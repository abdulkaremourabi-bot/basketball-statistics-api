<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePlayerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $player = $this->route('player');
        $playerId = is_object($player) ? $player->getKey() : $player;
        $teamId = $this->input('team_id', is_object($player) ? $player->team_id : null);

        return [
            'team_id' => ['sometimes', 'integer', 'exists:teams,id'],
            'jersey_number' => [
                'sometimes',
                'integer',
                'min:0',
                'max:99',
                Rule::unique('players', 'jersey_number')
                    ->ignore($playerId)
                    ->where(fn ($q) => $q->where('team_id', $teamId)),
            ],
            'first_name' => ['sometimes', 'string', 'max:100'],
            'last_name' => ['sometimes', 'string', 'max:100'],
            'position' => ['sometimes', 'string', Rule::in(['G', 'F', 'C', 'GF', 'FC', 'PG', 'SG', 'SF', 'PF'])],
            'photo' => ['nullable', 'string', 'max:255'],
        ];
    }
}
