<?php

declare(strict_types=1);

namespace App\Services\Migration;

use App\Models\Order;
use App\Models\PackageEntitlement;
use App\Models\RankReward;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Imports the legacy data behind the admin reports (idempotent, re-runnable):
 *
 * - `za` package purchases and upgrades → order history (no activity period,
 *   no PV), so a referral who already bought in the legacy
 *   system no longer earns their sponsor the invite bonus again;
 * - the last of those orders per user → user_programs, so the user stays
 *   active for the package's number of months from that purchase or upgrade;
 *   a running Pro also gets a package_entitlement without a variant, so it can
 *   be upgraded by the rules opened to legacy packages in the admin panel;
 * - `sa` travel and car (auto) bonuses → rank_rewards;
 * - the `users.gift_received` mark → users, so a gift is not handed out twice;
 * - hamkor (invite) and step bonuses, card top-ups and the turnover that is
 *   not a package order (Forever+, regional fees) → legacy_report_entries.
 *
 * Rows of users without a legacy_user_mappings row are skipped and counted.
 */
final class LegacyReportImporter
{
    private const CHUNK = 500;

    private const TIMEZONE = 'Asia/Tashkent';

    /**
     * Legacy package id (Start, Pro, Elite) => program and months of activity. The discontinued Lux and Premium
     * packages are not listed and grant no activity.
     *
     * @var array<int, array{program: string, months: int}>
     */
    public const PACKAGE_PROGRAMS = [
        1 => ['program' => 'A', 'months' => 3],
        3 => ['program' => 'B', 'months' => 10],
        5 => ['program' => 'C', 'months' => 18],
    ];

    private Closure $logger;

    /** @var array<int, int> legacy user id => target user id */
    private array $users = [];

    /** @var array<int, array<string, mixed>> target user id => snapshot */
    private array $snapshots = [];

    /** @var array<string, int> */
    private array $report = [];

    public function __construct(private readonly ActivityPeriodService $periods)
    {
        $this->logger = static function (): void {};
    }

    /**
     * @param  array<int, string>  $markets
     * @return array<string, int>
     */
    public function run(array $markets = ['UZ', 'KZ'], ?callable $logger = null, bool $dryRun = false): array
    {
        if ($logger !== null) {
            $this->logger = Closure::fromCallable($logger);
        }
        $this->report = ['orders' => 0, 'orders_updated' => 0, 'programs' => 0, 'programs_updated' => 0, 'programs_skipped' => 0, 'upgrade_entitlements' => 0, 'rank_rewards' => 0, 'rank_rewards_updated' => 0, 'gifts' => 0, 'invite' => 0, 'step' => 0, 'card_topup' => 0, 'turnover' => 0, 'already_imported' => 0, 'unmapped' => 0];
        if ($dryRun) {
            DB::beginTransaction();
        }
        try {
            foreach ($markets as $market) {
                $source = new LegacySource(market: $market, connection: 'legacy_'.strtolower($market));
                $legacy = DB::connection($source->connection);
                $this->users = DB::table('legacy_user_mappings')->where('market', $market)->pluck('user_id', 'legacy_user_id')->map(fn ($id): int => (int) $id)->all();
                $this->snapshots = [];
                $this->log("[$market] Importing package orders...");
                $this->importOrders($legacy, $source);
                $this->log("[$market] Importing travel and car bonuses...");
                $this->importRankRewards($legacy, $source);
                $this->log("[$market] Importing received gifts...");
                $this->importGifts($legacy);
                $this->log("[$market] Importing bonuses, card top-ups and turnover...");
                $this->importEntries($legacy, $source);
            }
            $this->log('Activating programs by the last package...');
            $this->activatePrograms();
        } finally {
            if ($dryRun) {
                DB::rollBack();
            }
        }

        return $this->report;
    }

    private function importOrders(Connection $legacy, LegacySource $source): void
    {
        $packages = $legacy->table('bolimlarga')->pluck('name', 'id')->all();
        $regions = DB::table('regions')->where('legacy_source', $source->connection)->pluck('id', 'legacy_id')->all();
        $districts = DB::table('districts')->where('legacy_source', $source->connection)->get(['id', 'legacy_id', 'region_id', 'name'])->keyBy('legacy_id');
        $regionNames = DB::table('regions')->pluck('name', 'id')->all();
        $legacy->table('za')->whereIn('hi', [1, 2])->orderBy('id')
            ->select(['id', 'tavarlar', 'package_variant_name', 'viloyat', 'tuman', 'com', 'add', 'sum', 'user', 'ak', 'hi', 'time'])
            ->chunkById(self::CHUNK, function (Collection $rows) use ($legacy, $source, $packages, $regions, $districts, $regionNames): void {
                $contents = $legacy->table('order_package_variant_items')->whereIn('order_id', $rows->pluck('id'))->orderBy('id')
                    ->get(['order_id', 'product_name', 'product_code', 'qty'])->groupBy('order_id');
                DB::transaction(function () use ($rows, $source, $packages, $regions, $districts, $regionNames, $contents): void {
                    $existing = Order::where('legacy_market', $source->market)->whereIn('legacy_id', $rows->pluck('id'))->get(['id', 'legacy_id', 'status'])->keyBy('legacy_id');
                    foreach ($rows as $row) {
                        $delivered = (int) $row->ak === 1;
                        if ($existing->has($row->id)) {
                            $order = $existing->get($row->id);
                            if ($delivered && $order->status !== 'delivered') {
                                $order->update(['status' => 'delivered', 'delivered_at' => now()]);
                                $this->report['orders_updated']++;
                            } else {
                                $this->report['already_imported']++;
                            }

                            continue;
                        }
                        $userId = $this->user((int) $row->user);
                        if ($userId === null) {
                            continue;
                        }
                        $time = $this->time($row->time, $source, 'za', $row->id);
                        $sum = $this->money($row->sum, $source, 'za', $row->id);
                        $packageId = (int) $row->tavarlar;
                        $package = (string) ($packages[$packageId] ?? 'Пакет');
                        $variant = trim((string) ($row->package_variant_name ?? ''));
                        $district = $districts->get((int) $row->tuman);
                        $regionId = $regions[(int) $row->viloyat] ?? $district?->region_id;
                        $address = trim((string) ($row->add ?? ''));
                        $items = ($contents->get($row->id) ?? collect())->map(fn (object $item): array => ['product_id' => null, 'name' => (string) $item->product_name, 'sku' => (string) ($item->product_code ?? ''), 'image' => null, 'quantity' => (int) $item->qty])->values()->all();
                        $order = Order::create(['public_id' => (string) Str::ulid($time), 'user_id' => $userId, 'idempotency_key' => (string) Str::uuid(),
                            'request_hash' => hash('sha256', 'legacy:'.$source->market.':za:'.$row->id), 'type' => (int) $row->hi === 2 ? 'package_upgrade' : 'package_purchase',
                            'status' => $delivered ? 'delivered' : 'processing', 'wallet' => 'regular_balance', 'market' => $source->market, 'currency' => 'USD', 'exchange_rate' => '1',
                            'original_total' => $sum, 'total' => $sum, 'pv' => '0', 'product_count' => array_sum(array_column($items, 'quantity')),
                            'region_id' => $regionId, 'district_id' => $district?->id, 'delivery_method' => $address === '' ? 'office_pickup' : 'delivery',
                            'delivery_snapshot' => ['country' => $source->market, 'region' => $regionId === null ? null : ($regionNames[$regionId] ?? null), 'district' => $district?->name,
                                'address' => $address === '' ? null : $address, 'postal_code' => trim((string) ($row->com ?? '')) ?: null],
                            'user_snapshot' => $this->snapshot($userId), 'activity_period_id' => null, 'converted_at' => $time, 'delivered_at' => $delivered ? $time : null,
                            'created_at' => $time, 'updated_at' => $time, 'legacy_market' => $source->market, 'legacy_id' => $row->id]);
                        $order->items()->create(['type' => $order->type, 'product_id' => null, 'package_variant_id' => null, 'name' => $variant === '' || $variant === $package ? $package : $package.' / '.$variant,
                            'sku' => 'LEGACY-PACKAGE-'.$packageId, 'image' => null, 'quantity' => 1, 'original_price' => $sum, 'converted_price' => $sum, 'line_total' => $sum, 'pv' => '0',
                            'snapshot' => ['legacy' => true, 'legacy_market' => $source->market, 'legacy_id' => $row->id, 'legacy_package_id' => $packageId, 'name' => $package,
                                'variant' => $variant === '' ? null : $variant, 'program' => null, 'bonus_eligible' => false, 'granted_pv' => '0.00'],
                            'contents' => $items]);
                        $this->report['orders']++;
                    }
                });
            });
    }

    /**
     * Each user's activity follows their last legacy package across both markets, whether it was a purchase or an
     * upgrade. Works from the imported orders, so a re-run also covers orders imported earlier.
     */
    private function activatePrograms(): void
    {
        $lastPackages = DB::table('orders')->join('order_items', 'order_items.order_id', '=', 'orders.id')->whereNotNull('orders.legacy_id')
            ->selectRaw("DISTINCT ON (orders.user_id) orders.user_id, orders.created_at, order_items.id AS order_item_id, (order_items.snapshot->>'legacy_package_id')::int AS legacy_package_id")
            ->orderBy('orders.user_id')->orderByDesc('orders.created_at')->orderByDesc('orders.legacy_id')->get();
        foreach ($lastPackages->chunk(self::CHUNK) as $packages) {
            DB::transaction(function () use ($packages): void {
                $existing = UserProgram::whereIn('user_id', $packages->pluck('user_id'))
                    ->whereIn('order_item_id', fn ($query) => $query->select('order_items.id')->from('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNotNull('orders.legacy_id'))
                    ->get()->keyBy('user_id');
                // An Elite replaced by a Pro bought in the new version ends when that Pro starts.
                $replacedAt = UserProgram::whereIn('user_id', $packages->pluck('user_id'))->where('program', 'B')->whereNotIn('id', $existing->pluck('id'))
                    ->get()->groupBy('user_id')->map(fn (Collection $programs): array => $programs->map(fn (UserProgram $program): int => $program->activated_at->getTimestamp())->all());
                foreach ($packages as $package) {
                    $program = self::PACKAGE_PROGRAMS[$package->legacy_package_id] ?? null;
                    if ($program === null) {
                        $this->report['programs_skipped']++;

                        continue;
                    }
                    $activatedAt = CarbonImmutable::parse($package->created_at)->utc();
                    $userProgram = $existing->get($package->user_id) ?? new UserProgram(['user_id' => $package->user_id]);
                    if ($userProgram->exists && in_array($userProgram->expires_at->getTimestamp(), $replacedAt->get($package->user_id, []), true)) {
                        continue;
                    }
                    $userProgram->fill(['program' => $program['program'], 'activated_at' => $activatedAt,
                        'expires_at' => $this->periods->programExpiration($activatedAt, $program['months']), 'order_item_id' => $package->order_item_id]);
                    if ($userProgram->isDirty()) {
                        $this->report[$userProgram->exists ? 'programs_updated' : 'programs']++;
                        $userProgram->save();
                    }
                }
                $this->syncUpgradeEntitlements($packages);
            });
        }
    }

    /**
     * Lets partners whose last legacy package is a running Pro upgrade it; entitlements already used are never touched.
     *
     * @param  Collection<int, object{user_id: int, created_at: string, order_item_id: int, legacy_package_id: int}>  $packages
     */
    private function syncUpgradeEntitlements(Collection $packages): void
    {
        $upgradable = [];
        foreach ($packages as $package) {
            $program = self::PACKAGE_PROGRAMS[$package->legacy_package_id] ?? null;
            $startedAt = CarbonImmutable::parse($package->created_at)->utc();
            if (($program['program'] ?? null) === 'B' && $this->periods->programExpiration($startedAt, $program['months'])->isFuture()) {
                $upgradable[$package->order_item_id] = ['user_id' => $package->user_id, 'program' => 'B', 'activity_periods' => $program['months'],
                    'expires_at' => $this->periods->programExpiration($startedAt, $program['months']), 'configuration' => ['legacy' => true, 'program' => 'B'], 'created_at' => $startedAt];
            }
        }
        PackageEntitlement::whereIn('user_id', $packages->pluck('user_id'))->whereNull('package_variant_id')->whereNull('upgrade_item_id')
            ->whereNotIn('order_item_id', array_keys($upgradable))->delete();
        $existing = PackageEntitlement::whereIn('order_item_id', array_keys($upgradable))->pluck('order_item_id')->flip();
        foreach ($upgradable as $orderItemId => $attributes) {
            if (! $existing->has($orderItemId)) {
                PackageEntitlement::create(['order_item_id' => $orderItemId, ...$attributes]);
                $this->report['upgrade_entitlements']++;
            }
        }
    }

    private function importRankRewards(Connection $legacy, LegacySource $source): void
    {
        $legacy->table('sa')->whereIn('n', ['1', '2'])->orderBy('id')->select(['id', 'user', 't', 'n', 'me', 'amount_usd', 'time', 'is_traveled', 'traveled_at'])
            ->chunkById(self::CHUNK, function (Collection $rows) use ($source): void {
                DB::transaction(function () use ($rows, $source): void {
                    $existing = RankReward::where('legacy_market', $source->market)->whereIn('legacy_id', $rows->pluck('id'))->get()->keyBy('legacy_id');
                    foreach ($rows as $row) {
                        $traveled = (int) $row->is_traveled === 1;
                        $traveledAt = $row->traveled_at === null ? null : CarbonImmutable::parse((string) $row->traveled_at, self::TIMEZONE)->utc();
                        if ($existing->has($row->id)) {
                            $reward = $existing->get($row->id);
                            // Never undo a trip marked in the new admin panel.
                            if ($traveled && ! $reward->is_traveled) {
                                $reward->update(['is_traveled' => true, 'traveled_at' => $traveledAt]);
                                $this->report['rank_rewards_updated']++;
                            } else {
                                $this->report['already_imported']++;
                            }

                            continue;
                        }
                        $userId = $this->user((int) $row->user);
                        $rank = (int) $row->t - 1;
                        if ($userId === null || $rank < 0 || $rank > 9) {
                            continue;
                        }
                        $type = (string) $row->n === '1' ? RankReward::TYPE_TRAVEL : RankReward::TYPE_AUTO;
                        // Legacy statistics count trips by amount_usd and car bonuses by `me`.
                        $amount = $this->money($type === RankReward::TYPE_TRAVEL ? $row->amount_usd : $row->me, $source, 'sa', $row->id);
                        $slot = (int) DB::table('rank_rewards')->where('user_id', $userId)->where('type', $type)->where('rank', $rank)->max('slot') + 1;
                        RankReward::create(['user_id' => $userId, 'type' => $type, 'rank' => $rank, 'slot' => $slot, 'amount' => $amount,
                            'awarded_at' => $this->time($row->time, $source, 'sa', $row->id), 'is_traveled' => $traveled, 'traveled_at' => $traveledAt,
                            'legacy_market' => $source->market, 'legacy_id' => $row->id]);
                        $this->report['rank_rewards']++;
                    }
                });
            });
    }

    private function importGifts(Connection $legacy): void
    {
        foreach ($legacy->table('users')->where('gift_received', 1)->orderBy('id')->get(['id', 'gifted_at']) as $row) {
            $userId = $this->user((int) $row->id);
            if ($userId === null) {
                continue;
            }
            // Never overwrite a gift marked in the new admin panel.
            $marked = DB::table('users')->where('id', $userId)->where('gift_received', false)->update(['gift_received' => true,
                'gifted_at' => $row->gifted_at === null ? null : CarbonImmutable::parse((string) $row->gifted_at, self::TIMEZONE)->utc(), 'updated_at' => now()]);
            $this->report[$marked === 1 ? 'gifts' : 'already_imported']++;
        }
    }

    private function importEntries(Connection $legacy, LegacySource $source): void
    {
        // Hamkor: `user` is the sponsor who earned it, `ank` the partner who bought.
        $this->importEntryRows($source, 'st', 'invite', $legacy->table('st')->where('name', 'Бонус предоставлен')
            ->select(['id', 'user', 'ank', 'sum', 'ak', 'name', 'text', 'time']), fn (object $row): array => [
                'user' => (int) $row->user, 'counterparty' => (int) $row->ank, 'amount' => $row->sum, 'paid' => (int) $row->ak === 1,
                'title' => $row->name, 'description' => $row->text, 'time' => $row->time]);
        $this->importEntryRows($source, 'summs', 'step', $legacy->table('summs')->where('st', 4)
            ->select(['id', 'user', 'sum', 'ak', 'time']), fn (object $row): array => [
                'user' => (int) $row->user, 'amount' => $row->sum, 'paid' => (int) $row->ak === 1, 'title' => 'Step бонус', 'time' => $row->time]);
        $this->importEntryRows($source, 'summs', 'card_topup', $legacy->table('summs')->where('odd_sum', '<>', 0)->where('ak', 1)->where('st', '<>', 4)
            ->select(['id', 'user', 'sum', 'description', 'time']), fn (object $row): array => [
                'user' => (int) $row->user, 'amount' => $row->sum, 'title' => 'Пополнение картой', 'description' => $row->description, 'time' => $row->time]);
        $this->importEntryRows($source, 'fp_order', 'turnover', $legacy->table('forever_plus_orders')->where('status', '<>', 'cancelled')
            ->where('volume_included', 1)->where('payment_source', 'main')->select(['id', 'user_id', 'subtotal', 'service_fee_total', 'created_at']), fn (object $row): array => [
                'user' => (int) $row->user_id, 'amount' => (string) BigDecimal::of((string) $row->subtotal)->plus((string) $row->service_fee_total),
                'title' => 'Forever Plus', 'time' => $row->created_at]);
        $this->importEntryRows($source, 'fp_adjust', 'turnover', $legacy->table('forever_plus_volume_adjustments')->where('amount', '>', 0)
            ->select(['id', 'user_id', 'amount', 'reason', 'created_at']), fn (object $row): array => [
                'user' => (int) $row->user_id, 'amount' => $row->amount, 'title' => 'Forever Plus: корректировка', 'description' => $row->reason, 'time' => $row->created_at]);
        $this->importEntryRows($source, 'service_fee', 'turnover', $legacy->table('service_fee_log')
            ->select(['id', 'user_id', 'fee_amount', 'created_at']), fn (object $row): array => [
                'user' => (int) $row->user_id, 'amount' => $row->fee_amount, 'title' => 'Региональный сбор', 'time' => $row->created_at]);
    }

    /** @param Closure(object): array{user: int, counterparty?: int, amount: mixed, paid?: bool, title: string, description?: ?string, time: mixed} $map */
    private function importEntryRows(LegacySource $source, string $table, string $kind, mixed $query, Closure $map): void
    {
        $query->orderBy('id')->chunkById(self::CHUNK, function (Collection $rows) use ($source, $table, $kind, $map): void {
            $existing = DB::table('legacy_report_entries')->where('market', $source->market)->where('source', $table)->whereIn('legacy_id', $rows->pluck('id'))->pluck('legacy_id')->flip();
            $inserts = [];
            foreach ($rows as $row) {
                if ($existing->has($row->id)) {
                    $this->report['already_imported']++;

                    continue;
                }
                $entry = $map($row);
                $amount = $this->money($entry['amount'], $source, $table, $row->id);
                if (BigDecimal::of($amount)->isZero()) {
                    continue;
                }
                $userId = $entry['user'] > 0 ? ($this->users[$entry['user']] ?? null) : null;
                if ($userId === null && $kind !== 'turnover') {
                    $this->report['unmapped']++;

                    continue;
                }
                $inserts[] = ['market' => $source->market, 'source' => $table, 'legacy_id' => $row->id, 'kind' => $kind, 'user_id' => $userId,
                    'counterparty_user_id' => isset($entry['counterparty']) ? ($this->users[$entry['counterparty']] ?? null) : null,
                    'amount' => $amount, 'is_paid' => $entry['paid'] ?? true, 'title' => $entry['title'], 'description' => isset($entry['description']) ? mb_substr((string) $entry['description'], 0, 2000) : null,
                    'occurred_at' => $this->time($entry['time'], $source, $table, $row->id), 'created_at' => now()];
            }
            if ($inserts !== []) {
                DB::table('legacy_report_entries')->insertOrIgnore($inserts);
                $this->report[$kind] += count($inserts);
            }
        });
    }

    private function user(int $legacyUserId): ?int
    {
        $userId = $this->users[$legacyUserId] ?? null;
        if ($userId === null) {
            $this->report['unmapped']++;
        }

        return $userId;
    }

    /** @return array<string, mixed> */
    private function snapshot(int $userId): array
    {
        return $this->snapshots[$userId] ??= (array) DB::table('users')->where('id', $userId)->first(['id', 'public_id', 'first_name', 'last_name', 'phone', 'market']);
    }

    private function money(mixed $value, LegacySource $source, string $table, int|string $id): string
    {
        $raw = trim(str_replace(',', '.', (string) ($value ?? '0')));
        try {
            return (string) BigDecimal::of($raw === '' ? '0' : $raw)->toScale(2, RoundingMode::HalfUp);
        } catch (MathException) {
            // float columns (summs.sum) may print in exponent notation
            if (is_numeric($raw)) {
                return number_format((float) $raw, 2, '.', '');
            }
            throw new RuntimeException(sprintf('[%s] Invalid amount in %s.id=%s: %s', $source->market, $table, $id, $raw));
        }
    }

    private function time(mixed $value, LegacySource $source, string $table, int|string $id): CarbonImmutable
    {
        $timestamp = (int) trim((string) $value);
        if ($timestamp <= 0) {
            throw new RuntimeException(sprintf('[%s] Invalid time in %s.id=%s', $source->market, $table, $id));
        }

        return CarbonImmutable::createFromTimestamp($timestamp);
    }

    private function log(string $message): void
    {
        try {
            ($this->logger)($message);
        } catch (Throwable) {
        }
    }
}
