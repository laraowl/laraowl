<?php

namespace App\Http\Requests\Settings;

use App\Services\ThemeService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AppearanceUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(ThemeService $themeService): array
    {
        return [
            'appearance' => ['sometimes', 'nullable', 'string', Rule::in(ThemeService::APPEARANCES)],
            'theme' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
                function (string $attribute, mixed $value, Closure $fail) use ($themeService): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    if ($themeService->findVisibleBySlug((string) $value, $this->user()) === null) {
                        $fail('The selected theme is not available.');
                    }
                },
            ],
        ];
    }
}
