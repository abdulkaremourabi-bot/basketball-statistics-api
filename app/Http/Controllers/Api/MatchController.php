<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\MatchIndexRequest;
use App\Http\Requests\StoreMatchRequest;
use App\Http\Requests\UpdateOpponentScoreRequest;
use App\Http\Resources\MatchResource;
use App\Models\MatchRecord;
use App\Models\Player;
use App\Services\LineupService;
use App\Services\MatchService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class MatchController extends Controller
{
    public function __construct(
        private MatchService $matchService,
        private LineupService $lineupService,
    ) {}

    public function index(MatchIndexRequest $request)
    {
        $validated = $request->validated();
        $query = MatchRecord::with('team', 'periods');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['date'])) {
            $query->whereDate('created_at', $validated['date']);
        }
        if (! empty($validated['team_id'])) {
            $query->where('team_id', $validated['team_id']);
        }

        $matches = $query->orderByDesc('id')->paginate($validated['per_page'] ?? 20);

        return MatchResource::collection($matches);
    }

    public function store(StoreMatchRequest $request)
    {
        $validated = $request->validated();

        $teamPlayerIds = Player::where('team_id', $validated['team_id'])
            ->whereIn('id', $validated['lineup'])
            ->pluck('id')
            ->all();

        if (count($teamPlayerIds) !== count($validated['lineup'])) {
            throw ValidationException::withMessages([
                'lineup' => ['All lineup players must belong to the selected team.'],
            ]);
        }

        $match = DB::transaction(function () use ($validated) {
            $match = $this->matchService->createMatch($validated);
            $this->lineupService->createInitialLineup($match, $validated['lineup']);

            $allPlayerIds = Player::where('team_id', $validated['team_id'])->pluck('id')->all();
            $this->lineupService->addBenchPlayers($match, $allPlayerIds, $validated['lineup']);

            return $match;
        });

        $match->load('team', 'periods', 'activePlayers.player');

        return (new MatchResource($match))->response()->setStatusCode(201);
    }

    public function show(MatchRecord $match)
    {
        $match->load('team', 'periods', 'activePlayers.player');

        return new MatchResource($match);
    }

    public function start(MatchRecord $match)
    {
        try {
            $this->matchService->startMatch($match);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return new MatchResource($match->fresh()->load('team', 'periods'));
    }

    public function togglePause(MatchRecord $match)
    {
        try {
            $paused = $this->matchService->togglePause($match);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'is_paused' => $paused,
            'match' => new MatchResource($match->fresh()->load('team', 'periods')),
        ]);
    }

    public function updateOpponentScore(UpdateOpponentScoreRequest $request, MatchRecord $match)
    {
        $validated = $request->validated();
        $match->update(['opponent_score' => $validated['score']]);

        return response()->json([
            'opponent_score' => $match->fresh()->opponent_score,
        ]);
    }

    public function endPeriod(MatchRecord $match)
    {
        try {
            $result = $this->matchService->endPeriod($match);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    public function addOvertime(MatchRecord $match)
    {
        try {
            $period = $this->matchService->addOvertime($match);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'period' => $period,
            'current_period' => $match->fresh()->current_period,
        ]);
    }

    public function endMatch(MatchRecord $match)
    {
        try {
            $result = $this->matchService->endMatch($match);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'match' => new MatchResource($result['match']->load('team', 'periods')),
            'result' => $result['result'],
        ]);
    }
}
