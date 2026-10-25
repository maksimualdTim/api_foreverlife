<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MitiBroadcastStatus;
use App\Enums\MitiDeliveryStatus;
use App\Models\MitiBroadcast;
use App\Models\TelegramSubscriber;
use App\Models\User;
use App\Services\Auth\ImpersonationService;
use App\Services\Auth\MobileTokenService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class MitiTelegramTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.bot_token' => '123:test-token',
            'services.telegram.bot_username' => 'fl_bot',
            'services.telegram.webhook_secret' => 'secret',
            'services.telegram.mini_app_url' => 'https://foreverlife.test/tg',
            'miti.broadcasts.batch_size' => 50,
        ]);
        Http::preventStrayRequests();
    }

    /** Builds initData the way Telegram signs it. */
    private function initData(int $telegramId, ?int $authDate = null, string $token = '123:test-token'): string
    {
        $fields = [
            'auth_date' => (string) ($authDate ?? time()),
            'query_id' => 'AAH',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'Ali', 'username' => 'ali_fl', 'language_code' => 'uz']),
        ];
        ksort($fields);
        $check = implode("\n", array_map(fn (string $key, string $value): string => $key.'='.$value, array_keys($fields), $fields));
        $fields['hash'] = hash_hmac('sha256', $check, hash_hmac('sha256', $token, 'WebAppData', true));

        return http_build_query($fields);
    }

    public function test_a_linked_account_signs_in_with_verified_init_data(): void
    {
        $user = User::factory()->create(['telegram_user_id' => 777]);

        $this->postJson('/api/v1/auth/telegram', ['init_data' => $this->initData(777)])->assertOk()
            ->assertJsonPath('status', 'authenticated')->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.telegramLinked', true)->assertJsonHas('access_token')->assertJsonPath('remember', true);
    }

    public function test_forged_expired_or_unlinked_init_data_never_signs_in(): void
    {
        User::factory()->create(['telegram_user_id' => 777]);
        $forged = $this->initData(777, token: '999:other-bot');

        $this->postJson('/api/v1/auth/telegram', ['init_data' => $forged])->assertJsonValidationErrors('init_data');
        $this->postJson('/api/v1/auth/telegram', ['init_data' => str_replace('ali_fl', 'evil', urldecode($this->initData(777)))])->assertJsonValidationErrors('init_data');
        $this->postJson('/api/v1/auth/telegram', ['init_data' => $this->initData(777, time() - 90000)])->assertJsonValidationErrors('init_data');
        $this->postJson('/api/v1/auth/telegram', ['init_data' => $this->initData(888)])->assertOk()->assertExactJson(['status' => 'link_required']);

        User::factory()->create(['telegram_user_id' => 999, 'status' => 'blocked']);
        $this->postJson('/api/v1/auth/telegram', ['init_data' => $this->initData(999)])->assertForbidden();
    }

    public function test_a_password_session_inside_the_mini_app_links_its_telegram(): void
    {
        $user = User::factory()->create();
        TelegramSubscriber::query()->create(['telegram_user_id' => 555, 'chat_id' => 555]);
        $token = app(MobileTokenService::class)->issue($user)['access_token'];

        $this->withToken($token)->postJson('/api/v1/telegram/link', ['init_data' => $this->initData(555)])->assertOk()->assertJsonPath('telegram_username', 'ali_fl');

        $this->assertSame(555, $user->refresh()->telegram_user_id);
        $this->assertSame($user->id, TelegramSubscriber::query()->sole()->user_id);
        $this->withToken($token)->postJson('/api/v1/telegram/link', ['init_data' => $this->initData(556)])->assertJsonValidationErrors('init_data');
        $other = User::factory()->create();
        $this->withToken(app(MobileTokenService::class)->issue($other)['access_token'])
            ->postJson('/api/v1/telegram/link', ['init_data' => $this->initData(555)])->assertJsonValidationErrors('init_data');
        $this->assertNull($other->refresh()->telegram_user_id);
    }

    public function test_an_administrator_impersonating_a_partner_cannot_link_their_telegram_to_them(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = User::factory()->create();
        $tokens = app(MobileTokenService::class)->issue($partner, impersonatorId: $admin->id);
        $this->assertNotNull(app(ImpersonationService::class));

        $this->withToken($tokens['access_token'])->postJson('/api/v1/telegram/link', ['init_data' => $this->initData(4242)])->assertForbidden();
        $this->assertNull($partner->refresh()->telegram_user_id);
    }

    public function test_start_registers_the_subscriber_and_offers_the_cabinet_mini_app(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $user = User::factory()->create(['telegram_user_id' => 321]);

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secret')->postJson('/api/telegram/webhook', [
            'message' => ['from' => ['id' => 321, 'first_name' => 'Ali', 'language_code' => 'uz'], 'chat' => ['id' => 321, 'type' => 'private'], 'text' => '/start'],
        ])->assertOk();

        $subscriber = TelegramSubscriber::query()->sole();
        $this->assertTrue($subscriber->is_active);
        $this->assertSame($user->id, $subscriber->user_id);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] === 'https://foreverlife.test/tg'
            && $request['reply_markup']['inline_keyboard'][0][0]['text'] === 'Kabinetni ochish');

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secret')->postJson('/api/telegram/webhook', [
            'my_chat_member' => ['chat' => ['id' => 321, 'type' => 'private'], 'from' => ['id' => 321], 'new_chat_member' => ['status' => 'kicked']],
        ])->assertOk();
        $this->assertFalse($subscriber->refresh()->is_active);
    }

    public function test_broadcasts_reach_active_subscribers_and_deactivate_unreachable_ones(): void
    {
        Http::fake(function (Request $request) {
            return $request['chat_id'] === 2
                ? Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)
                : Http::response(['ok' => true, 'result' => ['message_id' => 10 + $request['chat_id']]]);
        });
        foreach ([1, 2, 3] as $id) {
            TelegramSubscriber::query()->create(['telegram_user_id' => $id, 'chat_id' => $id]);
        }
        TelegramSubscriber::query()->create(['telegram_user_id' => 4, 'chat_id' => 4, 'is_active' => false]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/v1/admin/miti/broadcasts', ['text' => 'Новый урок уже в кабинете'])->assertCreated();

        $broadcast = MitiBroadcast::query()->sole();
        $this->assertSame(MitiBroadcastStatus::Completed, $broadcast->status);
        $this->assertSame([3, 2, 0, 1], [$broadcast->total_recipients, $broadcast->sent_count, $broadcast->failed_count, $broadcast->blocked_count]);
        $this->assertSame(MitiDeliveryStatus::Blocked, $broadcast->deliveries()->whereHas('subscriber', fn ($query) => $query->where('chat_id', 2))->sole()->status);
        $this->assertFalse(TelegramSubscriber::query()->where('chat_id', 2)->sole()->is_active);
        Http::assertSentCount(3);
    }

    public function test_a_photo_is_uploaded_once_then_resent_by_file_id(): void
    {
        Storage::fake('local');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 5, 'photo' => [['file_id' => 'small'], ['file_id' => 'large']]]])]);
        foreach ([1, 2] as $id) {
            TelegramSubscriber::query()->create(['telegram_user_id' => $id, 'chat_id' => $id]);
        }

        $this->actingAs(User::factory()->create(['role' => 'manager']))->post('/api/v1/admin/miti/broadcasts', [
            'text' => 'Фото', 'file' => UploadedFile::fake()->image('event.jpg', 200, 200),
        ], ['Accept' => 'application/json'])->assertCreated();

        $broadcast = MitiBroadcast::query()->sole();
        $this->assertSame('photo', $broadcast->file_kind);
        $this->assertSame('large', $broadcast->telegram_file_id);
        $this->assertSame(2, $broadcast->sent_count);
        Http::assertSent(fn (Request $request): bool => $request->isMultipart());
        Http::assertSent(fn (Request $request): bool => ! $request->isMultipart() && $request['photo'] === 'large' && $request['caption'] === 'Фото');
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson('/api/v1/admin/miti/broadcasts', ['text' => ' '])->assertJsonValidationErrors('text');
    }
}
