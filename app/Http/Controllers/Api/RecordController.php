<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RecordIndexRequest;
use App\Http\Resources\MatchResource;
use App\Models\MatchRecord;
use App\Services\ExportService;
use App\Services\StatisticsService;
use App\Services\MVPCalculator;

class RecordController extends Controller
{
    public function __construct(
        private StatisticsService $statisticsService,
        private MVPCalculator $mvpCalculator,
        private ExportService $exportService,
    ) {}

    public function index(RecordIndexRequest $request)
    {
        $validated = $request->validated();
        $query = MatchRecord::completed()->with('team');

        if (! empty($validated['date'])) {
            $query->whereDate('created_at', $validated['date']);
        }

        if (! empty($validated['team_id'])) {
            $query->where('team_id', $validated['team_id']);
        }

        if (! empty($validated['team'])) {
            $query->whereHas('team', function ($q) use ($validated) {
                $q->where('name', 'like', '%'.$validated['team'].'%');
            });
        }

        if (isset($validated['score_min'])) {
            $query->where('team_score', '>=', $validated['score_min']);
        }

        if (isset($validated['score_max'])) {
            $query->where('team_score', '<=', $validated['score_max']);
        }

        $matches = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 20);

        return MatchResource::collection($matches);
    }

    public function show(MatchRecord $match)
    {
        if ($match->status !== 'completed') {
            return response()->json(['message' => 'Match is not completed yet.'], 400);
        }

        $match->load('team', 'periods');

        return response()->json([
            'match' => new MatchResource($match),
            'team_stats' => $this->statisticsService->getTeamStats($match),
            'player_stats' => $this->statisticsService->getAllPlayerStats($match),
            'mvp' => $this->mvpCalculator->calculate($match),
            'flow' => $this->statisticsService->getFlowData($match),
        ]);
    }

    public function export(MatchRecord $match)
    {
        if ($match->status !== 'completed') {
            return response()->json(['message' => 'Match is not completed yet.'], 400);
        }

        return $this->exportService->downloadMatch($match);
    }
}
