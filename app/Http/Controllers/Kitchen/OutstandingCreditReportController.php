<?php

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ListOutstandingCreditReportRequest;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class OutstandingCreditReportController extends Controller
{
    public function index(ListOutstandingCreditReportRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $branchId = app('active_branch')->id;
        $perPage = $validated['per_page'] ?? 25;

        $baseQuery = $this->baseQuery($branchId, $validated);

        $students = (clone $baseQuery)
            ->with('wallet')
            ->when(
                ($validated['sort'] ?? 'credit') === 'name',
                fn ($q) => $q->orderBy('last_name')->orderBy('first_name'),
                fn ($q) => $q->orderByDesc('credit_balance'),
            )
            ->paginate($perPage);

        $summary = (clone $baseQuery)
            ->selectRaw('COUNT(*) AS students_with_credit, SUM(credit_balance) AS total_outstanding_credit')
            ->first();

        return response()->json([
            'data' => collect($students->items())->map(fn (Student $student) => [
                'id' => $student->id,
                'student_name' => $student->full_name,
                'student_number' => $student->student_number,
                'grade_level' => $student->grade_level,
                'current_balance' => (float) ($student->wallet?->balanceFloat ?? 0),
                'outstanding_credit' => (float) $student->credit_balance,
            ]),
            'meta' => $this->paginationMeta($students),
            'summary' => [
                'students_with_credit' => (int) ($summary?->students_with_credit ?? 0),
                'total_outstanding_credit' => round((float) ($summary?->total_outstanding_credit ?? 0), 2),
            ],
        ]);
    }

    /**
     * The summary (Requirement 2.2) is computed from this same filtered-but-unpaginated query,
     * so it always describes what's currently on screen rather than the branch-wide total.
     *
     * @param  array<string, mixed>  $validated
     */
    private function baseQuery(int $branchId, array $validated): Builder
    {
        return Student::where('branch_id', $branchId)
            ->where('credit_balance', '>', 0)
            ->when(filled($validated['grade'] ?? null), fn ($q) => $q->where('grade_level', $validated['grade']))
            ->when(filled($validated['search'] ?? null), fn ($q) => $q->where(fn ($sq) => $sq
                ->whereContainsLiteral("CONCAT(first_name, ' ', last_name)", $validated['search'])
                ->whereContainsLiteral('student_number', $validated['search'], 'or')));
    }
}
