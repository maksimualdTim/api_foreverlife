<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WalletType;
use App\Models\ActivityPeriod;
use App\Models\District;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PackageEntitlement;
use App\Models\PaymentSetting;
use App\Models\ProductRegion;
use App\Models\PvEvent;
use App\Models\Region;
use App\Models\User;
use App\Services\Wallet\WalletPostingService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderService
{
    public function __construct(private readonly CartService $cart, private readonly ActivityPeriodService $periods, private readonly WalletPostingService $wallets, private readonly OutboxService $outbox, private readonly ProgramService $programs, private readonly StepVolumeService $stepVolumes) {}

    /** @param array<string, mixed> $data */
    public function checkout(User $actor, array $data): Order
    {
        $this->cart->authorize($actor);
        ksort($data);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $data, $hash): Order {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['checkout:'.$data['idempotency_key']]);
            $existing = Order::where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                if ($existing->user_id !== $actor->id || $existing->request_hash !== $hash) {
                    $this->invalid('idempotency_key', 'requestInvalid');
                }

                return $existing;
            }
            $purchasedAt = CarbonImmutable::now();
            $period = $this->periods->at($purchasedAt);
            $period = ActivityPeriod::whereKey($period->id)->sharedLock()->firstOrFail();
            $settings = PaymentSetting::whereKey(1)->sharedLock()->firstOrFail();
            if ($settings->office_maintenance_enabled || $period->status !== 'open' || $period->ends_at->lessThanOrEqualTo($purchasedAt)) {
                $this->invalid('wallet', 'periodClosed');
            }
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->cart->authorize($user);
            $wallet = WalletType::from($data['wallet']);
            $region = Region::whereKey($data['region_id'])->where('country', $user->shoppingMarket())->first();
            if ($region === null) {
                $this->invalid('region_id', 'deliveryInvalid');
            }
            $district = null;
            if ($data['delivery_method'] === 'delivery') {
                $district = District::whereKey($data['district_id'] ?? 0)->where('region_id', $region->id)->where('country', $user->shoppingMarket())->first();
                if ($district === null || trim((string) ($data['address'] ?? '')) === '' || trim((string) ($data['postal_code'] ?? '')) === '') {
                    $this->invalid('district_id', 'deliveryInvalid');
                }
            } elseif ($data['delivery_method'] !== 'office_pickup') {
                $this->invalid('delivery_method', 'deliveryInvalid');
            }
            DB::select("SELECT pg_advisory_xact_lock_shared(hashtextextended('commerce-catalog', 0))");
            $items = $this->cart->items($user, true);
            if ($items->isEmpty()) {
                $this->invalid('items', 'itemsEmpty');
            }
            $quote = $this->cart->quote($user, $items, true, $period, $purchasedAt);
            if ($wallet === WalletType::GiftBalance && $quote['has_upgrade']) {
                $this->invalid('wallet', 'upgradeRegularOnly');
            }
            $earnsPv = $wallet === WalletType::RegularBalance && $this->programs->earnsPv($user->id, $quote['lines'], $purchasedAt);
            $pv = $earnsPv ? $quote['pv'] : '0.00';
            $types = array_unique(array_column($quote['lines'], 'type'));
            $order = Order::create(['public_id' => (string) Str::ulid(), 'user_id' => $user->id, 'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash,
                'type' => count($types) === 1 ? reset($types) : 'mixed_purchase', 'wallet' => $wallet->value, 'market' => $user->shoppingMarket(),
                'currency' => $quote['currency'], 'exchange_rate' => $quote['exchange_rate'], 'original_total' => $quote['original_total'], 'total' => $quote['total'], 'pv' => $pv,
                'product_count' => array_sum(array_map(fn (array $line): int => array_sum(array_column($line['contents'], 'quantity')), $quote['lines'])),
                'region_id' => $region->id, 'district_id' => $district?->id, 'delivery_method' => $data['delivery_method'],
                'delivery_snapshot' => ['country' => $user->shoppingMarket(), 'region' => $region->name, 'district' => $district?->name,
                    'address' => $district === null ? null : $data['address'], 'postal_code' => $district === null ? null : $data['postal_code']],
                'user_snapshot' => $user->only(['id', 'public_id', 'first_name', 'last_name', 'phone', 'market']), 'activity_period_id' => $period->id, 'converted_at' => $purchasedAt, 'created_at' => $purchasedAt, 'updated_at' => $purchasedAt]);
            foreach ($quote['lines'] as $line) {
                $unitPv = $earnsPv ? $line['pv'] : '0.00';
                $snapshot = [...$line['snapshot'], 'catalog_pv' => $line['pv'], 'bonus_eligible' => $earnsPv, 'granted_pv' => (string) BigDecimal::of($unitPv)->multipliedBy($line['quantity'])];
                $item = $order->items()->create([...collect($line)->only(['type', 'product_id', 'package_variant_id', 'name', 'sku', 'image', 'quantity', 'original_price', 'converted_price', 'line_total', 'contents'])->all(),
                    'pv' => $unitPv, 'snapshot' => $snapshot]);
                if ($wallet === WalletType::RegularBalance && $line['type'] !== 'product_purchase') {
                    $attributes = ['package_variant_id' => $line['package_variant_id'], 'program' => $snapshot['program'], 'activity_periods' => $snapshot['activity_periods'], 'expires_at' => $snapshot['expires_at'], 'configuration' => $snapshot];
                    if ($line['type'] === 'package_upgrade') {
                        $entitlement = PackageEntitlement::whereKey($snapshot['entitlement_id'])->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                        if ($entitlement->upgrade_item_id !== null) {
                            $this->invalid('items', 'upgradeInvalid');
                        }
                        $entitlement->update([...$attributes, 'upgrade_item_id' => $item->id]);
                    } else {
                        PackageEntitlement::create([...$attributes, 'user_id' => $user->id, 'order_item_id' => $item->id, 'start_period_id' => $period->id]);
                    }
                }
                $amount = BigDecimal::of($unitPv)->multipliedBy($line['quantity']);
                if ($amount->isPositive()) {
                    PvEvent::create(['user_id' => $user->id, 'order_item_id' => $item->id, 'activity_period_id' => $period->id, 'amount' => (string) $amount,
                        'is_upgrade' => $line['type'] === 'package_upgrade', 'occurred_at' => $order->created_at]);
                }
            }
            $this->programs->activateForOrder($user, $order->load('items'));
            $this->stepVolumes->credit(PvEvent::whereIn('order_item_id', $order->items->modelKeys())->orderBy('id')->get());
            foreach ($quote['stock'] as $productId => $quantity) {
                ProductRegion::where('product_id', $productId)->where('region', $user->shoppingMarket() === 'KZ' ? 'kk' : 'uz')->decrement('stock', $quantity);
            }
            if (BigDecimal::of($order->total)->isPositive()) {
                $posting = $this->wallets->post($user, $wallet, (string) BigDecimal::of($order->total)->negated(), 'order_payment', $order->public_id, ['order_id' => $order->id, 'activity_period_id' => $period->id, 'order_type' => $order->type]);
                $order->update(['ledger_transaction_id' => $posting->id]);
            }
            if (BigDecimal::of($pv)->isPositive() && $user->first_qualifying_period_id === null) {
                $user->forceFill(['first_qualifying_period_id' => $period->id])->save();
            }
            $items->each->delete();
            $this->outbox->record('order:'.$order->id, 'order_created', ['order_id' => $order->id]);
            $this->outbox->record('projection:order:'.$order->id, 'recalculate', ['period_id' => $period->id, 'user_id' => $user->id]);

            return $order;
        }, attempts: 3);
    }

    public function deliver(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === 'delivered') {
                return;
            }
            if ($order->status !== 'processing') {
                $this->invalid('status', 'statusInvalid');
            }
            $order->update(['status' => 'delivered', 'delivered_at' => now()]);
            Notification::create(['user_id' => $order->user_id, 'type' => 'order_delivered', 'title' => 'Заказ доставлен',
                'message' => 'Ваш заказ '.$order->public_id.' доставлен.', 'data' => ['order_id' => $order->id, 'url' => '/office/orders/'.$order->public_id], 'created_at' => now()]);
        });
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => __('commerce.'.$message)]);
    }
}
