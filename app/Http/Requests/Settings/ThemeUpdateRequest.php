<?php

namespace App\Http\Requests\Settings;

use App\Models\Theme;
use App\Services\ThemeService;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class ThemeUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): Response|bool
    {
        $theme = $this->route('theme');
        $user = $this->user();

        if (! $theme instanceof Theme || $user === null) {
            return false;
        }

        return Gate::forUser($user)->inspect('update', $theme);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_shared' => ['sometimes', 'boolean'],
            ...ThemeService::tokenValidationRules(),
        ];
    }

    /**
     * Prevent unsharing the active instance default theme.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(ThemeService $themeService): array
    {
        return [
            function (Validator $validator) use ($themeService): void {
                $theme = $this->route('theme');

                if (
                    $theme instanceof Theme &&
                    $this->has('is_shared') &&
                    ! $this->boolean('is_shared') &&
                    $themeService->instanceDefaultThemeSlug() === $theme->slug
                ) {
                    $validator->errors()->add(
                        'is_shared',
                        'The active instance default theme must remain shared.',
                    );
                }
            },
        ];
    }
}
