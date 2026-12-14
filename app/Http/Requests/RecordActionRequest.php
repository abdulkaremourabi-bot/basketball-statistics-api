<?php

namespace App\Http\Requests;

use App\Enums\ActionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'player_id' => ['required', 'integer', 'exists:players,id'],
            'action_type' => ['required', 'string', Rule::enum(ActionType::class)],
            'period_id' => ['nullable', 'integer', 'exists:match_periods,id'],
            'related_player_id' => ['nullable', 'integer', 'different:player_id', 'exists:players,id'],
        ];
    }
}
