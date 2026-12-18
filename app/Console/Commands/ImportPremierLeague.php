<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Models\CompetitionTeam;
use App\Models\Group;
use App\Models\MatchEvent;
use App\Models\MatchModel;
use App\Models\Player;
use App\Models\Referee;
use App\Models\Team;
use App\Services\TournamentService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ImportPremierLeague extends Command
{
    protected $signature = 'epl:import
        {--season= : Season in YYYY-YY format (defaults to the current season)}';

    protected $description = 'Import the current Premier League season from FPL and Football-Data.co.uk';

    private const TEAM_META = [
        'ARS' => ['name' => 'Arsenal', 'stadium' => 'Emirates Stadium', 'color' => '#EF0107'],
        'AVL' => ['name' => 'Aston Villa', 'stadium' => 'Villa Park', 'color' => '#670E36'],
        'BOU' => ['name' => 'Bournemouth', 'stadium' => 'Vitality Stadium', 'color' => '#DA291C'],
        'BRE' => ['name' => 'Brentford', 'stadium' => 'Gtech Community Stadium', 'color' => '#E30613'],
        'BHA' => ['name' => 'Brighton & Hove Albion', 'stadium' => 'American Express Stadium', 'color' => '#0057B8'],
        'CHE' => ['name' => 'Chelsea', 'stadium' => 'Stamford Bridge', 'color' => '#034694'],
        'COV' => ['name' => 'Coventry City', 'stadium' => 'Coventry Building Society Arena', 'color' => '#87CEEB'],
        'CRY' => ['name' => 'Crystal Palace', 'stadium' => 'Selhurst Park', 'color' => '#1B458F'],
        'EVE' => ['name' => 'Everton', 'stadium' => 'Hill Dickinson Stadium', 'color' => '#003399'],
        'FUL' => ['name' => 'Fulham', 'stadium' => 'Craven Cottage', 'color' => '#000000'],
        'HUL' => ['name' => 'Hull City', 'stadium' => 'MKM Stadium', 'color' => '#F5A12D'],
        'IPS' => ['name' => 'Ipswich Town', 'stadium' => 'Portman Road', 'color' => '#3A64A3'],
        'LEE' => ['name' => 'Leeds United', 'stadium' => 'Elland Road', 'color' => '#1D428A'],
        'LIV' => ['name' => 'Liverpool', 'stadium' => 'Anfield', 'color' => '#C8102E'],
        'MCI' => ['name' => 'Manchester City', 'stadium' => 'Etihad Stadium', 'color' => '#6CABDD'],
        'MUN' => ['name' => 'Manchester United', 'stadium' => 'Old Trafford', 'color' => '#DA291C'],
        'NEW' => ['name' => 'Newcastle United', 'stadium' => "St James' Park", 'color' => '#241F20'],
        'NFO' => ['name' => 'Nottingham Forest', 'stadium' => 'City Ground', 'color' => '#DD0000'],
        'TOT' => ['name' => 'Tottenham Hotspur', 'stadium' => 'Tottenham Hotspur Stadium', 'color' => '#132257'],
        'SUN' => ['name' => 'Sunderland', 'stadium' => 'Stadium of Light', 'color' => '#EB172B'],
    ];

    private const CSV_TEAM_ALIASES = [
        'Arsenal' => 'ARS',
        'Aston Villa' => 'AVL',
        'Bournemouth' => 'BOU',
        'Brentford' => 'BRE',
        'Brighton' => 'BHA',
        'Chelsea' => 'CHE',
        'Coventry' => 'COV',
        'Crystal Palace' => 'CRY',
        'Everton' => 'EVE',
        'Fulham' => 'FUL',
        'Hull' => 'HUL',
        'Ipswich' => 'IPS',
        'Leeds' => 'LEE',
        'Liverpool' => 'LIV',
        'Man City' => 'MCI',
        'Man United' => 'MUN',
        'Newcastle' => 'NEW',
        "Nott'm Forest" => 'NFO',
        'Tottenham' => 'TOT',
        'Sunderland' => 'SUN',
    ];

    public function handle(TournamentService $tournamentService): int
    {
        $season = $this->option('season') ?: $this->currentSeason();

        if (! preg_match('/^(\d{4})-(\d{2})$/', $season, $matches)) {
            $this->error('Season must use the YYYY-YY format, for example 2026-27.');

            return self::FAILURE;
        }

        $csvSeason = substr($matches[1], 2) . $matches[2];

        $this->info("Fetching Premier League {$season} data...");
        [$bootstrap, $fixtures, $csvRows] = $this->fetchSources($csvSeason);

        $summary = DB::transaction(function () use ($season, $bootstrap, $fixtures, $csvRows, $tournamentService) {
            $competition = Competition::updateOrCreate(
                ['slug' => 'premier-league'],
                [
                    'name' => 'Premier League',
                    'type' => 'league',
                    'is_active' => true,
                    'description' => "English Premier League {$season} season",
                ]
            );
            $group = Group::updateOrCreate(
                ['competition_id' => $competition->id, 'name' => 'Premier League'],
                []
            );

            $teamsByFplId = [];
            foreach ($bootstrap['teams'] as $fplTeam) {
                $shortName = $fplTeam['short_name'];
                $meta = self::TEAM_META[$shortName] ?? [];
                $team = Team::updateOrCreate(
                    ['group_id' => $group->id, 'short_name' => $shortName],
                    [
                        'name' => $meta['name'] ?? $fplTeam['name'],
                        'stadium_name' => $meta['stadium'] ?? null,
                        'primary_color' => $meta['color'] ?? null,
                    ]
                );
                $teamsByFplId[$fplTeam['id']] = $team;
            }

            $positionMap = $this->positionMap($bootstrap['element_types'] ?? []);
            $playersByFplId = [];
            foreach ($bootstrap['elements'] as $element) {
                $team = $teamsByFplId[$element['team']] ?? null;
                if (! $team) {
                    continue;
                }

                $name = trim(($element['first_name'] ?? '') . ' ' . ($element['second_name'] ?? ''));
                if ($name === '') {
                    $name = $element['web_name'];
                }

                $playersByFplId[$element['id']] = Player::updateOrCreate(
                    ['team_id' => $team->id, 'name' => $name],
                    [
                        'position' => $positionMap[$element['element_type']] ?? 'MID',
                        'shirt_number' => $element['squad_number'] ?? null,
                    ]
                );
            }

            $csvByKey = [];
            foreach ($csvRows as $row) {
                if (empty($row['Date']) || empty($row['HomeTeam']) || empty($row['AwayTeam'])) {
                    continue;
                }

                $homeShort = self::CSV_TEAM_ALIASES[$row['HomeTeam']] ?? null;
                $awayShort = self::CSV_TEAM_ALIASES[$row['AwayTeam']] ?? null;
                if (! $homeShort || ! $awayShort) {
                    continue;
                }

                $date = Carbon::createFromFormat('!d/m/Y', $row['Date'])->format('Y-m-d');
                $csvByKey["{$date}|{$homeShort}|{$awayShort}"] = $row;
            }

            $referees = [];
            $matchesImported = 0;
            $eventsImported = 0;
            $statsMatched = 0;

            foreach ($fixtures as $fixture) {
                $home = $teamsByFplId[$fixture['team_h']] ?? null;
                $away = $teamsByFplId[$fixture['team_a']] ?? null;
                if (! $home || ! $away || empty($fixture['kickoff_time'])) {
                    continue;
                }

                $kickoff = Carbon::parse($fixture['kickoff_time'])->utc();
                $status = $fixture['finished'] ? 'finished' : ($fixture['started'] ? 'live' : 'upcoming');
                $csvRow = $csvByKey[$kickoff->format('Y-m-d') . "|{$home->short_name}|{$away->short_name}"] ?? null;
                if ($csvRow) {
                    $statsMatched++;
                }

                $refereeName = $csvRow['Referee'] ?? null;
                $refereeId = null;
                if ($refereeName) {
                    $refereeId = $referees[$refereeName] ??= Referee::firstOrCreate(['name' => $refereeName])->id;
                }

                $statRows = collect($fixture['stats'] ?? [])->keyBy('identifier');
                $homeGoals = $this->expandStat($statRows, 'goals_scored', 'h');
                $awayGoals = $this->expandStat($statRows, 'goals_scored', 'a');
                $homeSaves = $this->statTotal($statRows, 'saves', 'h');
                $awaySaves = $this->statTotal($statRows, 'saves', 'a');

                $match = MatchModel::updateOrCreate(
                    [
                        'competition_id' => $competition->id,
                        'home_team_id' => $home->id,
                        'away_team_id' => $away->id,
                    ],
                    [
                        'group_id' => $group->id,
                        'stage' => 'group',
                        'matchday' => (int) $fixture['event'],
                        'match_date' => $kickoff,
                        'venue' => $home->stadium_name,
                        'status' => $status,
                        'started_at' => $status === 'live' ? $kickoff : null,
                        'home_score' => $fixture['finished'] ? (int) $fixture['team_h_score'] : 0,
                        'away_score' => $fixture['finished'] ? (int) $fixture['team_a_score'] : 0,
                        'referee_id' => $refereeId,
                        'referee' => $refereeName,
                        'home_shots' => $csvRow ? (int) $csvRow['HS'] : 0,
                        'away_shots' => $csvRow ? (int) $csvRow['AS'] : 0,
                        'home_corners' => $csvRow ? (int) $csvRow['HC'] : 0,
                        'away_corners' => $csvRow ? (int) $csvRow['AC'] : 0,
                        'home_fouls' => $csvRow ? (int) $csvRow['HF'] : 0,
                        'away_fouls' => $csvRow ? (int) $csvRow['AF'] : 0,
                        'home_saves' => $homeSaves,
                        'away_saves' => $awaySaves,
                        'home_scorers' => $this->scorerList($homeGoals, $playersByFplId),
                        'away_scorers' => $this->scorerList($awayGoals, $playersByFplId),
                    ]
                );
                $matchesImported++;

                MatchEvent::where('match_id', $match->id)->delete();
                if ($fixture['finished']) {
                    $eventsImported += $this->importMatchEvents($match, $home, $away, $statRows, $playersByFplId);
                }
            }

            $tournamentService->updateStandings($group);
            foreach (CompetitionTeam::where('competition_id', $competition->id)->get() as $compTeam) {
                Team::whereKey($compTeam->team_id)->update([
                    'played' => $compTeam->played,
                    'wins' => $compTeam->wins,
                    'draws' => $compTeam->draws,
                    'losses' => $compTeam->losses,
                    'goals_for' => $compTeam->goals_for,
                    'goals_against' => $compTeam->goals_against,
                    'points' => $compTeam->points,
                ]);
            }

            return [
                'teams' => count($teamsByFplId),
                'players' => count($playersByFplId),
                'matches' => $matchesImported,
                'finished' => collect($fixtures)->where('finished', true)->count(),
                'events' => $eventsImported,
                'stats' => $statsMatched,
                'competition' => $competition,
                'group' => $group,
            ];
        });

        $this->info("Imported {$summary['teams']} teams and {$summary['players']} players.");
        $this->info("Imported {$summary['matches']} fixtures ({$summary['finished']} finished with {$summary['stats']} match-stat rows and {$summary['events']} events).");
        $this->info('Standings updated for Group: ' . $summary['group']->name);

        return self::SUCCESS;
    }

    private function currentSeason(): string
    {
        $year = now()->month >= 7 ? now()->year : now()->year - 1;

        return $year . '-' . substr((string) ($year + 1), 2);
    }

    private function fetchSources(string $csvSeason): array
    {
        $http = Http::withHeaders(['User-Agent' => 'local-tournament-epl-importer/1.0'])->timeout(90);

        $bootstrapResponse = $http->acceptJson()->get('https://fantasy.premierleague.com/api/bootstrap-static/');
        $fixturesResponse = $http->acceptJson()->get('https://fantasy.premierleague.com/api/fixtures/');
        $csvResponse = $http->get("https://www.football-data.co.uk/mmz4281/{$csvSeason}/E0.csv");

        if (! $bootstrapResponse->successful() || ! $fixturesResponse->successful() || ! $csvResponse->successful()) {
            throw new RuntimeException('Could not download Premier League data from the upstream sources.');
        }

        $bootstrap = $bootstrapResponse->json();
        $fixtures = $fixturesResponse->json();
        if (! is_array($bootstrap) || ! isset($bootstrap['teams'], $bootstrap['elements']) || ! is_array($fixtures)) {
            throw new RuntimeException('The Premier League bootstrap or fixture response was not in the expected format.');
        }

        return [$bootstrap, $fixtures, $this->parseCsv($csvResponse->body())];
    }

    private function parseCsv(string $body): array
    {
        $body = ltrim($body, "\xEF\xBB\xBF");
        $lines = preg_split('/\r\n|\n|\r/', trim($body));
        if (! $lines || count($lines) < 2) {
            return [];
        }

        $headers = array_map('trim', str_getcsv(array_shift($lines)));
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $values = str_getcsv($line);
            $values = array_pad($values, count($headers), null);
            $rows[] = array_combine($headers, array_slice($values, 0, count($headers)));
        }

        return $rows;
    }

    private function positionMap(array $elementTypes): array
    {
        $map = [];
        $names = [
            'Goalkeeper' => 'GK',
            'Defender' => 'DEF',
            'Midfielder' => 'MID',
            'Forward' => 'FWD',
        ];

        foreach ($elementTypes as $type) {
            $map[$type['id']] = $names[$type['singular_name']] ?? 'MID';
        }

        return $map;
    }

    private function expandStat($statRows, string $identifier, string $side): array
    {
        $stat = $statRows->get($identifier);
        if (! $stat) {
            return [];
        }

        $elements = [];
        foreach ($stat[$side] ?? [] as $entry) {
            $count = (int) ($entry['value'] ?? 0);
            for ($i = 0; $i < $count; $i++) {
                $elements[] = $entry['element'] ?? null;
            }
        }

        return array_values(array_filter($elements));
    }

    private function statTotal($statRows, string $identifier, string $side): int
    {
        $stat = $statRows->get($identifier);

        return collect($stat[$side] ?? [])->sum(fn ($entry) => (int) ($entry['value'] ?? 0));
    }

    private function scorerList(array $elements, array $playersByFplId): ?string
    {
        $names = [];
        foreach ($elements as $elementId) {
            if (isset($playersByFplId[$elementId])) {
                $names[] = $playersByFplId[$elementId]->name;
            }
        }

        return $names ? implode(', ', $names) : null;
    }

    private function importMatchEvents(MatchModel $match, Team $home, Team $away, $statRows, array $playersByFplId): int
    {
        $created = 0;
        $teamSides = [['h', $home], ['a', $away]];

        foreach ($teamSides as [$side, $team]) {
            $goals = $this->expandStat($statRows, 'goals_scored', $side);
            $assists = $this->expandStat($statRows, 'assists', $side);

            foreach ($goals as $index => $elementId) {
                $player = $playersByFplId[$elementId] ?? null;
                if (! $player) {
                    continue;
                }

                $assistPlayer = isset($assists[$index]) ? ($playersByFplId[$assists[$index]] ?? null) : null;
                MatchEvent::create([
                    'match_id' => $match->id,
                    'team_id' => $team->id,
                    'player_id' => $player->id,
                    'assist_player_id' => $assistPlayer?->id,
                    'player_name' => $player->name,
                    'event_type' => 'goal',
                    'minute' => null,
                ]);
                $created++;
            }

            foreach (['yellow_cards' => 'yellow_card', 'red_cards' => 'red_card'] as $identifier => $eventType) {
                foreach ($this->expandStat($statRows, $identifier, $side) as $elementId) {
                    $player = $playersByFplId[$elementId] ?? null;
                    if (! $player) {
                        continue;
                    }

                    MatchEvent::create([
                        'match_id' => $match->id,
                        'team_id' => $team->id,
                        'player_id' => $player->id,
                        'player_name' => $player->name,
                        'event_type' => $eventType,
                        'minute' => null,
                    ]);
                    $created++;
                }
            }
        }

        return $created;
    }
}
