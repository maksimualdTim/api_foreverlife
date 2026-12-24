<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BinaryTreeNode;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use App\Services\OutboxService;
use App\Services\ProjectionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class TreeCommerceTest extends TestCase
{
    use CommerceFixtures;
    use LazilyRefreshDatabase;

    public function test_tree_activity_is_mlm_qualification_and_exposes_volumes_without_wallets_or_projected_bonuses(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $root = User::factory()->create();
        $child = User::factory()->create(['sponsor_id' => $root->id, 'balance' => '543.21']);
        $outside = User::factory()->create();
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $child->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $outside->id]);
        UserProgram::factory()->create(['user_id' => $root->id]);
        $this->pv($child, '25');
        $this->pv($child, '250', true);
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$child->id]);

        $response = $this->actingAs($root)->getJson('/api/v1/tree/subtree?public_id='.$root->public_id.'&depth=1')->assertOk()
            ->assertJsonPath('tree.activity.is_active', true)->assertJsonPath('tree.activity.left_pv', '275.00')->assertJsonPath('tree.activity.left_pv_without_upgrade', '25.00')
            ->assertJsonPath('tree.children.0.node.activity.is_active', true)->assertJsonPath('tree.children.0.node.activity.personal_pv', '275.00');
        $this->assertArrayNotHasKey('cashback', $response->json('tree.children.0.node.activity'));
        $this->assertArrayNotHasKey('balance', $response->json('tree.children.0.node'));
        $response->assertJsonPath('tree.rankVolumes.left_volume_with_upgrade', '275.00');
        $this->getJson('/api/v1/tree/subtree?public_id='.$outside->public_id)->assertNotFound();
        $this->assertSame('543.21', $child->fresh()->balance);
    }

    public function test_partner_selector_and_placement_use_real_unplaced_sponsored_users_and_reconcile_only_after_commit(): void
    {
        $actor = User::factory()->create();
        BinaryTreeNode::create(['user_id' => $actor->id]);
        UserProgram::factory()->create(['user_id' => $actor->id]);
        $partner = User::factory()->create(['sponsor_id' => $actor->id, 'first_name' => 'Searchable']);
        $unrelated = User::factory()->create();
        $blocked = User::factory()->create(['sponsor_id' => $actor->id, 'status' => 'blocked']);
        $this->pv($partner, '25');
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$partner->id]);
        $this->actingAs($actor)->getJson('/api/v1/tree/available?q=Search')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.publicId', $partner->public_id);
        $this->postJson('/api/v1/tree/placements', ['partner_public_id' => $unrelated->public_id, 'parent_public_id' => $actor->public_id, 'side' => 'left'])->assertNotFound();
        $this->postJson('/api/v1/tree/placements', ['partner_public_id' => $blocked->public_id, 'parent_public_id' => $actor->public_id, 'side' => 'left'])->assertNotFound();
        $data = ['partner_public_id' => $partner->public_id, 'parent_public_id' => $actor->public_id, 'side' => 'left'];
        $this->postJson('/api/v1/tree/placements', $data)->assertOk()->assertJsonPath('tree.publicId', $partner->public_id);
        $this->assertDatabaseHas('outbox_events', ['event_key' => 'placement:'.$partner->id.':'.$period->id, 'type' => 'recalculate']);
        $this->postJson('/api/v1/tree/placements', $data)->assertJsonValidationErrors('partner_public_id');
        $this->getJson('/api/v1/tree/available')->assertJsonCount(0, 'items');
        app(ProjectionService::class)->reconcile($period, [$partner->id]);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $actor->id, 'left_volume_with_upgrade' => '25']);
    }

    /** The legacy import gives every partner a node, so partners still waiting for placement have one without a parent. */
    public function test_imported_partner_without_a_parent_can_be_placed_and_then_found_with_the_volume_of_their_branch(): void
    {
        $sponsor = User::factory()->create();
        BinaryTreeNode::create(['user_id' => $sponsor->id]);
        UserProgram::factory()->create(['user_id' => $sponsor->id]);
        $partner = User::factory()->create(['sponsor_id' => $sponsor->id, 'first_name' => 'Imported', 'last_name' => 'Partner']);
        BinaryTreeNode::create(['user_id' => $partner->id]);
        $child = User::factory()->create(['sponsor_id' => $partner->id]);
        $this->pv($partner, '25');
        $this->pv($child, '40');
        $this->actingAs($partner)->postJson('/api/v1/tree/placements', ['partner_public_id' => $child->public_id, 'parent_public_id' => $partner->public_id, 'side' => 'left'])->assertOk();
        $this->processOutbox();

        $this->actingAs($sponsor)->getJson('/api/v1/tree/search?q=Imported Partner')->assertOk()->assertJsonCount(0, 'items');
        $this->getJson('/api/v1/tree/available')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.publicId', $partner->public_id);
        $data = ['partner_public_id' => $partner->public_id, 'parent_public_id' => $sponsor->public_id, 'side' => 'right'];
        $this->postJson('/api/v1/tree/placements', $data)->assertOk()->assertJsonPath('tree.publicId', $partner->public_id);
        $this->processOutbox();

        $this->getJson('/api/v1/tree/search?q=Imported Partner')->assertJsonCount(1, 'items')->assertJsonPath('items.0.publicId', $partner->public_id);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $sponsor->id, 'right_volume_with_upgrade' => '65']);
        $this->getJson('/api/v1/tree/available')->assertJsonCount(0, 'items');
        $this->postJson('/api/v1/tree/placements', $data)->assertJsonValidationErrors('partner_public_id');
    }

    public function test_placement_passes_earlier_purchases_to_every_ancestor_active_at_that_moment_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $root = User::factory()->create();
        $inactive = User::factory()->create();
        $sponsor = User::factory()->create();
        $partner = User::factory()->create(['sponsor_id' => $sponsor->id]);
        $child = User::factory()->create(['sponsor_id' => $partner->id]);
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $inactive->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $sponsor->id, 'parent_user_id' => $inactive->id, 'position' => 'right']);
        BinaryTreeNode::create(['user_id' => $partner->id]);
        BinaryTreeNode::create(['user_id' => $child->id, 'parent_user_id' => $partner->id, 'position' => 'left']);
        $this->pv($child, '40');
        $this->pv($partner, '30');
        // They become active only after the purchases, but before the placement.
        $this->travel(1)->hour();
        $this->pv($root, '25');
        $this->pv($sponsor, '25');
        $this->travel(1)->hour();

        $this->actingAs($sponsor)->postJson('/api/v1/tree/placements', ['partner_public_id' => $partner->public_id, 'parent_public_id' => $sponsor->public_id, 'side' => 'right'])->assertOk();
        $this->processOutbox();

        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $sponsor->id, 'step_right_volume' => '70', 'right_volume_with_upgrade' => '70']);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'step_left_volume' => '95', 'left_volume_with_upgrade' => '95']);
        // Without an active program neither volume grows.
        $this->assertDatabaseMissing('binary_tree_volumes', ['user_id' => $inactive->id]);
        // The partner was inactive when their child bought; placing the partner higher up does not change that.
        $this->assertDatabaseMissing('step_volume_credits', ['user_id' => $partner->id]);

        $this->travel(1)->hour();
        $this->pv($partner, '10');
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $sponsor->id, 'step_right_volume' => '80']);
    }

    public function test_placement_carries_volume_of_a_settled_period_without_changing_what_was_settled(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $sponsor = User::factory()->create();
        $partner = User::factory()->create(['sponsor_id' => $sponsor->id]);
        BinaryTreeNode::create(['user_id' => $sponsor->id]);
        $this->pv($sponsor, '30', package: 'B');
        $this->pv($partner, '50');
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$sponsor->id, $partner->id]);
        $period->update(['status' => 'settled']);
        $this->travelTo(CarbonImmutable::parse('2026-11-10', 'Asia/Tashkent'));

        $this->actingAs($sponsor)->postJson('/api/v1/tree/placements', ['partner_public_id' => $partner->public_id, 'parent_public_id' => $sponsor->public_id, 'side' => 'left'])->assertOk();
        $this->processOutbox();

        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $sponsor->id, 'step_left_volume' => '50', 'left_volume_with_upgrade' => '50']);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $sponsor->id, 'activity_period_id' => $period->id, 'left_pv' => '0']);
    }

    public function test_placement_rejects_a_parent_from_the_partners_own_branch(): void
    {
        $actor = User::factory()->create();
        $partner = User::factory()->create(['sponsor_id' => $actor->id]);
        BinaryTreeNode::create(['user_id' => $partner->id]);
        BinaryTreeNode::create(['user_id' => $actor->id, 'parent_user_id' => $partner->id, 'position' => 'left']);

        $this->actingAs($actor)->postJson('/api/v1/tree/placements', ['partner_public_id' => $partner->public_id, 'parent_public_id' => $actor->public_id, 'side' => 'left'])->assertJsonValidationErrors('partner_public_id');
        $this->assertDatabaseHas('binary_tree_nodes', ['user_id' => $partner->id, 'parent_user_id' => null]);
    }

    public function test_placement_rejects_a_parent_outside_actor_subtree_and_preserves_the_slot(): void
    {
        $actor = User::factory()->create();
        $outside = User::factory()->create();
        $partner = User::factory()->create(['sponsor_id' => $actor->id]);
        BinaryTreeNode::create(['user_id' => $actor->id]);
        BinaryTreeNode::create(['user_id' => $outside->id]);
        $this->actingAs($actor)->postJson('/api/v1/tree/placements', ['partner_public_id' => $partner->public_id, 'parent_public_id' => $outside->public_id, 'side' => 'left'])->assertForbidden();
        $this->assertDatabaseMissing('binary_tree_nodes', ['user_id' => $partner->id]);
        $this->assertDatabaseCount('outbox_events', 0);
    }

    private function processOutbox(): void
    {
        foreach (OutboxEvent::whereNull('processed_at')->orderBy('id')->pluck('id') as $id) {
            app(OutboxService::class)->process($id);
        }
    }
}
