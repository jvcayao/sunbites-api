<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PosMenuItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DailySummaryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        $this->branch = Branch::factory()->create(['is_active' => true]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);
    }

    private function asAdmin(): static
    {
        Sanctum::actingAs($this->admin, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    private function asUserWithRole(string $role): static
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        Sanctum::actingAs($user, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    /**
     * One completed order on `$date` containing one order item named `$name`.
     */
    private function sellItem(string $name, string $date): void
    {
        $order = Order::factory()->create([
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'created_at' => $date,
        ]);

        $menuItem = PosMenuItem::factory()->create(['branch_id' => $this->branch->id, 'name' => $name]);

        OrderItem::factory()->for($order)->create([
            'pos_menu_item_id' => $menuItem->id,
            'name' => $name,
            'quantity' => 1,
        ]);
    }

    public function test_items_sold_is_paginated_at_twenty_five_per_page_by_default(): void
    {
        $date = '2025-06-15';
        for ($i = 0; $i < 30; $i++) {
            $this->sellItem("Item {$i}", "{$date} 10:00:00");
        }

        $response = $this->asAdmin()->getJson("/api/v1/reports/daily-summary?date={$date}");

        $response->assertOk();
        $this->assertCount(25, $response->json('items_sold.data'));
        $this->assertSame(30, $response->json('items_sold.meta.total'));
        $this->assertSame(2, $response->json('items_sold.meta.last_page'));
    }

    public function test_items_sold_honors_per_page_param(): void
    {
        $date = '2025-06-15';
        for ($i = 0; $i < 30; $i++) {
            $this->sellItem("Item {$i}", "{$date} 10:00:00");
        }

        $response = $this->asAdmin()->getJson("/api/v1/reports/daily-summary?date={$date}&per_page=10");

        $response->assertOk();
        $this->assertCount(10, $response->json('items_sold.data'));
        $this->assertSame(3, $response->json('items_sold.meta.last_page'));
    }

    public function test_other_top_level_fields_are_unaffected_by_items_sold_pagination(): void
    {
        $date = '2025-06-15';
        $this->sellItem('Rice Bowl', "{$date} 10:00:00");

        $response = $this->asAdmin()->getJson("/api/v1/reports/daily-summary?date={$date}");

        $response->assertOk();
        $response->assertJsonStructure([
            'date',
            'total_orders',
            'payment_breakdown',
            'total_discounts',
            'total_revenue',
            'cashier_breakdown',
            'credit_collections',
            'items_sold' => ['data', 'meta'],
        ]);
        $this->assertSame(1, $response->json('total_orders'));
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->getJson('/api/v1/reports/daily-summary');

        $response->assertUnauthorized();
    }

    public function test_supervisor_cannot_access_daily_summary(): void
    {
        // This route's gate is admin|manager only — no supervisor — unlike most reports in
        // this spec, so the wrong-role test must use a supervisor specifically to prove it.
        $response = $this->asUserWithRole('supervisor')->getJson('/api/v1/reports/daily-summary');

        $response->assertForbidden();
    }

    public function test_manager_can_access_daily_summary(): void
    {
        $response = $this->asUserWithRole('manager')->getJson('/api/v1/reports/daily-summary');

        $response->assertOk();
    }
}
