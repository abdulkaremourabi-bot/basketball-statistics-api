<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MatchLifecycleApiTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        return $user;
    }

    private function seedTeamWithPlayers(): array
    {
        $team = Team::create(['name' => 'Al-Wahda', 'is_populated' => true]);
        $players = [];
        for ($i = 1; $i <= 6; $i++) {
            $players[] = Player::create([
                'team_id' => $team->id,
                'jersey_number' => $i,
                'first_name' => 'Player',
                'last_name' => (string) $i,
                'position' => 'PG',
            ]);
        }
        return [$team, $players];
    }

    private function createStartedMatch(array $players, int $teamId): array
    {
        $lineup = array_map(fn ($p) => $p->id, array_slice($players, 0, 5));

        $create = $this->postJson('/api/matches', [
            'type' => 'official',
            'team_id' => $teamId,
            'opponent_name' => 'Opponent',
            'lineup' => $lineup,
        ])->assertCreated();

        $matchId = $create->json('data.id');
        $this->patchJson("/api/matches/{$matchId}/start")->assertOk();

        return [$matchId, $lineup];
    }

    public function test_match_creation_validation_and_public_read(): void
    {
        [$team, $players] = $this->seedTeamWithPlayers();
        $this->actingAsAdmin();

        $this->postJson('/api/matches', [])->assertStatus(422)
            ->assertJsonValidationErrors(['type', 'team_id', 'opponent_name', 'lineup']);

        $this->postJson('/api/matches', [
            'type' => 'official',
            'team_id' => $team->id,
            'opponent_name' => 'Opponent',
            'lineup' => [$players[0]->id, $players[0]->id, $players[1]->id, $players[2]->id, $players[3]->id],
        ])->assertStatus(422);

        $otherTeam = Team::create(['name' => 'Other']);
        $otherPlayer = Player::create([
            'team_id' => $otherTeam->id,
            'jersey_number' => 99,
            'first_name' => 'X',
            'last_name' => 'Y',
            'position' => 'C',
        ]);

        $this->postJson('/api/matches', [
            'type' => 'official',
            'team_id' => $team->id,
            'opponent_name' => 'Opponent',
            'lineup' => [$players[0]->id, $players[1]->id, $players[2]->id, $players[3]->id, $otherPlayer->id],
        ])->assertStatus(422);

        [$matchId] = $this->createStartedMatch($players, $team->id);

        $this->getJson('/api/matches')->assertOk()->assertJsonPath('data.0.id', $matchId);
        $this->getJson("/api/matches/{$matchId}")->assertOk()->assertJsonPath('data.id', $matchId);
    }

    public function test_guest_cannot_create_or_mutate_match(): void
    {
        [$team, $players] = $this->seedTeamWithPlayers();
        $lineup = array_map(fn ($p) => $p->id, array_slice($players, 0, 5));

        $this->postJson('/api/matches', [
            'type' => 'official',
            'team_id' => $team->id,
            'opponent_name' => 'Opponent',
            'lineup' => $lineup,
        ])->assertStatus(401);
    }

    public function test_action_recording_updates_score_and_supports_undo(): void
    {
        [$team, $players] = $this->seedTeamWithPlayers();
        $this->actingAsAdmin();
        [$matchId, $lineup] = $this->createStartedMatch($players, $team->id);

        $this->postJson("/api/matches/{$matchId}/actions", [
            'player_id' => $lineup[0],
            'action_type' => 'shot_2pt_made',
        ])->assertOk()->assertJsonPath('team_score', 2);

        $this->postJson("/api/matches/{$matchId}/actions", [
            'player_id' => $lineup[1],
            'action_type' => 'shot_3pt_made',
        ])->assertOk()->assertJsonPath('team_score', 5);

        $this->postJson("/api/matches/{$matchId}/actions", [
            'player_id' => $lineup[0],
            'action_type' => 'ft_made',
        ])->assertOk()->assertJsonPath('team_score', 6);

        $this->getJson("/api/matches/{$matchId}/team-stats")
            ->assertOk()
            ->assertJsonPath('points', 6);

        $this->postJson("/api/matches/{$matchId}/undo")
            ->assertOk()
            ->assertJsonPath('team_score', 5);

        $this->getJson("/api/matches/{$matchId}/team-stats")
            ->assertOk()
            ->assertJsonPath('points', 5);
    }

    public function test_action_validation_rejects_invalid_type_and_unknown_player(): void
    {
        [$team, $players] = $this->seedTeamWithPlayers();
        $this->actingAsAdmin();
        [$matchId, $lineup] = $this->createStartedMatch($players, $team->id);

        $this->postJson("/api/matches/{$matchId}/actions", [
            'player_id' => $lineup[0],
            'action_type' => 'invalid',
        ])->assertStatus(422);

        $this->postJson("/api/matches/{$matchId}/actions", [
            'player_id' => 999999,
            'action_type' => 'shot_2pt_made',
        ])->assertStatus(422);
    }

    public function test_substitution_and_undo_are_atomic(): void
    {
        [$team, $players] = $this->seedTeamWithPlayers();
        $this->actingAsAdmin();
        [$matchId, $lineup] = $this->createStartedMatch($players, $team->id);
        $benchPlayerId = $players[5]->id;
        $starterOut = $lineup[0];

        $this->postJson("/api/matches/{$matchId}/substitute", [
            'player_out_id' => $starterOut,
            'player_in_id' => $benchPlayerId,
        ])->assertOk();

        $this->assertDatabaseHas('lineups', ['match_id' => $matchId, 'player_id' => $starterOut, 'is_active' => false]);
        $this->assertDatabaseHas('lineups', ['match_id' => $matchId, 'player_id' => $benchPlayerId, 'is_active' => true]);

        $this->postJson("/api/matches/{$matchId}/undo")->assertOk();

        $this->assertDatabaseHas('lineups', ['match_id' => $matchId, 'player_id' => $starterOut, 'is_active' => true]);
        $this->assertDatabaseHas('lineups', ['match_id' => $matchId, 'player_id' => $benchPlayerId, 'is_active' => false]);

        $this->assertDatabaseCount('player_actions', 2);
        $this->assertDatabaseHas('player_actions', ['match_id' => $matchId, 'action_type' => 'substitution_out', 'is_undo' => true]);
        $this->assertDatabaseHas('player_actions', ['match_id' => $matchId, 'action_type' => 'substitution_in', 'is_undo' => true]);
    }

    public function test_complete_match_lifecycle_stats_records_and_export(): void
    {
        [$team, $players] = $this->seedTeamWithPlayers();
        $this->actingAsAdmin();
        [$matchId, $lineup] = $this->createStartedMatch($players, $team->id);

        $this->postJson("/api/matches/{$matchId}/actions", ['player_id' => $lineup[0], 'action_type' => 'shot_2pt_made'])->assertOk();
        $this->postJson("/api/matches/{$matchId}/actions", ['player_id' => $lineup[1], 'action_type' => 'assist'])->assertOk();
        $this->postJson("/api/matches/{$matchId}/actions", ['player_id' => $lineup[2], 'action_type' => 'rebound'])->assertOk();

        $this->patchJson("/api/matches/{$matchId}/opponent-score", ['score' => 1])->assertOk();
        $this->patchJson("/api/matches/{$matchId}/pause")->assertOk()->assertJsonPath('is_paused', true);
        $this->patchJson("/api/matches/{$matchId}/pause")->assertOk()->assertJsonPath('is_paused', false);

        $this->postJson("/api/matches/{$matchId}/end")->assertOk()->assertJsonPath('result', 'win');

        $this->getJson("/api/matches/{$matchId}/team-stats")->assertOk()->assertJsonPath('points', 2);
        $this->getJson("/api/matches/{$matchId}/player-stats")->assertOk()->assertJsonStructure(['data']);
        $this->getJson("/api/matches/{$matchId}/mvp")->assertOk()->assertJsonStructure(['player_id', 'player_name', 'efficiency']);
        $this->getJson("/api/matches/{$matchId}/flow")->assertOk();

        $this->getJson('/api/records')->assertOk()->assertJsonPath('data.0.id', $matchId);
        $this->getJson("/api/records/{$matchId}")->assertOk()->assertJsonPath('match.id', $matchId);

        $export = $this->get("/api/records/{$matchId}/export");
        $export->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $export->headers->get('content-type'));
    }

    public function test_cannot_export_or_record_on_invalid_state(): void
    {
        [$team, $players] = $this->seedTeamWithPlayers();
        $this->actingAsAdmin();

        $lineup = array_map(fn ($p) => $p->id, array_slice($players, 0, 5));
        $create = $this->postJson('/api/matches', [
            'type' => 'official',
            'team_id' => $team->id,
            'opponent_name' => 'Opponent',
            'lineup' => $lineup,
        ])->assertCreated();
        $matchId = $create->json('data.id');

        $this->getJson("/api/records/{$matchId}")->assertStatus(400);
        $this->get("/api/records/{$matchId}/export")->assertStatus(400);

        $this->postJson("/api/matches/{$matchId}/end")->assertOk();

        $this->postJson("/api/matches/{$matchId}/actions", [
            'player_id' => $lineup[0],
            'action_type' => 'shot_2pt_made',
        ])->assertStatus(422);
    }
}
