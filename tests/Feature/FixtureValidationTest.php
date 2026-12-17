<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Group;
use App\Models\MatchModel;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FixtureValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_cannot_create_a_fixture_where_a_team_plays_itself(): void
    {
        [$competition, , $homeTeam] = $this->createCompetitionWithTeams();

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->post(route('admin.fixtures.store'), $this->fixtureData(
                $competition,
                $homeTeam,
                $homeTeam
            ))
            ->assertSessionHasErrors('away_team_id');

        $this->assertDatabaseCount('matches', 0);
    }

    public function test_admin_cannot_create_a_fixture_with_a_team_from_another_competition(): void
    {
        [$competition, , $homeTeam] = $this->createCompetitionWithTeams();
        [, , $otherTeam] = $this->createCompetitionWithTeams('Other Competition', 'other-competition');

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->post(route('admin.fixtures.store'), $this->fixtureData(
                $competition,
                $homeTeam,
                $otherTeam
            ))
            ->assertSessionHasErrors('away_team_id');

        $this->assertDatabaseCount('matches', 0);
    }

    public function test_group_stage_fixture_requires_teams_from_the_same_group(): void
    {
        [$competition, , $homeTeam] = $this->createCompetitionWithTeams();
        $otherGroup = Group::create([
            'name' => 'Group B',
            'competition_id' => $competition->id,
        ]);
        $awayTeam = Team::create([
            'name' => 'Away FC',
            'group_id' => $otherGroup->id,
        ]);

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->post(route('admin.fixtures.store'), $this->fixtureData(
                $competition,
                $homeTeam,
                $awayTeam
            ))
            ->assertSessionHasErrors('away_team_id');

        $this->assertDatabaseCount('matches', 0);
    }

    public function test_admin_can_create_a_fixture_for_two_teams_in_the_same_group(): void
    {
        [$competition, , $homeTeam, $awayTeam] = $this->createCompetitionWithTeams();

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->post(route('admin.fixtures.store'), $this->fixtureData(
                $competition,
                $homeTeam,
                $awayTeam
            ))
            ->assertRedirect();

        $this->assertDatabaseHas('matches', [
            'home_team_id' => $homeTeam->id,
            'away_team_id' => $awayTeam->id,
            'competition_id' => $competition->id,
        ]);
    }

    public function test_admin_cannot_update_a_fixture_to_make_a_team_play_itself(): void
    {
        [$competition, , $homeTeam, $awayTeam] = $this->createCompetitionWithTeams();
        $match = MatchModel::create([
            'home_team_id' => $homeTeam->id,
            'away_team_id' => $awayTeam->id,
            'competition_id' => $competition->id,
            'match_date' => now()->addDay(),
            'stage' => 'group',
            'status' => 'upcoming',
        ]);
        $data = $this->fixtureData($competition, $homeTeam, $homeTeam);
        $data['status'] = 'upcoming';

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->put(route('admin.fixtures.update', $match->id), $data)
            ->assertSessionHasErrors('away_team_id');

        $this->assertDatabaseHas('matches', [
            'id' => $match->id,
            'home_team_id' => $homeTeam->id,
            'away_team_id' => $awayTeam->id,
        ]);
    }

    private function createCompetitionWithTeams(
        string $name = 'Test Competition',
        string $slug = 'test-competition'
    ): array {
        $competition = Competition::create([
            'name' => $name,
            'slug' => $slug,
            'type' => 'league',
            'is_active' => true,
        ]);
        $group = Group::create([
            'name' => 'Group A',
            'competition_id' => $competition->id,
        ]);
        $homeTeam = Team::create(['name' => 'Home FC', 'group_id' => $group->id]);
        $awayTeam = Team::create(['name' => 'Away FC', 'group_id' => $group->id]);

        return [$competition, $group, $homeTeam, $awayTeam];
    }

    private function fixtureData(
        Competition $competition,
        Team $homeTeam,
        Team $awayTeam
    ): array {
        return [
            'home_team_id' => $homeTeam->id,
            'away_team_id' => $awayTeam->id,
            'competition_id' => $competition->id,
            'match_date' => now()->addDay()->toDateTimeString(),
            'stage' => 'group',
        ];
    }
}
