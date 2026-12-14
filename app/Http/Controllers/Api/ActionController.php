<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RecordActionRequest;
use App\Http\Requests\SubstitutePlayersRequest;
use App\Models\MatchRecord;
use App\Services\ActionService;
use App\Services\LineupService;
use InvalidArgumentException;

class ActionController extends Controller
{
    public function __construct(
        private ActionService $actionService,
        private LineupService $lineupService,
    ) {}

    public function record(RecordActionRequest $request, MatchRecord $match)
    {
        $validated = $request->validated();

        try {
            $action = $this->actionService->recordAction(
                $match,
                (int) $validated['player_id'],
                $validated['action_type'],
                isset($validated['period_id']) ? (int) $validated['period_id'] : null,
                isset($validated['related_player_id']) ? (int) $validated['related_player_id'] : null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $freshMatch = $match->fresh();

        $response = [
            'action' => $action,
            'team_score' => $freshMatch->team_score,
            'opponent_score' => $freshMatch->opponent_score,
        ];

        if (! empty($action->force_foul_out)) {
            $response['force_substitution'] = true;
            $response['fouled_player_name'] = $action->fouled_player_name ?? '';
            $response['fouled_player_id'] = $action->player_id;
        }

        return response()->json($response);
    }

    public function substitute(SubstitutePlayersRequest $request, MatchRecord $match)
    {
        $validated = $request->validated();

        try {
            $actions = $this->actionService->substitute(
                $match,
                (int) $validated['player_out_id'],
                (int) $validated['player_in_id'],
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'actions' => $actions,
            'active_players' => $this->lineupService->getActivePlayers($match),
            'bench_players' => $this->lineupService->getBenchPlayers($match),
        ]);
    }

    public function undo(MatchRecord $match)
    {
        $undoneAction = $this->actionService->undoLastAction($match);

        if (! $undoneAction) {
            return response()->json(['message' => 'No actions to undo.'], 404);
        }

        return response()->json([
            'undone_action' => $undoneAction,
            'team_score' => $match->fresh()->team_score,
            'active_players' => $this->lineupService->getActivePlayers($match),
        ]);
    }
}
