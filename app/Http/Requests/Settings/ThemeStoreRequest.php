<?php

namespace App\Http\Requests\Settings;

use App\Services\ThemeService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ThemeStoreRequest extends FormRequest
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
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_shared' => ['sometimes', 'boolean'],
            'apply' => ['sometimes', 'boolean'],
            ...ThemeService::tokenValidationRules(),
        ];
    }

    /**
     * Enforce the per-user custom theme quota.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $user = $this->user();
                $limit = (int) config('themes.max_per_user', 50);

                if ($user !== null && $user->themes()->count() >= $limit) {
                    $validator->errors()->add(
                        'name',
                        "You have reached the maximum of {$limit} custom themes.",
                    );
                }
            },
        ];
    }
}
