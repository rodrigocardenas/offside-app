<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Support\TeamResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * app:update-football-data must create national teams as type 'national' when
 * importing national-team competitions (World Cup, Copa America...), and clubs as 'club'.
 * No real HTTP: api-sports.io is faked.
 */
class UpdateFootballDataTeamTypeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        TeamResolver::resetCache();
        config(['services.football.key' => 'test-key']);
        Http::preventStrayRequests();
    }

    private function fakeFixtures(array $home, array $away, int $fixtureId = 9001): void
    {
        Http::fake([
            'https://v3.football.api-sports.io/fixtures*' => Http::response([
                'response' => [[
                    'fixture' => ['id' => $fixtureId, 'date' => now()->addDay()->toIso8601String(), 'status' => ['short' => 'NS']],
                    'league' => ['round' => 'Group Stage - 1'],
                    'teams' => ['home' => $home, 'away' => $away],
                    'goals' => ['home' => null, 'away' => null],
                ]],
            ], 200),
        ]);
    }

    public function test_world_cup_import_creates_national_teams(): void
    {
        $this->fakeFixtures(['id' => 26, 'name' => 'Argentina'], ['id' => 1531, 'name' => 'South Africa']);

        $this->artisan('app:update-football-data', ['league' => 'world-cup'])->assertExitCode(0);

        $this->assertSame('national', Team::where('name', 'Argentina')->value('type'));
        $this->assertSame('national', Team::where('name', 'South Africa')->value('type'));
    }

    public function test_club_competition_import_creates_clubs(): void
    {
        $this->fakeFixtures(['id' => 541, 'name' => 'Real Madrid'], ['id' => 529, 'name' => 'Barcelona']);

        $this->artisan('app:update-football-data', ['league' => 'la-liga'])->assertExitCode(0);

        $this->assertSame('club', Team::where('name', 'Real Madrid')->value('type'));
        $this->assertSame('club', Team::where('name', 'Barcelona')->value('type'));
    }

    public function test_existing_same_api_team_stored_as_club_is_fixed_in_national_competition(): void
    {
        // Same API id and exact name, saved with the column default 'club': clearly wrong.
        Team::create(['name' => 'Argentina', 'api_name' => 'Argentina', 'external_id' => '26', 'type' => 'club']);
        $this->fakeFixtures(['id' => 26, 'name' => 'Argentina'], ['id' => 1531, 'name' => 'South Africa']);

        $this->artisan('app:update-football-data', ['league' => 'world-cup'])->assertExitCode(0);

        $this->assertSame('national', Team::where('name', 'Argentina')->value('type'));
        $this->assertSame(1, Team::where('name', 'Argentina')->count());
    }

    public function test_existing_team_with_different_api_id_keeps_its_type(): void
    {
        // Same name but a different API id: not clearly the same team, do not touch it.
        Team::create(['name' => 'Argentina', 'api_name' => 'Argentina', 'external_id' => 'local-arg', 'type' => 'club']);
        $this->fakeFixtures(['id' => 26, 'name' => 'Argentina'], ['id' => 1531, 'name' => 'South Africa']);

        $this->artisan('app:update-football-data', ['league' => 'world-cup'])->assertExitCode(0);

        $this->assertSame('club', Team::where('name', 'Argentina')->value('type'));
    }

    public function test_club_competition_never_changes_existing_team_type(): void
    {
        Team::create(['name' => 'Real Madrid', 'api_name' => 'Real Madrid', 'external_id' => '541', 'type' => 'club']);
        Team::create(['name' => 'Chile', 'api_name' => 'Chile', 'external_id' => '2383', 'type' => 'national']);
        $this->fakeFixtures(['id' => 541, 'name' => 'Real Madrid'], ['id' => 2383, 'name' => 'Chile']);

        $this->artisan('app:update-football-data', ['league' => 'la-liga'])->assertExitCode(0);

        $this->assertSame('club', Team::where('name', 'Real Madrid')->value('type'));
        $this->assertSame('national', Team::where('name', 'Chile')->value('type'));
    }
}
