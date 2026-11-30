<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Wallet;

use App\Jobs\SendNotificationToTelegram;
use App\Jobs\SendTransferTelegramNotification;
use App\Models\LedgerAccount;
use App\Models\Notification;
use App\Models\User;
use App\Services\Wallet\TransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class TransferServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_transfer_between_markets_posts_balanced_entries_updates_projections_and_notifies_once(): void
    {
        Queue::fake();
        $sender = $this->partner('100.00', 'UZ');
        $receiver = $this->partner('5.00', 'KZ');
        $sender->update(['telegram_user_id' => 123]);
        $receiver->update(['telegram_user_id' => 456]);
        $uuid = (string) Str::uuid();
        $service = app(TransferService::class);
        $transaction = $service->transfer($sender, $receiver->id, '12.34', $uuid);
        $replay = $service->transfer($sender, $receiver->id, '12.34', $uuid);

        $this->assertSame($transaction->id, $replay->id);
        $this->assertSame('87.66', $sender->fresh()->balance);
        $this->assertSame('17.34', $receiver->fresh()->balance);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertSame('0.00', (string) DB::table('ledger_entries')->sum('amount'));
        $this->assertDatabaseHas('ledger_entries', ['transaction_id' => $transaction->id, 'amount' => '-12.34', 'counterparty_tenant' => 'KZ']);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['user_id' => $receiver->id, 'type' => 'funds_received']);
        Queue::assertPushed(SendTransferTelegramNotification::class, fn ($job): bool => $job->transactionId === $transaction->id && $job->afterCommit === true);
        Queue::assertPushed(SendTransferTelegramNotification::class, 1);
        Queue::assertPushed(SendNotificationToTelegram::class, 1);
        Queue::assertCount(2);
    }

    #[TestWith(['amount'])]
    #[TestWith(['recipient'])]
    #[TestWith(['sender'])]
    public function test_request_id_replay_rejects_changed_transfer_details(string $changed): void
    {
        Queue::fake();
        $sender = $this->partner('100.00');
        $receiver = $this->partner('0.00');
        $other = $this->partner('100.00');
        $uuid = (string) Str::uuid();
        $service = app(TransferService::class);
        $service->transfer($sender, $receiver->id, '10.00', $uuid);
        try {
            $service->transfer($changed === 'sender' ? $other : $sender, $changed === 'recipient' ? $other->id : $receiver->id,
                $changed === 'amount' ? '11.00' : '10.00', $uuid);
            $this->fail('Changed replay was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('request_id', $e->errors());
        }
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertSame('90.00', $sender->fresh()->balance);
        $this->assertSame('10.00', $receiver->fresh()->balance);
    }

    #[TestWith(['insufficient'])]
    #[TestWith(['zero'])]
    #[TestWith(['self'])]
    #[TestWith(['blocked_sender'])]
    #[TestWith(['pending_receiver'])]
    #[TestWith(['staff_receiver'])]
    #[TestWith(['deleted_receiver'])]
    public function test_rejects_invalid_transfer_without_any_financial_side_effect(string $condition): void
    {
        Queue::fake();
        $sender = $this->partner('10.00');
        $receiver = $this->partner('0.00');
        if ($condition === 'blocked_sender') {
            $sender->update(['status' => 'blocked']);
        } elseif ($condition === 'pending_receiver') {
            $receiver->update(['status' => 'pending']);
        } elseif ($condition === 'staff_receiver') {
            $receiver->update(['role' => 'admin']);
        } elseif ($condition === 'deleted_receiver') {
            $receiver->delete();
        }
        try {
            app(TransferService::class)->transfer($sender, $condition === 'self' ? $sender->id : $receiver->id,
                $condition === 'zero' ? '0' : '10.01', (string) Str::uuid());
            $this->fail('Invalid transfer was accepted.');
        } catch (ValidationException) {
            $this->assertSame('10.00', $sender->fresh()->balance);
        }
        $this->assertDatabaseCount('ledger_transactions', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertNothingPushed();
    }

    #[TestWith(['+998901234567', '+77011234567'])]
    #[TestWith(['+77011234567', '+998901234567'])]
    public function test_rejects_transfer_between_uz_and_kz_phones(string $senderPhone, string $receiverPhone): void
    {
        Queue::fake();
        $sender = $this->partner('10.00');
        $receiver = $this->partner('0.00');
        $sender->update(['phone' => $senderPhone]);
        $receiver->update(['phone' => $receiverPhone]);
        try {
            app(TransferService::class)->transfer($sender, $receiver->id, '1.00', (string) Str::uuid());
            $this->fail('Cross-country transfer was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('recipient_id', $e->errors());
        }
        $this->assertSame('10.00', $sender->fresh()->balance);
        $this->assertSame('0.00', $receiver->fresh()->balance);
        $this->assertDatabaseCount('ledger_transactions', 0);
        Queue::assertNothingPushed();
    }

    public function test_recipient_search_only_returns_same_country_phones(): void
    {
        $sender = $this->partner('10.00', 'UZ');
        $sender->update(['first_name' => 'Sender', 'phone' => '+998901111111']);
        $uz = $this->partner('0.00', 'KZ');
        $uz->update(['first_name' => 'Searchable', 'phone' => '+998902222222']);
        $kz = $this->partner('0.00', 'UZ');
        $kz->update(['first_name' => 'Searchable', 'phone' => '+77013333333']);

        $ids = $this->actingAs($sender)->getJson('/api/v1/balance/recipients?q=Searchable')
            ->assertOk()->json('data.*.id');

        $this->assertSame([$uz->id], $ids);
    }

    public function test_staff_cannot_initiate_transfers(): void
    {
        $staff = User::factory()->create(['role' => 'manager']);
        $receiver = $this->partner('0.00');
        $this->expectException(AuthorizationException::class);
        app(TransferService::class)->transfer($staff, $receiver->id, '1', (string) Str::uuid());
    }

    public function test_notification_failure_rolls_back_entries_balances_and_job(): void
    {
        Queue::fake();
        $sender = $this->partner('10.00');
        $receiver = $this->partner('0.00');
        Notification::creating(static function (): never {
            throw new RuntimeException('Simulated notification failure');
        });
        try {
            app(TransferService::class)->transfer($sender, $receiver->id, '1.23', (string) Str::uuid());
            $this->fail('Expected failure.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated notification failure', $e->getMessage());
        } finally {
            Notification::flushEventListeners();
        }
        $this->assertSame('10.00', $sender->fresh()->balance);
        $this->assertSame('0.00', $receiver->fresh()->balance);
        $this->assertDatabaseCount('ledger_transactions', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
        Queue::assertNothingPushed();
    }

    public function test_missing_ledger_account_never_changes_balance(): void
    {
        Queue::fake();
        $sender = $this->partner('10.00');
        $receiver = User::factory()->create();
        try {
            app(TransferService::class)->transfer($sender, $receiver->id, '1', (string) Str::uuid());
            $this->fail('Expected missing account.');
        } catch (RuntimeException) {
            $this->assertSame('10.00', $sender->fresh()->balance);
        }
        $this->assertDatabaseCount('ledger_transactions', 0);
        Queue::assertNothingPushed();
    }

    private function partner(string $balance, string $market = 'UZ'): User
    {
        $user = User::factory()->create(compact('balance', 'market'));
        LedgerAccount::create(['user_id' => $user->id, 'type' => 'user', 'asset_code' => 'BALANCE']);

        return $user;
    }
}
