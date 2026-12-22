<?php

namespace App\Http\Requests\Kitchen;

use App\Models\SystemConfiguration;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSystemConfigurationRequest extends FormRequest
{
    private ?SystemConfiguration $configuration = null;

    /**
     * Role authorization is enforced by route middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The setting named by the `{key}` route segment. The rules need it, so an unknown key is
     * a 404 before the value is validated.
     */
    public function configuration(): SystemConfiguration
    {
        return $this->configuration ??= SystemConfiguration::where('key', $this->route('key'))->firstOrFail();
    }

    /**
     * Normalizes a boolean-type value to '1'/'0' before validation. Without this, submitting
     * `false` ends up stored by the generic controller as `(string) false === ''`, not '0' —
     * leaving an empty string in the database for "disabled" instead of a readable value.
     */
    protected function prepareForValidation(): void
    {
        if ($this->configuration()->type === 'boolean' && $this->has('value')) {
            $this->merge(['value' => $this->boolean('value') ? '1' : '0']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return match ($this->configuration()->type) {
            'integer' => ['value' => ['required', 'integer', 'min:0']],
            'decimal' => ['value' => ['required', 'numeric', 'min:0']],
            'boolean' => ['value' => ['required', 'boolean']],
            default => ['value' => ['required', 'string', 'max:255']],
        };
    }
}
