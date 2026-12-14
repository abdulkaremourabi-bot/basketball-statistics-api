<?php

namespace App\Services;

use App\Enums\ActionType;
use App\Events\MatchUpdated;
use App\Events\PlayerActionRecorded;
use App\Models\MatchPeriod;
use App\Models\MatchRecord;
use App\Models\PlayerAction;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ActionService
{
    public function __construct(
        private LineupService $lineupService,
        private MatchService $matchService,
    ) {}

    public function recordAction(
        MatchRecord $match,
        int $playerId,
        string $actionType,
        ?int $periodId = null,
        ?int $relatedPlayerId = null
    ): PlayerAction {
        if ($match->status !== 'in_progress') {
            throw new InvalidArgumentException('Match is not in progress.');
        }

        $lineup = $this->lineupService->getPlayerLineup($match, $playerId);
        if (! $lineup) {
            throw new InvalidArgumentException('Player is not in the match lineup.');
        }

        try {
            $actionTypeEnum = ActionType::from($actionType);
        } catch (\ValueError $e) {
            throw new InvalidArgumentException('Invalid action type.');
        }

        if (in_array($actionTypeEnum, [ActionType::SubstitutionIn, ActionType::SubstitutionOut], true)) {
            throw new InvalidArgumentException('Use the substitute endpoint for substitutions.');
        }

        if (! $lineup->is_active) {
            throw new InvalidArgumentException('Player is not on the court.');
        }

        if (! $this->lineupService->canPlay($lineup)) {
            throw new InvalidArgumentException('Player is fouled out and cannot play.');
        }

        $period = $periodId ? MatchPeriod::find($periodId) : $this->matchService->getCurrentPeriod($match);
        if (! $period || $period->match_id !== $match->id) {
            throw new InvalidArgumentException('Invalid match period.');
        }

        $now = now();
        if (! $period->started_at) {
            $period->update(['started_at' => $now]);
        }

        $actionTimestamp = $period->started_at
            ? $now->diffInSeconds($period->started_at)
            : 0;

        return DB::transaction(function () use ($match, $playerId, $actionTypeEnum, $period, $actionTimestamp, $relatedPlayerId) {
            $action = PlayerAction::create([
                'match_id' => $match->id,
                'player_id' => $playerId,
                'action_type' => $actionTypeEnum->value,
                'period_id' => $period->id,
                'action_timestamp' => $actionTimestamp,
                'points' => $actionTypeEnum->points(),
                'related_player_id' => $relatedPlayerId,
                'is_undo' => false,
            ]);

            $points = $actionTypeEnum->points();
            if ($points > 0) {
                $match->increment('team_score', $points);
            }

            if ($actionTypeEnum === ActionType::Foul) {
                $this->lineupService->addFoul($match, $playerId);
                $lineup = $this->lineupService->getPlayerLineup($match, $playerId);
                if ($lineup && $this->lineupService->isFouledOut($lineup)) {
                    $lineup->loadMissing('player');
                    $action->force_foul_out = true;
                    $action->fouled_player_name = $lineup->player?->last_name ?? '';
                }
            }

            $match->refresh();
            $action->load('player');

            PlayerActionRecorded::dispatch($action);
            MatchUpdated::dispatch($match);

            return $action;
        });
    }

    public function substitute(MatchRecord $match, int $playerOutId, int $playerInId): array
    {
        if ($match->status !== 'in_progress') {
            throw new InvalidArgumentException('Match is not in progress.');
        }

        if ($playerOutId === $playerInId) {
            throw new InvalidArgumentException('Substitution players must be different.');
        }

        $period = $this->matchService->getCurrentPeriod($match);
        if (! $period) {
            throw new InvalidArgumentException('Match period not found.');
        }

        $now = now();
        if (! $period->started_at) {
            $period->update(['started_at' => $now]);
        }

        $actionTimestamp = $period->started_at
            ? $now->diffInSeconds($period->started_at)
            : 0;

        return DB::transaction(function () use ($match, $playerOutId, $playerInId, $period, $actionTimestamp) {
            $this->lineupService->substitute($match, $playerOutId, $playerInId);

            $actionOut = PlayerAction::create([
                'match_id' => $match->id,
                'player_id' => $playerOutId,
                'action_type' => ActionType::SubstitutionOut->value,
                'period_id' => $period->id,
                'action_timestamp' => $actionTimestamp,
                'points' => 0,
                'related_player_id' => $playerInId,
                'is_undo' => false,
            ]);

            $actionIn = PlayerAction::create([
                'match_id' => $match->id,
                'player_id' => $playerInId,
                'action_type' => ActionType::SubstitutionIn->value,
                'period_id' => $period->id,
                'action_timestamp' => $actionTimestamp,
                'points' => 0,
                'related_player_id' => $playerOutId,
                'is_undo' => false,
            ]);

            $actionOut->load('player');
            $actionIn->load('player');

            PlayerActionRecorded::dispatch($actionOut);
            PlayerActionRecorded::dispatch($actionIn);
            MatchUpdated::dispatch($match->fresh());

            return [$actionOut, $actionIn];
        });
    }

    public function undoLastAction(MatchRecord $match): ?PlayerAction
    {
        $lastAction = PlayerAction::where('match_id', $match->id)
            ->where('is_undo', false)
            ->orderByDesc('id')
            ->first();

        if (! $lastAction) {
            return null;
        }

        return DB::transaction(function () use ($match, $lastAction) {
            $actionType = ActionType::from($lastAction->action_type);

            // Substitutions are recorded as a pair (out + in). Undo them together.
            if (in_array($actionType, [ActionType::SubstitutionOut, ActionType::SubstitutionIn], true)) {
                $pairedAction = PlayerAction::where('match_id', $match->id)
                    ->where('is_undo', false)
                    ->where('id', '!=', $lastAction->id)
                    ->where('action_timestamp', $lastAction->action_timestamp)
                    ->where('period_id', $lastAction->period_id)
                    ->whereIn('action_type', [ActionType::SubstitutionOut->value, ActionType::SubstitutionIn->value])
                    ->where('related_player_id', $lastAction->player_id)
                    ->where('player_id', $lastAction->related_player_id)
                    ->orderByDesc('id')
                    ->first();

                $outAction = $actionType === ActionType::SubstitutionOut ? $lastAction : $pairedAction;
                $inAction = $actionType === ActionType::SubstitutionIn ? $lastAction : $pairedAction;

                if ($outAction && $inAction) {
                    // Reverse lineup swap (out went to bench, in came on).
                    $this->lineupService->substitute($match, (int) $inAction->player_id, (int) $outAction->player_id);
                    $outAction->update(['is_undo' => true]);
                    $inAction->update(['is_undo' => true]);

                    $lastAction->refresh();
                    $lastAction->load('player');
                    $match->refresh();

                    PlayerActionRecorded::dispatch($lastAction);
                    MatchUpdated::dispatch($match);

                    return $lastAction;
                }
            }

            $this->reverseActionEffects($match, $actionType, $lastAction->player_id, $lastAction->related_player_id);

            if ($actionType === ActionType::Foul) {
                $this->lineupService->removeFoul($match, $lastAction->player_id);
            }

            $lastAction->update(['is_undo' => true]);
            $lastAction->load('player');
            $match->refresh();

            PlayerActionRecorded::dispatch($lastAction);
            MatchUpdated::dispatch($match);

            return $lastAction;
        });
    }

    private function reverseActionEffects(MatchRecord $match, ActionType $type, int $playerId, ?int $relatedPlayerId): void
    {
        $points = $type->points();

        if ($points > 0) {
            $match->decrement('team_score', $points);
        }

        // Legacy safety for older data where substitution side-effects were stored differently.
        if ($type === ActionType::SubstitutionOut && $relatedPlayerId) {
            $lineupOut = $this->lineupService->getPlayerLineup($match, $relatedPlayerId);
            $lineupIn = $this->lineupService->getPlayerLineup($match, $playerId);
            if ($lineupOut && $lineupOut->is_active && $lineupIn && ! $lineupIn->is_active) {
                $this->lineupService->substitute($match, $relatedPlayerId, $playerId);
            }
        }

        if ($type === ActionType::SubstitutionIn && $relatedPlayerId) {
            $lineupOut = $this->lineupService->getPlayerLineup($match, $playerId);
            $lineupIn = $this->lineupService->getPlayerLineup($match, $relatedPlayerId);
            if ($lineupOut && $lineupOut->is_active && $lineupIn && ! $lineupIn->is_active) {
                $this->lineupService->substitute($match, $playerId, $relatedPlayerId);
            }
        }
    }
}
