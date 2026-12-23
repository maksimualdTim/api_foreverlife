<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserProgram;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AdminUserListTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00', 'Asia/Tashkent'));
        $this->partner('Start', [['A', '2026-12-01', '2027-01-01 00:00']]);
        // Elite runs over an older Pro that lasts longer: the higher package is the one in effect.
        $this->partner('Elite', [['B', '2026-11-01', '2028-11-01 00:00'], ['C', '2026-12-01', '2027-06-30 23:30']]);
        $this->partner('Expired', [['C', '2025-01-01', '2026-12-23 12:00']]);
        $this->partner('Never', []);
        $this->partner('Banned', [['B', '2026-12-01', '2027-10-01 10:00']], ['banned_at' => now()]);
    }

    /** @param list<array{0: string, 1: string, 2: string}> $programs */
    private function partner(string $name, array $programs, array $attributes = []): void
    {
        $user = User::factory()->create(['first_name' => $name]);
        $user->forceFill(['expected_income' => '10.00', ...$attributes])->save();
        foreach ($programs as [$program, $activatedAt, $expiresAt]) {
            UserProgram::factory()->create(['user_id' => $user->id, 'program' => $program, 'activated_at' => CarbonImmutable::parse($activatedAt, 'Asia/Tashkent')->utc(), 'expires_at' => CarbonImmutable::parse($expiresAt, 'Asia/Tashkent')->utc()]);
        }
    }

    #[TestWith(['admin'])]
    #[TestWith(['manager'])]
    public function test_the_list_shows_the_activity_and_the_package_in_effect(string $role): void
    {
        $rows = collect($this->actingAs(User::factory()->create(['role' => $role, 'first_name' => 'Staff']))->getJson('/api/v1/admin/users')->assertOk()->json('users.data'))
            ->mapWithKeys(fn (array $row): array => [$row['firstName'] => [$row['isActive'], $row['program'], $row['programExpiresAt'], $row['expectedIncome']]]);

        $this->assertSame([true, 'A', '2026-12-31T19:00:00.000000Z', '10.00'], $rows['Start']);
        $this->assertSame([true, 'C', '2027-06-30T18:30:00.000000Z', '10.00'], $rows['Elite']);
        $this->assertSame([false, null, null, '0'], $rows['Expired']);
        $this->assertSame([false, null, null, '0'], $rows['Never']);
        $this->assertSame([true, 'B', '2027-10-01T05:00:00.000000Z', '0'], $rows['Banned']);
        $this->assertCount(6, $rows);
    }

    /** @param list<string> $expected */
    #[DataProvider('filters')]
    public function test_the_list_is_filtered_by_activity_package_and_expiration(string $query, array $expected): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => 'manager', 'first_name' => 'Staff']))->getJson('/api/v1/admin/users?'.$query)->assertOk();

        $this->assertSame($expected, array_column($response->json('users.data'), 'firstName'));
        $this->assertSame(count($expected), $response->json('users.total'));
        parse_str($query, $filters);
        $this->assertSame($filters, array_intersect_key($response->json('filters'), $filters));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function filters(): array
    {
        return [
            'active' => ['activity=active', ['Banned', 'Elite', 'Start']],
            'inactive' => ['activity=inactive', ['Staff', 'Never', 'Expired']],
            'package' => ['program=B', ['Banned']],
            'package in effect only' => ['program=C', ['Elite']],
            'expires within Tashkent days' => ['expires_from=2027-01-01&expires_to=2027-06-30', ['Elite', 'Start']],
            'expires by' => ['expires_to=2026-12-31', []],
            'soonest first' => ['activity=active&sort=program_expires_at&direction=asc', ['Start', 'Elite', 'Banned']],
        ];
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/v1/admin/users?activity=x&program=D&expires_from=2027-01-02&expires_to=2027-01-01')
            ->assertJsonValidationErrors(['activity', 'program', 'expires_to']);
    }
}
