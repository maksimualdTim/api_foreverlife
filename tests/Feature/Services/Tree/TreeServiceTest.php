<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Tree;

use App\Models\User;
use App\Services\Tree\TreeService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TreeServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_subtree_depth_and_search_are_restricted_to_the_owners_downline(): void
    {
        $owner = $this->node('Owner');
        $child = $this->node('Target child', $owner);
        $grandchild = $this->node('Target grandchild', $child);
        $outside = $this->node('Target outside');
        $service = app(TreeService::class);
        $tree = $service->getTree($owner->id, depth: 1);
        $this->assertSame($owner->public_id, $tree['publicId']);
        $this->assertSame($child->public_id, $tree['children'][0]['node']['publicId']);
        $this->assertNull($tree['children'][0]['node']['children'][0]['node']);
        $this->assertNull($tree['children'][1]['node']);
        $results = $service->search($owner->id, 'Target');
        $this->assertEqualsCanonicalizing([$child->public_id, $grandchild->public_id], array_column($results, 'publicId'));
        $this->assertSame([], $service->search($owner->id, '  '));
        $this->expectException(ModelNotFoundException::class);
        $service->getTree($owner->id, $outside->public_id);
    }

    public function test_personal_partners_follow_sponsor_relation_even_when_not_placed_in_tree(): void
    {
        $owner = User::factory()->create();
        $partner = User::factory()->create(['sponsor_id' => $owner->id]);
        User::factory()->create();
        $service = app(TreeService::class);
        $this->assertFalse($service->isPlaced($partner->id));
        $result = $service->getPersonalPartners($owner->id, perPage: 1);
        $this->assertSame(1, $result['total']);
        $this->assertSame($partner->public_id, $result['items'][0]['publicId']);
    }

    #[TestWith([-1, 'none', 'Без статуса'])]
    #[TestWith([0, 'partner', 'Партнёр'])]
    #[TestWith([1, 'leader', 'Лидер'])]
    public function test_tree_rank_display_uses_current_rank_instead_of_historical_rank(int $rank, string $code, string $name): void
    {
        $owner = $this->node('Owner');
        $owner->forceFill(['current_rank' => $rank])->save();
        DB::table('user_rank_history')->insert(['user_id' => $owner->id, 'rank' => 9, 'awarded_at' => now()]);

        $tree = app(TreeService::class)->getTree($owner->id);

        $this->assertSame(['code' => $code, 'name' => $name], $tree['status']);
    }

    private function node(string $firstName, ?User $parent = null): User
    {
        $user = User::factory()->create(['first_name' => $firstName]);
        DB::table('binary_tree_nodes')->insert(['user_id' => $user->id, 'parent_user_id' => $parent?->id, 'position' => $parent ? 'left' : null]);
        DB::table('binary_tree_volumes')->insert(['user_id' => $user->id]);

        return $user;
    }
}
