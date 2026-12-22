<?php

namespace App\Http\Controllers\Public;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\KioskLookupRequest;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class KioskLookupController extends Controller
{
    public function lookup(KioskLookupRequest $request): JsonResponse
    {
        $student = Student::withoutBranch()
            ->with('wallet')
            ->where('qr_code', $request->validated('qr_code'))
            ->first();

        abort_if(! $student, 404, 'Student not found.');
        abort_if($student->enrollment_status !== EnrollmentStatus::Enrolled, 403, 'Student is not eligible.');

        $initials = Str::upper(mb_substr($student->first_name, 0, 1).mb_substr($student->last_name, 0, 1));

        return response()->json([
            'name' => $student->full_name,
            'initials' => $initials,
            'grade_level' => $student->grade_level,
            'student_type' => $student->student_type->value,
            'balance' => number_format($student->wallet?->balanceFloatNum ?? 0.0, 2),
        ]);
    }
}
