<?php

namespace App\Http\Requests\Settings;

use App\Services\ThemeService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InstanceDefaultThemeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isInstanceOperator() ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(ThemeService $themeService): array
    {
        return [
            'theme' => [
                'required',
                'string',
                'max:100',
                function (string $attribute, mixed $value, Closure $fail) use ($themeService): void {
                    if ($themeService->findVisibleBySlug((string) $value, $this->user()) === null) {
                        $fail('The selected default theme is not available.');
                    }
                },
            ],
            'appearance' => ['required', 'string', Rule::in(ThemeService::APPEARANCES)],
        ];
    }
}
