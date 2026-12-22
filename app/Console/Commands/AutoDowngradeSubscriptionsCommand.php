<?php

namespace App\Console\Commands;

use App\Actions\DowngradeStudentSubscriptionAction;
use App\Enums\PaymentStatus;
use App\Enums\SchoolMonth;
use App\Enums\StudentType;
use App\Models\Student;
use App\Models\SystemConfiguration;
use App\Notifications\SubscriptionAutoDowngradedNotification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('subscriptions:auto-downgrade')]
#[Description('Downgrade subscription students unpaid for the current school month, if enabled.')]
class AutoDowngradeSubscriptionsCommand extends Command
{
    public function handle(DowngradeStudentSubscriptionAction $downgrade): int
    {
        if (SystemConfiguration::getValue('auto_downgrade_subscriptions_enabled', false) !== true) {
            $this->info('Auto-downgrade is disabled. Nothing to do.');

            return self::SUCCESS;
        }

        $now = now();
        $schoolMonth = SchoolMonth::fromMonthNumber($now->month);

        if ($schoolMonth === null) {
            $this->info("No school month for {$now->format('F')}. Nothing to do.");

            return self::SUCCESS;
        }

        $year = $now->year;

        $studentIds = Student::withoutBranch()
            ->where('student_type', StudentType::Subscription->value)
            ->whereHas('monthlyPayments', fn ($query) => $query
                ->where('school_month', $schoolMonth->value)
                ->where('year', $year)
                ->whereIn('status', [PaymentStatus::Unpaid->value, PaymentStatus::Voided->value]))
            ->pluck('id');

        $downgradedCount = 0;

        foreach ($studentIds as $studentId) {
            try {
                $student = Student::withoutBranch()->findOrFail($studentId);
                $downgraded = $downgrade->execute($student, null, 'scheduler');

                foreach ($downgraded->parents as $parent) {
                    $parent->notify(new SubscriptionAutoDowngradedNotification(
                        $parent, $downgraded, $schoolMonth->value, $year,
                    ));
                }

                $downgradedCount++;
            } catch (Throwable $e) {
                report($e);
                $this->error("Failed to downgrade student #{$studentId}: {$e->getMessage()}");
            }
        }

        $this->info("Auto-downgrade complete: {$downgradedCount} student(s) downgraded.");

        return self::SUCCESS;
    }
}
