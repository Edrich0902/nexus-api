<?php

namespace Tests\Feature\Api\V1;

use App\Models\Sports\SportsEvent;
use App\Models\Sports\SportsLeague;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MatchdayApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_matchday_returns_live_and_upcoming_events(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $league = SportsLeague::query()->create([
            'sportsdb_id' => 4446,
            'sport_slug' => 'rugby',
            'name' => 'United Rugby Championship',
        ]);

        $live = SportsEvent::query()->create([
            'sportsdb_id' => 900001,
            'sports_league_id' => $league->id,
            'sport_slug' => 'rugby',
            'name' => 'Bulls vs Stormers',
            'league_name' => 'United Rugby Championship',
            'event_date' => now()->toDateString(),
            'starts_at' => now()->subHour(),
            'status' => 'In Progress',
            'is_live' => true,
            'live_clock' => "63'",
            'home_team' => 'Bulls',
            'away_team' => 'Stormers',
            'home_score' => 24,
            'away_score' => 21,
        ]);

        $upcoming = SportsEvent::query()->create([
            'sportsdb_id' => 900002,
            'sports_league_id' => $league->id,
            'sport_slug' => 'rugby',
            'name' => 'Sharks vs Lions',
            'league_name' => 'United Rugby Championship',
            'event_date' => now()->addDay()->toDateString(),
            'starts_at' => now()->addDay(),
            'status' => 'Not Started',
            'is_live' => false,
            'home_team' => 'Sharks',
            'away_team' => 'Lions',
        ]);

        $res = $this->getJson('/api/v1/sports/matchday');

        $res->assertOk()
            ->assertJsonCount(1, 'live')
            ->assertJsonPath('live.0.id', $live->id)
            ->assertJsonCount(1, 'upcoming')
            ->assertJsonPath('upcoming.0.id', $upcoming->id);
    }

    public function test_matchday_stats_normalizes_espn_summary(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        config(['services.sportsdb.espn_paths' => [4446 => 'rugby/270557']]);

        $league = SportsLeague::query()->create([
            'sportsdb_id' => 4446,
            'sport_slug' => 'rugby',
            'name' => 'United Rugby Championship',
        ]);

        $event = SportsEvent::query()->create([
            'sportsdb_id' => 900003,
            'sports_league_id' => $league->id,
            'sport_slug' => 'rugby',
            'name' => 'Bulls vs Stormers',
            'league_name' => 'United Rugby Championship',
            'event_date' => now()->toDateString(),
            'starts_at' => now()->subHour(),
            'status' => 'In Progress',
            'is_live' => true,
            'live_clock' => "63'",
            'home_team' => 'Bulls',
            'away_team' => 'Stormers',
            'raw' => ['espn_event_id' => '40123456'],
        ]);

        Http::fake([
            'https://site.api.espn.com/*' => Http::response([
                'header' => [
                    'competitions' => [[
                        'status' => ['type' => ['shortDetail' => "64'"]],
                        'competitors' => [
                            ['homeAway' => 'home', 'team' => ['id' => '1']],
                            ['homeAway' => 'away', 'team' => ['id' => '2']],
                        ],
                    ]],
                ],
                'boxscore' => [
                    'teams' => [
                        [
                            'team' => ['id' => '1'],
                            'statistics' => [
                                ['name' => 'possessionPct', 'label' => 'Possession', 'displayValue' => '56%', 'value' => 56],
                            ],
                        ],
                        [
                            'team' => ['id' => '2'],
                            'statistics' => [
                                ['name' => 'possessionPct', 'label' => 'Possession', 'displayValue' => '44%', 'value' => 44],
                            ],
                        ],
                    ],
                ],
                'keyEvents' => [[
                    'team' => ['id' => '1'],
                    'clock' => ['displayValue' => "61'"],
                    'type' => ['text' => 'Try'],
                    'text' => 'Try scored in the right corner.',
                ]],
                'gameInfo' => [
                    'venue' => ['fullName' => 'Loftus Versfeld'],
                    'attendance' => 41200,
                    'officials' => [['displayName' => 'Andrew Brace']],
                ],
            ]),
        ]);

        $res = $this->getJson("/api/v1/sports/matchday/{$event->id}/stats");

        $res->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('venue', 'Loftus Versfeld')
            ->assertJsonPath('referee', 'Andrew Brace')
            ->assertJsonPath('attendance', 41200)
            ->assertJsonPath('stats.0.label', 'Possession')
            ->assertJsonPath('stats.0.display_home', '56%')
            ->assertJsonPath('timeline.0.kind', 'TRY');
    }
}
