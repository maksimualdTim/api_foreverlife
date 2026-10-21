<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\LedgerAccount;
use App\Models\User;
use App\Services\Wallet\TransferService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_month_summary_uses_tashkent_month_boundaries_and_exact_decimals(): void
    {
        Queue::fake();
        $this->travelTo(now()->setDate(2026, 10, 15)->startOfDay());
        $owner = $this->partner('10.00');
        $other = $this->partner('10.00');
        $rows = [[$other, $owner, '0.01', '2026-09-30 19:00:00'], [$owner, $other, '1.02', '2026-10-31 18:59:59'],
            [$other, $owner, '2.00', '2026-09-30 18:59:59'], [$owner, $other, '3.00', '2026-10-31 19:00:00']];
        foreach ($rows as [$sender, $receiver, $amount, $occurredAt]) {
            $tx = app(TransferService::class)->transfer($sender, $receiver->id, $amount, (string) Str::uuid());
            DB::table('ledger_entries')->where('transaction_id', $tx->id)->update(['occurred_at' => $occurredAt]);
        }
        $this->assertSame(['income' => '0.01', 'expense' => '1.02', 'from' => '2026-10-01', 'to' => '2026-10-31'], app(WalletService::class)->monthlySummary($owner));
    }

    public function test_cursor_pages_are_owner_scoped_stable_when_timestamps_match_and_do_not_duplicate_entries(): void
    {
        Queue::fake();
        $owner = $this->partner('10.00');
        $other = $this->partner('10.00');
        $this->freezeTime();
        for ($i = 0; $i < 3; $i++) {
            app(TransferService::class)->transfer($owner, $other->id, '0.01', (string) Str::uuid());
        }
        $wallet = app(WalletService::class);
        $page = $wallet->transactions($owner, 2);
        $this->assertCount(2, $page->items());
        $this->assertTrue($page->hasMorePages());
        $cursor = $page->nextCursor();
        $firstIds = collect($page->items())->pluck('id')->all();
        app('request')->query->set('cursor', $cursor->encode());
        $next = $wallet->transactions($owner, 2);
        $this->assertCount(1, $next->items());
        $this->assertFalse($next->hasMorePages());
        $this->assertNotContains($next->items()[0]->id, $firstIds);
        $this->assertSame($wallet->accountFor($owner)->id, $next->items()[0]->account_id);
    }

    private function partner(string $balance): User
    {
        $user = User::factory()->create(compact('balance'));
        LedgerAccount::create(['user_id' => $user->id, 'type' => 'user', 'asset_code' => 'BALANCE']);

        return $user;
    }
}
