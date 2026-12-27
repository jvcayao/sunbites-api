<?php

namespace Tests\Feature\Reports;

use App\Enums\CreditTransactionType;
use App\Models\Branch;
use App\Models\CreditTransaction;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OutstandingCreditHistoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $supervisor;

    private Branch $branch;

    private Student $student;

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

        $this->student = Student::factory()->create(['branch_id' => $this->branch->id, 'credit_balance' => 100.00]);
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

    private function createCreditTransaction(CreditTransactionType $type, float $amount = 100.00): CreditTransaction
    {
        return CreditTransaction::create([
            'student_id' => $this->student->id,
            'branch_id' => $this->student->branch_id,
            'order_id' => null,
            'type' => $type,
            'amount' => $amount,
            'notes' => "Test {$type->value} transaction.",
            'performed_by' => $this->admin->id,
            'created_at' => now(),
        ]);
    }

    public function test_supervisor_cannot_access_outstanding_credit_history(): void
    {
        $response = $this->asSupervisor()
            ->getJson("/api/v1/reports/credits/outstanding/{$this->student->id}/history?type=charged");

        $response->assertForbidden();
    }

    public function test_type_charged_returns_only_charged_rows(): void
    {
        $this->createCreditTransaction(CreditTransactionType::Charged, 120.00);
        $this->createCreditTransaction(CreditTransactionType::Settled, 50.00);
        $this->createCreditTransaction(CreditTransactionType::Waived, 30.00);
        $this->createCreditTransaction(CreditTransactionType::Voided, 10.00);

        $response = $this->asAdmin()
            ->getJson("/api/v1/reports/credits/outstanding/{$this->student->id}/history?type=charged");

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('charged', $response->json('data.0.type'));
    }

    public function test_type_paid_returns_settled_and_waived_merged_sorted_newest_first_never_voided(): void
    {
        $this->createCreditTransaction(CreditTransactionType::Charged, 200.00);

        $settled = $this->createCreditTransaction(CreditTransactionType::Settled, 50.00);
        $settled->created_at = now()->subMinutes(5);
        $settled->save();

        $waived = $this->createCreditTransaction(CreditTransactionType::Waived, 30.00);
        $waived->created_at = now();
        $waived->save();

        $this->createCreditTransaction(CreditTransactionType::Voided, 10.00);

        $response = $this->asAdmin()
            ->getJson("/api/v1/reports/credits/outstanding/{$this->student->id}/history?type=paid");

        $response->assertOk();
        $types = collect($response->json('data'))->pluck('type')->all();
        $this->assertEquals(['waived', 'settled'], $types, 'Must merge settled+waived, newest first, and never include voided.');
    }

    public function test_row_shape_matches_design(): void
    {
        $entry = $this->createCreditTransaction(CreditTransactionType::Charged, 120.00);

        $response = $this->asAdmin()
            ->getJson("/api/v1/reports/credits/outstanding/{$this->student->id}/history?type=charged");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'date', 'type', 'type_label', 'amount', 'payment_method', 'payment_method_label', 'description', 'performed_by']],
                'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
            ]);

        $row = $response->json('data.0');
        $this->assertEquals($entry->id, $row['id']);
        $this->assertEquals('Charged', $row['type_label']);
        $this->assertEquals(120.0, $row['amount']);
        $this->assertNull($row['payment_method']);
        $this->assertEquals($entry->notes, $row['description']);
        $this->assertEquals($this->admin->full_name, $row['performed_by']);
    }

    public function test_pagination_last_page_and_load_more_page_2(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->createCreditTransaction(CreditTransactionType::Charged, 10.00);
        }

        $response = $this->asAdmin()
            ->getJson("/api/v1/reports/credits/outstanding/{$this->student->id}/history?type=charged&per_page=2");

        $response->assertOk();
        $this->assertEquals(2, $response->json('meta.last_page'));
        $this->assertCount(2, $response->json('data'));

        $page2 = $this->asAdmin()
            ->getJson("/api/v1/reports/credits/outstanding/{$this->student->id}/history?type=charged&per_page=2&page=2");

        $page2->assertOk();
        $this->assertCount(1, $page2->json('data'));
    }

    public function test_student_from_another_branch_returns_404(): void
    {
        $otherBranch = Branch::factory()->create();
        $otherStudent = Student::factory()->create(['branch_id' => $otherBranch->id]);

        // Bind active_branch before the request so BranchScope filters correctly
        // during route model binding (same pattern used by WalletHistoryTest).
        app()->instance('active_branch', $this->branch);

        $response = $this->asAdmin()
            ->getJson("/api/v1/reports/credits/outstanding/{$otherStudent->id}/history?type=charged");

        $response->assertNotFound();
    }

    public function test_cashier_role_gets_403(): void
    {
        $cashier = User::factory()->create();
        $cashier->assignRole('cashier');
        $cashier->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        Sanctum::actingAs($cashier, ['staff']);
        $response = $this->withHeaders(['X-Branch-Id' => $this->branch->id])
            ->getJson("/api/v1/reports/credits/outstanding/{$this->student->id}/history?type=charged");

        $response->assertForbidden();
    }
}
