<?php

namespace Tests\Feature\Kitchen;

use App\Actions\DowngradeStudentSubscriptionAction;
use App\Enums\SchoolMonth;
use App\Models\Branch;
use App\Models\ParentUser;
use App\Models\Student;
use App\Models\StudentMonthlyPayment;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Notifications\SubscriptionAutoDowngradedNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AutoDowngradeSubscriptionsCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Branch $branch;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['is_active' => true]);
        $this->staff = User::factory()->create();

        // Clock fixed to a month with a real SchoolMonth match, so tests are not
        // accidentally run during April/May without realizing it.
        $this->travelTo(now()->year(2026)->month(7)->day(1)->startOfDay());
    }

    private function enableToggle(): void
    {
        SystemConfiguration::updateOrCreate(
            ['key' => 'auto_downgrade_subscriptions_enabled'],
            ['value' => '1', 'type' => 'boolean', 'label' => 'Auto-Downgrade Unpaid Subscriptions', 'description' => 'test override'],
        );
    }

    private function linkParent(ParentUser $parent, Student $student): void
    {
        $parent->students()->attach($student->id, [
            'linked_at' => now(),
            'linked_by' => $this->staff->id,
            'wallet_alert_threshold' => 0,
        ]);
    }

    private function createSubscriptionStudentWithPayment(string $status, ?ParentUser $parent = null): Student
    {
        $student = Student::factory()->subscription()->create(['branch_id' => $this->branch->id]);

        // 'june' always exists as a real SchoolMonth; tests that travel to April/May
        // (no matching SchoolMonth) rely on the command's own no-op guard, not on this
        // row being absent.
        $currentSchoolMonth = SchoolMonth::fromMonthNumber(now()->month)?->value ?? 'june';

        StudentMonthlyPayment::factory()->create([
            'student_id' => $student->id,
            'school_month' => $currentSchoolMonth,
            'year' => now()->year,
            'status' => $status,
            'voided_at' => $status === 'voided' ? now() : null,
        ]);

        if ($parent) {
            $this->linkParent($parent, $student);
        }

        return $student;
    }

    public function test_toggle_off_by_default_makes_no_changes_and_exits_zero(): void
    {
        Notification::fake();

        $parent = ParentUser::factory()->create();
        $student = $this->createSubscriptionStudentWithPayment('unpaid', $parent);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'subscription']);
        Notification::assertNothingSent();
    }

    public function test_toggle_on_unpaid_current_month_downgrades_and_notifies(): void
    {
        Notification::fake();
        $this->enableToggle();

        $parent = ParentUser::factory()->create();
        $student = $this->createSubscriptionStudentWithPayment('unpaid', $parent);
        $unpaidPaymentId = $student->monthlyPayments()->first()->id;

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'non_subscription']);
        $this->assertDatabaseMissing('student_monthly_payments', ['id' => $unpaidPaymentId]);

        Notification::assertSentTo($parent, SubscriptionAutoDowngradedNotification::class);

        $this->assertDatabaseHas('activity_log', [
            'subject_type' => Student::class,
            'subject_id' => $student->id,
            'description' => 'students.downgraded_to_non_subscription',
        ]);

        $activity = Activity::where('subject_type', Student::class)
            ->where('subject_id', $student->id)
            ->where('description', 'students.downgraded_to_non_subscription')
            ->firstOrFail();
        $this->assertSame('scheduler', $activity->properties['triggered_by']);
    }

    public function test_toggle_on_voided_current_month_is_also_downgraded(): void
    {
        Notification::fake();
        $this->enableToggle();

        $parent = ParentUser::factory()->create();
        $student = $this->createSubscriptionStudentWithPayment('voided', $parent);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'non_subscription']);
        Notification::assertSentTo($parent, SubscriptionAutoDowngradedNotification::class);
    }

    public function test_toggle_on_paid_current_month_is_untouched(): void
    {
        Notification::fake();
        $this->enableToggle();

        $parent = ParentUser::factory()->create();
        $student = $this->createSubscriptionStudentWithPayment('paid', $parent);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'subscription']);
        Notification::assertNotSentTo($parent, SubscriptionAutoDowngradedNotification::class);
    }

    public function test_toggle_on_student_with_no_row_for_current_month_is_untouched(): void
    {
        Notification::fake();
        $this->enableToggle();

        $student = Student::factory()->subscription()->create(['branch_id' => $this->branch->id]);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'subscription']);
        Notification::assertNothingSent();
    }

    public function test_a_parent_with_two_downgraded_children_gets_two_separate_notifications(): void
    {
        Notification::fake();
        $this->enableToggle();

        $parent = ParentUser::factory()->create();
        $this->createSubscriptionStudentWithPayment('unpaid', $parent);
        $this->createSubscriptionStudentWithPayment('unpaid', $parent);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        Notification::assertSentToTimes($parent, SubscriptionAutoDowngradedNotification::class, 2);
    }

    public function test_april_has_no_matching_school_month_and_the_command_no_ops(): void
    {
        Notification::fake();
        $this->enableToggle();

        $this->travelTo(now()->year(2026)->month(4)->day(1)->startOfDay());

        $parent = ParentUser::factory()->create();
        $student = $this->createSubscriptionStudentWithPayment('unpaid', $parent);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'subscription']);
        Notification::assertNothingSent();
    }

    public function test_may_has_no_matching_school_month_and_the_command_no_ops(): void
    {
        Notification::fake();
        $this->enableToggle();

        $this->travelTo(now()->year(2026)->month(5)->day(1)->startOfDay());

        $parent = ParentUser::factory()->create();
        $student = $this->createSubscriptionStudentWithPayment('unpaid', $parent);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'subscription']);
        Notification::assertNothingSent();
    }

    public function test_january_after_the_calendar_year_rolls_over_still_matches_its_payment_row(): void
    {
        // The school year starting June 2026 runs into January-March 2027 (see
        // SchoolMonth::calendarYearFor()). This pins that the command's `$now->year`
        // lines up with the calendar year EnrollmentService actually stored on the
        // January/February/March rows, not the school year's start year.
        Notification::fake();
        $this->enableToggle();

        $this->travelTo(now()->year(2027)->month(1)->day(1)->startOfDay());

        $parent = ParentUser::factory()->create();
        $student = $this->createSubscriptionStudentWithPayment('unpaid', $parent);

        $this->assertDatabaseHas('student_monthly_payments', [
            'student_id' => $student->id,
            'school_month' => 'january',
            'year' => 2027,
        ]);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'non_subscription']);
        Notification::assertSentTo($parent, SubscriptionAutoDowngradedNotification::class);
    }

    public function test_running_the_command_twice_in_a_row_is_idempotent(): void
    {
        Notification::fake();
        $this->enableToggle();

        $parent = ParentUser::factory()->create();
        $student = $this->createSubscriptionStudentWithPayment('unpaid', $parent);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);
        $this->assertDatabaseHas('students', ['id' => $student->id, 'student_type' => 'non_subscription']);
        Notification::assertSentToTimes($parent, SubscriptionAutoDowngradedNotification::class, 1);

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        // The student no longer matches the query (already non_subscription) — no second notification.
        Notification::assertSentToTimes($parent, SubscriptionAutoDowngradedNotification::class, 1);
    }

    public function test_one_students_failure_does_not_block_the_others_and_the_command_still_exits_zero(): void
    {
        Notification::fake();
        $this->enableToggle();

        $failingParent = ParentUser::factory()->create();
        $failingStudent = $this->createSubscriptionStudentWithPayment('unpaid', $failingParent);

        $okParent = ParentUser::factory()->create();
        $okStudent = $this->createSubscriptionStudentWithPayment('unpaid', $okParent);

        $failingStudentId = $failingStudent->id;

        $this->app->bind(DowngradeStudentSubscriptionAction::class, function () use ($failingStudentId) {
            return new class($failingStudentId) extends DowngradeStudentSubscriptionAction
            {
                public function __construct(private readonly int $failingStudentId) {}

                public function execute(Student $student, ?User $causer, string $triggeredBy = 'staff'): Student
                {
                    if ($student->id === $this->failingStudentId) {
                        throw new RuntimeException('Simulated downgrade failure for test.');
                    }

                    return parent::execute($student, $causer, $triggeredBy);
                }
            };
        });

        $this->artisan('subscriptions:auto-downgrade')->assertExitCode(0);

        $this->assertDatabaseHas('students', ['id' => $failingStudent->id, 'student_type' => 'subscription']);
        $this->assertDatabaseHas('students', ['id' => $okStudent->id, 'student_type' => 'non_subscription']);

        Notification::assertNotSentTo($failingParent, SubscriptionAutoDowngradedNotification::class);
        Notification::assertSentTo($okParent, SubscriptionAutoDowngradedNotification::class);
    }
}
