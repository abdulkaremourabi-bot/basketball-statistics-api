<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePlayerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'jersey_number' => [
                'required',
                'integer',
                'min:0',
                'max:99',
                Rule::unique('players', 'jersey_number')->where(fn ($q) => $q->where('team_id', $this->input('team_id'))),
            ],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'position' => ['required', 'string', Rule::in(['G', 'F', 'C', 'GF', 'FC', 'PG', 'SG', 'SF', 'PF'])],
            'photo' => ['nullable', 'string', 'max:255'],
        ];
    }
}
