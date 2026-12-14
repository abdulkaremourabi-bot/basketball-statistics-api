<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlayerStatsResource;
use App\Models\MatchRecord;
use App\Services\StatisticsService;
use App\Services\MVPCalculator;

class StatisticsController extends Controller
{
    public function __construct(
        private StatisticsService $statisticsService,
        private MVPCalculator $mvpCalculator,
    ) {}

    public function teamStats(MatchRecord $match)
    {
        return response()->json($this->statisticsService->getTeamStats($match));
    }

    public function playerStats(MatchRecord $match)
    {
        $stats = $this->statisticsService->getAllPlayerStats($match);

        return PlayerStatsResource::collection($stats);
    }

    public function playerDetail(MatchRecord $match, int $playerId)
    {
        $lineup = $match->lineups()->where('player_id', $playerId)->exists();
        if (! $lineup) {
            return response()->json(['message' => 'Player is not part of this match.'], 404);
        }

        return response()->json($this->statisticsService->getPlayerStats($match, $playerId));
    }

    public function flow(MatchRecord $match)
    {
        return response()->json($this->statisticsService->getFlowData($match));
    }

    public function mvp(MatchRecord $match)
    {
        $mvp = $this->mvpCalculator->calculate($match);

        if (! $mvp) {
            return response()->json(['message' => 'No MVP data available.'], 404);
        }

        return response()->json($mvp);
    }
}
