<?php

namespace Tests\Feature\Reports;

use App\Enums\OrderStatus;
use App\Enums\StaffStatus;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\StaffDailyStatus;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $supervisor;

    private Branch $branch;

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

    public function test_dashboard_returns_student_stat_cards(): void
    {
        Student::factory()->count(3)->create(['branch_id' => $this->branch->id, 'enrollment_status' => 'enrolled']);
        Student::factory()->create(['branch_id' => $this->branch->id, 'enrollment_status' => 'paused']);

        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk()
            ->assertJsonPath('total_students', 4)
            ->assertJsonPath('enrolled_count', 3);
    }

    public function test_dashboard_returns_meals_today_count(): void
    {
        Order::factory()->count(2)->create([
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->admin->id,
            'status' => OrderStatus::Completed,
        ]);
        Order::factory()->create([
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->admin->id,
            'status' => OrderStatus::Voided,
        ]);

        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk()
            ->assertJsonPath('meals_today', 2);
    }

    public function test_dashboard_shows_low_stock_items(): void
    {
        InventoryItem::factory()->create([
            'branch_id' => $this->branch->id,
            'name' => 'Rice',
            'quantity' => 0,
            'restock_threshold' => 10,
        ]);
        InventoryItem::factory()->create([
            'branch_id' => $this->branch->id,
            'name' => 'Chicken',
            'quantity' => 5,
            'restock_threshold' => 10,
        ]);
        InventoryItem::factory()->create([
            'branch_id' => $this->branch->id,
            'name' => 'Oil',
            'quantity' => 50,
            'restock_threshold' => 10,
        ]);

        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk();

        $lowStock = $response->json('low_stock');
        $this->assertCount(2, $lowStock);

        $riceItem = collect($lowStock)->firstWhere('name', 'Rice');
        $this->assertEquals('out', $riceItem['status']);

        $chickenItem = collect($lowStock)->firstWhere('name', 'Chicken');
        $this->assertEquals('low', $chickenItem['status']);
    }

    public function test_dashboard_caps_low_stock_at_ten_and_orders_out_of_stock_first(): void
    {
        for ($i = 0; $i < 15; $i++) {
            InventoryItem::factory()->create([
                'branch_id' => $this->branch->id,
                'name' => "Low Stock Item {$i}",
                // the first 5 are out-of-stock, the rest are merely low
                'quantity' => $i < 5 ? 0 : 5,
                'restock_threshold' => 10,
            ]);
        }

        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk();

        $lowStock = $response->json('low_stock');
        $this->assertCount(10, $lowStock);
        $this->assertSame(15, $response->json('low_stock_total_count'));

        $outOfStockCount = collect($lowStock)->where('status', 'out')->count();
        $this->assertSame(5, $outOfStockCount);
        foreach (array_slice($lowStock, 0, 5) as $item) {
            $this->assertSame('out', $item['status']);
        }
    }

    public function test_dashboard_low_stock_is_branch_scoped(): void
    {
        $otherBranch = Branch::factory()->create(['is_active' => true]);
        InventoryItem::factory()->create([
            'branch_id' => $otherBranch->id,
            'quantity' => 0,
            'restock_threshold' => 10,
        ]);

        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk();
        $this->assertSame([], $response->json('low_stock'));
        $this->assertSame(0, $response->json('low_stock_total_count'));
    }

    public function test_dashboard_low_stock_is_empty_with_no_error_when_branch_has_none(): void
    {
        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk();
        $this->assertSame([], $response->json('low_stock'));
        $this->assertSame(0, $response->json('low_stock_total_count'));
    }

    public function test_dashboard_shows_credit_alerts(): void
    {
        Student::factory()->create([
            'branch_id' => $this->branch->id,
            'credit_balance' => 150.00,
        ]);
        Student::factory()->create([
            'branch_id' => $this->branch->id,
            'credit_balance' => 0,
        ]);

        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk();
        $this->assertCount(1, $response->json('credit_alerts'));
        $this->assertEquals(150.0, $response->json('credit_alerts.0.credit_balance'));
    }

    public function test_dashboard_caps_credit_alerts_at_ten_ordered_by_highest_balance(): void
    {
        for ($i = 0; $i < 15; $i++) {
            Student::factory()->create([
                'branch_id' => $this->branch->id,
                'credit_balance' => ($i + 1) * 10,
            ]);
        }

        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk();

        $creditAlerts = $response->json('credit_alerts');
        $this->assertCount(10, $creditAlerts);
        $this->assertSame(15, $response->json('credit_alerts_total_count'));

        $balances = array_column($creditAlerts, 'credit_balance');
        $this->assertSame($balances, collect($balances)->sortDesc()->values()->all());
        $this->assertEquals(150.0, $balances[0]);
    }

    public function test_dashboard_credit_alerts_is_empty_with_no_error_when_branch_has_none(): void
    {
        Student::factory()->create([
            'branch_id' => $this->branch->id,
            'credit_balance' => 0,
        ]);

        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk();
        $this->assertSame([], $response->json('credit_alerts'));
        $this->assertSame(0, $response->json('credit_alerts_total_count'));
    }

    public function test_supervisor_can_access_dashboard(): void
    {
        $response = $this->asSupervisor()->getJson('/api/v1/dashboard');

        $response->assertOk();
    }

    public function test_staff_status_upsert_creates_record(): void
    {
        $staffUser = User::factory()->create();
        $staffUser->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $response = $this->asAdmin()->postJson('/api/v1/dashboard/staff-status', [
            'user_id' => $staffUser->id,
            'status' => StaffStatus::OnLeave->value,
        ]);

        $response->assertOk();

        $this->assertDatabaseHas('staff_daily_statuses', [
            'user_id' => $staffUser->id,
            'branch_id' => $this->branch->id,
            'status' => StaffStatus::OnLeave->value,
        ]);
    }

    public function test_staff_status_for_a_user_of_another_branch_returns_422_and_records_nothing(): void
    {
        $otherBranch = Branch::factory()->create(['is_active' => true]);
        $otherBranchUser = User::factory()->create();
        $otherBranchUser->branches()->attach($otherBranch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $response = $this->asAdmin()->postJson('/api/v1/dashboard/staff-status', [
            'user_id' => $otherBranchUser->id,
            'status' => StaffStatus::OnLeave->value,
        ]);

        $response->assertUnprocessable();
        $this->assertSame(
            ['message' => 'Validation failed.', 'errors' => ['user_id' => ['The selected user id is invalid.']]],
            $response->json(),
        );
        $this->assertDatabaseCount('staff_daily_statuses', 0);
    }

    public function test_staff_status_upsert_updates_existing_record(): void
    {
        $staffUser = User::factory()->create();
        $staffUser->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        StaffDailyStatus::create([
            'user_id' => $staffUser->id,
            'branch_id' => $this->branch->id,
            'date' => today(),
            'status' => StaffStatus::Working->value,
            'updated_by' => $this->admin->id,
        ]);

        $this->asAdmin()->postJson('/api/v1/dashboard/staff-status', [
            'user_id' => $staffUser->id,
            'status' => StaffStatus::OnBreak->value,
        ]);

        $this->assertDatabaseCount('staff_daily_statuses', 1);
        $this->assertDatabaseHas('staff_daily_statuses', [
            'user_id' => $staffUser->id,
            'status' => StaffStatus::OnBreak->value,
        ]);
    }

    public function test_staff_roster_defaults_working_when_no_status_record(): void
    {
        $response = $this->asAdmin()->getJson('/api/v1/dashboard');

        $response->assertOk();

        // The admin user is in the branch — verify roster contains them
        $roster = $response->json('staff_roster');
        $adminEntry = collect($roster)->firstWhere('id', $this->admin->id);

        $this->assertNotNull($adminEntry);
        $this->assertEquals(StaffStatus::Working->value, $adminEntry['status']);
    }

    public function test_unauthenticated_user_cannot_access_dashboard(): void
    {
        $response = $this->withHeaders(['X-Branch-Id' => $this->branch->id])
            ->getJson('/api/v1/dashboard');

        $response->assertUnauthorized();
    }

    public function test_cashier_cannot_access_dashboard(): void
    {
        $cashier = User::factory()->create();
        $cashier->assignRole('cashier');
        Sanctum::actingAs($cashier, ['staff']);

        $response = $this->withHeaders(['X-Branch-Id' => $this->branch->id])
            ->getJson('/api/v1/dashboard');

        $response->assertForbidden();
    }
}
