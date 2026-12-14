<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTeamRequest;
use App\Http\Requests\UpdateTeamRequest;
use App\Http\Resources\TeamResource;
use App\Models\Team;
use Illuminate\Support\Facades\Storage;

class TeamController extends Controller
{
    public function index()
    {
        $teams = Team::withCount('players')->orderBy('name')->get();

        return TeamResource::collection($teams);
    }

    public function store(StoreTeamRequest $request)
    {
        $data = $request->validated();

        if ($request->hasFile('logo')) {
            $data['logo'] = $request->file('logo')->store('teams', 'public');
        }

        $team = Team::create($data);

        return (new TeamResource($team->loadCount('players')))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Team $team)
    {
        $team->load('players')->loadCount('players');

        return new TeamResource($team);
    }

    public function update(UpdateTeamRequest $request, Team $team)
    {
        $data = $request->validated();

        if ($request->hasFile('logo')) {
            $newLogo = $request->file('logo')->store('teams', 'public');

            if ($team->logo) {
                Storage::disk('public')->delete($team->logo);
            }

            $data['logo'] = $newLogo;
        }

        $team->update($data);

        return new TeamResource($team->fresh()->load('players')->loadCount('players'));
    }

    public function destroy(Team $team)
    {
        if ($team->matches()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a team that has matches.',
            ], 422);
        }

        if ($team->players()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a team that has players. Remove or reassign players first.',
            ], 422);
        }

        if ($team->logo) {
            Storage::disk('public')->delete($team->logo);
        }

        $team->delete();

        return response()->json([
            'message' => 'Team deleted successfully.',
        ]);
    }
}
