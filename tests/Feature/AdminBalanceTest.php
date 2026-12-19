<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendTransferTelegramNotification;
use App\Models\AdminTopUp;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminBalanceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const URL = '/api/v1/admin/balance/top-ups';

    private User $admin;

    private ?string $code = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.bot_username' => 'test_bot']);
        $this->admin = User::factory()->create(['role' => 'admin', 'telegram_user_id' => 777, 'market' => 'UZ', 'phone' => '+998900000001']);
    }

    private function fakeTelegram(): void
    {
        Http::fake(function ($request) {
            $this->assertSame(777, $request['chat_id']);
            $this->assertStringContainsString('150.50', $request['text']);
            preg_match('/`(\d{6})`/', $request['text'], $match);
            $this->code = $match[1];

            return Http::response(['ok' => true, 'result' => []]);
        });
    }

    private function wrongCode(): string
    {
        return $this->code === '000000' ? '111111' : '000000';
    }

    public function test_an_administrator_tops_up_the_own_balance_with_a_telegram_code_once(): void
    {
        $this->fakeTelegram();
        $this->actingAs($this->admin);
        $id = $this->postJson(self::URL, ['amount' => '150.5'])->assertCreated()->assertJsonPath('amount', '150.50')->assertJsonMissingPath('otp_hash')->json('id');
        $this->assertSame('0.00', $this->admin->fresh()->balance);

        $this->postJson(self::URL."/$id/confirm", ['code' => $this->wrongCode()])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson(self::URL."/$id/confirm", ['code' => $this->code])->assertOk()->assertJsonPath('balance', '150.50');
        $this->postJson(self::URL."/$id/confirm", ['code' => $this->code])->assertUnprocessable();

        $this->assertSame('150.50', $this->admin->fresh()->balance);
        $this->assertDatabaseHas('ledger_transactions', ['type' => 'admin_top_up', 'reference_id' => $id, 'initiated_by_user_id' => $this->admin->id]);
        $this->assertSame(0, (int) DB::table('ledger_entries')->sum('amount'));
        $this->actingAs($this->admin->fresh())->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('balance', '150.50')->assertJsonPath('totals.turnover', '0.00');
    }

    public function test_a_code_stops_working_after_five_wrong_attempts_expiry_or_a_new_request(): void
    {
        $this->fakeTelegram();
        $this->actingAs($this->admin);
        $id = $this->postJson(self::URL, ['amount' => '150.50'])->json('id');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(self::URL."/$id/confirm", ['code' => $this->wrongCode()])->assertUnprocessable();
        }
        $this->postJson(self::URL."/$id/confirm", ['code' => $this->code])->assertUnprocessable();

        $replaced = $this->postJson(self::URL, ['amount' => '150.50'])->json('id');
        $replacedCode = $this->code;
        $expired = $this->postJson(self::URL, ['amount' => '150.50'])->json('id');
        $this->postJson(self::URL."/$replaced/confirm", ['code' => $replacedCode])->assertUnprocessable();
        $this->travel(6)->minutes();
        $this->postJson(self::URL."/$expired/confirm", ['code' => $this->code])->assertUnprocessable();

        $this->assertSame('0.00', $this->admin->fresh()->balance);
        $this->assertDatabaseMissing('ledger_transactions', ['type' => 'admin_top_up']);
    }

    public function test_only_the_administrator_who_asked_can_confirm(): void
    {
        $this->fakeTelegram();
        $id = $this->actingAs($this->admin)->postJson(self::URL, ['amount' => '150.50'])->json('id');
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson(self::URL."/$id/confirm", ['code' => $this->code])->assertNotFound();
        foreach (['partner', 'manager', 'accountant'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'telegram_user_id' => null]));
            $this->postJson(self::URL, ['amount' => '10'])->assertForbidden();
            $this->postJson(self::URL."/$id/confirm", ['code' => $this->code])->assertForbidden();
        }
    }

    public function test_invalid_amounts_and_an_unreachable_bot_create_no_usable_code(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->actingAs($this->admin);
        Http::fake(['*' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
        foreach (['0', '0.00', '-5', '1.234', '1e5', '1000000000', ''] as $amount) {
            $this->postJson(self::URL, ['amount' => $amount])->assertUnprocessable()->assertJsonValidationErrors('amount');
        }
        $this->postJson(self::URL, ['amount' => '10'])->assertConflict()->assertJsonPath('code', 'telegram_bot_required')->assertJsonPath('bot_url', 'https://t.me/test_bot');
        $this->assertNull(AdminTopUp::sole()->otp_hash);

        $this->admin->update(['telegram_user_id' => null]);
        $this->postJson(self::URL, ['amount' => '10'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    }

    public function test_an_administrator_sends_money_to_partners_of_both_countries(): void
    {
        Queue::fake();
        $kz = User::factory()->create(['role' => 'partner', 'market' => 'KZ', 'phone' => '+77010000001', 'first_name' => 'Recipient', 'last_name' => 'Kz']);
        $manager = User::factory()->create(['role' => 'manager', 'market' => 'UZ']);
        DB::table('users')->where('id', $this->admin->id)->update(['balance' => '100.00']);
        LedgerAccount::insert(array_map(fn (int $id): array => ['user_id' => $id, 'type' => 'user', 'asset_code' => 'BALANCE'], [$this->admin->id, $kz->id]));
        $this->actingAs($this->admin->fresh());
        $this->getJson('/api/v1/balance/recipients?q=Recipient')->assertOk()->assertJsonPath('data.0.id', $kz->id);
        $send = fn (int $to, string $amount) => $this->postJson('/api/v1/balance/transfers', ['recipient_id' => $to, 'amount' => $amount, 'request_id' => (string) Str::uuid()]);
        $send($kz->id, '100.01')->assertUnprocessable()->assertJsonValidationErrors('amount');
        $send($manager->id, '10')->assertUnprocessable()->assertJsonValidationErrors('recipient_id');
        $send($kz->id, '40')->assertOk();
        $this->assertSame(['60.00', '40.00'], [$this->admin->fresh()->balance, $kz->fresh()->balance]);
        Queue::assertPushed(SendTransferTelegramNotification::class);
    }
}
