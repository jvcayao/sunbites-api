<?php

namespace App\Http\Controllers\Kitchen;

use App\Enums\CreditTransactionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ListOutstandingCreditHistoryRequest;
use App\Models\CreditTransaction;
use App\Models\Student;
use Illuminate\Http\JsonResponse;

class OutstandingCreditHistoryController extends Controller
{
    /**
     * `{student}` route-model binding relies on `Student`'s existing global `BranchScope` to
     * 404 a cross-branch student id — the same mechanism `WalletHistoryController` depends on.
     *
     * Deliberately no `branch_id` filter on the `CreditTransaction` query: this endpoint shows
     * one already-branch-verified student's own full history, including entries whose
     * `branch_id` snapshot points at a branch they've since transferred out of.
     * `CreditTransaction` has no `HasBranch`/`BranchScope` at all (see its class doc comment),
     * and `WalletHistoryController::credit()` is the existing precedent for this exact
     * no-branch-filter behavior.
     */
    public function index(ListOutstandingCreditHistoryRequest $request, Student $student): JsonResponse
    {
        $validated = $request->validated();

        $perPage = $validated['per_page'] ?? 15;
        $types = $validated['type'] === 'charged'
            ? [CreditTransactionType::Charged->value]
            : [CreditTransactionType::Settled->value, CreditTransactionType::Waived->value];

        $entries = CreditTransaction::with('performer')
            ->where('student_id', $student->id)
            ->whereIn('type', $types)
            ->latest('created_at')
            ->paginate($perPage);

        $data = $entries->getCollection()->map(fn (CreditTransaction $entry) => [
            'id' => $entry->id,
            'date' => $entry->created_at?->toIso8601String(),
            'type' => $entry->type?->value,
            'type_label' => $entry->type?->label(),
            'amount' => (float) $entry->amount,
            'payment_method' => $entry->payment_method?->value,
            'payment_method_label' => $entry->payment_method?->label(),
            'description' => $entry->notes,
            'performed_by' => $entry->performer?->full_name ?? '—',
        ]);

        return response()->json([
            'data' => $data,
            'meta' => $this->paginationMeta($entries),
        ]);
    }
}
