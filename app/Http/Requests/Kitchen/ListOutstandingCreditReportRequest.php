<?php

namespace App\Http\Requests\Kitchen;

use Illuminate\Foundation\Http\FormRequest;

class ListOutstandingCreditReportRequest extends FormRequest
{
    /**
     * Role authorization is enforced by route middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The default sort (`credit`, highest-owed-first) is applied in the controller, not here.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'grade' => ['nullable', 'string'],
            'sort' => ['nullable', 'in:name,credit'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
