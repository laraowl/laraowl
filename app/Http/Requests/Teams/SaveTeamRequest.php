<?php

namespace App\Http\Requests\Teams;

use App\Rules\TeamName;
use App\Services\Dependencies\Policy;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveTeamRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'dependency_alert_level' => ['sometimes', 'nullable', Rule::in(Policy::LEVELS)],
            'name' => ['required', 'string', 'max:255', new TeamName],
        ];
    }
}
