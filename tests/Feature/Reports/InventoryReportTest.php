<?php

namespace Tests\Feature\Reports;

use App\Enums\InventoryLogType;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryReportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $supervisor;

    private Branch $branch;

    private InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        $this->branch = Branch::factory()->create(['is_active' => true]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $this->supervisor = User::factory()->create();
        $this->supervisor->assignRole('supervisor');
        $this->supervisor->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $this->item = InventoryItem::factory()->create([
            'branch_id' => $this->branch->id,
            'name' => 'Rice',
            'quantity' => 50,
            'restock_threshold' => 10,
        ]);
    }

    private function asAdmin(): static
    {
        Sanctum::actingAs($this->admin, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    private function asSupervisor(): static
    {
        Sanctum::actingAs($this->supervisor, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    /** @param  string|null  $createdAt  Y-m-d H:i:s or null for now */
    private function makeLog(InventoryItem $item, InventoryLogType $type, float $quantityChange, ?string $createdAt = null): void
    {
        InventoryLog::create([
            'branch_id' => $item->branch_id,
            'inventory_item_id' => $item->id,
            'adjusted_by' => $this->admin->id,
            'type' => $type->value,
            'quantity_change' => $quantityChange,
            'stock_after' => max(0, (float) $item->quantity + $quantityChange),
            'reason' => 'Test',
            'item_name_snapshot' => $item->name,
            'created_at' => $createdAt ?? now()->toDateTimeString(),
        ]);
    }

    // -------------------------------------------------------------------------
    // Date range filter
    // -------------------------------------------------------------------------

    public function test_date_range_filter_returns_only_logs_within_range(): void
    {
        $this->makeLog($this->item, InventoryLogType::Restock, 10, '2024-01-10 08:00:00');
        $this->makeLog($this->item, InventoryLogType::Restock, 10, '2024-01-15 08:00:00');
        $this->makeLog($this->item, InventoryLogType::Restock, 10, '2024-01-20 08:00:00');

        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory?from=2024-01-11&to=2024-01-18');

        $response->assertOk();
        $this->assertCount(1, $response->json('logs.data'));
    }

    // -------------------------------------------------------------------------
    // Type filter
    // -------------------------------------------------------------------------

    public function test_type_filter_narrows_to_specified_type(): void
    {
        $this->makeLog($this->item, InventoryLogType::Restock, 10);
        $this->makeLog($this->item, InventoryLogType::Manual, -2);
        $this->makeLog($this->item, InventoryLogType::Waste, -1);

        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory?type=restock');

        $response->assertOk();
        $this->assertCount(1, $response->json('logs.data'));
        $this->assertSame('restock', $response->json('logs.data.0.type'));
    }

    // -------------------------------------------------------------------------
    // Item filter
    // -------------------------------------------------------------------------

    public function test_item_filter_narrows_to_single_items_logs(): void
    {
        $other = InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Chicken']);
        $this->makeLog($this->item, InventoryLogType::Restock, 10);
        $this->makeLog($other, InventoryLogType::Restock, 5);

        $response = $this->asAdmin()->getJson("/api/v1/reports/inventory?item_id={$this->item->id}");

        $response->assertOk();
        $this->assertCount(1, $response->json('logs.data'));
        $this->assertSame('Rice', $response->json('logs.data.0.item_name_snapshot'));
    }

    // -------------------------------------------------------------------------
    // Summary counts
    // -------------------------------------------------------------------------

    public function test_summary_counts_reflect_database_state(): void
    {
        // setUp creates one OK item (quantity=50, threshold=10, no overstock_threshold)
        InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'quantity' => 0, 'restock_threshold' => 10]);
        InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'quantity' => 5, 'restock_threshold' => 10]);
        InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'quantity' => 50, 'restock_threshold' => 10, 'overstock_threshold' => 30]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory');

        $response->assertOk();
        $this->assertSame(1, $response->json('summary.out_of_stock'));
        $this->assertSame(1, $response->json('summary.below_threshold'));
        $this->assertSame(1, $response->json('summary.over_stock'));
        $this->assertSame(4, $response->json('summary.total_items'));
    }

    public function test_summary_counts_reflect_the_full_branch_even_when_items_is_a_single_row_page(): void
    {
        // setUp creates one OK item (quantity=50, threshold=10, no overstock_threshold)
        InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'quantity' => 0, 'restock_threshold' => 10]);
        InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'quantity' => 5, 'restock_threshold' => 10]);
        InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'quantity' => 50, 'restock_threshold' => 10, 'overstock_threshold' => 30]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory?per_page=1');

        $response->assertOk();
        $this->assertCount(1, $response->json('items.data'));
        $this->assertSame(1, $response->json('summary.out_of_stock'));
        $this->assertSame(1, $response->json('summary.below_threshold'));
        $this->assertSame(1, $response->json('summary.over_stock'));
        $this->assertSame(4, $response->json('summary.total_items'));
    }

    // -------------------------------------------------------------------------
    // Stock Snapshot (items) pagination and status filter
    // -------------------------------------------------------------------------

    public function test_items_list_is_paginated_at_twenty_five_per_page_by_default(): void
    {
        InventoryItem::factory()->count(30)->create(['branch_id' => $this->branch->id]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory');

        $response->assertOk();
        $this->assertCount(25, $response->json('items.data'));
        // setUp's own item + the 30 just created = 31
        $this->assertSame(31, $response->json('items.meta.total'));
        $this->assertSame(2, $response->json('items.meta.last_page'));
    }

    public function test_status_filter_narrows_items_to_matching_status(): void
    {
        $outOfStock = InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Out Item', 'quantity' => 0, 'restock_threshold' => 10]);
        $low = InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Low Item', 'quantity' => 5, 'restock_threshold' => 10]);
        $over = InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Over Item', 'quantity' => 50, 'restock_threshold' => 10, 'overstock_threshold' => 30]);

        $outResponse = $this->asAdmin()->getJson('/api/v1/reports/inventory?status=out');
        $outResponse->assertOk();
        $this->assertSame([$outOfStock->id], array_column($outResponse->json('items.data'), 'id'));

        $lowResponse = $this->asAdmin()->getJson('/api/v1/reports/inventory?status=low');
        $lowResponse->assertOk();
        $this->assertSame([$low->id], array_column($lowResponse->json('items.data'), 'id'));

        $overResponse = $this->asAdmin()->getJson('/api/v1/reports/inventory?status=over');
        $overResponse->assertOk();
        $this->assertSame([$over->id], array_column($overResponse->json('items.data'), 'id'));
    }

    public function test_invalid_status_value_returns_422(): void
    {
        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory?status=bogus');

        $response->assertStatus(422);
    }

    public function test_out_of_range_per_page_returns_422(): void
    {
        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory?per_page=99999');

        $response->assertStatus(422);
    }

    // -------------------------------------------------------------------------
    // Discrepancy section
    // -------------------------------------------------------------------------

    public function test_discrepancy_section_groups_manual_logs_by_item_with_correct_net_change(): void
    {
        $other = InventoryItem::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Chicken']);

        $this->makeLog($this->item, InventoryLogType::Manual, 5);    // Rice: +5
        $this->makeLog($this->item, InventoryLogType::Manual, -3);   // Rice: -3 → net = +2
        $this->makeLog($other, InventoryLogType::Manual, -10);       // Chicken: -10
        $this->makeLog($this->item, InventoryLogType::Restock, 20);  // not a manual log — excluded

        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory');

        $response->assertOk();
        $discrepancy = $response->json('discrepancy.data');
        $this->assertCount(2, $discrepancy);

        // Sorted by abs(net_change) desc — Chicken(|-10|=10) before Rice(|+2|=2)
        $this->assertSame('Chicken', $discrepancy[0]['item_name']);
        $this->assertSame(1, $discrepancy[0]['adjustment_count']);
        $this->assertEquals(-10, $discrepancy[0]['net_change']);

        $this->assertSame('Rice', $discrepancy[1]['item_name']);
        $this->assertSame(2, $discrepancy[1]['adjustment_count']);
        $this->assertEquals(2, $discrepancy[1]['net_change']);
    }

    public function test_discrepancy_section_is_empty_when_no_manual_logs_in_range(): void
    {
        $this->makeLog($this->item, InventoryLogType::Restock, 10, '2024-01-05 08:00:00');
        $this->makeLog($this->item, InventoryLogType::Waste, -2, '2024-01-05 08:00:00');

        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory?from=2024-01-01&to=2024-01-31');

        $response->assertOk();
        $this->assertEmpty($response->json('discrepancy.data'));
    }

    public function test_discrepancy_paginates_independently_of_items_and_logs(): void
    {
        $items = InventoryItem::factory()->count(30)->create(['branch_id' => $this->branch->id]);
        foreach ($items as $index => $item) {
            // Distinct net_change per item so ordering is deterministic.
            $this->makeLog($item, InventoryLogType::Manual, $index + 1);
        }
        $this->makeLog($this->item, InventoryLogType::Restock, 10);

        $response = $this->asAdmin()->getJson('/api/v1/reports/inventory?discrepancy_page=2');

        $response->assertOk();
        $this->assertSame(2, $response->json('discrepancy.meta.current_page'));
        $this->assertSame(25, $response->json('discrepancy.meta.per_page'));
        $this->assertSame(30, $response->json('discrepancy.meta.total'));
        // `page` (logs) is untouched by `discrepancy_page`.
        $this->assertSame(1, $response->json('logs.meta.current_page'));

        $pageTwoResponse = $this->asAdmin()->getJson('/api/v1/reports/inventory?page=2');
        $pageTwoResponse->assertOk();
        // `page` (logs) does not move `discrepancy_page`.
        $this->assertSame(1, $pageTwoResponse->json('discrepancy.meta.current_page'));
    }

    // -------------------------------------------------------------------------
    // Auth & roles
    // -------------------------------------------------------------------------

    public function test_supervisor_can_view_inventory_report(): void
    {
        $response = $this->asSupervisor()->getJson('/api/v1/reports/inventory');

        $response->assertOk();
    }

    public function test_supervisor_cannot_export_inventory_report(): void
    {
        $response = $this->asSupervisor()->getJson('/api/v1/reports/inventory/export');

        $response->assertForbidden();
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->getJson('/api/v1/reports/inventory');

        $response->assertUnauthorized();
    }
}
