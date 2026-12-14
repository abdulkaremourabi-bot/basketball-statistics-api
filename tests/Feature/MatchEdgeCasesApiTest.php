<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MatchEdgeCasesApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }

    private function makeTeamAndPlayers(): array
    {
        $team = Team::create(['name' => 'Edge Team']);
        $players = [];
        foreach (range(1, 6) as $n) {
            $players[] = Player::create([
                'team_id' => $team->id,
                'jersey_number' => $n,
                'first_name' => 'P',
                'last_name' => (string) $n,
                'position' => 'PG',
            ]);
        }
        return [$team, $players];
    }

    private function startMatch($team, $players): int
    {
        $lineup = collect($players)->take(5)->pluck('id')->all();
        $res = $this->postJson('/api/matches', [
            'type' => 'official',
            'team_id' => $team->id,
            'opponent_name' => 'Opp',
            'lineup' => $lineup,
        ])->assertCreated();
        $id = $res->json('data.id');
        $this->patchJson("/api/matches/{$id}/start")->assertOk();
        return $id;
    }

    public function test_overtime_flow_when_tied_after_regulation(): void
    {
        $this->admin();
        [$team, $players] = $this->makeTeamAndPlayers();
        $matchId = $this->startMatch($team, $players);

        // End Q1-Q4 with tie score 0-0
        foreach ([1,2,3,4] as $q) {
            $res = $this->postJson("/api/matches/{$matchId}/end-period")->assertOk();
            if ($q < 4) {
                $res->assertJsonPath('period_ended', true);
            }
        }
        // After Q4 tie, service should create OT
        $this->assertDatabaseHas('matches', ['id' => $matchId, 'status' => 'in_progress']);
        $this->assertDatabaseHas('match_periods', ['match_id' => $matchId, 'type' => 'OT']);

        // End OT period while still tied -> should create another OT (current logic)
        $res = $this->postJson("/api/matches/{$matchId}/end-period")->assertOk();
        $res->assertJsonPath('overtime_required', true);
    }

    public function test_cannot_add_overtime_when_not_tied(): void
    {
        $this->admin();
        [$team, $players] = $this->makeTeamAndPlayers();
        $matchId = $this->startMatch($team, $players);
        $lineupPlayer = $players[0]->id;

        $this->postJson("/api/matches/{$matchId}/actions", [
            'player_id' => $lineupPlayer,
            'action_type' => 'shot_2pt_made',
        ])->assertOk();

        $this->postJson("/api/matches/{$matchId}/overtime")->assertStatus(422);
    }

    public function test_substitution_validation_and_undo_consistency(): void
    {
        $this->admin();
        [$team, $players] = $this->makeTeamAndPlayers();
        $matchId = $this->startMatch($team, $players);
        $starter = $players[0]->id;
        $bench = $players[5]->id;

        $this->postJson("/api/matches/{$matchId}/substitute", [
            'player_out_id' => $starter,
            'player_in_id' => $starter,
        ])->assertStatus(422);

        $this->postJson("/api/matches/{$matchId}/substitute", [
            'player_out_id' => $starter,
            'player_in_id' => $bench,
        ])->assertOk();

        $this->postJson("/api/matches/{$matchId}/substitute", [
            'player_out_id' => $starter,
            'player_in_id' => $bench,
        ])->assertStatus(422); // starter no longer active

        $this->postJson("/api/matches/{$matchId}/undo")->assertOk();
        $this->assertDatabaseHas('lineups', ['match_id' => $matchId, 'player_id' => $starter, 'is_active' => true]);
        $this->assertDatabaseHas('lineups', ['match_id' => $matchId, 'player_id' => $bench, 'is_active' => false]);
    }

    public function test_statistics_mvp_and_export_for_completed_match(): void
    {
        $this->admin();
        [$team, $players] = $this->makeTeamAndPlayers();
        $matchId = $this->startMatch($team, $players);

        $this->postJson("/api/matches/{$matchId}/actions", ['player_id' => $players[0]->id, 'action_type' => 'shot_3pt_made'])->assertOk();
        $this->postJson("/api/matches/{$matchId}/actions", ['player_id' => $players[0]->id, 'action_type' => 'assist'])->assertOk();
        $this->postJson("/api/matches/{$matchId}/actions", ['player_id' => $players[1]->id, 'action_type' => 'shot_2pt_made'])->assertOk();
        $this->postJson("/api/matches/{$matchId}/actions", ['player_id' => $players[1]->id, 'action_type' => 'shot_2pt_missed'])->assertOk();

        $this->patchJson("/api/matches/{$matchId}/opponent-score", ['score' => 2])->assertOk();
        $this->postJson("/api/matches/{$matchId}/end")->assertOk();

        $stats = $this->getJson("/api/matches/{$matchId}/player-stats")->assertOk()->json('data');
        $p1 = collect($stats)->firstWhere('player_id', $players[0]->id);
        $this->assertSame(3, $p1['points']);
        $this->assertSame(1, $p1['assists']);

        $this->getJson("/api/matches/{$matchId}/mvp")->assertOk()->assertJsonPath('player_id', $players[0]->id);

        $export = $this->get("/api/records/{$matchId}/export");
        $export->assertOk();
        $export->assertDownload();
        $this->assertStringContainsString('spreadsheetml', (string) $export->headers->get('content-type'));
    }

    public function test_completed_match_rejects_pause_and_end(): void
    {
        $this->admin();
        [$team, $players] = $this->makeTeamAndPlayers();
        $matchId = $this->startMatch($team, $players);
        $this->postJson("/api/matches/{$matchId}/end")->assertOk();

        $this->patchJson("/api/matches/{$matchId}/pause")->assertStatus(422);
        $this->postJson("/api/matches/{$matchId}/end")->assertStatus(422);
    }
}
