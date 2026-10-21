<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    #[TestWith(['ru'])]
    #[TestWith(['uz'])]
    #[TestWith(['kk'])]
    public function test_requested_locale_drives_the_registration_offer(string $locale): void
    {
        $this->api('GET', '/register', headers: ['X-Locale' => $locale])->assertOk()
            ->assertHeader('Content-Language', $locale)
            ->assertJsonPath('offer.locale', $locale)
            ->assertJsonPath('offer.url', "/documents/foreverlife_public_offer_{$locale}.pdf");
        $this->assertFileExists(public_path("documents/foreverlife_public_offer_{$locale}.pdf"));
    }

    public function test_explicit_choice_is_kept_in_the_flow_and_on_the_account(): void
    {
        $this->api('POST', '/locale', ['locale' => 'uz'])->assertOk()->assertExactJson(['locale' => 'uz']);
        $this->api('GET', '/register')->assertHeader('Content-Language', 'uz');

        $user = User::factory()->create();
        $this->signIn($user);
        $this->api('POST', '/locale', ['locale' => 'kk'])->assertOk();
        $this->assertSame('kk', $user->fresh()->locale);
    }

    #[TestWith(['en'])]
    #[TestWith([['ru']])]
    public function test_unsupported_locale_is_rejected_without_changing_the_flow(mixed $locale): void
    {
        $this->api('POST', '/locale', ['locale' => 'kk'])->assertOk();
        $this->api('POST', '/locale', ['locale' => $locale])->assertUnprocessable()->assertJsonValidationErrors('locale');
        $this->assertSame('kk', $this->flowState('locale'));
    }
}
