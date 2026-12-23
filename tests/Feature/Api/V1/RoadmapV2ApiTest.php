<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoadmapV2ApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_goals_crud_and_progress(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        DB::table('library_books')->insert([
            'user_id' => $user->id,
            'title' => 'Test Book',
            'status' => 'finished',
            'finished_at' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $created = $this->postJson('/api/v1/goals', [
            'title' => 'Read 10 books',
            'metric' => 'books_finished',
            'period' => 'year',
            'target' => 10,
            'year' => (int) now()->year,
        ])->assertCreated()
            ->assertJsonPath('current', 1)
            ->assertJsonPath('percent', 10);

        $id = $created->json('id');

        $this->getJson('/api/v1/goals')
            ->assertOk()
            ->assertJsonPath('goals.0.id', $id);

        $this->patchJson("/api/v1/goals/{$id}", ['target' => 5])
            ->assertOk()
            ->assertJsonPath('percent', 20);

        $this->deleteJson("/api/v1/goals/{$id}")
            ->assertOk();
    }

    public function test_mood_timeline_returns_points_and_milestones(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $trackId = DB::table('spotify_tracks')->insertGetId([
            'spotify_id' => 'mood-track-1',
            'name' => 'Energetic Track',
            'artists' => json_encode([['id' => 'a1', 'name' => 'Artist One']]),
            'duration_ms' => 200000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('spotify_recently_played')->insert([
            'user_id' => $user->id,
            'spotify_track_id' => $trackId,
            'played_at' => now()->subDays(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('track_audio_features')->insert([
            'spotify_track_id' => $trackId,
            'provider' => 'reccobeats',
            'energy' => 0.82,
            'valence' => 0.64,
            'danceability' => 0.71,
            'acousticness' => 0.12,
            'tempo' => 124.5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/spotify/stats/mood-timeline?range=90d')
            ->assertOk()
            ->assertJsonPath('points.0.energy', 0.82)
            ->assertJsonPath('points.0.tempo', 124.5);
    }

    public function test_period_digest_endpoints(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/digest/periods')
            ->assertOk()
            ->assertJsonCount(6, 'months')
            ->assertJsonCount(3, 'years');

        $this->getJson('/api/v1/digest/period/month/'.now()->format('Y-m'))
            ->assertOk()
            ->assertJsonPath('period_type', 'month');

        $this->getJson('/api/v1/digest/period/year/'.now()->format('Y'))
            ->assertOk()
            ->assertJsonPath('period_type', 'year');

        $this->getJson('/api/v1/digest/period/day/2026-12-01')
            ->assertStatus(422);
    }
}
