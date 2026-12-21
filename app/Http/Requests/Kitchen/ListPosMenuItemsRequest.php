<?php

namespace App\Http\Requests\Kitchen;

use App\Enums\MenuCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListPosMenuItemsRequest extends FormRequest
{
    /**
     * Role authorization is enforced by route middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'category' => ['nullable', Rule::enum(MenuCategory::class)],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }
}
