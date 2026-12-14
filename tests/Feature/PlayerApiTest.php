<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlayerApiTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        return $user;
    }

    public function test_public_can_list_and_show_players(): void
    {
        $team = Team::create(['name' => 'Team A']);
        $player = Player::create([
            'team_id' => $team->id,
            'jersey_number' => 10,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'position' => 'PG',
        ]);

        $this->getJson('/api/players')
            ->assertOk()
            ->assertJsonPath('data.0.id', $player->id);

        $this->getJson("/api/players/{$player->id}")
            ->assertOk()
            ->assertJsonPath('data.full_name', 'John Doe');
    }

    public function test_admin_can_create_update_and_delete_player(): void
    {
        $this->actingAsAdmin();
        $team = Team::create(['name' => 'Team A']);

        $create = $this->postJson('/api/players', [
            'team_id' => $team->id,
            'jersey_number' => 7,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'position' => 'SG',
        ]);

        $create->assertCreated()->assertJsonPath('data.jersey_number', 7);
        $playerId = $create->json('data.id');

        $this->patchJson("/api/players/{$playerId}", [
            'last_name' => 'Updated',
            'position' => 'SF',
        ])->assertOk()
            ->assertJsonPath('data.last_name', 'Updated')
            ->assertJsonPath('data.position', 'SF');

        $this->deleteJson("/api/players/{$playerId}")
            ->assertOk();

        $this->assertDatabaseMissing('players', ['id' => $playerId]);
    }

    public function test_player_validation_rejects_duplicate_jersey_in_same_team(): void
    {
        $this->actingAsAdmin();
        $team = Team::create(['name' => 'Team A']);
        Player::create([
            'team_id' => $team->id,
            'jersey_number' => 7,
            'first_name' => 'A',
            'last_name' => 'One',
            'position' => 'PG',
        ]);

        $this->postJson('/api/players', [
            'team_id' => $team->id,
            'jersey_number' => 7,
            'first_name' => 'B',
            'last_name' => 'Two',
            'position' => 'SG',
        ])->assertStatus(422)->assertJsonValidationErrors(['jersey_number']);
    }

    public function test_guest_cannot_create_player(): void
    {
        $team = Team::create(['name' => 'Team A']);

        $this->postJson('/api/players', [
            'team_id' => $team->id,
            'jersey_number' => 7,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'position' => 'SG',
        ])->assertStatus(401);
    }
}
