<?php

namespace Tests\Feature\Api\V1\Digest;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WeeklyDigestApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_digest_requires_authentication(): void
    {
        $this->getJson('/api/v1/digest')->assertUnauthorized();
    }

    public function test_digest_index_and_show_return_weekly_summary(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $monday = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();

        $trackId = DB::table('spotify_tracks')->insertGetId([
            'spotify_id' => 'track-digest-1',
            'name' => 'Digest Song',
            'artists' => json_encode([['id' => 'artist-1', 'name' => 'Digest Artist']]),
            'duration_ms' => 180000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('spotify_recently_played')->insert([
            'user_id' => $user->id,
            'spotify_track_id' => $trackId,
            'played_at' => $monday->addHours(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sports_favorites')->insert([
            'user_id' => $user->id,
            'kind' => 'team',
            'sport_slug' => 'rugby',
            'name' => 'Bulls',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sports_events')->insert([
            'sportsdb_id' => 'ev-digest-1',
            'sport_slug' => 'rugby',
            'name' => 'Bulls vs Lions',
            'league_name' => 'URC',
            'event_date' => $monday->addDays(1)->toDateString(),
            'home_team' => 'Bulls',
            'away_team' => 'Lions',
            'home_score' => 31,
            'away_score' => 24,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/digest')
            ->assertOk()
            ->assertJsonPath('active.summary.listening.plays', 1)
            ->assertJsonPath('active.summary.listening.minutes', 3)
            ->assertJsonPath('active.summary.listening.top_track.name', 'Digest Song')
            ->assertJsonPath('active.summary.sports.count', 1)
            ->assertJsonPath('active.summary.sports.highlights.0.starred', true)
            ->assertJsonCount(4, 'weeks');

        $this->getJson('/api/v1/digest/'.$monday->toDateString())
            ->assertOk()
            ->assertJsonPath('week_start', $monday->toDateString());

        $this->getJson('/api/v1/digest/not-a-date')
            ->assertStatus(422);
    }
}
