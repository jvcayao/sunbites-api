<?php

namespace App\Actions;

use App\Enums\PaymentStatus;
use App\Enums\StudentType;
use App\Models\Student;
use App\Models\StudentMonthlyPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class DowngradeStudentSubscriptionAction
{
    public function execute(Student $student, ?User $causer, string $triggeredBy = 'staff'): Student
    {
        return DB::transaction(function () use ($student, $causer, $triggeredBy): Student {
            $allPayments = $student->monthlyPayments()->get();

            $unpaidPayments = $allPayments->filter(fn ($payment) => $payment->status === PaymentStatus::Unpaid);
            $paidPayments = $allPayments->filter(fn ($payment) => $payment->status === PaymentStatus::Paid);

            $monthLabel = fn ($payment) => $payment->school_month->label().' '.$payment->year;

            $deletedMonthLabels = $unpaidPayments->map($monthLabel)->values()->all();
            $paidMonthLabels = $paidPayments->map($monthLabel)->values()->all();

            StudentMonthlyPayment::whereIn('id', $unpaidPayments->pluck('id'))->delete();

            $student->update(['student_type' => StudentType::NonSubscription]);

            activity('students')
                ->causedBy($causer)
                ->performedOn($student)
                ->withProperties([
                    'deleted_months' => $deletedMonthLabels,
                    'deleted_count' => count($deletedMonthLabels),
                    'paid_months_retained' => $paidMonthLabels,
                    'note' => 'Unpaid monthly payments were removed. Paid months are retained for history.',
                    'triggered_by' => $triggeredBy,
                ])
                ->log('students.downgraded_to_non_subscription');

            return $student->fresh();
        });
    }
}
