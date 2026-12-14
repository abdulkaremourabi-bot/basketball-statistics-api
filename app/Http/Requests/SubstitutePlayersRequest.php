<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubstitutePlayersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'player_out_id' => ['required', 'integer', 'different:player_in_id', 'exists:players,id'],
            'player_in_id' => ['required', 'integer', 'exists:players,id'],
        ];
    }
}
