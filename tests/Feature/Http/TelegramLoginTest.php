<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\TelegramSubscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

class TelegramLoginTest extends TestCase
{
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    private const CLIENT_ID = '123456789';

    private const TELEGRAM_ID = 987654321;

    private OpenSSLAsymmetricKey $telegramKey;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.login.client_id' => self::CLIENT_ID,
            'services.telegram.login.client_secret' => 'client-secret',
            'services.telegram.login.redirect_uri' => 'https://foreverlife.test/login/telegram',
        ]);
        $this->telegramKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    }

    public function test_start_returns_the_telegram_authorization_url_with_pkce(): void
    {
        $url = (string) $this->api('POST', '/auth/telegram-login')->assertOk()->json('url');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://oauth.telegram.org/auth?', $url);
        $this->assertSame(self::CLIENT_ID, $query['client_id']);
        $this->assertSame('https://foreverlife.test/login/telegram', $query['redirect_uri']);
        $this->assertStringContainsString('phone', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame($this->flowState('auth.telegram_login.state'), $query['state']);
    }

    public function test_existing_account_is_found_by_phone_and_receives_the_telegram_id(): void
    {
        $user = User::factory()->create(['phone' => '+998901234567', 'telegram_user_id' => 111]);
        $previousOwner = User::factory()->create(['telegram_user_id' => self::TELEGRAM_ID]);
        TelegramSubscriber::query()->create(['telegram_user_id' => self::TELEGRAM_ID, 'chat_id' => self::TELEGRAM_ID, 'is_active' => true]);
        $this->fakeTelegram($this->claims(['phone_number' => '998901234567']));
        $state = $this->startLogin();

        $response = $this->api('POST', '/auth/telegram-login/callback', ['code' => 'auth-code', 'state' => $state])
            ->assertOk()->assertJsonPath('status', 'authenticated')->assertJsonPath('user.id', $user->id);

        $this->assertTokensIssuedFor($response, $user);
        $this->assertSame(self::TELEGRAM_ID, $user->fresh()->telegram_user_id);
        $this->assertSame('johndoe', $user->fresh()->telegram_username);
        $this->assertNull($previousOwner->fresh()->telegram_user_id);
        $this->assertDatabaseHas('telegram_subscribers', ['telegram_user_id' => self::TELEGRAM_ID, 'user_id' => $user->id]);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://oauth.telegram.org/token'
            && $request['code'] === 'auth-code' && $request['code_verifier'] === $this->verifierUsed
            && $request->hasHeader('Authorization', 'Basic '.base64_encode(self::CLIENT_ID.':client-secret')));
    }

    public function test_state_mismatch_and_reused_state_are_refused_without_contacting_telegram(): void
    {
        User::factory()->create(['phone' => '+998901234567']);
        $this->fakeTelegram($this->claims());
        $state = $this->startLogin();

        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'auth-code', 'state' => 'forged'])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram');
        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'auth-code', 'state' => $state])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram');

        Http::assertNothingSent();
        $this->assertDatabaseCount('mobile_tokens', 0);
    }

    public function test_id_token_not_signed_by_telegram_or_for_another_bot_is_refused(): void
    {
        $user = User::factory()->create(['phone' => '+998901234567']);
        $realKey = $this->telegramKey;
        $this->telegramKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $forged = $this->idToken($this->claims());
        $this->telegramKey = $realKey;
        $this->fakeTelegram($this->claims(), idToken: $forged);

        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'c', 'state' => $this->startLogin()])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram');

        $this->fakeTelegram($this->claims(['aud' => '555']));
        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'c', 'state' => $this->startLogin()])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram');

        $this->assertDatabaseCount('mobile_tokens', 0);
        $this->assertNull($user->fresh()->telegram_user_id);
    }

    public function test_sign_in_without_a_shared_phone_number_is_refused(): void
    {
        $this->fakeTelegram($this->claims(['phone_number' => null]));

        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'c', 'state' => $this->startLogin()])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram');

        $this->assertNull($this->flowState('auth.telegram_registration'));
    }

    public function test_blocked_account_cannot_sign_in(): void
    {
        $user = User::factory()->create(['phone' => '+998901234567', 'status' => 'blocked']);
        $this->fakeTelegram($this->claims());

        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'c', 'state' => $this->startLogin()])
            ->assertUnprocessable()->assertJsonPath('errors.auth.0', 'ACCOUNT_BLOCKED');

        $this->assertNull($user->fresh()->telegram_user_id);
        $this->assertDatabaseCount('mobile_tokens', 0);
    }

    public function test_accounts_in_two_markets_choose_a_branch_and_the_chosen_one_receives_the_telegram_id(): void
    {
        $uzbek = User::factory()->create(['phone' => '+998901234567']);
        $kazakh = User::factory()->create(['phone' => '+998901234567', 'market' => 'KZ']);
        $this->fakeTelegram($this->claims());

        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'c', 'state' => $this->startLogin()])
            ->assertOk()->assertJsonPath('status', 'branch_selection_required')->assertJsonMissingPath('access_token');
        $this->api('GET', '/login/branch')->assertOk()->assertJsonCount(2, 'accounts');
        $selected = $this->api('POST', '/login/branch', ['market' => 'KZ'])->assertOk()->assertJsonPath('user.id', $kazakh->id);

        $this->assertTokensIssuedFor($selected, $kazakh);
        $this->assertSame(self::TELEGRAM_ID, $kazakh->fresh()->telegram_user_id);
        $this->assertNull($uzbek->fresh()->telegram_user_id);
    }

    public function test_first_sign_in_requires_registration_with_the_telegram_phone(): void
    {
        $sponsor = User::factory()->create(['market' => 'KZ']);
        $this->fakeTelegram($this->claims(['phone_number' => '77012345678']));

        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'c', 'state' => $this->startLogin()])
            ->assertOk()->assertJsonPath('status', 'registration_required')->assertJsonPath('phone', '+77012345678')
            ->assertJsonPath('draft.first_name', 'John')->assertJsonPath('draft.last_name', 'Doe')
            ->assertJsonStructure(['offer' => ['version', 'locale', 'url']])->assertJsonMissingPath('access_token');
        $this->assertDatabaseCount('mobile_tokens', 0);
        $this->api('GET', '/auth/telegram-login/registration')->assertOk()->assertJsonPath('phone', '+77012345678');

        $response = $this->api('POST', '/auth/telegram-login/registration', [
            'first_name' => ' Иван ', 'last_name' => 'Петров', 'sponsor_id' => $sponsor->id, 'agreement_accepted' => true,
        ])->assertCreated()->assertJsonPath('status', 'authenticated');

        $user = User::query()->where('phone', '+77012345678')->sole();
        $this->assertTokensIssuedFor($response, $user);
        $this->assertSame(['Иван', 'Петров', 'KZ', $sponsor->id, self::TELEGRAM_ID], [$user->first_name, $user->last_name, $user->market, $user->sponsor_id, $user->telegram_user_id]);
        $this->assertNotNull($user->phone_verified_at);
        $this->assertDatabaseHas('user_agreements', ['user_id' => $user->id, 'type' => 'public_offer']);
        $this->api('GET', '/auth/telegram-login/registration')->assertNotFound();
    }

    public function test_registration_requires_the_offer_and_a_pending_telegram_sign_in(): void
    {
        $sponsor = User::factory()->create();
        $data = ['first_name' => 'Ivan', 'last_name' => 'Petrov', 'sponsor_id' => $sponsor->id, 'agreement_accepted' => true];

        $this->api('POST', '/auth/telegram-login/registration', $data)->assertUnprocessable()->assertJsonValidationErrors('telegram');

        $this->fakeTelegram($this->claims());
        $this->api('POST', '/auth/telegram-login/callback', ['code' => 'c', 'state' => $this->startLogin()])->assertJsonPath('status', 'registration_required');
        $this->api('POST', '/auth/telegram-login/registration', [...$data, 'agreement_accepted' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('agreement_accepted');

        $this->travel(31)->minutes();
        $this->api('POST', '/auth/telegram-login/registration', $data)->assertUnprocessable()->assertJsonValidationErrors('telegram');
        $this->assertDatabaseMissing('users', ['phone' => '+998901234567']);
    }

    public function test_password_sign_in_recovery_and_form_registration_are_switched_off(): void
    {
        config(['auth.password_sign_in' => false]);
        $user = User::factory()->create(['phone' => '+998901234567']);

        $this->api('POST', '/login', ['phone' => $user->phone, 'password' => 'password'])->assertNotFound();
        $this->api('GET', '/register')->assertNotFound();
        $this->api('POST', '/forgot-password', ['phone' => $user->phone])->assertNotFound();
        $this->signIn($user);
        $this->api('PATCH', '/profile/password', ['current_password' => 'password', 'new_password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertNotFound();
        $this->assertDatabaseCount('mobile_tokens', 1);
    }

    private string $verifierUsed = '';

    private function startLogin(): string
    {
        $this->api('POST', '/auth/telegram-login')->assertOk();
        $this->verifierUsed = (string) $this->flowState('auth.telegram_login.verifier');

        return (string) $this->flowState('auth.telegram_login.state');
    }

    /** @param array<string, mixed> $claims */
    private function fakeTelegram(array $claims, ?string $idToken = null): void
    {
        $details = openssl_pkey_get_details($this->telegramKey);
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $idToken ??= $this->idToken($claims);

        Http::fake([
            'oauth.telegram.org/token' => Http::response(['access_token' => 'a', 'token_type' => 'Bearer', 'expires_in' => 3600, 'id_token' => $idToken]),
            'oauth.telegram.org/.well-known/jwks.json' => Http::response(['keys' => [[
                'kty' => 'RSA', 'kid' => 'test-key', 'use' => 'sig', 'alg' => 'RS256',
                'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e']),
            ]]]),
        ]);
        cache()->forget('telegram-oidc:jwks');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function claims(array $overrides = []): array
    {
        return array_filter([
            'iss' => 'https://oauth.telegram.org', 'aud' => self::CLIENT_ID, 'sub' => '1234123412341234123',
            'iat' => time(), 'exp' => time() + 3600, 'id' => self::TELEGRAM_ID, 'name' => 'John Doe',
            'given_name' => 'John', 'family_name' => 'Doe', 'preferred_username' => 'johndoe',
            'phone_number' => '998901234567', 'phone_number_verified' => true, ...$overrides,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $claims */
    private function idToken(array $claims): string
    {
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $input = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'test-key'])).'.'.$encode((string) json_encode($claims));
        openssl_sign($input, $signature, $this->telegramKey, OPENSSL_ALGO_SHA256);

        return $input.'.'.$encode($signature);
    }
}
