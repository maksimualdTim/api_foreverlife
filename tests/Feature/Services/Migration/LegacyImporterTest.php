<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Migration;

use App\Services\Migration\LegacyImporter;
use App\Services\Tree\StatusService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\LegacyFixtures;
use Tests\TestCase;

class LegacyImporterTest extends TestCase
{
    use DatabaseMigrations;
    use LegacyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureLegacyFixtures();
    }

    public function test_identical_keys_and_phones_in_different_markets_remain_separate_with_source_specific_sponsors_and_volumes(): void
    {
        foreach (['UZ', 'KZ'] as $market) {
            DB::connection('legacy_'.strtolower($market))->table('bolimlarga')->insert(['id' => 1, 'name' => 'START', 'sum' => '10.25']);
            $this->legacyUser($market, ['chap' => '101.0', 'vip' => 1, 'sum' => '45.67']);
            $this->legacyUser($market, ['id' => 2, 'key' => '101', 'ref' => 100, 'vip' => 1, 'login' => '998901234568']);
            DB::connection('legacy_'.strtolower($market))->table('user_rank_history')->insert([
                ['id' => 1, 'user_id' => 1, 'rank' => 0, 'awarded_at' => 1700000000],
                ['id' => 2, 'user_id' => 1, 'rank' => 2, 'awarded_at' => 1700000001],
            ]);
        }
        $report = app(LegacyImporter::class)->run();
        $this->assertSame(4, $report['users']);
        $this->assertSame(2, $report['roots']);
        $this->assertDatabaseCount('users', 4);
        $this->assertDatabaseCount('legacy_user_mappings', 4);
        $this->assertDatabaseCount('user_rank_history', 2);
        foreach (['UZ', 'KZ'] as $market) {
            $root = DB::table('users')->where('market', $market)->where('public_id', '100')->first();
            $child = DB::table('users')->where('market', $market)->where('public_id', '101')->first();
            $this->assertSame($root->id, $child->sponsor_id);
            $this->assertSame('45.67', $root->balance);
            $this->assertDatabaseHas('binary_tree_nodes', ['user_id' => $child->id, 'parent_user_id' => $root->id, 'position' => 'left']);
            $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '10.25']);
        }
        try {
            app(LegacyImporter::class)->run();
            $this->fail('Populated target was overwritten.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not empty', $e->getMessage());
        }
        $this->assertDatabaseCount('users', 4);
    }

    public function test_the_highest_legacy_rank_is_kept_even_below_current_terms(): void
    {
        $this->legacyUser('UZ');
        DB::connection('legacy_uz')->table('user_rank_history')->insert([
            ['id' => 1, 'user_id' => 1, 'rank' => 4, 'awarded_at' => 1700000000],
            ['id' => 2, 'user_id' => 1, 'rank' => 1, 'awarded_at' => 1700000001],
        ]);

        app(LegacyImporter::class)->run();

        $user = DB::table('users')->where('market', 'UZ')->where('public_id', '100')->sole();
        $this->assertSame(4, $user->current_rank);
        $this->assertDatabaseHas('user_rank_history', ['user_id' => $user->id, 'rank' => 4]);
        // No volume and no partners: the Gold rank earned before stays after a recalculation.
        DB::transaction(fn () => app(StatusService::class)->recalculate([$user->id]));
        $this->assertSame(4, DB::table('users')->where('id', $user->id)->value('current_rank'));
    }

    public function test_legacy_groups_become_roles_in_both_markets(): void
    {
        $roles = [1 => 'partner', 3 => 'accountant', 4 => 'manager', 5 => 'storekeeper', 6 => 'admin'];
        foreach (['UZ', 'KZ'] as $market) {
            foreach (array_keys($roles) as $group) {
                $this->legacyUser($market, ['id' => $group, 'key' => (string) (100 + $group), 'group' => $group, 'login' => '99890123450'.$group]);
            }
        }

        app(LegacyImporter::class)->run();

        foreach (['UZ', 'KZ'] as $market) {
            foreach ($roles as $group => $role) {
                $this->assertDatabaseHas('users', ['market' => $market, 'public_id' => (string) (100 + $group), 'role' => $role]);
            }
        }
        // Only partners take a place in the binary tree.
        $this->assertSame(['partner'], DB::table('binary_tree_nodes')->join('users', 'users.id', '=', 'binary_tree_nodes.user_id')->distinct()->pluck('role')->all());
    }

    public function test_an_unknown_legacy_group_stops_the_import(): void
    {
        foreach (['UZ', 'KZ'] as $market) {
            $this->legacyUser($market, ['group' => $market === 'KZ' ? 2 : 1]);
        }

        try {
            app(LegacyImporter::class)->run();
            $this->fail('An unknown legacy group was imported.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Unsupported legacy user group: 2', $e->getMessage());
        }
        $this->assertDatabaseCount('users', 0);
    }

    #[TestWith(['fractional_key'])]
    #[TestWith(['overflow_key'])]
    #[TestWith(['missing_child'])]
    #[TestWith(['cycle'])]
    #[TestWith(['multiple_parents'])]
    #[TestWith(['missing_phone'])]
    #[TestWith(['missing_sponsor'])]
    public function test_invalid_kz_source_rolls_back_both_markets(string $condition): void
    {
        $this->legacyUser('UZ');
        $root = match ($condition) {
            'fractional_key' => ['key' => '100.5'], 'overflow_key' => ['key' => '99999999999999999999999'],
            'missing_child' => ['chap' => 999], 'cycle', 'multiple_parents' => ['chap' => 101],
            'missing_phone' => ['login' => '0'], 'missing_sponsor' => ['ref' => 999],
        };
        $this->legacyUser('KZ', $root);
        if (in_array($condition, ['cycle', 'multiple_parents'], true)) {
            $this->legacyUser('KZ', ['id' => 2, 'key' => 101, 'chap' => $condition === 'cycle' ? 100 : 0, 'login' => '77012345678']);
        }
        if ($condition === 'multiple_parents') {
            $this->legacyUser('KZ', ['id' => 3, 'key' => 102, 'chap' => 101, 'login' => '77012345679']);
        }
        try {
            app(LegacyImporter::class)->run();
            $this->fail('Invalid source was imported.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('legacy_user_mappings', 0);
            $this->assertDatabaseCount('binary_tree_nodes', 0);
        }
    }
}
