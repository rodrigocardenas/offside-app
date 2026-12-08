<?php

namespace Tests\Feature\Questions;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Team;
use App\Models\TemplateQuestion;
use App\Services\QuestionEvaluationService;
use App\Traits\HandlesQuestions;
use Database\Seeders\NewVerifiableTemplatesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T46: 10 plantillas verificables nuevas, enrutado sin colisiones (nuevas + antiguas),
 * faltas recibidas y atribucion de autogoles. Datos en formato api-sports.
 */
class NewVerifiableTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private QuestionEvaluationService $service;

    private Group $group;

    private int $fixture = 990000;

    private const YES_NO = ['Sí', 'No'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['question_evaluation.gemini_fallback_enabled' => false]);
        Http::preventStrayRequests();

        $this->service = app(QuestionEvaluationService::class);
        $this->group = Group::factory()->create();
    }

    // ---- Helpers ------------------------------------------------------------

    private static function ev(int $time, string $type, string $team, string $player, ?string $detail): array
    {
        return ['time' => $time, 'type' => $type, 'team' => $team, 'player' => $player, 'assist' => null, 'detail' => $detail];
    }

    private static function goal(int $time, string $team, string $player = 'Player', string $detail = 'Normal Goal'): array
    {
        return self::ev($time, 'Goal', $team, $player, $detail);
    }

    private function match(int $home, int $away, ?array $events = [], ?array $teamStats = null): FootballMatch
    {
        return FootballMatch::create([
            'external_id' => ++$this->fixture,
            'home_team' => 'Arsenal',
            'away_team' => 'Liverpool',
            'date' => now()->subHours(3),
            'status' => 'Match Finished',
            'home_team_score' => $home,
            'away_team_score' => $away,
            'league' => 'PL',
            'events' => $events === null ? null : json_encode($events),
            'statistics' => json_encode(array_filter([
                'source' => 'API Football PRO',
                'api_verified' => true,
                'teams' => $teamStats,
            ], fn ($value) => $value !== null)),
        ]);
    }

    private function evaluate(FootballMatch $match, string $title, array $options): array
    {
        $question = Question::withoutEvents(fn () => Question::create([
            'title' => $title, 'type' => 'predictive', 'match_id' => $match->id, 'group_id' => $this->group->id,
            'points' => 300, 'available_until' => now()->subHours(3),
        ]));

        foreach ($options as $text) {
            QuestionOption::create(['question_id' => $question->id, 'text' => $text, 'is_correct' => false]);
        }

        $ids = $this->service->evaluateQuestion($question->fresh('options'), $match);

        return QuestionOption::whereIn('id', $ids)->orderBy('id')->pluck('text')->all();
    }

    // ---- Enrutado -----------------------------------------------------------

    public static function allActiveTemplates(): array
    {
        return [
            // Antiguas (TemplateQuestionSeeder, CreateNewQuestionTypesSeeder, T45)
            ['¿Cuál será el resultado del partido?', 'winner'],
            ['¿Cuál equipo tendrá más posesión en el partido?', 'possession'],
            ['¿Cuál equipo anotará el primer gol en el partido?', 'first_goal'],
            ['¿Cuál equipo recibirá más faltas en el partido?', 'fouls'],
            ['¿Cuál equipo recibirá más tarjetas amarillas en el partido?', 'yellow_cards'],
            ['¿Cuál equipo recibirá más tarjetas rojas en el partido?', 'red_cards'],
            ['¿Cuál equipo anotará un autogol?', 'own_goal'],
            ['¿Cuál equipo anotará un gol de penal?', 'penalty_goal'],
            ['¿Cuál equipo anotará el último gol del partido?', 'last_goal'],
            ['¿Habrá gol en los últimos 15 minutos del partido?', 'late_goal'],
            ['¿Habrá al menos un gol en el primer tiempo?', 'goal_before_halftime'],
            ['¿Cuál equipo tendrá más tiros al arco?', 'shots_on_target'],
            ['¿Cuántos goles de penal habrá en el partido?', 'penalty_count'],
            // Nuevas (T46)
            ['¿Marcarán ambos equipos?', 'both_score'],
            ['¿Habrá más de 2 goles en el partido?', 'goals_over_under'],
            ['¿Cuál será el marcador exacto?', 'exact_score'],
            ['¿Qué equipo tendrá más córners?', 'corners_more'],
            ['¿Habrá un penal fallado en el partido?', 'missed_penalty'],
            ['¿Se anulará algún gol por el VAR?', 'var_goal'],
            ['¿Cuántas tarjetas habrá en total?', 'total_cards'],
            ['¿Arsenal terminará sin recibir goles?', 'clean_sheet'],
            ['¿Real Madrid terminará sin recibir goles?', 'clean_sheet'],
            ['¿Algún jugador marcará doblete?', 'brace'],
            ['¿Habrá remontada?', 'comeback'],
        ];
    }

    #[DataProvider('allActiveTemplates')]
    public function test_every_active_template_routes_to_its_own_evaluator(string $text, string $evaluator): void
    {
        $this->assertSame($evaluator, $this->service->resolveEvaluator($text));
        $this->assertTrue($this->service->isVerifiableText($text), "{$text} must be verifiable");
    }

    public function test_seeder_is_idempotent_and_templates_route_without_collisions(): void
    {
        $this->seed(NewVerifiableTemplatesSeeder::class);
        $this->seed(NewVerifiableTemplatesSeeder::class);

        $templates = TemplateQuestion::where('type', 'predictive')->get();
        $this->assertCount(10, $templates);
        $this->assertTrue($templates->every(fn ($t) => $t->is_active === true));

        $evaluators = $templates->map(fn ($t) => $this->service->resolveEvaluator($t->text));
        $this->assertCount(10, $evaluators->unique(), 'each new template has its own evaluator');
        $this->assertTrue($templates->every(fn ($t) => $this->service->isVerifiableText($t->text)));
    }

    public function test_questions_created_from_the_new_templates_keep_their_options(): void
    {
        $this->seed(NewVerifiableTemplatesSeeder::class);
        Team::create(['name' => 'Arsenal', 'api_name' => 'Arsenal', 'external_id' => 'ars', 'is_featured' => true]);
        Team::create(['name' => 'Liverpool', 'api_name' => 'Liverpool', 'external_id' => 'liv']);
        $filler = new class
        {
            use HandlesQuestions;

            public function make($template, $match, $group)
            {
                return $this->createQuestionFromTemplate($template, $match, $group);
            }
        };

        $make = function (string $text) use ($filler) {
            $match = FootballMatch::create(['external_id' => ++$this->fixture, 'home_team' => 'Arsenal', 'away_team' => 'Liverpool', 'date' => now()->addDay(), 'status' => 'Not Started', 'league' => 'PL']);

            return $filler->make(TemplateQuestion::where('text', $text)->firstOrFail(), $match, $this->group)->load('options');
        };

        $brace = $make('¿Algún jugador marcará doblete?');
        $this->assertSame(self::YES_NO, $brace->options->pluck('text')->all(), '"jugador" no longer replaces Sí/No options');

        $cleanSheet = $make('¿{{home_team}} terminará sin recibir goles?');
        $this->assertSame('¿Arsenal terminará sin recibir goles?', $cleanSheet->title);

        $exact = $make('¿Cuál será el marcador exacto?');
        $this->assertContains('Arsenal 2-1 Liverpool', $exact->options->pluck('text')->all());
        $this->assertContains('Otro resultado', $exact->options->pluck('text')->all());
    }

    // ---- 1. Ambos marcan ------------------------------------------------------

    public function test_both_teams_score(): void
    {
        $q = '¿Marcarán ambos equipos?';
        $this->assertSame(['Sí'], $this->evaluate($this->match(1, 1), $q, self::YES_NO));
        $this->assertSame(['No'], $this->evaluate($this->match(2, 0), $q, self::YES_NO));
        $this->assertSame(['No'], $this->evaluate($this->match(0, 0), $q, self::YES_NO));
        $this->assertSame(['Sí'], $this->evaluate($this->match(1, 1, null), $q, self::YES_NO), 'score-based: no events needed');
    }

    // ---- 2. Mas de 2 goles ----------------------------------------------------

    public function test_more_than_two_goals(): void
    {
        $q = '¿Habrá más de 2 goles en el partido?';
        $options = ['Más de 2 goles', '2 goles o menos'];

        $this->assertSame(['Más de 2 goles'], $this->evaluate($this->match(2, 1), $q, $options));
        $this->assertSame(['2 goles o menos'], $this->evaluate($this->match(1, 1), $q, $options), 'exactly 2 goals');
        $this->assertSame(['2 goles o menos'], $this->evaluate($this->match(0, 0), $q, $options));
        $this->assertSame(['2 goles o menos'], $this->evaluate($this->match(1, 0, null), $q, $options), 'no events needed');
    }

    // ---- 3. Marcador exacto ---------------------------------------------------

    public function test_exact_score(): void
    {
        $q = '¿Cuál será el marcador exacto?';
        $options = array_merge(
            array_map(fn ($s) => "Arsenal {$s} Liverpool", NewVerifiableTemplatesSeeder::EXACT_SCORES),
            ['Otro resultado']
        );

        $this->assertSame(['Arsenal 2-1 Liverpool'], $this->evaluate($this->match(2, 1), $q, $options));
        $this->assertSame(['Arsenal 1-2 Liverpool'], $this->evaluate($this->match(1, 2), $q, $options), 'home-away order');
        $this->assertSame(['Arsenal 0-0 Liverpool'], $this->evaluate($this->match(0, 0), $q, $options));
        $this->assertSame(['Otro resultado'], $this->evaluate($this->match(3, 1), $q, $options));
    }

    // ---- 4. Mas corners -------------------------------------------------------

    public function test_more_corners(): void
    {
        $q = '¿Qué equipo tendrá más córners?';
        $options = ['Arsenal', 'Empate', 'Liverpool'];
        $stats = fn ($home, $away) => ['Arsenal' => ['team' => 'Arsenal', 'corner_kicks' => $home], 'Liverpool' => ['team' => 'Liverpool', 'corner_kicks' => $away]];

        $this->assertSame(['Arsenal'], $this->evaluate($this->match(0, 0, [], $stats(7, 2)), $q, $options));
        $this->assertSame(['Liverpool'], $this->evaluate($this->match(0, 0, [], $stats(2, 5)), $q, $options));
        $this->assertSame(['Empate'], $this->evaluate($this->match(0, 0, [], $stats(4, 4)), $q, $options));
        $this->assertSame(['Empate'], $this->evaluate($this->match(0, 0, [], $stats(null, null)), $q, $options), 'api-sports null = 0 corners');
        $this->assertSame([], $this->evaluate($this->match(0, 0, []), $q, $options), 'no statistics: not verified');
    }

    // ---- 5. Penal fallado -----------------------------------------------------

    public function test_missed_penalty(): void
    {
        $q = '¿Habrá un penal fallado en el partido?';

        $this->assertSame(['Sí'], $this->evaluate($this->match(0, 0, [self::goal(30, 'Arsenal', 'Saka', 'Missed Penalty')]), $q, self::YES_NO));
        $this->assertSame(['No'], $this->evaluate($this->match(1, 0, [self::goal(30, 'Arsenal', 'Saka', 'Penalty')]), $q, self::YES_NO), 'a scored penalty is not missed');
        $this->assertSame([], $this->evaluate($this->match(0, 0, null), $q, self::YES_NO), 'no events: not verified');
    }

    // ---- 6. VAR -------------------------------------------------------------------

    public function test_goal_disallowed_by_var(): void
    {
        $q = '¿Se anulará algún gol por el VAR?';

        $this->assertSame(['Sí'], $this->evaluate($this->match(0, 0, [self::ev(40, 'Var', 'Arsenal', 'Saka', 'Goal cancelled')]), $q, self::YES_NO));
        $this->assertSame(['Sí'], $this->evaluate($this->match(0, 0, [self::ev(40, 'Var', 'Arsenal', 'Saka', 'Goal Disallowed - offside')]), $q, self::YES_NO));
        $this->assertSame(['No'], $this->evaluate($this->match(1, 0, [self::ev(40, 'Var', 'Arsenal', 'Saka', 'Penalty confirmed'), self::goal(42, 'Arsenal', 'Saka', 'Penalty')]), $q, self::YES_NO));
        $this->assertSame([], $this->evaluate($this->match(0, 0, null), $q, self::YES_NO));
    }

    // ---- 7. Tarjetas en total -------------------------------------------------

    public function test_total_cards(): void
    {
        $q = '¿Cuántas tarjetas habrá en total?';
        $options = ['Menos de 2', 'De 2 a 4', 'Más de 4'];
        $cards = fn (int $n) => array_map(fn ($i) => self::ev(10 + $i, 'Card', $i % 2 ? 'Arsenal' : 'Liverpool', "P{$i}", 'Yellow Card'), range(1, $n));

        $this->assertSame(['Menos de 2'], $this->evaluate($this->match(0, 0, array_merge($cards(1), [self::goal(5, 'Arsenal')])), $q, $options));
        $this->assertSame(['De 2 a 4'], $this->evaluate($this->match(0, 0, $cards(2)), $q, $options), 'exactly 2');
        $this->assertSame(['De 2 a 4'], $this->evaluate($this->match(0, 0, $cards(4)), $q, $options), 'exactly 4');
        $this->assertSame(['Más de 4'], $this->evaluate($this->match(0, 0, $cards(5)), $q, $options));

        // Segunda amarilla: cada evento de la API cuenta 1 (amarilla + "Second Yellow card" = 2).
        $secondYellow = [self::ev(20, 'Card', 'Arsenal', 'Rice', 'Yellow Card'), self::ev(70, 'Card', 'Arsenal', 'Rice', 'Second Yellow card')];
        $this->assertSame(['De 2 a 4'], $this->evaluate($this->match(0, 0, $secondYellow), $q, $options));
        $this->assertSame(['Menos de 2'], $this->evaluate($this->match(0, 0, [self::goal(5, 'Arsenal')]), $q, $options), '0 cards');
    }

    // ---- 8. Porteria a cero ---------------------------------------------------

    public function test_home_team_clean_sheet(): void
    {
        $q = '¿Arsenal terminará sin recibir goles?';

        $this->assertSame(['Sí'], $this->evaluate($this->match(2, 0), $q, self::YES_NO));
        $this->assertSame(['No'], $this->evaluate($this->match(2, 1), $q, self::YES_NO));
        $this->assertSame(['Sí'], $this->evaluate($this->match(0, 0), $q, self::YES_NO), '0-0');
        // Equipo visitante en el texto: mira los goles del local.
        $this->assertSame(['Sí'], $this->evaluate($this->match(0, 2), '¿Liverpool terminará sin recibir goles?', self::YES_NO));
        $this->assertSame(['No'], $this->evaluate($this->match(1, 0), '¿Liverpool terminará sin recibir goles?', self::YES_NO));
    }

    // ---- 9. Doblete -----------------------------------------------------------

    public function test_brace(): void
    {
        $q = '¿Algún jugador marcará doblete?';

        $this->assertSame(['Sí'], $this->evaluate($this->match(2, 0, [
            self::goal(10, 'Arsenal', 'Saka'), self::goal(60, 'Arsenal', 'Saka', 'Penalty'),
        ]), $q, self::YES_NO), 'a penalty counts');

        $this->assertSame(['No'], $this->evaluate($this->match(2, 1, [
            self::goal(10, 'Arsenal', 'Saka'), self::goal(30, 'Arsenal', 'Saka', 'Missed Penalty'),
            self::goal(50, 'Liverpool', 'Salah'), self::goal(70, 'Arsenal', 'Rice'),
        ]), $q, self::YES_NO), 'a missed penalty does not count');

        $this->assertSame(['No'], $this->evaluate($this->match(1, 1, [
            self::goal(10, 'Liverpool', 'Konate'), self::goal(80, 'Liverpool', 'Konate', 'Own Goal'),
        ]), $q, self::YES_NO), 'an own goal does not complete a brace');

        $this->assertSame([], $this->evaluate($this->match(2, 0, null), $q, self::YES_NO), 'no events: not verified');
    }

    // ---- 10. Remontada ----------------------------------------------------------

    public function test_comeback(): void
    {
        $q = '¿Habrá remontada?';

        $this->assertSame(['Sí'], $this->evaluate($this->match(2, 1, [
            self::goal(20, 'Liverpool'), self::goal(60, 'Arsenal'), self::goal(80, 'Arsenal'),
        ]), $q, self::YES_NO), 'losing at HT, wins');

        $this->assertSame(['Sí'], $this->evaluate($this->match(1, 1, [
            self::goal(20, 'Liverpool'), self::goal(88, 'Arsenal'),
        ]), $q, self::YES_NO), 'losing at HT, draws');

        $this->assertSame(['No'], $this->evaluate($this->match(2, 1, [
            self::goal(10, 'Arsenal'), self::goal(30, 'Liverpool'), self::goal(70, 'Arsenal'),
        ]), $q, self::YES_NO), 'draw at half time -> No');

        $this->assertSame(['No'], $this->evaluate($this->match(1, 0, [self::goal(10, 'Arsenal')]), $q, self::YES_NO));
        $this->assertSame(['No'], $this->evaluate($this->match(0, 0, null), $q, self::YES_NO), '0-0 needs no events');

        // Autogol de un jugador del Arsenal al 40' (cuenta para Liverpool) y remontada del Arsenal.
        $this->assertSame(['Sí'], $this->evaluate($this->match(2, 1, [
            self::goal(40, 'Arsenal', 'White', 'Own Goal'), self::goal(55, 'Arsenal', 'Saka'), self::goal(75, 'Arsenal', 'Havertz'),
        ]), $q, self::YES_NO), 'own goal attributed to the rival');

        $this->assertSame([], $this->evaluate($this->match(2, 1, [self::goal(20, 'Liverpool')]), $q, self::YES_NO), 'events do not match the score: not verified');
    }

    // ---- Hallazgos de T45 -----------------------------------------------------

    public function test_fouls_received_are_the_fouls_committed_by_the_rival(): void
    {
        $stats = ['Arsenal' => ['team' => 'Arsenal', 'fouls' => 9], 'Liverpool' => ['team' => 'Liverpool', 'fouls' => 12]];
        $options = ['Arsenal', 'Liverpool', 'Ninguno'];
        $events = [self::goal(10, 'Arsenal')];

        $this->assertSame(['Arsenal'], $this->evaluate($this->match(1, 0, $events, $stats), '¿Cuál equipo recibirá más faltas en el partido?', $options));
        $this->assertSame(['Liverpool'], $this->evaluate($this->match(1, 0, $events, $stats), '¿Cuál equipo cometerá más faltas en el partido?', $options));

        $even = ['Arsenal' => ['team' => 'Arsenal', 'fouls' => 10], 'Liverpool' => ['team' => 'Liverpool', 'fouls' => 10]];
        $this->assertSame(['Ninguno'], $this->evaluate($this->match(1, 0, $events, $even), '¿Cuál equipo recibirá más faltas en el partido?', $options));
    }

    public function test_own_goals_count_for_the_rival_in_first_and_last_goal(): void
    {
        $options = ['Arsenal', 'Liverpool', 'Ninguno'];

        // 5' autogol de Konate (Liverpool) -> gol del Arsenal; 60' Salah.
        $first = $this->match(1, 1, [self::goal(5, 'Liverpool', 'Konate', 'Own Goal'), self::goal(60, 'Liverpool', 'Salah')]);
        $this->assertSame(['Arsenal'], $this->evaluate($first, '¿Cuál equipo anotará el primer gol en el partido?', $options));

        // 10' Saka; 85' autogol de White (Arsenal) -> gol del Liverpool.
        $last = $this->match(1, 1, [self::goal(10, 'Arsenal', 'Saka'), self::goal(85, 'Arsenal', 'White', 'Own Goal')]);
        $this->assertSame(['Liverpool'], $this->evaluate($last, '¿Cuál equipo anotará el último gol del partido?', $options));

        // "¿Cuál equipo anotará un autogol?" sigue siendo el equipo del jugador.
        $this->assertSame(['Arsenal'], $this->evaluate($last, '¿Cuál equipo anotará un autogol?', $options));
    }
}
