<?php

namespace Tests\Feature\Football;

use App\Models\Competition;
use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\Team;
use App\Services\Features\FeaturedMatchService;
use App\Support\TeamResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * T44: importacion fiable de partidos (api-sports.io falseado), destacados y auditoria.
 */
class FootballImportMappingTest extends TestCase
{
    use RefreshDatabase;

    private int $fixtureSeq = 7000;

    protected function setUp(): void
    {
        parent::setUp();

        TeamResolver::resetCache();
        config(['services.football.key' => 'test-key']);
        Http::preventStrayRequests();
    }

    // ---- Helpers ------------------------------------------------------------

    private function fixture(array $home, array $away, string $round = 'Regular Season - 15', ?string $date = null): array
    {
        return [
            'fixture' => ['id' => ++$this->fixtureSeq, 'date' => $date ?? now()->addDays(2)->toIso8601String(), 'status' => ['short' => 'NS']],
            'league' => ['round' => $round],
            'teams' => ['home' => $home, 'away' => $away],
            'goals' => ['home' => null, 'away' => null],
        ];
    }

    private function fakeFixtures(array $fixtures): void
    {
        Http::fake(['https://v3.football.api-sports.io/fixtures*' => Http::response(['response' => $fixtures], 200)]);
    }

    private function team(string $name, array $attributes = []): Team
    {
        static $seq = 0;
        $seq++;

        return Team::create(array_merge([
            'name' => $name,
            'api_name' => $name,
            'external_id' => "local-{$seq}",
            'type' => 'club',
        ], $attributes));
    }

    private function import(string $league = 'la-liga'): void
    {
        $this->artisan('app:update-football-data', ['league' => $league])->assertExitCode(0);
    }

    // ---- Resolucion de equipos ---------------------------------------------

    public function test_team_is_resolved_by_api_sports_id_even_with_another_name(): void
    {
        $milan = $this->team('AC Milan', ['api_name' => 'Milan', 'api_sports_id' => 489, 'external_id' => '209']);
        $this->fakeFixtures([$this->fixture(['id' => 489, 'name' => 'AC Milan'], ['id' => 505, 'name' => 'Inter'])]);

        $this->import('serie-a');

        $match = FootballMatch::firstOrFail();
        $this->assertSame($milan->id, $match->home_team_id);
        $this->assertSame('Milan', $match->home_team);
        $this->assertSame(1, Team::where('api_sports_id', 489)->count());
        $this->assertSame('209', $milan->fresh()->external_id, 'external_id is never touched');
    }

    public function test_exact_name_match_stores_the_api_sports_id(): void
    {
        $madrid = $this->team('Real Madrid');
        $this->fakeFixtures([$this->fixture(['id' => 541, 'name' => 'Real Madrid'], ['id' => 529, 'name' => 'Barcelona'])]);

        $this->import();

        $this->assertSame(541, $madrid->fresh()->api_sports_id);
        $this->assertSame($madrid->id, FootballMatch::firstOrFail()->home_team_id);
    }

    public function test_unknown_team_is_created_and_never_fuzzy_assigned(): void
    {
        $milan = $this->team('AC Milan', ['api_sports_id' => 489]);
        $betis = $this->team('Real Betis');
        $this->fakeFixtures([$this->fixture(
            ['id' => 531, 'name' => 'Malaga', 'logo' => 'https://media.api-sports.io/football/teams/531.png'],
            ['id' => 116, 'name' => 'Lens']
        )]);

        $this->import();

        $malaga = Team::where('api_sports_id', 531)->firstOrFail();
        $this->assertSame('Malaga', $malaga->name);
        $this->assertSame('Malaga', $malaga->api_name);
        $this->assertSame('https://media.api-sports.io/football/teams/531.png', $malaga->crest_url);
        $this->assertSame('club', $malaga->type);
        $this->assertNotSame($milan->id, $malaga->id);
        $this->assertSame(116, Team::where('name', 'Lens')->value('api_sports_id'));
        $this->assertNull($betis->fresh()->api_sports_id);

        $match = FootballMatch::firstOrFail();
        $this->assertSame([$malaga->id, 'Malaga'], [$match->home_team_id, $match->home_team]);
    }

    public function test_same_name_with_another_api_id_is_a_different_team(): void
    {
        $other = $this->team('Barcelona', ['api_sports_id' => 1131]); // Barcelona SC (Ecuador)
        $this->fakeFixtures([$this->fixture(['id' => 541, 'name' => 'Real Madrid'], ['id' => 529, 'name' => 'Barcelona'])]);

        $this->import();

        $created = Team::where('api_sports_id', 529)->firstOrFail();
        $this->assertNotSame($other->id, $created->id);
        $this->assertSame($created->id, FootballMatch::firstOrFail()->away_team_id);
    }

    public function test_duplicates_by_exact_name_prefer_the_featured_team(): void
    {
        $this->team('Bayern Munich');
        $featured = $this->team('Bayern Munich', ['is_featured' => true]);
        $this->fakeFixtures([$this->fixture(['id' => 157, 'name' => 'Bayern Munich'], ['id' => 541, 'name' => 'Real Madrid'], 'League Stage - 6')]);

        $this->import('champions-league');

        $this->assertSame($featured->id, FootballMatch::firstOrFail()->home_team_id);
        $this->assertSame(157, $featured->fresh()->api_sports_id);
    }

    // ---- Partido: ids, liga y competicion ---------------------------------

    public function test_match_gets_team_ids_league_competition_and_round(): void
    {
        $laliga = Competition::create(['name' => 'La Liga', 'type' => 'laliga', 'logo' => 'x.png']);
        $this->fakeFixtures([$this->fixture(['id' => 541, 'name' => 'Real Madrid'], ['id' => 546, 'name' => 'Getafe'], 'Regular Season - 15')]);

        $this->import();

        $match = FootballMatch::firstOrFail();
        $this->assertSame(Team::where('api_sports_id', 541)->value('id'), $match->home_team_id);
        $this->assertSame(Team::where('api_sports_id', 546)->value('id'), $match->away_team_id);
        $this->assertSame('PD', $match->league);
        $this->assertSame($laliga->id, $match->competition_id);
        $this->assertSame('15', $match->matchday);
        $this->assertSame('Regular Season - 15', $match->stage);
        $this->assertSame('Real Madrid', $match->homeTeam->name);
    }

    public function test_friendlies_use_api_league_10_and_national_teams(): void
    {
        $this->fakeFixtures([$this->fixture(['id' => 9, 'name' => 'Spain'], ['id' => 2, 'name' => 'France'], 'Friendlies 1')]);

        $this->import('friendlies');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/fixtures') && $request['league'] == 10);
        $this->assertSame('FR', FootballMatch::firstOrFail()->league);
        $this->assertSame('national', Team::where('api_sports_id', 9)->value('type'));
    }

    public function test_unknown_competition_code_fails_instead_of_importing_the_premier_league(): void
    {
        Http::fake();

        $this->artisan('app:update-football-data', ['league' => 'bundesliga'])->assertExitCode(1);

        Http::assertNothingSent();
        $this->assertSame(0, FootballMatch::count());
    }

    // ---- Destacados ---------------------------------------------------------

    public function test_import_marks_barcelona_vs_manchester_city_as_featured_but_not_a_normal_match(): void
    {
        $this->team('Barcelona', ['is_featured' => true]);
        $this->team('Manchester City', ['is_featured' => true]);
        $this->team('Real Madrid', ['is_featured' => true]);
        $this->fakeFixtures([
            $this->fixture(['id' => 529, 'name' => 'Barcelona'], ['id' => 50, 'name' => 'Manchester City'], 'League Stage - 6'),
            $this->fixture(['id' => 541, 'name' => 'Real Madrid'], ['id' => 1000, 'name' => 'Qarabag'], 'League Stage - 6'),
        ]);

        $this->import('champions-league');

        $this->assertTrue(FootballMatch::where('home_team', 'Barcelona')->value('is_featured'));
        $this->assertFalse(FootballMatch::where('home_team', 'Real Madrid')->value('is_featured'), 'One big team is no longer enough');
    }

    public function test_featured_criteria(): void
    {
        $service = app(FeaturedMatchService::class);
        $make = fn (string $home, string $away, array $attrs = []) => FootballMatch::create(array_merge([
            'home_team' => $home, 'away_team' => $away, 'date' => now()->addDay(), 'status' => 'Not Started', 'league' => 'PD',
        ], $attrs));

        $derby = $make('Sevilla', 'Real Betis');
        $atleti = $make('Atletico de Madrid', 'Real Madrid');
        $knockout = $make('Club Brugge', 'Benfica', ['league' => 'CL', 'stage' => 'Round of 16']);
        $leagueStage = $make('Club Brugge', 'Benfica', ['league' => 'CL', 'stage' => 'League Stage - 3']);
        $worldCup = $make('Spain', 'Japan', ['league' => 'WC']);
        $normal = $make('Getafe', 'Alaves');

        $service->updateFeaturedMatches();

        $this->assertTrue($derby->fresh()->is_featured, 'derbi de la lista');
        $this->assertTrue($atleti->fresh()->is_featured, 'clasico con variante de nombre');
        $this->assertTrue($knockout->fresh()->is_featured, 'eliminatoria de Champions');
        $this->assertFalse($leagueStage->fresh()->is_featured, 'fase de liga de Champions');
        $this->assertTrue($worldCup->fresh()->is_featured, 'el Mundial sigue destacado');
        $this->assertFalse($normal->fresh()->is_featured);
    }

    public function test_featured_uses_team_ids_when_present(): void
    {
        $barca = $this->team('FC Barcelona', ['api_name' => 'Barcelona', 'is_featured' => true]);
        $city = $this->team('Manchester City', ['is_featured' => true]);
        // Stale names in the match row; the ids are the truth.
        $match = FootballMatch::create([
            'home_team' => 'Sweden', 'away_team' => 'Unknown', 'home_team_id' => $barca->id, 'away_team_id' => $city->id,
            'date' => now()->addDay(), 'status' => 'Not Started', 'league' => 'CL', 'stage' => 'League Stage - 6',
        ]);

        app(FeaturedMatchService::class)->updateFeaturedMatches();

        $this->assertTrue($match->fresh()->is_featured);
    }

    public function test_featured_match_promotes_its_open_predictive_questions(): void
    {
        $this->team('Barcelona', ['is_featured' => true]);
        $this->team('Manchester City', ['is_featured' => true]);
        $match = FootballMatch::create([
            'home_team' => 'Barcelona', 'away_team' => 'Manchester City', 'date' => now()->addDay(), 'status' => 'Not Started', 'league' => 'CL',
        ]);
        $group = Group::factory()->create();
        $worldCupGroup = Group::factory()->create(['is_world_cup' => true]);

        $open = Question::create(['title' => 'Q1', 'type' => 'predictive', 'group_id' => $group->id, 'match_id' => $match->id, 'points' => 300, 'is_featured' => false, 'available_until' => now()->addDay()]);
        $closed = Question::withoutEvents(fn () => Question::create(['title' => 'Q2', 'type' => 'predictive', 'group_id' => Group::factory()->create()->id, 'match_id' => $match->id, 'points' => 300, 'is_featured' => false, 'available_until' => now()->subHour()]));
        $worldCup = Question::withoutEvents(fn () => Question::create(['title' => 'Q3', 'type' => 'predictive', 'group_id' => $worldCupGroup->id, 'match_id' => $match->id, 'points' => 300, 'is_featured' => false, 'available_until' => now()->addDay()]));

        app(FeaturedMatchService::class)->updateFeaturedMatches();

        $this->assertTrue($match->fresh()->is_featured);
        $this->assertSame([600, true], [(int) $open->fresh()->points, $open->fresh()->is_featured]);
        $this->assertSame(300, (int) $closed->fresh()->points, 'closed questions are not touched');
        $this->assertSame(300, (int) $worldCup->fresh()->points, 'World Cup groups keep their fixed points');
    }

    // ---- Auditoria ----------------------------------------------------------

    private function fakeApiTeams(): void
    {
        $teams = fn (array $rows) => Http::response(['response' => array_map(fn ($r) => ['team' => ['id' => $r[0], 'name' => $r[1]]], $rows)], 200);

        Http::fake([
            'https://v3.football.api-sports.io/teams?league=140*' => $teams([[541, 'Real Madrid'], [529, 'Barcelona'], [531, 'Malaga']]),
            'https://v3.football.api-sports.io/teams?league=39*' => $teams([[50, 'Manchester City']]),
            'https://v3.football.api-sports.io/teams?league=2*' => $teams([[489, 'AC Milan'], [157, 'Bayern Munich']]),
            'https://v3.football.api-sports.io/teams?league=135*' => $teams([]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditScenario(): array
    {
        $madrid = $this->team('Real Madrid');                                          // unique exact -> assignable
        $milan = $this->team('AC Milan', ['api_name' => 'Sweden', 'api_sports_id' => 489]); // suspicious api_name
        $bayernA = $this->team('Bayern Munich', ['is_featured' => true]);              // duplicates
        $bayernB = $this->team('FC Bayern', ['api_name' => 'Bayern Munich']);

        $noQuestions = FootballMatch::create(['home_team' => 'Real Madrid', 'away_team' => 'Sweden', 'date' => now()->addDay(), 'status' => 'Not Started', 'league' => 'CL']);
        $withQuestions = FootballMatch::create(['home_team' => 'Real Madrid', 'away_team' => 'Sweden', 'date' => now()->addDays(2), 'status' => 'Not Started', 'league' => 'CL']);
        Question::create(['title' => 'Q', 'type' => 'predictive', 'group_id' => Group::factory()->create()->id, 'match_id' => $withQuestions->id, 'points' => 300, 'available_until' => now()->addDays(2)]);
        $unknown = FootballMatch::create(['home_team' => 'Nobody FC', 'away_team' => 'Real Madrid', 'date' => now()->addDays(3), 'status' => 'Not Started', 'league' => 'PD']);

        return compact('madrid', 'milan', 'bayernA', 'bayernB', 'noQuestions', 'withQuestions', 'unknown');
    }

    public function test_audit_report_mode_writes_nothing(): void
    {
        $this->fakeApiTeams();
        $s = $this->auditScenario();
        $teamsBefore = Team::orderBy('id')->get()->toArray();
        $matchesBefore = FootballMatch::orderBy('id')->get()->toArray();

        $this->artisan('teams:audit-api-mapping')
            ->expectsOutputToContain('Modo informe')
            ->expectsOutputToContain('asignables): 1')
            ->expectsOutputToContain('propuesta de merge, no se aplica): 1')
            ->expectsOutputToContain('api_name sospechosos (no coincide con el nombre API de su id): 1')
            ->expectsOutputToContain('no casa con ningun equipo (o con varios): 1')
            ->assertExitCode(0);

        $this->assertSame($teamsBefore, Team::orderBy('id')->get()->toArray());
        $this->assertSame($matchesBefore, FootballMatch::orderBy('id')->get()->toArray());
        Http::assertSentCount(4);
    }

    public function test_audit_apply_only_makes_safe_changes(): void
    {
        $this->fakeApiTeams();
        $s = $this->auditScenario();

        $this->artisan('teams:audit-api-mapping', ['--apply' => true])->assertExitCode(0);

        $this->assertSame(541, $s['madrid']->fresh()->api_sports_id, 'unique exact match gets its id');
        $this->assertNull($s['bayernA']->fresh()->api_sports_id, 'duplicates are only proposed');
        $this->assertNull($s['bayernB']->fresh()->api_sports_id);
        $this->assertModelExists($s['bayernB']);
        $this->assertSame('Sweden', $s['milan']->fresh()->api_name, 'suspicious api_name is only reported');

        $fixed = $s['noQuestions']->fresh();
        $this->assertSame([$s['madrid']->id, $s['milan']->id], [$fixed->home_team_id, $fixed->away_team_id]);

        $untouched = $s['withQuestions']->fresh();
        $this->assertSame([null, null], [$untouched->home_team_id, $untouched->away_team_id], 'matches with questions are not touched');
        $this->assertNull($s['unknown']->fresh()->home_team_id);
    }

    public function test_competition_resolves_production_serie_a_alias_and_league_code_fallback(): void
    {
        $serieA = Competition::create(['name' => 'Serie A', 'type' => 'seria-a', 'logo' => 'x.png']);
        $this->assertSame($serieA->id, \App\Console\Commands\UpdateFootballData::resolveCompetition('SA')?->id);
        $this->assertNull(\App\Console\Commands\UpdateFootballData::resolveCompetition('XX'));
    }
}
