<?php

declare(strict_types=1);

namespace App\Services\Migration;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class LegacyTransactionImporter
{
    private const ASSET_CODE = 'BALANCE';

    private const CLEARING_ACCOUNT_CODE = 'legacy_clearing';

    private Connection $target;

    private Closure $logger;

    public function __construct()
    {
        $this->target = DB::connection('pgsql');

        $this->logger = static function (): void {
            //
        };
    }

    /**
     * @return list<LegacySource>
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
        string $market = 'ALL',
        int $chunkSize = 1000,
    ): array {
        if ($logger !== null) {
            $this->logger = Closure::fromCallable(
                $logger,
            );
        }

        if ($chunkSize < 1) {
            throw new RuntimeException(
                'Chunk size must be greater than zero.',
            );
        }

        $sources = $this->resolveSources(
            $market,
        );

        $this->ensureMappingsExist(
            $sources,
        );

        $this->log(
            'Ensuring ledger accounts...',
        );

        $this->ensureUserAccounts();

        $clearingAccountId =
            $this->ensureClearingAccount();

        $reports = [];

        foreach ($sources as $source) {
            $reports[$source->market] =
                $this->importSource(
                    source: $source,
                    clearingAccountId: $clearingAccountId,
                    chunkSize: $chunkSize,
                );
        }

        return [
            'markets' => $reports,

            'transactions_imported' => array_sum(
                array_column(
                    $reports,
                    'transactions_imported',
                ),
            ),

            'step_bonus_analytics' => array_sum(
                array_column(
                    $reports,
                    'step_bonus_analytics',
                ),
            ),

            'not_posted' => array_sum(
                array_column(
                    $reports,
                    'not_posted',
                ),
            ),

            'unsupported' => array_sum(
                array_column(
                    $reports,
                    'unsupported',
                ),
            ),

            'zero_amount' => array_sum(
                array_column(
                    $reports,
                    'zero_amount',
                ),
            ),

            'already_imported' => array_sum(
                array_column(
                    $reports,
                    'already_imported',
                ),
            ),
        ];
    }

    /**
     * @return list<LegacySource>
     */
    private function resolveSources(
        string $market,
    ): array {
        $market = strtoupper(
            trim($market),
        );

        if ($market === 'ALL') {
            return $this->sources();
        }

        foreach ($this->sources() as $source) {
            if ($source->market === $market) {
                return [$source];
            }
        }

        throw new RuntimeException(
            sprintf(
                'Unsupported market: %s',
                $market,
            ),
        );
    }

    private function importSource(
        LegacySource $source,
        int $clearingAccountId,
        int $chunkSize,
    ): array {
        $legacy = DB::connection(
            $source->connection,
        );

        $sourceName =
            $this->sourceName($source);

        $stats = [
            'transactions_imported' => 0,
            'step_bonus_analytics' => 0,
            'not_posted' => 0,
            'unsupported' => 0,
            'zero_amount' => 0,
            'already_imported' => 0,
        ];

        $total = (int) $legacy
            ->table('summs')
            ->count();

        $this->log(
            sprintf(
                '[%s] Found %d legacy rows.',
                $source->market,
                $total,
            ),
        );

        $processed = 0;

        $legacy
            ->table('summs as s')
            ->leftJoin(
                'users as cp',
                'cp.id',
                '=',
                's.ank',
            )
            ->select([
                's.id as id',
                's.key as legacy_key',
                's.user as legacy_user_id',
                's.user_key',
                's.curs',
                's.odd_sum',
                's.ank',
                's.karta',
                's.sum as raw_amount',
                's.st',
                's.ak',

                's.cp_tenant',
                's.cp_user_id',
                's.cp_name_cached',

                's.description',
                's.time',

                'cp.key as local_cp_key',
                'cp.group as local_cp_group',
                'cp.username as local_cp_first_name',
                'cp.userfam as local_cp_last_name',
            ])
            ->chunkById(
                $chunkSize,
                function (
                    Collection $rows
                ) use (
                    $source,
                    $sourceName,
                    $clearingAccountId,
                    &$stats,
                    &$processed,
                    $total,
                ): void {
                    $chunkStats =
                        $this->importChunk(
                            source: $source,
                            sourceName: $sourceName,
                            rows: $rows,
                            clearingAccountId: $clearingAccountId,
                        );

                    foreach (
                        $chunkStats as $key => $value
                    ) {
                        $stats[$key] += $value;
                    }

                    $processed += $rows->count();

                    $this->log(
                        sprintf(
                            '[%s] Processed %d/%d rows.',
                            $source->market,
                            $processed,
                            $total,
                        ),
                    );
                },
                's.id',
                'id',
            );

        return $stats;
    }

    private function importChunk(
        LegacySource $source,
        string $sourceName,
        Collection $rows,
        int $clearingAccountId,
    ): array {
        return $this->target->transaction(function () use ($source, $sourceName, $rows, $clearingAccountId): array {
            $this->target->select(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                ['legacy-ledger:'.$sourceName],
            );

            return $this->importLockedChunk($source, $sourceName, $rows, $clearingAccountId);
        });
    }

    private function importLockedChunk(
        LegacySource $source,
        string $sourceName,
        Collection $rows,
        int $clearingAccountId,
    ): array {
        $stats = [
            'transactions_imported' => 0,
            'step_bonus_analytics' => 0,
            'not_posted' => 0,
            'unsupported' => 0,
            'zero_amount' => 0,
            'already_imported' => 0,
        ];

        if ($rows->isEmpty()) {
            return $stats;
        }

        $legacyIds = $rows
            ->pluck('id')
            ->map(
                static fn ($id): int => (int) $id,
            )
            ->all();

        /*
         * Idempotency.
         */
        $existing = $this->target
            ->table('legacy_ledger_imports')
            ->where('source', $sourceName)
            ->whereIn(
                'legacy_id',
                $legacyIds,
            )
            ->pluck('legacy_id')
            ->mapWithKeys(
                static fn ($id): array => [
                    (int) $id => true,
                ],
            )
            ->all();

        $stats['already_imported'] =
            count($existing);

        $rows = $rows
            ->reject(
                static fn (object $row): bool => isset(
                    $existing[(int) $row->id]
                ),
            )
            ->values();

        if ($rows->isEmpty()) {
            return $stats;
        }

        /*
         * Загружаем mappings владельцев и всех
         * потенциальных counterparties.
         */
        $mappings = $this->loadMappings(
            $source,
            $rows,
        );

        /*
         * Собираем все target users, которые могут
         * понадобиться для определения роли и имени.
         */
        $targetUserIds = [];

        foreach ($mappings as $marketMap) {
            foreach ($marketMap as $userId) {
                $targetUserIds[$userId] = true;
            }
        }

        $targetUsers =
            $this->loadTargetUsers(
                array_keys($targetUserIds),
            );

        /*
         * Owner mappings обязательны.
         */
        $ownerTargetIds = [];

        foreach ($rows as $row) {
            $legacyUserId =
                (int) $row->legacy_user_id;

            $targetUserId =
                $mappings[$source->market][
                    $legacyUserId
                ]
                ?? null;

            if (
                $targetUserId === null
                || $targetUserId === ''
                || ! is_numeric($targetUserId)
                || (int) $targetUserId <= 0
            ) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Invalid owner mapping: summs.id=%d legacy_user_id=%d target_user_id=%s',
                        $source->market,
                        (int) $row->id,
                        $legacyUserId,
                        var_export(
                            $targetUserId,
                            true,
                        ),
                    ),
                );
            }

            $ownerTargetIds[] =
                (int) $targetUserId;
        }

        $ownerTargetIds = array_values(
            array_unique(
                $ownerTargetIds,
            ),
        );

        $accountMap =
            $this->loadAccountMap(
                $ownerTargetIds,
            );

        $transactions = [];

        /*
         * legacy_id => prepared data
         */
        $prepared = [];

        /*
         * st=4 / pending / unsupported etc.
         *
         * Они попадут только в
         * legacy_ledger_imports.
         */
        $nonFinancialImports = [];

        $now = CarbonImmutable::now();

        foreach ($rows as $row) {
            $legacyId = (int) $row->id;

            $payload =
                $this->legacyPayload(
                    $source,
                    $row,
                );

            $st = (int) $row->st;
            $ak = (int) $row->ak;

            /*
             * st=4 — аналитическая запись
             * step bonus.
             *
             * НЕ влияет на ledger balance.
             */
            if ($st === 4) {
                $nonFinancialImports[] = [
                    'source' => $sourceName,

                    'legacy_id' => $legacyId,

                    'transaction_id' => null,
                    'entry_id' => null,

                    'classification' => 'step_bonus_analytics',

                    'payload' => $payload,

                    'imported_at' => $now,
                ];

                $stats[
                    'step_bonus_analytics'
                ]++;

                continue;
            }

            /*
             * Пока финансовыми считаем только
             * st=1 и st=2.
             */
            if (
                $st !== 1
                && $st !== 2
            ) {
                $nonFinancialImports[] = [
                    'source' => $sourceName,

                    'legacy_id' => $legacyId,

                    'transaction_id' => null,
                    'entry_id' => null,

                    'classification' => 'unsupported_status',

                    'payload' => $payload,

                    'imported_at' => $now,
                ];

                $stats['unsupported']++;

                continue;
            }

            /*
             * ak=1 == завершено.
             *
             * Pending legacy operation не должна
             * становиться ledger posting.
             */
            if ($ak !== 1) {
                $nonFinancialImports[] = [
                    'source' => $sourceName,

                    'legacy_id' => $legacyId,

                    'transaction_id' => null,
                    'entry_id' => null,

                    'classification' => 'not_posted',

                    'payload' => $payload,

                    'imported_at' => $now,
                ];

                $stats['not_posted']++;

                continue;
            }

            $amount = $this->money(
                (string) $row->raw_amount,
                sprintf(
                    '[%s] summs.id=%d',
                    $source->market,
                    $legacyId,
                ),
            );

            if (
                $amount->isNegative()
            ) {
                /*
                 * st уже определяет направление.
                 * Отрицательный legacy sum означает,
                 * что данные требуют отдельного разбора.
                 */
                throw new RuntimeException(
                    sprintf(
                        '[%s] Negative transaction amount: summs.id=%d amount=%s st=%d',
                        $source->market,
                        $legacyId,
                        $amount,
                        $st,
                    ),
                );
            }

            if ($amount->isZero()) {
                $nonFinancialImports[] = [
                    'source' => $sourceName,

                    'legacy_id' => $legacyId,

                    'transaction_id' => null,
                    'entry_id' => null,

                    'classification' => 'zero_amount',

                    'payload' => $payload,

                    'imported_at' => $now,
                ];

                $stats['zero_amount']++;

                continue;
            }

            $ownerLegacyId =
                (int) $row->legacy_user_id;

            $ownerUserId =
                $mappings[$source->market][
                    $ownerLegacyId
                ];

            $ownerAccountId =
                $accountMap[$ownerUserId]
                ?? null;

            if ($ownerAccountId === null) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Ledger account not found: target_user_id=%d',
                        $source->market,
                        $ownerUserId,
                    ),
                );
            }

            $counterparty =
                $this->resolveCounterparty(
                    source: $source,
                    row: $row,
                    mappings: $mappings,
                    targetUsers: $targetUsers,
                );

            $kind =
                $this->resolveTransactionKind(
                    row: $row,
                    counterparty: $counterparty,
                );

            $occurredAt =
                $this->legacyTimestamp(
                    $row->time,
                    $source,
                    $legacyId,
                );

            $publicId =
                (string) Str::ulid();

            $signedAmount =
                $st === 1
                    ? $amount->negated()
                    : $amount;

            $transactions[] = [
                'public_id' => $publicId,

                'type' => $kind['type'],

                'subtype' => $kind['subtype'],

                /*
                 * Для legacy не пытаемся угадать,
                 * кто именно нажал кнопку операции.
                 */
                'initiated_by_user_id' => null,

                'description' => $this->nullableString(
                    $row->description,
                ),

                'reference_type' => null,

                'reference_id' => null,

                'reversal_of_id' => null,

                'metadata' => json_encode(
                    [
                        'legacy' => [
                            'source' => $sourceName,

                            'market' => $source->market,

                            'id' => $legacyId,

                            'st' => $st,

                            'ak' => $ak,

                            'key' => (string)
                                $row->legacy_key,

                            'ank' => (int) $row->ank,
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),

                'occurred_at' => $occurredAt,

                'created_at' => $now,
            ];

            $prepared[$legacyId] = [
                'public_id' => $publicId,

                'owner_user_id' => $ownerUserId,

                'owner_account_id' => $ownerAccountId,

                'amount' => (string) $signedAmount,

                'occurred_at' => $occurredAt,

                'counterparty' => $counterparty,

                'payload' => $payload,

                'classification' => $st === 1
                        ? 'financial_debit'
                        : 'financial_credit',
            ];
        }

        /*
         * Один PostgreSQL transaction на chunk.
         *
         * Если что-то упадёт между ledger_transactions,
         * ledger_entries и legacy_ledger_imports,
         * весь chunk откатится.
         */
        $this->target->transaction(
            function () use (
                $transactions,
                $prepared,
                $nonFinancialImports,
                $clearingAccountId,
                $source,
                $sourceName,
                $targetUsers,
                $now,
            ): void {
                if (
                    $nonFinancialImports !== []
                ) {
                    $this->target
                        ->table(
                            'legacy_ledger_imports',
                        )
                        ->insert(
                            $nonFinancialImports,
                        );
                }

                if ($transactions === []) {
                    return;
                }

                $this->target
                    ->table(
                        'ledger_transactions',
                    )
                    ->insert(
                        $transactions,
                    );

                $publicIds = array_column(
                    $transactions,
                    'public_id',
                );

                /*
                 * public_id уникален, поэтому через него
                 * получаем generated bigint id.
                 */
                $transactionIds =
                    $this->target
                        ->table(
                            'ledger_transactions',
                        )
                        ->whereIn(
                            'public_id',
                            $publicIds,
                        )
                        ->pluck(
                            'id',
                            'public_id',
                        )
                        ->mapWithKeys(
                            static fn (
                                $id,
                                $publicId,
                            ): array => [
                                (string) $publicId => (int) $id,
                            ],
                        )
                        ->all();

                $entries = [];

                foreach (
                    $prepared as $legacyId => $item
                ) {
                    $transactionId =
                        $transactionIds[
                            $item['public_id']
                        ]
                        ?? null;

                    if ($transactionId === null) {
                        throw new RuntimeException(
                            sprintf(
                                '[%s] Inserted transaction not found: legacy_id=%d',
                                $source->market,
                                $legacyId,
                            ),
                        );
                    }

                    $counterparty =
                        $item['counterparty'];

                    /*
                     * Пользовательская сторона.
                     */
                    $entries[] = [
                        'transaction_id' => $transactionId,

                        'account_id' => $item[
                                'owner_account_id'
                            ],

                        'amount' => $item['amount'],

                        'counterparty_type' => $counterparty['type'],

                        'counterparty_user_id' => $counterparty[
                                'user_id'
                            ],

                        'counterparty_name' => $counterparty[
                                'name'
                            ],

                        'counterparty_tenant' => $counterparty[
                                'market'
                            ],

                        'occurred_at' => $item['occurred_at'],

                        'metadata' => null,

                        'created_at' => $now,
                    ];

                    /*
                     * Legacy clearing side.
                     *
                     * Не пытаемся склеивать две старые
                     * summs-строки в одну transaction.
                     */
                    $entries[] = [
                        'transaction_id' => $transactionId,

                        'account_id' => $clearingAccountId,

                        'amount' => $this->negateMoney(
                            $item['amount'],
                        ),

                        'counterparty_type' => 'user',

                        'counterparty_user_id' => $item[
                                'owner_user_id'
                            ],

                        'counterparty_name' => $this->targetUserName(
                            $targetUsers[
                                $item[
                                    'owner_user_id'
                                ]
                            ]
                            ?? null,
                        ),

                        'counterparty_tenant' => $source->market,

                        'occurred_at' => $item['occurred_at'],

                        'metadata' => null,

                        'created_at' => $now,
                    ];
                }

                foreach (
                    array_chunk(
                        $entries,
                        1000,
                    ) as $entryChunk
                ) {
                    $this->target
                        ->table(
                            'ledger_entries',
                        )
                        ->insert(
                            $entryChunk,
                        );
                }

                /*
                 * Находим именно user-facing entry.
                 * В каждой transaction:
                 *
                 * 1 user account entry
                 * 1 legacy_clearing entry
                 */
                $transactionIdList =
                    array_values(
                        $transactionIds,
                    );

                $userEntryIds = [];

                $entryRows =
                    $this->target
                        ->table(
                            'ledger_entries',
                        )
                        ->whereIn(
                            'transaction_id',
                            $transactionIdList,
                        )
                        ->where(
                            'account_id',
                            '!=',
                            $clearingAccountId,
                        )
                        ->get([
                            'id',
                            'transaction_id',
                        ]);

                foreach ($entryRows as $entry) {
                    $userEntryIds[
                        (int)
                        $entry->transaction_id
                    ] = (int) $entry->id;
                }

                $legacyImports = [];

                foreach (
                    $prepared as $legacyId => $item
                ) {
                    $transactionId =
                        $transactionIds[
                            $item['public_id']
                        ];

                    $entryId =
                        $userEntryIds[
                            $transactionId
                        ]
                        ?? null;

                    if ($entryId === null) {
                        throw new RuntimeException(
                            sprintf(
                                '[%s] User ledger entry not found: legacy_id=%d transaction_id=%d',
                                $source->market,
                                $legacyId,
                                $transactionId,
                            ),
                        );
                    }

                    $legacyImports[] = [
                        'source' => $sourceName,

                        'legacy_id' => $legacyId,

                        'transaction_id' => $transactionId,

                        'entry_id' => $entryId,

                        'classification' => $item[
                                'classification'
                            ],

                        'payload' => $item['payload'],

                        'imported_at' => $now,
                    ];
                }

                $this->target
                    ->table(
                        'legacy_ledger_imports',
                    )
                    ->insert(
                        $legacyImports,
                    );
            },
        );

        $stats['transactions_imported'] =
            count($transactions);

        return $stats;
    }

    /**
     * @return array<string, array<int, int>>
     *
     * [
     *     'UZ' => [
     *         legacy_user_id => target_user_id,
     *     ],
     *     'KZ' => [...]
     * ]
     */
    private function loadMappings(
        LegacySource $source,
        Collection $rows,
    ): array {
        $requested = [
            $source->market => [],
        ];

        foreach ($rows as $row) {
            /*
             * Владелец операции.
             */
            $requested[$source->market][
                (int) $row->legacy_user_id
            ] = true;

            /*
             * Local counterparty.
             */
            $ank = (int) $row->ank;

            if ($ank > 0) {
                $requested[$source->market][
                    $ank
                ] = true;
            }

            /*
             * Cross-market counterparty.
             */
            $cpMarket = strtoupper(
                trim(
                    (string)
                    ($row->cp_tenant ?? ''),
                ),
            );

            $cpUserId =
                (int)
                ($row->cp_user_id ?? 0);

            if (
                in_array(
                    $cpMarket,
                    ['UZ', 'KZ'],
                    true,
                )
                && $cpUserId > 0
            ) {
                $requested[$cpMarket] ??= [];

                $requested[$cpMarket][
                    $cpUserId
                ] = true;
            }
        }

        $result = [];

        foreach (
            $requested as $market => $ids
        ) {
            if ($ids === []) {
                continue;
            }

            $result[$market] =
                $this->target
                    ->table(
                        'legacy_user_mappings',
                    )
                    ->where(
                        'market',
                        $market,
                    )
                    ->whereIn(
                        'legacy_user_id',
                        array_keys($ids),
                    )
                    ->pluck(
                        'user_id',
                        'legacy_user_id',
                    )
                    ->mapWithKeys(
                        static fn (
                            $userId,
                            $legacyUserId,
                        ): array => [
                            (int) $legacyUserId => (int) $userId,
                        ],
                    )
                    ->all();
        }

        return $result;
    }

    private function loadTargetUsers(
        array $ids,
    ): array {
        if ($ids === []) {
            return [];
        }

        $rows = $this->target
            ->table('users')
            ->whereIn('id', $ids)
            ->get([
                'id',
                'market',
                'public_id',
                'first_name',
                'last_name',
                'role',
            ]);

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row->id] = [
                'id' => (int) $row->id,

                'market' => (string) $row->market,

                'public_id' => (string) $row->public_id,

                'first_name' => (string) $row->first_name,

                'last_name' => (string) $row->last_name,

                'role' => (string) $row->role,
            ];
        }

        return $result;
    }

    private function resolveCounterparty(
        LegacySource $source,
        object $row,
        array $mappings,
        array $targetUsers,
    ): array {
        /*
         * Cross-market reference имеет приоритет.
         */
        $cpMarket = strtoupper(
            trim(
                (string)
                ($row->cp_tenant ?? ''),
            ),
        );

        $cpLegacyUserId =
            (int)
            ($row->cp_user_id ?? 0);

        if (
            in_array(
                $cpMarket,
                ['UZ', 'KZ'],
                true,
            )
            && $cpLegacyUserId > 0
        ) {
            $targetUserId =
                $mappings[$cpMarket][
                    $cpLegacyUserId
                ]
                ?? null;

            if ($targetUserId !== null) {
                $targetUser =
                    $targetUsers[
                        $targetUserId
                    ]
                    ?? null;

                if (
                    $this->isSystemRole(
                        $targetUser['role']
                        ?? null,
                    )
                ) {
                    return [
                        'type' => 'system',
                        'user_id' => null,
                        'name' => 'Система',
                        'market' => $cpMarket,
                    ];
                }

                return [
                    'type' => 'user',

                    'user_id' => $targetUserId,

                    'name' => $this->nullableString(
                        $row->cp_name_cached,
                    )
                        ?? $this->targetUserName(
                            $targetUser,
                        ),

                    'market' => $cpMarket,
                ];
            }

            /*
             * Если cross-market запись не разрешилась,
             * историю всё равно не теряем.
             */
            return [
                'type' => 'external',
                'user_id' => null,

                'name' => $this->nullableString(
                    $row->cp_name_cached,
                )
                    ?? sprintf(
                        'Пользователь #%d',
                        $cpLegacyUserId,
                    ),

                'market' => $cpMarket,
            ];
        }

        /*
         * Local counterparty.
         */
        $ank = (int) $row->ank;

        if ($ank <= 0) {
            return [
                'type' => 'system',
                'user_id' => null,
                'name' => 'Система',
                'market' => null,
            ];
        }

        $targetUserId =
            $mappings[$source->market][$ank]
            ?? null;

        if ($targetUserId !== null) {
            $targetUser =
                $targetUsers[$targetUserId]
                ?? null;

            /*
             * Admin/accountant/manager/storekeeper
             * в пользовательском feed = Система.
             */
            if (
                $this->isSystemRole(
                    $targetUser['role']
                    ?? null,
                )
            ) {
                return [
                    'type' => 'system',
                    'user_id' => null,
                    'name' => 'Система',
                    'market' => $source->market,
                ];
            }

            $legacyName = trim(
                trim(
                    (string)
                    ($row->local_cp_last_name ?? ''),
                )
                .' '.
                trim(
                    (string)
                    ($row->local_cp_first_name ?? ''),
                ),
            );

            return [
                'type' => 'user',

                'user_id' => $targetUserId,

                'name' => $legacyName !== ''
                        ? $legacyName
                        : $this->targetUserName(
                            $targetUser,
                        ),

                'market' => $source->market,
            ];
        }

        /*
         * В legacy мог быть технический пользователь,
         * которого мы не импортировали.
         */
        $legacyGroup =
            $row->local_cp_group !== null
                ? (int) $row->local_cp_group
                : null;

        if (
            $legacyGroup !== null
            && $legacyGroup !== 1
        ) {
            return [
                'type' => 'system',
                'user_id' => null,
                'name' => 'Система',
                'market' => $source->market,
            ];
        }

        $legacyName = trim(
            trim(
                (string)
                ($row->local_cp_last_name ?? ''),
            )
            .' '.
            trim(
                (string)
                ($row->local_cp_first_name ?? ''),
            ),
        );

        return [
            'type' => 'external',
            'user_id' => null,

            'name' => $legacyName !== ''
                    ? $legacyName
                    : sprintf(
                        'Пользователь #%d',
                        $ank,
                    ),

            'market' => $source->market,
        ];
    }

    private function resolveTransactionKind(
        object $row,
        array $counterparty,
    ): array {
        /*
         * Не называем каждое системное зачисление
         * "bonus" без доказательств.
         *
         * Из legacy description уверенно распознаём
         * только явно названные bonus/cashback/gift.
         */
        if (
            (int) $row->st === 2
            && $counterparty['type'] === 'system'
            && $this->descriptionLooksLikeBonus(
                $row->description,
            )
        ) {
            return [
                'type' => 'bonus',
                'subtype' => $this->bonusSubtype(
                    $row->description,
                ),
            ];
        }

        if (
            $counterparty['type'] === 'user'
            || $counterparty['type'] === 'external'
        ) {
            return [
                'type' => 'transfer',
                'subtype' => null,
            ];
        }

        return [
            'type' => 'system_transfer',
            'subtype' => null,
        ];
    }

    private function descriptionLooksLikeBonus(
        mixed $description,
    ): bool {
        $description =
            mb_strtolower(
                trim(
                    (string)
                    ($description ?? ''),
                ),
            );

        if ($description === '') {
            return false;
        }

        foreach (
            [
                'bonus',
                'бонус',
                'cashback',
                'кэшбэк',
                'gift',
            ] as $needle
        ) {
            if (
                str_contains(
                    $description,
                    $needle,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    private function bonusSubtype(
        mixed $description,
    ): ?string {
        $description =
            mb_strtolower(
                trim(
                    (string)
                    ($description ?? ''),
                ),
            );

        if (
            str_contains(
                $description,
                'cashback',
            )
            || str_contains(
                $description,
                'gift',
            )
        ) {
            return 'cashback_gift';
        }

        return null;
    }

    private function isSystemRole(
        ?string $role,
    ): bool {
        if ($role === null) {
            return false;
        }

        return in_array(
            $role,
            [
                'admin',
                'accountant',
                'manager',
                'storekeeper',
            ],
            true,
        );
    }

    private function ensureUserAccounts(): void
    {
        $owners = $this->target->table('legacy_user_mappings')
            ->distinct()
            ->selectRaw('user_id, NULL AS code, ? AS type, ? AS asset_code, ?::timestamptz AS created_at', [
                'user', self::ASSET_CODE, CarbonImmutable::now()->toIso8601String(),
            ]);

        $this->target->table('ledger_accounts')->insertOrIgnoreUsing(
            ['user_id', 'code', 'type', 'asset_code', 'created_at'],
            $owners,
        );
    }

    private function ensureClearingAccount(): int
    {
        $this->target
            ->table('ledger_accounts')
            ->insertOrIgnore([
                'user_id' => null,

                'code' => self::CLEARING_ACCOUNT_CODE,

                'type' => 'system',

                'asset_code' => self::ASSET_CODE,

                'created_at' => CarbonImmutable::now(),
            ]);

        $id = $this->target
            ->table('ledger_accounts')
            ->where(
                'code',
                self::CLEARING_ACCOUNT_CODE,
            )
            ->where(
                'asset_code',
                self::ASSET_CODE,
            )
            ->value('id');

        if ($id === null) {
            throw new RuntimeException(
                'Unable to create legacy clearing account.',
            );
        }

        return (int) $id;
    }

    private function loadAccountMap(
        array $userIds,
    ): array {
        if ($userIds === []) {
            return [];
        }

        return $this->target
            ->table('ledger_accounts')
            ->where('type', 'user')
            ->where(
                'asset_code',
                self::ASSET_CODE,
            )
            ->whereIn(
                'user_id',
                $userIds,
            )
            ->pluck(
                'id',
                'user_id',
            )
            ->mapWithKeys(
                static fn (
                    $accountId,
                    $userId,
                ): array => [
                    (int) $userId => (int) $accountId,
                ],
            )
            ->all();
    }

    private function ensureMappingsExist(
        array $sources,
    ): void {
        foreach ($sources as $source) {
            $exists = $this->target
                ->table(
                    'legacy_user_mappings',
                )
                ->where(
                    'market',
                    $source->market,
                )
                ->exists();

            if (! $exists) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] No legacy user mappings found. Import users first.',
                        $source->market,
                    ),
                );
            }
        }
    }

    private function sourceName(
        LegacySource $source,
    ): string {
        return 'summs:'.$source->market;
    }

    private function legacyPayload(
        LegacySource $source,
        object $row,
    ): string {
        return json_encode(
            [
                'market' => $source->market,

                'id' => (int) $row->id,

                'key' => (string) $row->legacy_key,

                'user' => (int) $row->legacy_user_id,

                'user_key' => (string) $row->user_key,

                'curs' => (string) $row->curs,

                'odd_sum' => (string) $row->odd_sum,

                'ank' => (int) $row->ank,

                'karta' => (string) $row->karta,

                'sum' => (string) $row->raw_amount,

                'st' => (int) $row->st,

                'ak' => (int) $row->ak,

                'cp_tenant' => $this->nullableString(
                    $row->cp_tenant,
                ),

                'cp_user_id' => $row->cp_user_id !== null
                        ? (int) $row->cp_user_id
                        : null,

                'cp_name_cached' => $this->nullableString(
                    $row->cp_name_cached,
                ),

                'description' => $this->nullableString(
                    $row->description,
                ),

                'time' => (string) $row->time,
            ],
            JSON_THROW_ON_ERROR,
        );
    }

    private function legacyTimestamp(
        mixed $raw,
        LegacySource $source,
        int $legacyId,
    ): CarbonImmutable {
        $timestamp = (int) $raw;

        if ($timestamp <= 0) {
            throw new RuntimeException(
                sprintf(
                    '[%s] Invalid transaction timestamp: summs.id=%d value=%s',
                    $source->market,
                    $legacyId,
                    (string) $raw,
                ),
            );
        }

        return CarbonImmutable::createFromTimestampUTC(
            $timestamp,
        );
    }

    private function money(
        string $raw,
        string $context,
    ): BigDecimal {
        try {
            return BigDecimal::of(
                trim($raw),
            )->toScale(
                2,
                RoundingMode::HalfUp,
            );
        } catch (Throwable $e) {
            throw new RuntimeException(
                sprintf(
                    'Invalid money amount: %s value=%s',
                    $context,
                    $raw,
                ),
                previous: $e,
            );
        }
    }

    private function negateMoney(
        string $amount,
    ): string {
        return (string)
            BigDecimal::of($amount)
                ->negated();
    }

    private function nullableString(
        mixed $value,
    ): ?string {
        if ($value === null) {
            return null;
        }

        $value = trim(
            (string) $value,
        );

        return $value === ''
            ? null
            : $value;
    }

    private function targetUserName(
        ?array $user,
    ): ?string {
        if ($user === null) {
            return null;
        }

        $name = trim(
            trim(
                (string)
                $user['last_name'],
            )
            .' '.
            trim(
                (string)
                $user['first_name'],
            ),
        );

        return $name !== ''
            ? $name
            : null;
    }

    private function log(
        string $message,
    ): void {
        ($this->logger)($message);
    }
}
