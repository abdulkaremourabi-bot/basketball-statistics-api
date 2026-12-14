<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeamApiTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        return $user;
    }

    public function test_public_can_list_and_show_teams(): void
    {
        $team = Team::create(['name' => 'Al-Wahda', 'is_populated' => true]);

        $this->getJson('/api/teams')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Al-Wahda');

        $this->getJson("/api/teams/{$team->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $team->id);
    }

    public function test_admin_can_create_update_and_delete_team(): void
    {
        $this->actingAsAdmin();

        $create = $this->postJson('/api/teams', [
            'name' => 'Al-Ittihad',
            'is_populated' => false,
        ]);

        $create->assertCreated()
            ->assertJsonPath('data.name', 'Al-Ittihad');

        $teamId = $create->json('data.id');

        $this->patchJson("/api/teams/{$teamId}", [
            'name' => 'Al-Ittihad Updated',
            'is_populated' => true,
        ])->assertOk()
            ->assertJsonPath('data.name', 'Al-Ittihad Updated')
            ->assertJsonPath('data.is_populated', true);

        $this->deleteJson("/api/teams/{$teamId}")
            ->assertOk()
            ->assertJsonPath('message', 'Team deleted successfully.');

        $this->assertDatabaseMissing('teams', ['id' => $teamId]);
    }

    public function test_team_validation_and_uniqueness(): void
    {
        $this->actingAsAdmin();
        Team::create(['name' => 'Al-Wahda']);

        $this->postJson('/api/teams', [])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->postJson('/api/teams', ['name' => 'Al-Wahda'])->assertStatus(422)->assertJsonValidationErrors(['name']);
    }

    public function test_cannot_delete_team_with_players_or_matches(): void
    {
        $this->actingAsAdmin();
        $team = Team::create(['name' => 'Al-Wahda']);
        Player::create([
            'team_id' => $team->id,
            'jersey_number' => 1,
            'first_name' => 'A',
            'last_name' => 'B',
            'position' => 'PG',
        ]);

        $this->deleteJson("/api/teams/{$team->id}")
            ->assertStatus(422);
    }
}
