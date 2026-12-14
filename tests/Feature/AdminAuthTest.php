<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_can_view_read_only_endpoints(): void
    {
        $team = Team::create(['name' => 'Al-Wahda', 'is_populated' => true]);
        $match = MatchRecord::create([
            'type' => 'official',
            'team_id' => $team->id,
            'opponent_name' => 'Opponent',
            'team_score' => 10,
            'opponent_score' => 8,
            'status' => 'completed',
            'current_period' => 4,
            'is_paused' => false,
        ]);

        $this->getJson('/api/teams')->assertOk();
        $this->getJson('/api/players')->assertOk();
        $this->getJson('/api/matches')->assertOk();
        $this->getJson("/api/matches/{$match->id}")->assertOk();
        $this->getJson('/api/records')->assertOk();
        $this->getJson("/api/records/{$match->id}")->assertOk();
    }

    public function test_guest_cannot_perform_management_actions(): void
    {
        $team = Team::create(['name' => 'Al-Wahda', 'is_populated' => true]);

        $this->postJson('/api/teams', ['name' => 'New Team'])->assertStatus(401);
        $this->patchJson("/api/teams/{$team->id}", ['name' => 'Updated'])->assertStatus(401);
        $this->deleteJson("/api/teams/{$team->id}")->assertStatus(401);
        $this->postJson('/api/players', [])->assertStatus(401);
        $this->postJson('/api/matches', [])->assertStatus(401);
    }

    public function test_admin_can_login_logout_and_access_protected_routes(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'secret-password',
        ]);

        $login = $this->postJson('/api/auth/login', [
            'email' => 'admin@example.com',
            'password' => 'secret-password',
        ]);

        $login->assertOk()
            ->assertJsonStructure(['token', 'token_type', 'user' => ['id', 'name', 'email']]);

        $token = $login->json('token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'admin@example.com');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/teams', ['name' => 'New Team'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'New Team');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/logout')
            ->assertOk();
    }

    public function test_login_rejects_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'secret-password',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(422);
    }
}
