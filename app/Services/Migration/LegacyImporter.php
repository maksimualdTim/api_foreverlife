<?php

declare(strict_types=1);

namespace App\Services\Migration;

use App\Enums\WalletType;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Services\Wallet\WalletPostingService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class LegacyImporter
{
    private const LEGACY_PARTNER_GROUP = 1;

    private Connection $target;

    private Closure $logger;

    private LegacyRankImporter $rankImporter;

    public function __construct(private readonly WalletPostingService $wallets)
    {
        $this->target = DB::connection('pgsql');
        $this->rankImporter =
            new LegacyRankImporter(
                $this->target,
            );
        $this->logger = static function (): void {
            //
        };
    }

    /**
     * @return array<int, LegacySource>
     */
    private function sources(): array
    {

        return [
            new LegacySource(
                market: 'UZ',
                connection: 'legacy_uz',
            ),
            new LegacySource(
                market: 'KZ',
                connection: 'legacy_kz',
            ),
        ];
    }

    public function run(
        ?callable $logger = null,
    ): array {

        if ($logger !== null) {
            $this->logger = Closure::fromCallable(
                $logger,
            );
        }

        /*
         * Сначала загружаем обе legacy базы.
         *
         * Target transaction пока не открываем, чтобы
         * не держать PostgreSQL transaction во время
         * чтения MySQL.
         */
        $datasets = [];

        foreach ($this->sources() as $source) {
            $legacy = DB::connection(
                $source->connection,
            );
            $this->log(
                sprintf(
                    '[%s] Loading legacy packages...',
                    $source->market,
                ),
            );
            $packages = $this->loadPackages(
                $legacy,
                $source,
            );
            $this->log(
                sprintf(
                    '[%s] Loaded %d legacy packages.',
                    $source->market,
                    count($packages),
                ),
            );
            $this->log(
                sprintf(
                    '[%s] Loading legacy users...',
                    $source->market,
                ),
            );
            $users = $this->loadUsers(
                $legacy,
                $source,
            );
            $this->log(
                sprintf(
                    '[%s] Loaded %d legacy users.',
                    $source->market,
                    count($users),
                ),
            );
            $this->log(
                sprintf(
                    '[%s] Loading legacy ranks...',
                    $source->market,
                ),
            );
            $ranks = $this->rankImporter
                ->load(
                    $legacy,
                    $source,
                );
            $this->log(
                sprintf(
                    '[%s] Loaded %d legacy ranks.',
                    $source->market,
                    count($ranks),
                ),
            );
            // Read and group financial source rows before opening the PostgreSQL transaction.
            // Legacy user IDs (not public `key`) are used in za/st/Forever+.
            $this->log(sprintf('[%s] Loading volume sources...', $source->market));
            $withoutUpgradeByUser = $this->loadWithoutUpgradeVolumes($legacy, $source);
            $kzDeltaByUser = $source->market === 'KZ'
                ? $this->loadKzCorrectionVolumes($legacy, $source)
                : [];
            $foreverPlusByUser = $source->market === 'UZ'
                ? $this->loadForeverPlusVolumes($legacy, $source)
                : [];
            $datasets[] = [
                'source' => $source,
                'packages' => $packages,
                'users' => $users,
                'ranks' => $ranks,
                'without_upgrade' => $withoutUpgradeByUser,
                'kz_correction' => $kzDeltaByUser,
                'forever_plus' => $foreverPlusByUser,
                'unplaced_hamkor' => $this->loadUnplacedHamkor($legacy, $source),
            ];
        }
        $marketReports = [];
        $this->target->beginTransaction();

        try {
            /*
             * Must be the first statement after BEGIN.
             */
            $this->target->statement(
                'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
            );
            /*
             * Проверяем target только один раз.
             *
             * После импорта UZ target уже, естественно,
             * не будет пустым, поэтому нельзя делать это
             * внутри importSource().
             */
            $this->ensureTargetEmpty();
            foreach ($datasets as $dataset) {
                /** @var LegacySource $source */
                $source = $dataset['source'];
                /** @var array $users */
                $users = $dataset['users'];
                /** @var array $packages */
                $packages = $dataset['packages'];
                /** @var array $ranks */
                $ranks = $dataset['ranks'];
                $this->log(
                    sprintf(
                        '[%s] Importing users...',
                        $source->market,
                    ),
                );
                /*
                 * Этот mapping намеренно локален для source.
                 *
                 * Поэтому KZ ref/chap/ong никогда не смогут
                 * разрешиться через UZ пользователя.
                 *
                 * key => target users.id
                 */
                $mapping = $this->importUsers(
                    $source,
                    $users,
                );
                $this->log(
                    sprintf(
                        '[%s] Importing sponsors...',
                        $source->market,
                    ),
                );
                $this->importSponsors(
                    $source,
                    $users,
                    $mapping,
                );
                $this->log(sprintf('[%s] Importing unpaid Hamkor bonus...', $source->market));
                $hamkor = $this->importHamkor($source, $users, $mapping, $dataset['unplaced_hamkor']);
                $this->log(
                    sprintf(
                        '[%s] Importing ranks...',
                        $source->market,
                    ),
                );
                $this->rankImporter
                    ->import(
                        $source,
                        $ranks,
                        $mapping,
                    );
                $this->log(
                    sprintf(
                        '[%s] Building binary tree...',
                        $source->market,
                    ),
                );
                $nodes = $this->buildTree(
                    $source,
                    $users,
                    $mapping,
                    $packages,
                    $dataset['without_upgrade'],
                    $dataset['kz_correction'],
                    $dataset['forever_plus'],
                );
                $this->log(
                    sprintf(
                        '[%s] Calculating upgrade and non-upgrade volumes...',
                        $source->market,
                    ),
                );
                $this->calculateVolumes(
                    $source,
                    $nodes,
                );
                $this->log(
                    sprintf(
                        '[%s] Persisting binary tree...',
                        $source->market,
                    ),
                );
                $this->persistTree(
                    $source,
                    $nodes,
                );
                $marketReports[$source->market] = [...$this->buildReport(
                    $source,
                    $users,
                    $nodes,
                ), 'hamkor' => $hamkor];
            }
            $this->target->commit();
        } catch (Throwable $e) {
            $this->target->rollBack();
            throw $e;
        }

        return $this->buildTotalReport(
            $marketReports,
        );
    }

    /** @return array{imported:int, already_imported:int, unmapped:int, needs_review:int} */
    public function importGiftBalances(): array
    {
        $report = ['imported' => 0, 'already_imported' => 0, 'unmapped' => 0, 'needs_review' => 0];
        foreach ($this->sources() as $source) {
            foreach (DB::connection($source->connection)->table('users')->select('id')->selectRaw('CAST(gift_balance AS CHAR) AS gift_balance')->where('gift_balance', '<>', 0)->orderBy('id')->lazyById(500) as $row) {
                $amount = $this->decimal((string) $row->gift_balance, $source->market.':gift:'.$row->id);
                $userId = $this->target->table('legacy_user_mappings')->where('market', $source->market)->where('legacy_user_id', $row->id)->value('user_id');
                if ($userId === null) {
                    $report['unmapped']++;

                    continue;
                }
                $result = $this->target->transaction(function () use ($userId, $source, $row, $amount): string {
                    $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
                    $reference = $source->market.':gift:'.$row->id;
                    if ($this->target->table('ledger_transactions')->where('reference_type', 'legacy_import')->where('reference_id', $reference)->exists()) {
                        return 'already_imported';
                    }
                    $account = LedgerAccount::where('user_id', $user->id)->where('asset_code', 'GIFT_BALANCE')->first();
                    if (! BigDecimal::of($user->gift_balance)->isZero() || ($account !== null && $account->entries()->exists())) {
                        $user->forceFill(['balance_review_required' => true])->save();

                        return 'needs_review';
                    }
                    $this->wallets->post($user, WalletType::GiftBalance, (string) $amount, 'legacy_import', $reference, ['opening_balance' => true, 'legacy_user_id' => $row->id, 'source' => $source->connection]);

                    return 'imported';
                });
                $report[$result]++;
            }
        }

        return $report;
    }

    private function loadPackages(
        Connection $legacy,
        LegacySource $source,
    ): array {
        $rows = $legacy->select(
            <<<'SQL'
            SELECT
                id,
                name,
                CAST(sum AS CHAR) AS volume
            FROM bolimlarga
            SQL,
        );
        $packages = [];

        foreach ($rows as $row) {
            $volume = $this->decimal(
                (string) $row->volume,
                sprintf(
                    '[%s] package_id=%d',
                    $source->market,
                    $row->id,
                ),
            );
            if (
                $volume->compareTo(
                    BigDecimal::of('0'),
                ) < 0
            ) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Negative package volume: package_id=%d volume=%s',
                        $source->market,
                        $row->id,
                        $volume,
                    ),
                );
            }
            $packages[(int) $row->id] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'volume' => $volume,
            ];
        }

        return $packages;
    }

    /**
     * Gross non-upgrade volume from za.hi=1 for each legacy user ID.
     * Do not subtract chap_w/ong_w here: those are separately stored payouts.
     *
     * @return array<int, BigDecimal>
     */
    private function loadWithoutUpgradeVolumes(Connection $legacy, LegacySource $source): array
    {

        return $this->loadGroupedDecimals(
            $legacy,
            $source,
            <<<'SQL'
                SELECT z.`user` AS legacy_user_id,
                       CAST(SUM(z.`sum`) AS CHAR) AS volume
                FROM za z
                WHERE z.hi = '1' AND z.`user` > 0
                GROUP BY z.`user`
            SQL,
            'za hi=1',
        );
    }

    /**
     * Same KZ correction as BranchPackagePlusStDelta in the Go legacy service.
     * Its SQL used <= for both endpoints; preserve the inclusive upper bound.
     * Delta is 230 per ST event, not 230 per user or per current VIP.
     *
     * @return array<int, BigDecimal>
     */
    private function loadKzCorrectionVolumes(Connection $legacy, LegacySource $source): array
    {
        $start = 1763299181;
        $end = 1767890618;
        $rows = $legacy->select(
            <<<'SQL'
                SELECT s.`user` AS legacy_user_id, COUNT(*) AS event_count
                FROM st s
                WHERE s.name IN ('Пакет куплен', 'Пакет апгрейд')
                  AND s.`sum` = 400
                  AND s.`user` > 0
                  AND CAST(s.`time` AS UNSIGNED) >= ?
                  AND CAST(s.`time` AS UNSIGNED) <= ?
                GROUP BY s.`user`
            SQL,
            [$start, $end],
        );
        $totals = [];

        foreach ($rows as $row) {
            $userId = (int) $row->legacy_user_id;
            $events = $this->decimal((string) $row->event_count, sprintf(
                '[%s] ST count user_id=%d', $source->market, $userId,
            ));
            $totals[$userId] = $events->multipliedBy('230');
        }

        return $totals;
    }

    /**
     * Forever+ legacy branch turnover consists of included, non-cancelled
     * orders and explicit volume adjustments. 50% is credited to the general
     * (with-upgrade) volume when constructing nodes, not here.
     *
     * @return array<int, BigDecimal>
     */
    private function loadForeverPlusVolumes(Connection $legacy, LegacySource $source): array
    {
        $orders = $this->loadGroupedDecimals(
            $legacy,
            $source,
            <<<'SQL'
                SELECT o.user_id AS legacy_user_id,
                       CAST(SUM(o.subtotal) AS CHAR) AS volume
                FROM forever_plus_orders o
                WHERE o.status <> 'cancelled'
                  AND o.volume_included = 1
                  AND o.user_id > 0
                GROUP BY o.user_id
            SQL,
            'Forever+ orders',
        );
        $adjustments = $this->loadGroupedDecimals(
            $legacy,
            $source,
            <<<'SQL'
                SELECT a.user_id AS legacy_user_id,
                       CAST(SUM(a.amount) AS CHAR) AS volume
                FROM forever_plus_volume_adjustments a
                WHERE a.user_id > 0
                GROUP BY a.user_id
            SQL,
            'Forever+ adjustments',
        );

        foreach ($adjustments as $userId => $volume) {
            $orders[$userId] = ($orders[$userId] ?? BigDecimal::of('0'))->plus($volume);
        }

        return $orders;
    }

    /**
     * Aggregate in MySQL once per source instead of recursively querying for
     * every partner. All amounts are converted from decimal strings without
     * passing through PHP floats.
     *
     * @return array<int, BigDecimal>
     */
    private function loadGroupedDecimals(
        Connection $legacy,
        LegacySource $source,
        string $sql,
        string $label,
    ): array {
        $result = [];

        foreach ($legacy->select($sql) as $row) {
            // These financial tables reference legacy users.id, NOT users.`key`.
            $userId = (int) $row->legacy_user_id;
            if ($userId <= 0) {
                // Unlinked legacy rows are not members of any binary subtree.
                continue;
            }
            $result[$userId] = $this->decimal(
                (string) ($row->volume ?? '0'),
                sprintf('[%s] %s user_id=%d', $source->market, $label, $userId),
            );
        }

        return $result;
    }

    private function loadUsers(
        Connection $legacy,
        LegacySource $source,
    ): array {
        // KZ's BranchPackagePlusStDelta uses vip_int; UZ uses vip.
        $vipColumn = $source->market === 'KZ' ? 'vip_int' : 'vip';
        $giftColumn = $legacy->getSchemaBuilder()->hasColumn('users', 'gift_balance') ? "COALESCE(CAST(gift_balance AS CHAR), '0')" : "'0'";
        $rows = $legacy->select(
            <<<SQL
            SELECT
                id,
                `key` AS legacy_key,
                {$giftColumn} AS gift_balance,
                `group` AS legacy_group,
                COALESCE(username, '') AS first_name,
                COALESCE(userfam, '') AS last_name,
                COALESCE(login, '') AS phone,
                COALESCE(password, '') AS password_hash,
                COALESCE(ban, 1) AS ban,
                COALESCE(ref, 0) AS sponsor_key,
                COALESCE(reg_date, 0) AS registered_at,
                COALESCE(
                    CAST(sum AS CHAR),
                    '0'
                ) AS balance,
                COALESCE(CAST(wallet AS CHAR), '0') AS hamkor_balance,
                COALESCE(
                    CAST(chap AS CHAR),
                    '0'
                ) AS left_key,
                COALESCE(
                    CAST(ong AS CHAR),
                    '0'
                ) AS right_key,
                COALESCE(
                    CAST(chap_w AS CHAR),
                    '0'
                ) AS paid_left_without_upgrade,
                COALESCE(
                    CAST(ong_w AS CHAR),
                    '0'
                ) AS paid_right_without_upgrade,
                COALESCE(
                    CAST({$vipColumn} AS CHAR),
                    '0'
                ) AS vip_id
            FROM users
            WHERE `key` > 0
            ORDER BY id
            SQL,
        );
        $users = [];
        $seenKeys = [];

        foreach ($rows as $row) {
            $key = $this->parseLegacyKey((string) $row->legacy_key);
            if ($key <= 0) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Legacy user has invalid key: id=%d key=%d',
                        $source->market,
                        $row->id,
                        $key,
                    ),
                );
            }
            /*
             * Duplicate key внутри ОДНОЙ страны запрещён.
             *
             * Но одинаковый key между UZ и KZ разрешён,
             * потому что loadUsers() вызывается отдельно.
             */
            if (isset($seenKeys[$key])) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Duplicate legacy key=%d users=%d,%d',
                        $source->market,
                        $key,
                        $seenKeys[$key],
                        $row->id,
                    ),
                );
            }
            $seenKeys[$key] = (int) $row->id;
            $users[] = [
                'id' => (int) $row->id,
                'key' => $key,
                'group' => (int) $row->legacy_group,
                'first_name' => trim(
                    (string) $row->first_name,
                ),
                'last_name' => trim(
                    (string) $row->last_name,
                ),
                'phone' => trim(
                    (string) $row->phone,
                ),
                'password_hash' => (string) $row->password_hash,
                /*
                 * Legacy:
                 * ban = 1 means NOT banned.
                 */
                'banned' => (int) $row->ban !== 1,
                'sponsor_key' => $this->parseLegacyKey((string) $row->sponsor_key),
                'registered_at' => (int) $row->registered_at,
                'balance' => $this->decimal(
                    (string) $row->balance,
                    sprintf(
                        '[%s] balance user_key=%d',
                        $source->market,
                        $key,
                    ),
                ),
                'gift_balance' => $this->decimal((string) $row->gift_balance, $source->market.':gift:'.$row->id),
                'hamkor_balance' => $this->decimal((string) $row->hamkor_balance, $source->market.':hamkor:'.$row->id),
                'left_key' => $this->parseLegacyKey(
                    (string) $row->left_key,
                ),
                'right_key' => $this->parseLegacyKey(
                    (string) $row->right_key,
                ),
                'paid_left_without_upgrade' => $this->decimal(
                    (string) $row->paid_left_without_upgrade,
                    sprintf('[%s] chap_w user_key=%d', $source->market, $key),
                ),
                'paid_right_without_upgrade' => $this->decimal(
                    (string) $row->paid_right_without_upgrade,
                    sprintf('[%s] ong_w user_key=%d', $source->market, $key),
                ),
                'vip_id' => $this->parseLegacyInteger(
                    (string) $row->vip_id,
                ),
            ];
        }

        return $users;
    }

    /**
     * @return array<int, int>
     *
     * legacy key => target users.id
     */
    private function importUsers(
        LegacySource $source,
        array $users,
    ): array {
        $mapping = [];

        foreach ($users as $user) {
            $role = $this->legacyRole(
                $user['group'],
            );
            $publicId = (string) $user['key'];
            if (strlen($publicId) > 8) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Legacy public ID exceeds VARCHAR(8): key=%d',
                        $source->market,
                        $user['key'],
                    ),
                );
            }
            $status = $user['banned']
                ? 'blocked'
                : 'active';
            $activatedAt =
                $this->legacyTimestamp(
                    $user['registered_at'],
                );
            $phone = $this->legacyPhone(
                $user['phone'],
            );
            if ($phone === null) {
                throw new RuntimeException(sprintf(
                    '[%s] Missing phone: legacy_user_id=%d key=%d; resolve source data before import.',
                    $source->market, $user['id'], $user['key'],
                ));
            }
            /*
             * IMPORTANT:
             *
             * Query Builder is intentional here.
             *
             * Do not use User::create(), otherwise the
             * "hashed" model cast would hash this value again.
             */
            $targetUserId = $this->target
                ->table('users')
                ->insertGetId(
                    [
                        'market' => $source->market,
                        'public_id' => $publicId,
                        'first_name' => $user['first_name'],
                        'last_name' => $user['last_name'],
                        'phone' => $phone,
                        'password' => $this->legacyPasswordHash(
                            $user['password_hash'],
                        ),
                        'role' => $role,
                        'status' => $status,
                        // Bonuses, the users list and unbanning rely on banned_at, not on the status.
                        'banned_at' => $user['banned'] ? CarbonImmutable::now() : null,
                        /*
                         * Deliberately NOT migrated.
                         *
                         * Old Telegram IDs cannot be
                         * trusted as proof of ownership.
                         */
                        'telegram_user_id' => null,
                        'balance' => (string) $user['balance'],
                        'gift_balance' => '0.00',
                        'balance_review_required' => $user['balance']->isNegative() || $user['gift_balance']->isNegative(),
                        'activated_at' => $activatedAt,
                        'created_at' => $activatedAt,
                        'updated_at' => CarbonImmutable::now(),
                    ],
                    'id',
                );
            $targetUserId =
                (int) $targetUserId;
            /*
             * Plain insert, not firstOrCreate(): inside a transaction
             * createOrFirst() opens a SAVEPOINT per call, and every
             * subtransaction XID holds a lock-table slot until COMMIT.
             * Thousands of users exhaust max_locks_per_transaction.
             * The target is verified empty, so no existence check is needed.
             */
            $this->target
                ->table('ledger_accounts')
                ->insert([
                    ['user_id' => $targetUserId, 'asset_code' => 'BALANCE', 'type' => 'user'],
                    ['user_id' => $targetUserId, 'asset_code' => 'GIFT_BALANCE', 'type' => 'user'],
                ]);
            if (! $user['gift_balance']->isZero()) {
                $this->wallets->post(User::findOrFail($targetUserId), WalletType::GiftBalance, (string) $user['gift_balance'], 'legacy_import', $source->market.':gift:'.$user['id'], ['opening_balance' => true, 'legacy_user_id' => $user['id'], 'source' => $source->connection]);
            }
            /*
             * Persist legacy -> new mapping.
             *
             * Нужен не только для дерева, но и позже для:
             *
             * - summs.user
             * - summs.ank
             * - cp_user_id
             * - purchases
             * - bonus history
             * - прочих legacy references
             */
            $this->target
                ->table('legacy_user_mappings')
                ->insert([
                    'market' => $source->market,
                    'legacy_user_id' => $user['id'],
                    'legacy_key' => $user['key'],
                    'user_id' => $targetUserId,
                    'created_at' => CarbonImmutable::now(),
                ]);
            /*
             * Этот mapping нужен только для текущей
             * страны и текущего запуска buildTree().
             */
            $mapping[$user['key']] =
                $targetUserId;
        }

        return $mapping;
    }

    /**
     * Hamkor bonus of referrals who bought a package but were not placed in the tree: the legacy system moves it to the
     * sponsor's wallet (st.ak 5 → 1) only on placement. `user` is the sponsor who earned it, `ank` the partner who bought.
     *
     * @return list<array{id: int, sponsor_id: int, referral_id: int, amount: BigDecimal}>
     */
    private function loadUnplacedHamkor(Connection $legacy, LegacySource $source): array
    {
        return array_map(fn (object $row): array => ['id' => (int) $row->id, 'sponsor_id' => (int) $row->sponsor_id, 'referral_id' => (int) $row->referral_id,
            'amount' => $this->decimal((string) $row->amount, $source->market.':st:'.$row->id)], $legacy->select(<<<'SQL'
                SELECT s.id, s.`user` AS sponsor_id, s.ank AS referral_id, s.`sum` AS amount
                FROM st s
                WHERE s.nimaga = 13 AND s.ak = 5
                ORDER BY s.id
            SQL));
    }

    /**
     * Keeps the Hamkor bonus the legacy system has not paid out yet (users.wallet and the bonus of unplaced referrals) for the
     * next accrual run. A bonus whose sponsor or referral no longer exists is only reported.
     *
     * @param  list<array<string, mixed>>  $users
     * @param  array<int, int>  $mapping  legacy key => target users.id
     * @param  list<array{id: int, sponsor_id: int, referral_id: int, amount: BigDecimal}>  $unplaced
     * @return array{partners: int, wallet: string, unplaced: string, skipped: string}
     */
    private function importHamkor(LegacySource $source, array $users, array $mapping, array $unplaced): array
    {
        $targetIds = [];
        $totals = array_fill_keys(['wallet', 'unplaced', 'skipped'], BigDecimal::zero());
        $rows = [];
        foreach ($users as $user) {
            $targetIds[$user['id']] = $mapping[$user['key']];
            if ($user['hamkor_balance']->isNegative()) {
                throw new RuntimeException(sprintf('[%s] Negative Hamkor wallet: legacy_user_id=%d amount=%s', $source->market, $user['id'], $user['hamkor_balance']));
            }
            if ($user['hamkor_balance']->isPositive()) {
                $rows[] = ['user_id' => $mapping[$user['key']], 'market' => $source->market, 'source' => 'users', 'legacy_id' => $user['id'], 'amount' => (string) $user['hamkor_balance']];
                $totals['wallet'] = $totals['wallet']->plus($user['hamkor_balance']);
            }
        }
        foreach ($unplaced as $bonus) {
            if (! isset($targetIds[$bonus['sponsor_id']], $targetIds[$bonus['referral_id']]) || ! $bonus['amount']->isPositive()) {
                $totals['skipped'] = $totals['skipped']->plus($bonus['amount']);

                continue;
            }
            $rows[] = ['user_id' => $targetIds[$bonus['sponsor_id']], 'market' => $source->market, 'source' => 'st', 'legacy_id' => $bonus['id'], 'amount' => (string) $bonus['amount']];
            $totals['unplaced'] = $totals['unplaced']->plus($bonus['amount']);
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            $this->target->table('legacy_hamkor_balances')->insert($chunk);
        }

        return ['partners' => count(array_unique(array_column($rows, 'user_id'))), ...array_map(fn (BigDecimal $total): string => (string) $total->toScale(2, RoundingMode::HalfUp), $totals)];
    }

    private function importSponsors(
        LegacySource $source,
        array $users,
        array $mapping,
    ): void {

        foreach ($users as $user) {
            $sponsorKey =
                $user['sponsor_key'];
            if ($sponsorKey <= 0) {
                continue;
            }
            $userId =
                $mapping[$user['key']]
                ?? null;
            if ($userId === null) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] User mapping not found: key=%d',
                        $source->market,
                        $user['key'],
                    ),
                );
            }
            /*
             * IMPORTANT:
             *
             * Sponsor ищется ТОЛЬКО в mapping текущей
             * страны.
             *
             * Никакого fallback в другую страну.
             */
            $sponsorId =
                $mapping[$sponsorKey]
                ?? null;
            if ($sponsorId === null) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Sponsor mapping not found: user_key=%d sponsor_key=%d',
                        $source->market,
                        $user['key'],
                        $sponsorKey,
                    ),
                );
            }
            if ($userId === $sponsorId) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] User references itself as sponsor: key=%d',
                        $source->market,
                        $user['key'],
                    ),
                );
            }
            $affected = $this->target
                ->table('users')
                ->where('id', $userId)
                ->update([
                    'sponsor_id' => $sponsorId,
                    'updated_at' => CarbonImmutable::now(),
                ]);
            if ($affected !== 1) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Unexpected sponsor update count: user_key=%d rows=%d',
                        $source->market,
                        $user['key'],
                        $affected,
                    ),
                );
            }
        }
    }

    private function buildTree(
        LegacySource $source,
        array $users,
        array $mapping,
        array $packages,
        array $withoutUpgradeByUser,
        array $kzDeltaByUser,
        array $foreverPlusByUser,
    ): array {
        $nodes = [];

        foreach ($users as $user) {
            if (
                $user['group']
                !== self::LEGACY_PARTNER_GROUP
            ) {
                continue;
            }
            $targetUserId =
                $mapping[$user['key']]
                ?? null;
            if ($targetUserId === null) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Target user mapping not found: legacy_key=%d',
                        $source->market,
                        $user['key'],
                    ),
                );
            }
            $ownVolume =
                BigDecimal::of('0');
            if ($user['vip_id'] > 0) {
                $package =
                    $packages[$user['vip_id']]
                    ?? null;
                if ($package === null) {
                    throw new RuntimeException(
                        sprintf(
                            '[%s] Package not found: user_key=%d vip=%d',
                            $source->market,
                            $user['key'],
                            $user['vip_id'],
                        ),
                    );
                }
                $ownVolume =
                    $package['volume'];
            }
            $legacyUserId = $user['id'];
            $ownWithoutUpgrade = $withoutUpgradeByUser[$legacyUserId]
                ?? BigDecimal::of('0');
            $kzCorrection = $kzDeltaByUser[$legacyUserId]
                ?? BigDecimal::of('0');
            $foreverPlusCredit = isset($foreverPlusByUser[$legacyUserId])
                ? $foreverPlusByUser[$legacyUserId]->multipliedBy('0.5')
                : BigDecimal::of('0');
            $ownVolume = $ownVolume->plus($kzCorrection)->plus($foreverPlusCredit);
            /*
             * nodes индексируется legacy key ТОЛЬКО
             * внутри текущего source.
             *
             * Поэтому одинаковый key в UZ/KZ не мешает.
             */
            $nodes[$user['key']] = [
                'legacy' => $user,
                'target_user_id' => $targetUserId,
                'parent_key' => 0,
                'position' => null,
                'own_upgrade_volume' => $ownVolume,
                'own_without_upgrade_volume' => $ownWithoutUpgrade,
                'kz_correction_volume' => $kzCorrection,
                'forever_plus_credit' => $foreverPlusCredit,
                'left_upgrade_volume' => BigDecimal::of('0'),
                'right_upgrade_volume' => BigDecimal::of('0'),
                'subtree_upgrade_volume' => BigDecimal::of('0'),
                'left_without_upgrade_volume' => BigDecimal::of('0'),
                'right_without_upgrade_volume' => BigDecimal::of('0'),
                'subtree_without_upgrade_volume' => BigDecimal::of('0'),
            ];
        }

        foreach ($nodes as $key => $node) {
            $legacy = $node['legacy'];
            if ($legacy['left_key'] > 0) {
                $this->attachChild(
                    $source,
                    $nodes,
                    $key,
                    $legacy['left_key'],
                    'left',
                );
            }
            if ($legacy['right_key'] > 0) {
                $this->attachChild(
                    $source,
                    $nodes,
                    $key,
                    $legacy['right_key'],
                    'right',
                );
            }
        }

        return $nodes;
    }

    private function attachChild(
        LegacySource $source,
        array &$nodes,
        int $parentKey,
        int $childKey,
        string $position,
    ): void {

        if ($parentKey === $childKey) {
            throw new RuntimeException(
                sprintf(
                    '[%s] Self reference: user_key=%d position=%s',
                    $source->market,
                    $parentKey,
                    $position,
                ),
            );
        }

        /*
         * Если KZ ссылается на key, которого нет в KZ,
         * здесь будет ошибка.
         *
         * Мы НИКОГДА не ищем его в UZ.
         */

        if (! isset($nodes[$childKey])) {
            throw new RuntimeException(
                sprintf(
                    '[%s] Binary child not found: parent_key=%d child_key=%d position=%s',
                    $source->market,
                    $parentKey,
                    $childKey,
                    $position,
                ),
            );
        }

        if (
            $nodes[$childKey]['parent_key']
            !== 0
        ) {
            throw new RuntimeException(
                sprintf(
                    '[%s] Binary node has multiple parents: child_key=%d existing_parent=%d new_parent=%d',
                    $source->market,
                    $childKey,
                    $nodes[$childKey]['parent_key'],
                    $parentKey,
                ),
            );
        }
        $nodes[$childKey]['parent_key'] =
            $parentKey;
        $nodes[$childKey]['position'] =
            $position;
    }

    private function calculateVolumes(
        LegacySource $source,
        array &$nodes,
    ): void {

        /*
         * 0 = unvisited
         * 1 = visiting
         * 2 = done
         */
        $state = [];

        foreach (array_keys($nodes) as $key) {
            $this->calculateNodeVolume(
                $source,
                $key,
                $nodes,
                $state,
            );
        }
    }

    private function calculateNodeVolume(
        LegacySource $source,
        int $key,
        array &$nodes,
        array &$state,
    ): void {

        if (! isset($nodes[$key])) {
            throw new RuntimeException(
                sprintf(
                    '[%s] Tree node not found: key=%d',
                    $source->market,
                    $key,
                ),
            );
        }
        $currentState =
            $state[$key] ?? 0;

        if ($currentState === 1) {
            throw new RuntimeException(
                sprintf(
                    '[%s] Cycle detected at user_key=%d',
                    $source->market,
                    $key,
                ),
            );
        }

        if ($currentState === 2) {
            return;
        }
        $state[$key] = 1;
        $legacy =
            $nodes[$key]['legacy'];
        $leftVolume =
            BigDecimal::of('0');
        $rightVolume =
            BigDecimal::of('0');
        $leftWithoutUpgrade = BigDecimal::of('0');
        $rightWithoutUpgrade = BigDecimal::of('0');

        if ($legacy['left_key'] > 0) {
            $leftKey = $legacy['left_key'];
            $this->calculateNodeVolume($source, $leftKey, $nodes, $state);
            $leftVolume = $nodes[$leftKey]['subtree_upgrade_volume'];
            $leftWithoutUpgrade = $nodes[$leftKey]['subtree_without_upgrade_volume'];
        }

        if ($legacy['right_key'] > 0) {
            $rightKey = $legacy['right_key'];
            $this->calculateNodeVolume($source, $rightKey, $nodes, $state);
            $rightVolume = $nodes[$rightKey]['subtree_upgrade_volume'];
            $rightWithoutUpgrade = $nodes[$rightKey]['subtree_without_upgrade_volume'];
        }
        $nodes[$key][
            'left_upgrade_volume'
        ] = $leftVolume;
        $nodes[$key][
            'right_upgrade_volume'
        ] = $rightVolume;
        $subtree =
            $nodes[$key]['own_upgrade_volume']
                ->plus($leftVolume)
                ->plus($rightVolume);
        $nodes[$key][
            'subtree_upgrade_volume'
        ] = $subtree;
        $nodes[$key]['left_without_upgrade_volume'] = $leftWithoutUpgrade;
        $nodes[$key]['right_without_upgrade_volume'] = $rightWithoutUpgrade;
        $nodes[$key]['subtree_without_upgrade_volume'] =
            $nodes[$key]['own_without_upgrade_volume']
                ->plus($leftWithoutUpgrade)
                ->plus($rightWithoutUpgrade);
        $state[$key] = 2;
    }

    private function persistTree(
        LegacySource $source,
        array $nodes,
    ): void {

        /*
         * First create every node without parent.
         *
         * UZ и KZ users имеют разные target user_id,
         * поэтому PK user_id не конфликтует.
         */
        $rows = [];

        foreach ($nodes as $node) {
            $rows[] = [
                'user_id' => $node['target_user_id'],
            ];
        }

        foreach (
            array_chunk($rows, 1000) as $chunk
        ) {
            $this->target
                ->table('binary_tree_nodes')
                ->insert($chunk);
        }

        /*
         * Assign parent / position afterwards.
         */

        foreach ($nodes as $node) {
            if ($node['parent_key'] === 0) {
                continue;
            }
            $parent =
                $nodes[$node['parent_key']]
                ?? null;
            if ($parent === null) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Parent node not found: child_key=%d parent_key=%d',
                        $source->market,
                        $node['legacy']['key'],
                        $node['parent_key'],
                    ),
                );
            }
            $affected = $this->target
                ->table('binary_tree_nodes')
                ->where(
                    'user_id',
                    $node['target_user_id'],
                )
                ->update([
                    'parent_user_id' => $parent['target_user_id'],
                    'position' => $node['position'],
                    'updated_at' => CarbonImmutable::now(),
                ]);
            if ($affected !== 1) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Unexpected binary node update count: child_key=%d rows=%d',
                        $source->market,
                        $node['legacy']['key'],
                        $affected,
                    ),
                );
            }
        }

        /*
         * Persist calculated aggregates.
         */
        $volumes = [];

        foreach ($nodes as $node) {
            $volumes[] = [
                'user_id' => $node['target_user_id'],
                'left_volume_without_upgrade' => (string) $node['left_without_upgrade_volume'],
                'right_volume_without_upgrade' => (string) $node['right_without_upgrade_volume'],
                'left_volume_with_upgrade' => (string) $node[
                        'left_upgrade_volume'
                    ],
                'right_volume_with_upgrade' => (string) $node[
                        'right_upgrade_volume'
                    ],
                // Backwards compatibility: previously stored chap_w in this column.
                'consumed_volume_without_upgrade' => (string) $node['legacy']['paid_left_without_upgrade'],
                // New independent paid-out sides. Requires the accompanying migration.
                'left_paid_volume_without_upgrade' => (string) $node['legacy']['paid_left_without_upgrade'],
                'right_paid_volume_without_upgrade' => (string) $node['legacy']['paid_right_without_upgrade'],
                // Step bonus counters start from the legacy non-upgrade volume and the matched volume already paid.
                'step_left_volume' => (string) $node['left_without_upgrade_volume'],
                'step_right_volume' => (string) $node['right_without_upgrade_volume'],
                'step_paid_volume' => (string) BigDecimal::min($node['left_without_upgrade_volume'], $node['right_without_upgrade_volume'],
                    BigDecimal::max($node['legacy']['paid_left_without_upgrade'], $node['legacy']['paid_right_without_upgrade'])),
                'updated_at' => CarbonImmutable::now(),
            ];
        }

        foreach (
            array_chunk(
                $volumes,
                1000,
            ) as $chunk
        ) {
            $this->target
                ->table('binary_tree_volumes')
                ->insert($chunk);
        }
    }

    private function ensureTargetEmpty(): void
    {
        $tables = [
            'user_rank_history',
            'binary_tree_volumes',
            'binary_tree_nodes',
            'legacy_user_mappings',
            'users',
        ];

        foreach ($tables as $table) {
            if (
                $this->target
                    ->table($table)
                    ->exists()
            ) {
                throw new RuntimeException(
                    sprintf(
                        'Target table %s is not empty; refusing legacy import',
                        $table,
                    ),
                );
            }
        }
    }

    private function buildReport(
        LegacySource $source,
        array $users,
        array $nodes,
    ): array {
        $roots = 0;
        $totalOwnUpgradeVolume = BigDecimal::of('0');
        $totalOwnWithoutUpgradeVolume = BigDecimal::of('0');
        $totalKzCorrectionVolume = BigDecimal::of('0');
        $totalForeverPlusCredit = BigDecimal::of('0');

        foreach ($nodes as $node) {
            if ($node['parent_key'] === 0) {
                $roots++;
            }
            $totalOwnUpgradeVolume = $totalOwnUpgradeVolume->plus($node['own_upgrade_volume']);
            $totalOwnWithoutUpgradeVolume = $totalOwnWithoutUpgradeVolume->plus($node['own_without_upgrade_volume']);
            $totalKzCorrectionVolume = $totalKzCorrectionVolume->plus($node['kz_correction_volume']);
            $totalForeverPlusCredit = $totalForeverPlusCredit->plus($node['forever_plus_credit']);
        }

        return [
            'balances_for_review' => array_values(array_map(fn (array $user): array => ['legacy_user_id' => $user['id'], 'balance' => (string) $user['balance']], array_filter($users, fn (array $user): bool => $user['balance']->isNegative() || $user['gift_balance']->isNegative()))),
            'market' => $source->market,
            'users' => count($users),
            'tree_nodes' => count($nodes),
            'roots' => $roots,
            'total_own_upgrade_volume' => (string) $totalOwnUpgradeVolume,
            'total_own_without_upgrade_volume' => (string) $totalOwnWithoutUpgradeVolume,
            'total_kz_correction_volume' => (string) $totalKzCorrectionVolume,
            'total_forever_plus_credit' => (string) $totalForeverPlusCredit,
        ];
    }

    private function buildTotalReport(
        array $marketReports,
    ): array {
        $users = 0;
        $treeNodes = 0;
        $roots = 0;
        $totalOwnUpgradeVolume = BigDecimal::of('0');
        $totalOwnWithoutUpgradeVolume = BigDecimal::of('0');
        $totalKzCorrectionVolume = BigDecimal::of('0');
        $totalForeverPlusCredit = BigDecimal::of('0');

        foreach ($marketReports as $report) {
            $users +=
                $report['users'];
            $treeNodes +=
                $report['tree_nodes'];
            $roots +=
                $report['roots'];
            foreach ([
                'total_own_upgrade_volume' => 'totalOwnUpgradeVolume',
                'total_own_without_upgrade_volume' => 'totalOwnWithoutUpgradeVolume',
                'total_kz_correction_volume' => 'totalKzCorrectionVolume',
                'total_forever_plus_credit' => 'totalForeverPlusCredit',
            ] as $field => $aggregate) {
                $$aggregate = $$aggregate->plus(BigDecimal::of($report[$field]));
            }
        }

        /*
         * Старые top-level поля сохраняем.
         *
         * Если существующая artisan command ожидает:
         *
         * report['users']
         * report['tree_nodes']
         * report['roots']
         *
         * она продолжит работать.
         */

        return [
            'users' => $users,
            'tree_nodes' => $treeNodes,
            'roots' => $roots,
            'total_own_upgrade_volume' => (string) $totalOwnUpgradeVolume,
            'total_own_without_upgrade_volume' => (string) $totalOwnWithoutUpgradeVolume,
            'total_kz_correction_volume' => (string) $totalKzCorrectionVolume,
            'total_forever_plus_credit' => (string) $totalForeverPlusCredit,
            'markets' => $marketReports,
        ];
    }

    private function legacyRole(
        int $group,
    ): string {

        return match ($group) {
            1 => 'partner',
            3 => 'accountant',
            4 => 'manager',
            5 => 'storekeeper',
            6 => 'admin',
            default => throw new RuntimeException(
                sprintf(
                    'Unsupported legacy user group: %d',
                    $group,
                ),
            ),
        };
    }

    private function legacyPasswordHash(
        string $hash,
    ): string {

        return '$legacy$'.$hash;
    }

    private function legacyTimestamp(
        int $value,
    ): CarbonImmutable {

        if ($value <= 0) {
            return CarbonImmutable::now();
        }

        return CarbonImmutable::createFromTimestamp(
            $value,
        );
    }

    /**
     * Legacy login -> normalized phone.
     *
     * Пустые значения и "0" не должны превращаться
     * в "+0".
     */
    private function legacyPhone(
        string $raw,
    ): ?string {
        $raw = trim($raw);

        if (
            $raw === ''
            || preg_match('/^0+$/', $raw) === 1
        ) {
            return null;
        }
        $digits = preg_replace(
            '/\D+/',
            '',
            $raw,
        );

        if (
            $digits === null
            || $digits === ''
            || preg_match('/^0+$/', $digits) === 1
        ) {
            return null;
        }

        /*
         * Не пытаемся угадывать код страны.
         *
         * Legacy уже хранит номера вроде:
         *
         * 998901234567
         * 77012345678
         */

        return '+'.$digits;
    }

    private function parseLegacyKey(
        string $raw,
    ): int {
        $raw = trim($raw);

        if (
            $raw === ''
            || $raw === '0'
        ) {
            return 0;
        }

        /*
         * Некоторые старые numeric поля могут
         * прийти как "123.0".
         */

        if (
            ! preg_match(
                '/^\+?(\d+)(?:\.(\d+))?$/',
                $raw,
                $matches,
            )
        ) {
            throw new RuntimeException(
                sprintf(
                    'Invalid legacy key: %s',
                    $raw,
                ),
            );
        }
        $fraction =
            $matches[2] ?? '';

        if (
            $fraction !== ''
            && trim($fraction, '0') !== ''
        ) {
            throw new RuntimeException(
                sprintf(
                    'Fractional legacy key: %s',
                    $raw,
                ),
            );
        }

        if (BigDecimal::of($matches[1])->isGreaterThan((string) PHP_INT_MAX)) {
            throw new RuntimeException(sprintf('Legacy key exceeds supported integer range: %s', $raw));
        }
        $value = (int) $matches[1];

        if ($value < 0) {
            throw new RuntimeException(
                sprintf(
                    'Negative legacy key: %s',
                    $raw,
                ),
            );
        }

        return $value;
    }

    private function parseLegacyInteger(
        string $raw,
    ): int {
        $raw = trim($raw);

        if (
            $raw === ''
            || $raw === '0'
        ) {
            return 0;
        }

        if (
            ! preg_match(
                '/^[+-]?\d+$/',
                $raw,
            )
        ) {
            throw new RuntimeException(
                sprintf(
                    'Invalid legacy integer: %s',
                    $raw,
                ),
            );
        }

        return (int) $raw;
    }

    private function decimal(
        string $value,
        string $context,
    ): BigDecimal {
        $value = trim($value);

        try {
            return BigDecimal::of(
                $value,
            );
        } catch (Throwable $e) {
            throw new RuntimeException(
                sprintf(
                    'Invalid decimal: %s value=%s',
                    $context,
                    $value,
                ),
                previous: $e,
            );
        }
    }

    private function log(
        string $message,
    ): void {
        ($this->logger)($message);
    }
}
