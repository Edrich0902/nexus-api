<?php

namespace Tests\Feature\Api\V1;

use App\Models\Sports\SportsEvent;
use App\Models\Sports\SportsLeague;
use App\Models\Sports\SportsStanding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SportsHubApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create());
        Http::fake([
            'site.api.espn.com/*' => Http::response(['events' => []], 200),
            'www.thesportsdb.com/*' => Http::response(['teams' => [], 'player' => []], 200),
        ]);
    }

    public function test_event_detail_returns_match_mode_with_h2h_form_and_standings(): void
    {
        $league = SportsLeague::query()->create([
            'sportsdb_id' => 4328,
            'sport_slug' => 'football',
            'name' => 'English Premier League',
        ]);

        SportsStanding::query()->create([
            'sports_league_id' => $league->id,
            'season' => '2026-2027',
            'synced_at' => now(),
            'rows' => [
                ['intRank' => 1, 'strTeam' => 'Arsenal', 'intPlayed' => 10, 'intWin' => 8, 'intDraw' => 1, 'intLoss' => 1, 'intGoalDifference' => 15, 'intPoints' => 25],
                ['intRank' => 2, 'strTeam' => 'Chelsea', 'intPlayed' => 10, 'intWin' => 6, 'intDraw' => 2, 'intLoss' => 2, 'intGoalDifference' => 9, 'intPoints' => 20],
            ],
        ]);

        SportsEvent::query()->create([
            'sportsdb_id' => 1001,
            'sports_league_id' => $league->id,
            'sport_slug' => 'football',
            'name' => 'Arsenal vs Chelsea',
            'league_name' => $league->name,
            'starts_at' => now()->subDays(30),
            'home_team' => 'Arsenal',
            'away_team' => 'Chelsea',
            'home_score' => 2,
            'away_score' => 1,
            'is_live' => false,
        ]);

        $upcoming = SportsEvent::query()->create([
            'sportsdb_id' => 1002,
            'sports_league_id' => $league->id,
            'sport_slug' => 'football',
            'name' => 'Chelsea vs Arsenal',
            'league_name' => $league->name,
            'starts_at' => now()->addDays(2),
            'home_team' => 'Chelsea',
            'away_team' => 'Arsenal',
            'is_live' => false,
        ]);

        $this->getJson("/api/v1/sports/events/{$upcoming->id}/detail")
            ->assertOk()
            ->assertJsonPath('data.mode', 'match')
            ->assertJsonPath('data.event.id', $upcoming->id)
            ->assertJsonCount(1, 'data.h2h')
            ->assertJsonPath('data.form.home.0.result', 'L')
            ->assertJsonPath('data.form.away.0.result', 'W')
            ->assertJsonCount(2, 'data.standings.rows');
    }

    public function test_event_detail_returns_tournament_mode_for_teamless_golf_event(): void
    {
        $league = SportsLeague::query()->create([
            'sportsdb_id' => 4425,
            'sport_slug' => 'golf',
            'name' => 'PGA Tour',
        ]);

        $event = SportsEvent::query()->create([
            'sportsdb_id' => 2001,
            'sports_league_id' => $league->id,
            'sport_slug' => 'golf',
            'name' => 'The American Express',
            'league_name' => 'PGA Tour',
            'starts_at' => now()->addDays(10),
            'is_live' => false,
        ]);

        $this->getJson("/api/v1/sports/events/{$event->id}/detail")
            ->assertOk()
            ->assertJsonPath('data.mode', 'tournament')
            ->assertJsonPath('data.event.name', 'The American Express');
    }

    public function test_league_detail_and_team_detail_and_search_return_expected_shapes(): void
    {
        $league = SportsLeague::query()->create([
            'sportsdb_id' => 4446,
            'sport_slug' => 'rugby',
            'name' => 'United Rugby Championship',
        ]);

        SportsEvent::query()->create([
            'sportsdb_id' => 3001,
            'sports_league_id' => $league->id,
            'sport_slug' => 'rugby',
            'name' => 'Bulls vs Stormers',
            'league_name' => $league->name,
            'starts_at' => now()->addDays(3),
            'home_team' => 'Bulls',
            'away_team' => 'Stormers',
            'is_live' => false,
        ]);

        $this->getJson("/api/v1/sports/leagues/{$league->id}")
            ->assertOk()
            ->assertJsonPath('data.league.name', 'United Rugby Championship')
            ->assertJsonCount(1, 'data.upcoming');

        $this->getJson('/api/v1/sports/teams/Bulls')
            ->assertOk()
            ->assertJsonPath('data.profile.name', 'Bulls')
            ->assertJsonCount(1, 'data.upcoming');

        $this->getJson('/api/v1/sports/search?q=Bulls')
            ->assertOk()
            ->assertJsonCount(1, 'data.teams')
            ->assertJsonCount(1, 'data.events');
    }
}
