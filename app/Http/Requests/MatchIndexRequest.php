<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MatchIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', 'in:in_progress,completed'],
            'date' => ['nullable', 'date'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
