<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OutstandingCreditReportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $manager;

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

        $this->manager = User::factory()->create();
        $this->manager->assignRole('manager');
        $this->manager->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $this->supervisor = User::factory()->create();
        $this->supervisor->assignRole('supervisor');
        $this->supervisor->branches()->attach($this->branch->id, ['assigned_at' => now(), 'assigned_by' => null]);
    }

    private function asAdmin(): static
    {
        Sanctum::actingAs($this->admin, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    private function asManager(): static
    {
        Sanctum::actingAs($this->manager, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    private function asSupervisor(): static
    {
        Sanctum::actingAs($this->supervisor, ['staff']);

        return $this->withHeaders(['X-Branch-Id' => $this->branch->id]);
    }

    public function test_supervisor_cannot_access_outstanding_credit_report(): void
    {
        $response = $this->asSupervisor()->getJson('/api/v1/reports/credits/outstanding');

        $response->assertForbidden();
    }

    public function test_manager_can_access_outstanding_credit_report(): void
    {
        $response = $this->asManager()->getJson('/api/v1/reports/credits/outstanding');

        $response->assertOk()
            ->assertJsonStructure(['data', 'meta', 'summary']);
    }

    public function test_only_students_with_positive_credit_balance_appear(): void
    {
        Student::factory()->create(['branch_id' => $this->branch->id, 'credit_balance' => 150.00]);
        Student::factory()->create(['branch_id' => $this->branch->id, 'credit_balance' => 0]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
    }

    public function test_a_student_settled_down_to_zero_does_not_appear(): void
    {
        Student::factory()->create(['branch_id' => $this->branch->id, 'credit_balance' => 0]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding');

        $response->assertOk();
        $this->assertCount(0, $response->json('data'));
    }

    public function test_empty_branch_returns_empty_data(): void
    {
        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding');

        $response->assertOk()
            ->assertJson(['data' => []]);
    }

    public function test_row_shape_matches_design(): void
    {
        $student = Student::factory()->create([
            'branch_id' => $this->branch->id,
            'credit_balance' => 250.00,
        ]);
        $student->deposit(15500);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'student_name', 'student_number', 'grade_level', 'current_balance', 'outstanding_credit']],
            ]);

        $row = $response->json('data.0');
        $this->assertEquals($student->id, $row['id']);
        $this->assertEquals($student->full_name, $row['student_name']);
        $this->assertEquals($student->student_number, $row['student_number']);
        $this->assertEquals($student->grade_level, $row['grade_level']);
        $this->assertEquals(155.0, $row['current_balance']);
        $this->assertEquals(250.0, $row['outstanding_credit']);
    }

    public function test_summary_reflects_filtered_set_not_branch_wide_total(): void
    {
        Student::factory()->create(['branch_id' => $this->branch->id, 'grade_level' => 'Grade 1', 'credit_balance' => 100.00]);
        Student::factory()->create(['branch_id' => $this->branch->id, 'grade_level' => 'Grade 2', 'credit_balance' => 300.00]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding?grade=Grade+1');

        $response->assertOk();
        $this->assertEquals(1, $response->json('summary.students_with_credit'));
        $this->assertEquals(100.0, $response->json('summary.total_outstanding_credit'));
    }

    public function test_search_matches_by_name(): void
    {
        Student::factory()->create(['branch_id' => $this->branch->id, 'first_name' => 'Athalia', 'last_name' => 'Adia', 'credit_balance' => 100.00]);
        Student::factory()->create(['branch_id' => $this->branch->id, 'first_name' => 'Marco', 'last_name' => 'Reyes', 'credit_balance' => 100.00]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding?search=Athalia');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('Athalia Adia', $response->json('data.0.student_name'));
    }

    public function test_search_matches_by_student_number(): void
    {
        $target = Student::factory()->create(['branch_id' => $this->branch->id, 'student_number' => 'S-0042', 'credit_balance' => 100.00]);
        Student::factory()->create(['branch_id' => $this->branch->id, 'student_number' => 'S-0099', 'credit_balance' => 100.00]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding?search=S-0042');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals($target->id, $response->json('data.0.id'));
    }

    public function test_grade_filter_restricts_to_matching_grade(): void
    {
        Student::factory()->create(['branch_id' => $this->branch->id, 'grade_level' => 'Grade 1', 'credit_balance' => 100.00]);
        $matching = Student::factory()->create(['branch_id' => $this->branch->id, 'grade_level' => 'Grade 3', 'credit_balance' => 100.00]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding?grade=Grade+3');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals($matching->id, $response->json('data.0.id'));
    }

    public function test_default_sort_is_outstanding_credit_descending(): void
    {
        Student::factory()->create(['branch_id' => $this->branch->id, 'last_name' => 'Aaron', 'credit_balance' => 50.00]);
        Student::factory()->create(['branch_id' => $this->branch->id, 'last_name' => 'Zane', 'credit_balance' => 500.00]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding');

        $response->assertOk();
        $amounts = collect($response->json('data'))->pluck('outstanding_credit')->all();
        $this->assertEquals([500.0, 50.0], $amounts);
    }

    public function test_sort_by_name_orders_alphabetically_by_last_then_first_name(): void
    {
        Student::factory()->create(['branch_id' => $this->branch->id, 'last_name' => 'Zane', 'first_name' => 'Amy', 'credit_balance' => 10.00]);
        Student::factory()->create(['branch_id' => $this->branch->id, 'last_name' => 'Aaron', 'first_name' => 'Bea', 'credit_balance' => 500.00]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding?sort=name');

        $response->assertOk();
        $names = collect($response->json('data'))->pluck('student_name')->all();
        $this->assertEquals(['Bea Aaron', 'Amy Zane'], $names);
    }

    public function test_another_branchs_students_never_appear(): void
    {
        $otherBranch = Branch::factory()->create();
        Student::factory()->create(['branch_id' => $otherBranch->id, 'credit_balance' => 999.00]);
        Student::factory()->create(['branch_id' => $this->branch->id, 'credit_balance' => 100.00]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
    }

    public function test_meta_pagination_shape(): void
    {
        Student::factory()->count(3)->create(['branch_id' => $this->branch->id, 'credit_balance' => 100.00]);

        $response = $this->asAdmin()->getJson('/api/v1/reports/credits/outstanding?per_page=2');

        $response->assertOk()
            ->assertJsonStructure(['meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to']]);
        $this->assertEquals(3, $response->json('meta.total'));
        $this->assertEquals(2, $response->json('meta.last_page'));
    }
}
