<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'in:official,training'],
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'opponent_name' => ['required', 'string', 'max:100'],
            'lineup' => ['required', 'array', 'size:5'],
            'lineup.*' => ['distinct', 'integer', 'exists:players,id'],
        ];
    }
}
