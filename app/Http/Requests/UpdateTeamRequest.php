<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $team = $this->route('team');
        $teamId = is_object($team) ? $team->getKey() : $team;

        return [
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('teams', 'name')->ignore($teamId)],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'is_populated' => ['sometimes', 'boolean'],
        ];
    }
}
