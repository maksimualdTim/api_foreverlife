<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\ProcessOutboxEvent;
use App\Models\ActivityPeriod;
use App\Models\BonusSettlement;
use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Services\Reports\PoolBonusReport;
use App\Services\Telegram\TelegramOrderNotifier;
use App\Services\Telegram\TelegramTransferNotifier;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

final class OutboxService
{
    public function __construct(private readonly ProjectionService $projections, private readonly TelegramOrderNotifier $orders, private readonly TelegramTransferNotifier $telegram) {}

    /** @param array<string, mixed> $payload */
    public function record(string $key, string $type, array $payload): OutboxEvent
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Outbox writes require a transaction.');
        }
        $event = OutboxEvent::firstOrCreate(['event_key' => $key], ['type' => $type, 'payload' => $payload, 'available_at' => now()]);
        DB::afterCommit(function () use ($event): void {
            if (config('queue.default') !== 'sync') {
                try {
                    ProcessOutboxEvent::dispatch($event->id);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });

        return $event;
    }

    public function dispatchPending(): void
    {
        foreach (OutboxEvent::whereNull('processed_at')->where('available_at', '<=', now())->orderBy('id')->limit(200)->get(['id']) as $event) {
            try {
                ProcessOutboxEvent::dispatch($event->id);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function process(int $id): void
    {
        $lock = 'outbox:'.$id;
        if (! DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS acquired', [$lock])->acquired) {
            return;
        }
        $event = null;
        try {
            $event = OutboxEvent::findOrFail($id);
            if ($event->processed_at !== null || $event->available_at->isFuture()) {
                return;
            }
            $event->increment('attempts');
            if ($event->type === 'recalculate') {
                DB::transaction(function () use ($event): void {
                    $this->projections->reconcile(ActivityPeriod::findOrFail($event->payload['period_id']), [(int) $event->payload['user_id']], placed: (bool) ($event->payload['placed'] ?? false));
                    $event->update(['processed_at' => now(), 'last_error' => null]);
                });

                return;
            }
            if ($event->type === 'expected_income') {
                DB::transaction(function () use ($event): void {
                    $this->projections->refreshExpectedIncome(app(ActivityPeriodService::class)->at());
                    $event->update(['processed_at' => now(), 'last_error' => null]);
                });

                return;
            }
            if ($event->type === 'rank_rewards') {
                DB::transaction(function () use ($event): void {
                    app(RankRewardService::class)->grant(User::findOrFail($event->payload['user_id']), (int) $event->payload['from'], (int) $event->payload['to']);
                    $event->update(['processed_at' => now(), 'last_error' => null]);
                });

                return;
            }
            if ($event->type === 'order_created') {
                $this->orders->send(Order::with('items')->findOrFail($event->payload['order_id']), $event);
            } else {
                $run = BonusSettlement::with('period')->findOrFail($event->payload['settlement_id']);
                if ($event->type === 'settlement_started') {
                    $this->telegram->send("🔒 <b>Начисление бонусов запущено</b>\nВремя: ".$run->started_at->setTimezone(ActivityPeriodService::TIMEZONE)->format('d.m.Y H:i')." (Tashkent)\nСайт переведён в режим обслуживания.", ['parse_mode' => 'HTML'], retry: false);
                } elseif ($event->type === 'settlement_completed') {
                    if ($run->completed_at === null) {
                        throw new RuntimeException('Settlement is not complete.');
                    }
                    if (OutboxEvent::where('event_key', 'settlement:'.$run->id.':started')->whereNull('processed_at')->exists()) {
                        throw new RuntimeException('Waiting for the start message.');
                    }
                    $seconds = max(0, $run->completed_at->getTimestamp() - $run->started_at->getTimestamp());
                    $totals = $run->totals;
                    $this->telegram->send(sprintf("✅ Начисления бонусов завершены (%s)\n\n• Кэшбэк (сумма): %s у.е.\n• Бинар (сумма): %s у.е.\n• Hamkor (сумма): %s у.е.\n• Pool (сумма): %s у.е.\n• Итого: %s у.е.\n\nДлительность: %dm%02ds\nСайт всё ещё 🔒. Проверьте выборочно и затем разблокируйте.",
                        $run->completed_at->setTimezone(ActivityPeriodService::TIMEZONE)->format('d.m.Y H:i'), $totals['cashback'], $totals['binary'], $totals['invite'], $totals['pool'] ?? '0.00', $totals['total'], intdiv($seconds, 60), $seconds % 60), retry: false);
                } elseif ($event->type === 'pool_report') {
                    if (OutboxEvent::where('event_key', 'settlement:'.$run->id.':completed')->whereNull('processed_at')->exists()) {
                        throw new RuntimeException('Waiting for the completion message.');
                    }
                    app(PoolBonusReport::class)->send($run);
                } else {
                    throw new LogicException('Unknown outbox event type.');
                }
            }
            $event->update(['processed_at' => now(), 'last_error' => null]);
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            $token = (string) config('services.telegram.bot_token');
            if ($token !== '') {
                $error = str_replace($token, '[redacted]', $error);
            }
            $event?->update(['last_error' => mb_substr($error, 0, 4000), 'available_at' => now()->addSeconds([30, 120, 300, 900, 3600][min(4, max(0, $event->attempts - 1))])]);
            throw $exception;
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
        }
    }
}
