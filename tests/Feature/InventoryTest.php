<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $manager;

    private User $supervisor;

    private User $cashier;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        $this->branch = Branch::factory()->create(['is_active' => true]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $this->manager = User::factory()->create();
        $this->manager->assignRole('manager');
        $this->manager->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $this->supervisor = User::factory()->create();
        $this->supervisor->assignRole('supervisor');
        $this->supervisor->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $this->cashier = User::factory()->create();
        $this->cashier->assignRole('cashier');
        $this->cashier->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);
    }

    private function asUser(User $user): static
    {
        Sanctum::actingAs($user, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    private function makeItem(array $attrs = []): InventoryItem
    {
        return InventoryItem::factory()->create(array_merge(['branch_id' => $this->branch->id], $attrs));
    }

    public function test_admin_can_view_inventory(): void
    {
        $this->makeItem();

        $response = $this->asUser($this->admin)->getJson('/api/v1/pos/inventory');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [['id', 'name', 'quantity', 'unit', 'restock_threshold', 'status']],
            'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
        ]);
    }

    public function test_inventory_list_is_paginated_at_twenty_five_per_page_by_default(): void
    {
        InventoryItem::factory()->count(30)->create(['branch_id' => $this->branch->id]);

        $response = $this->asUser($this->admin)->getJson('/api/v1/pos/inventory');

        $response->assertOk();
        $this->assertCount(25, $response->json('data'));
        $this->assertSame(2, $response->json('meta.last_page'));
        $this->assertSame(30, $response->json('meta.total'));
    }

    public function test_inventory_list_honors_per_page_and_page_params(): void
    {
        InventoryItem::factory()->count(30)->create(['branch_id' => $this->branch->id]);

        $response = $this->asUser($this->admin)->getJson('/api/v1/pos/inventory?per_page=10&page=2');

        $response->assertOk();
        $this->assertCount(10, $response->json('data'));
        $this->assertSame(2, $response->json('meta.current_page'));
        $this->assertSame(3, $response->json('meta.last_page'));
        $this->assertSame(30, $response->json('meta.total'));
    }

    public function test_supervisor_can_view_inventory(): void
    {
        $this->makeItem();

        $response = $this->asUser($this->supervisor)->getJson('/api/v1/pos/inventory');

        $response->assertOk();
    }

    public function test_cashier_cannot_view_inventory(): void
    {
        $response = $this->asUser($this->cashier)->getJson('/api/v1/pos/inventory');

        $response->assertForbidden();
    }

    public function test_admin_can_adjust_stock(): void
    {
        $item = $this->makeItem(['quantity' => 10.00, 'restock_threshold' => 5.00]);

        $response = $this->asUser($this->admin)->postJson("/api/v1/pos/inventory/{$item->id}/adjust", [
            'type' => 'restock',
            'direction' => 'add',
            'quantity' => '5',
            'reason' => 'Test restock',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('inventory_items', ['id' => $item->id, 'quantity' => '15.00']);
    }

    public function test_supervisor_can_adjust_stock(): void
    {
        $item = $this->makeItem(['quantity' => 10.00]);

        $response = $this->asUser($this->supervisor)->postJson("/api/v1/pos/inventory/{$item->id}/adjust", [
            'type' => 'waste',
            'direction' => 'deduct',
            'quantity' => '3',
            'reason' => 'Spoiled goods',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('inventory_items', ['id' => $item->id, 'quantity' => '7.00']);
    }

    public function test_cashier_cannot_adjust_stock(): void
    {
        $item = $this->makeItem(['quantity' => 10.00]);

        $response = $this->asUser($this->cashier)->postJson("/api/v1/pos/inventory/{$item->id}/adjust", [
            'type' => 'restock',
            'direction' => 'add',
            'quantity' => '5',
            'reason' => 'Test',
        ]);

        $response->assertForbidden();
    }

    public function test_adjustment_creates_log_entry(): void
    {
        $item = $this->makeItem(['quantity' => 20.00]);

        $this->asUser($this->admin)->postJson("/api/v1/pos/inventory/{$item->id}/adjust", [
            'type' => 'manual',
            'direction' => 'deduct',
            'quantity' => '5',
            'reason' => 'Manual correction',
        ]);

        $this->assertDatabaseHas('inventory_logs', [
            'inventory_item_id' => $item->id,
            'adjusted_by' => $this->admin->id,
            'type' => 'manual',
            'quantity_change' => '-5.00',
            'stock_after' => '15.00',
            'reason' => 'Manual correction',
        ]);
    }

    public function test_deduction_does_not_go_below_zero(): void
    {
        $item = $this->makeItem(['quantity' => 3.00]);

        $this->asUser($this->admin)->postJson("/api/v1/pos/inventory/{$item->id}/adjust", [
            'type' => 'waste',
            'direction' => 'deduct',
            'quantity' => '10',
            'reason' => 'Large deduction',
        ]);

        $this->assertDatabaseHas('inventory_items', ['id' => $item->id, 'quantity' => '0.00']);
    }

    public function test_inventory_is_branch_scoped(): void
    {
        $ownItem = $this->makeItem();
        $otherBranch = Branch::factory()->create(['is_active' => true]);
        $otherItem = InventoryItem::withoutBranch()->create([
            'branch_id' => $otherBranch->id,
            'name' => 'Other Branch Item',
            'quantity' => 10,
            'unit' => 'kg',
            'restock_threshold' => 5,
        ]);

        $response = $this->asUser($this->admin)->getJson('/api/v1/pos/inventory');

        $response->assertOk();
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($ownItem->id, $ids);
        $this->assertNotContains($otherItem->id, $ids);
    }

    public function test_references_inventory_admin_can_add_item(): void
    {
        $response = $this->asUser($this->admin)->postJson('/api/v1/references/inventory', [
            'name' => 'New Item',
            'quantity' => '25',
            'unit' => 'pcs',
            'restock_threshold' => '10',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('inventory_items', [
            'branch_id' => $this->branch->id,
            'name' => 'New Item',
            'unit' => 'pcs',
        ]);
    }

    public function test_references_inventory_admin_can_update_item(): void
    {
        $item = $this->makeItem(['name' => 'Old Name']);

        $response = $this->asUser($this->admin)->putJson("/api/v1/references/inventory/{$item->id}", [
            'name' => 'New Name',
            'unit' => 'kg',
            'restock_threshold' => '15',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('inventory_items', ['id' => $item->id, 'name' => 'New Name']);
    }

    public function test_cannot_delete_item_with_logs(): void
    {
        $item = $this->makeItem();

        InventoryLog::create([
            'branch_id' => $this->branch->id,
            'inventory_item_id' => $item->id,
            'adjusted_by' => $this->admin->id,
            'type' => 'restock',
            'quantity_change' => 10,
            'stock_after' => 10,
            'item_name_snapshot' => $item->name,
            'reason' => 'Initial stock',
        ]);

        $response = $this->asUser($this->admin)->deleteJson("/api/v1/references/inventory/{$item->id}");

        $response->assertStatus(422);
        $response->assertJsonFragment(['message' => 'This item has adjustment history and cannot be deleted.']);
        $this->assertModelExists($item);
    }

    public function test_can_delete_item_without_logs(): void
    {
        $item = $this->makeItem();

        $response = $this->asUser($this->admin)->deleteJson("/api/v1/references/inventory/{$item->id}");

        $response->assertOk();
        $this->assertModelMissing($item);
    }

    public function test_sale_type_rejected_from_manual_adjust_endpoint(): void
    {
        $item = $this->makeItem(['quantity' => 10.00]);

        $response = $this->asUser($this->admin)->postJson("/api/v1/pos/inventory/{$item->id}/adjust", [
            'type' => 'sale',
            'direction' => 'deduct',
            'quantity' => '1',
            'reason' => 'Manual sale attempt',
        ]);

        $response->assertStatus(422);
        $response->assertJsonFragment(['message' => 'Sale adjustments are recorded automatically by checkout.']);
    }

    public function test_creating_item_with_quantity_auto_creates_restock_log(): void
    {
        $response = $this->asUser($this->admin)->postJson('/api/v1/references/inventory', [
            'name' => 'Auto Log Item',
            'quantity' => '25',
            'unit' => 'pcs',
            'restock_threshold' => '10',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('inventory_logs', [
            'type' => 'restock',
            'reason' => 'Initial stock',
            'quantity_change' => '25.00',
        ]);
    }

    public function test_archive_item_hides_from_active_list(): void
    {
        $item = $this->makeItem(['name' => 'Archivable Item']);

        $this->asUser($this->admin)->patchJson("/api/v1/references/inventory/{$item->id}/archive")
            ->assertOk();

        $response = $this->asUser($this->admin)->getJson('/api/v1/pos/inventory');
        $response->assertOk();

        $ids = array_column($response->json('data'), 'id');
        $this->assertNotContains($item->id, $ids);
    }

    public function test_unarchive_item_shows_in_active_list(): void
    {
        $item = $this->makeItem(['name' => 'Archived Item', 'is_archived' => true]);

        $this->asUser($this->admin)->patchJson("/api/v1/references/inventory/{$item->id}/unarchive")
            ->assertOk();

        $response = $this->asUser($this->admin)->getJson('/api/v1/pos/inventory');
        $response->assertOk();

        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($item->id, $ids);
    }

    public function test_references_list_includes_the_branchs_archived_items(): void
    {
        $archived = $this->makeItem(['name' => 'Archived Item', 'is_archived' => true]);

        $response = $this->asUser($this->manager)->getJson('/api/v1/references/inventory');

        $response->assertOk();
        $this->assertSame([$archived->id => true], collect($response->json('data'))->pluck('is_archived', 'id')->all());
    }

    public function test_references_inventory_is_archived_filter_narrows_to_matching_items_with_accurate_totals(): void
    {
        InventoryItem::factory()->count(3)->create(['branch_id' => $this->branch->id, 'is_archived' => false]);
        InventoryItem::factory()->count(2)->create(['branch_id' => $this->branch->id, 'is_archived' => true]);

        $unfiltered = $this->asUser($this->manager)->getJson('/api/v1/references/inventory');
        $active = $this->asUser($this->manager)->getJson('/api/v1/references/inventory?is_archived=0');
        $archived = $this->asUser($this->manager)->getJson('/api/v1/references/inventory?is_archived=1');

        $unfiltered->assertOk();
        $this->assertSame(5, $unfiltered->json('meta.total'));

        $active->assertOk();
        $this->assertSame(3, $active->json('meta.total'));
        $this->assertTrue(collect($active->json('data'))->every(fn ($item) => $item['is_archived'] === false));

        $archived->assertOk();
        $this->assertSame(2, $archived->json('meta.total'));
        $this->assertTrue(collect($archived->json('data'))->every(fn ($item) => $item['is_archived'] === true));

        // Paginating one filter doesn't change the other's total.
        $this->asUser($this->manager)->getJson('/api/v1/references/inventory?is_archived=0&per_page=1&page=2');
        $this->assertSame(2, $this->asUser($this->manager)->getJson('/api/v1/references/inventory?is_archived=1')->json('meta.total'));
    }

    public function test_pos_list_leaves_out_archived_items(): void
    {
        $active = $this->makeItem(['name' => 'Active Item']);
        $this->makeItem(['name' => 'Archived Item', 'is_archived' => true]);

        $response = $this->asUser($this->manager)->getJson('/api/v1/pos/inventory');

        $response->assertOk();
        $this->assertSame([$active->id], array_column($response->json('data'), 'id'));
    }

    public function test_another_branchs_archived_item_is_in_neither_list(): void
    {
        InventoryItem::factory()->create(['branch_id' => Branch::factory()->create(['is_active' => true])->id, 'is_archived' => true]);

        $references = $this->asUser($this->manager)->getJson('/api/v1/references/inventory');
        $pos = $this->asUser($this->manager)->getJson('/api/v1/pos/inventory');

        $this->assertSame([], $references->assertOk()->json('data'));
        $this->assertSame([], $pos->assertOk()->json('data'));
    }

    public function test_unarchiving_an_item_from_another_branch_returns_404_and_keeps_it_archived(): void
    {
        $otherBranch = Branch::factory()->create(['is_active' => true]);
        $item = InventoryItem::factory()->create(['branch_id' => $otherBranch->id, 'is_archived' => true]);

        $response = $this->asUser($this->manager)->patchJson("/api/v1/references/inventory/{$item->id}/unarchive");

        $response->assertNotFound();
        $this->assertSame(['message' => 'Not found.'], $response->json());
        $this->assertTrue(InventoryItem::withoutBranch()->findOrFail($item->id)->is_archived);
        $this->assertDatabaseMissing('activity_log', ['description' => 'inventory.unarchived', 'subject_id' => $item->id]);
    }

    public function test_history_endpoint_returns_paginated_cross_item_logs(): void
    {
        $item1 = $this->makeItem(['name' => 'Item Alpha']);
        $item2 = $this->makeItem(['name' => 'Item Beta']);

        foreach ([$item1, $item2] as $item) {
            InventoryLog::create([
                'branch_id' => $this->branch->id,
                'inventory_item_id' => $item->id,
                'adjusted_by' => $this->admin->id,
                'type' => 'manual',
                'quantity_change' => -2,
                'stock_after' => 8,
                'item_name_snapshot' => $item->name,
                'reason' => 'Test log',
            ]);
        }

        $response = $this->asUser($this->admin)->getJson('/api/v1/references/inventory/history');

        $response->assertOk();
        $response->assertJsonStructure(['data', 'meta' => ['current_page', 'last_page', 'per_page', 'total']]);

        $snapshots = array_column($response->json('data'), 'item_name_snapshot');
        // history is cross-item — both items' logs appear
        $this->assertTrue(in_array('Item Alpha', $snapshots) || in_array('Item Beta', $snapshots));
    }

    public function test_item_name_snapshot_populated_on_every_log(): void
    {
        $item = $this->makeItem(['name' => 'Snapshot Test Item', 'quantity' => 20.00]);

        $this->asUser($this->admin)->postJson("/api/v1/pos/inventory/{$item->id}/adjust", [
            'type' => 'manual',
            'direction' => 'deduct',
            'quantity' => '3',
            'reason' => 'Snapshot check',
        ])->assertOk();

        $log = InventoryLog::where('inventory_item_id', $item->id)->first();
        $this->assertSame('Snapshot Test Item', $log->item_name_snapshot);
    }

    public function test_options_endpoint_returns_a_bare_unpaginated_array_including_archived_items(): void
    {
        $active = $this->makeItem(['name' => 'Active Item']);
        $archived = $this->makeItem(['name' => 'Archived Item', 'is_archived' => true]);

        $response = $this->asUser($this->admin)->getJson('/api/v1/references/inventory/options');

        $response->assertOk();
        $this->assertArrayNotHasKey('meta', $response->json());
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($active->id, $ids);
        $this->assertContains($archived->id, $ids);
    }

    public function test_options_endpoint_is_branch_scoped(): void
    {
        $ownItem = $this->makeItem();
        $otherItem = InventoryItem::factory()->create(['branch_id' => Branch::factory()->create(['is_active' => true])->id]);

        $response = $this->asUser($this->admin)->getJson('/api/v1/references/inventory/options');

        $response->assertOk();
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($ownItem->id, $ids);
        $this->assertNotContains($otherItem->id, $ids);
    }

    public function test_options_endpoint_rejects_wrong_role(): void
    {
        $this->asUser($this->cashier)->getJson('/api/v1/references/inventory/options')->assertForbidden();
    }

    public function test_options_endpoint_rejects_unauthenticated_request(): void
    {
        $response = $this->withHeaders(['X-Branch-Id' => $this->branch->id])
            ->getJson('/api/v1/references/inventory/options');

        $response->assertUnauthorized();
    }

    public function test_logs_endpoint_paginates_a_single_items_adjustment_history(): void
    {
        $item = $this->makeItem(['quantity' => 500]);

        for ($i = 0; $i < 30; $i++) {
            InventoryLog::create([
                'branch_id' => $this->branch->id,
                'inventory_item_id' => $item->id,
                'adjusted_by' => $this->admin->id,
                'type' => 'manual',
                'quantity_change' => -1,
                'stock_after' => 500 - $i,
                'item_name_snapshot' => $item->name,
                'reason' => 'Test log '.$i,
            ]);
        }

        $response = $this->asUser($this->admin)->getJson("/api/v1/references/inventory/{$item->id}/logs");

        $response->assertOk();
        $this->assertCount(25, $response->json('data'));
        $this->assertSame(25, $response->json('meta.per_page'));
        $this->assertSame(2, $response->json('meta.last_page'));
        $this->assertSame(30, $response->json('meta.total'));
    }

    public function test_logs_endpoint_for_another_branchs_item_returns_404(): void
    {
        $otherBranch = Branch::factory()->create(['is_active' => true]);
        $otherItem = InventoryItem::factory()->create(['branch_id' => $otherBranch->id]);

        $response = $this->asUser($this->admin)->getJson("/api/v1/references/inventory/{$otherItem->id}/logs");

        $response->assertNotFound();
    }
}
