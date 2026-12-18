<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\CompetitionTeam;
use App\Models\Group;
use App\Models\MatchEvent;
use App\Models\MatchModel;
use App\Models\Player;
use App\Models\Referee;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EplImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_imports_premier_league_teams_players_fixtures_and_standings(): void
    {
        $bootstrap = [
            'teams' => [
                ['id' => 1, 'name' => 'Arsenal', 'short_name' => 'ARS'],
                ['id' => 2, 'name' => 'Chelsea', 'short_name' => 'CHE'],
            ],
            'element_types' => [
                ['id' => 1, 'singular_name' => 'Goalkeeper'],
                ['id' => 2, 'singular_name' => 'Defender'],
                ['id' => 3, 'singular_name' => 'Midfielder'],
                ['id' => 4, 'singular_name' => 'Forward'],
            ],
            'elements' => [
                [
                    'id' => 1,
                    'first_name' => 'Bukayo',
                    'second_name' => 'Saka',
                    'web_name' => 'Saka',
                    'team' => 1,
                    'element_type' => 4,
                    'squad_number' => null,
                ],
                [
                    'id' => 2,
                    'first_name' => 'Martin',
                    'second_name' => 'Odegaard',
                    'web_name' => 'Odegaard',
                    'team' => 1,
                    'element_type' => 3,
                    'squad_number' => null,
                ],
                [
                    'id' => 3,
                    'first_name' => 'David',
                    'second_name' => 'Raya',
                    'web_name' => 'Raya',
                    'team' => 1,
                    'element_type' => 1,
                    'squad_number' => null,
                ],
                [
                    'id' => 4,
                    'first_name' => 'Cole',
                    'second_name' => 'Palmer',
                    'web_name' => 'Palmer',
                    'team' => 2,
                    'element_type' => 3,
                    'squad_number' => null,
                ],
            ],
        ];

        $fixtures = [
            [
                'team_h' => 1,
                'team_a' => 2,
                'event' => 1,
                'kickoff_time' => '2026-08-21T19:00:00Z',
                'finished' => true,
                'started' => true,
                'team_h_score' => 2,
                'team_a_score' => 0,
                'stats' => [
                    [
                        'identifier' => 'goals_scored',
                        'h' => [
                            ['value' => 1, 'element' => 1],
                            ['value' => 1, 'element' => 2],
                        ],
                        'a' => [],
                    ],
                    [
                        'identifier' => 'assists',
                        'h' => [['value' => 1, 'element' => 2]],
                        'a' => [],
                    ],
                    [
                        'identifier' => 'yellow_cards',
                        'h' => [],
                        'a' => [['value' => 1, 'element' => 4]],
                    ],
                    [
                        'identifier' => 'red_cards',
                        'h' => [],
                        'a' => [],
                    ],
                    [
                        'identifier' => 'saves',
                        'h' => [['value' => 2, 'element' => 3]],
                        'a' => [],
                    ],
                ],
            ],
            [
                'team_h' => 2,
                'team_a' => 1,
                'event' => 2,
                'kickoff_time' => '2026-08-28T19:00:00Z',
                'finished' => false,
                'started' => false,
                'team_h_score' => null,
                'team_a_score' => null,
                'stats' => [],
            ],
        ];

        $csv = "Div,Date,Time,HomeTeam,AwayTeam,FTHG,FTAG,FTR,Referee,HS,AS,HC,AC,HF,AF\n"
            . "E0,21/08/2026,20:00,Arsenal,Chelsea,2,0,H,T Bramall,14,7,6,3,10,12\n";

        Http::fake([
            'https://fantasy.premierleague.com/api/bootstrap-static/' => Http::response($bootstrap),
            'https://fantasy.premierleague.com/api/fixtures/' => Http::response($fixtures),
            'https://www.football-data.co.uk/mmz4281/2627/E0.csv' => Http::response($csv),
        ]);

        $this->artisan('epl:import', ['--season' => '2026-27'])->assertExitCode(0);

        $competition = Competition::where('slug', 'premier-league')->firstOrFail();
        $group = Group::where('competition_id', $competition->id)->firstOrFail();

        $this->assertSame('Premier League', $competition->name);
        $this->assertTrue((bool) $competition->is_active);
        $this->assertDatabaseHas('teams', [
            'name' => 'Arsenal',
            'short_name' => 'ARS',
            'stadium_name' => 'Emirates Stadium',
            'group_id' => $group->id,
        ]);
        $this->assertDatabaseHas('teams', [
            'name' => 'Chelsea',
            'short_name' => 'CHE',
            'stadium_name' => 'Stamford Bridge',
            'group_id' => $group->id,
        ]);
        $this->assertDatabaseCount('players', 4);
        $this->assertDatabaseHas('players', ['name' => 'David Raya', 'position' => 'GK']);
        $this->assertDatabaseHas('players', ['name' => 'Bukayo Saka', 'position' => 'FWD']);

        $finished = MatchModel::where('status', 'finished')->with('assignedReferee')->firstOrFail();
        $this->assertSame(2, $finished->home_score);
        $this->assertSame(0, $finished->away_score);
        $this->assertSame(1, $finished->matchday);
        $this->assertSame(14, $finished->home_shots);
        $this->assertSame(7, $finished->away_shots);
        $this->assertSame(6, $finished->home_corners);
        $this->assertSame(3, $finished->away_corners);
        $this->assertSame(10, $finished->home_fouls);
        $this->assertSame(12, $finished->away_fouls);
        $this->assertSame(2, $finished->home_saves);
        $this->assertSame('T Bramall', $finished->assignedReferee->name);

        $upcoming = MatchModel::where('status', 'upcoming')->firstOrFail();
        $this->assertSame(2, $upcoming->matchday);
        $this->assertSame('Stamford Bridge', $upcoming->venue);

        $this->assertDatabaseCount('match_events', 3);
        $this->assertSame(2, MatchEvent::where('event_type', 'goal')->count());
        $this->assertSame(1, MatchEvent::where('event_type', 'yellow_card')->count());
        $this->assertSame(1, MatchEvent::whereNotNull('assist_player_id')->count());
        $this->assertSame(0, MatchEvent::whereNotNull('minute')->count());

        $arsenal = Team::where('short_name', 'ARS')->firstOrFail();
        $chelsea = Team::where('short_name', 'CHE')->firstOrFail();
        $this->assertDatabaseHas('competition_teams', [
            'competition_id' => $competition->id,
            'team_id' => $arsenal->id,
            'played' => 1,
            'wins' => 1,
            'goals_for' => 2,
            'goals_against' => 0,
            'points' => 3,
        ]);
        $this->assertDatabaseHas('competition_teams', [
            'competition_id' => $competition->id,
            'team_id' => $chelsea->id,
            'played' => 1,
            'losses' => 1,
            'points' => 0,
        ]);
        $this->assertSame(3, $arsenal->fresh()->points);
        $this->assertSame(1, $arsenal->fresh()->wins);
        $this->assertSame(1, $chelsea->fresh()->losses);
        $this->assertSame(1, Referee::count());
        $this->assertSame(4, Player::count());
        $this->assertSame(2, CompetitionTeam::count());
    }
}
