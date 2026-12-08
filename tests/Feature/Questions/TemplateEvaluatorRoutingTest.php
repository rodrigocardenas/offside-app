<?php

namespace Tests\Feature\Questions;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Services\QuestionEvaluationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T45: cada plantilla predictiva cae en su evaluador y, con un partido en formato api-sports
 * (events de /fixtures/events y statistics de /fixtures/statistics), da la opcion correcta.
 *
 * Partido: Arsenal 3-1 Liverpool
 *   10' Gol Arsenal (Normal Goal)         30' Amarilla Liverpool
 *   35' Gol Liverpool (Penalty)           50' Penal fallado Arsenal (Missed Penalty)
 *   60' Amarilla Arsenal                  62' Amarilla Liverpool      70' Roja Liverpool
 *   80' Autogol de Liverpool (Own Goal)   88' Gol Arsenal (Normal Goal)
 *   Posesion 58/42, faltas 9/12, tiros a puerta 6/3.
 */
class TemplateEvaluatorRoutingTest extends TestCase
{
    use RefreshDatabase;

    private QuestionEvaluationService $service;

    private FootballMatch $match;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        config(['question_evaluation.gemini_fallback_enabled' => false]);
        Http::preventStrayRequests();

        $this->service = app(QuestionEvaluationService::class);
        $this->group = Group::factory()->create();

        $event = fn (int $time, string $type, string $team, string $player, ?string $detail) => [
            'time' => $time, 'type' => $type, 'team' => $team, 'player' => $player, 'assist' => null, 'detail' => $detail,
        ];

        $this->match = FootballMatch::create([
            'external_id' => 880001,
            'home_team' => 'Arsenal',
            'away_team' => 'Liverpool',
            'date' => now()->subHours(3),
            'status' => 'Match Finished',
            'home_team_score' => 3,
            'away_team_score' => 1,
            'league' => 'PL',
            'events' => json_encode([
                $event(10, 'Goal', 'Arsenal', 'Saka', 'Normal Goal'),
                $event(30, 'Card', 'Liverpool', 'Mac Allister', 'Yellow Card'),
                $event(35, 'Goal', 'Liverpool', 'Salah', 'Penalty'),
                $event(50, 'Goal', 'Arsenal', 'Odegaard', 'Missed Penalty'),
                $event(60, 'Card', 'Arsenal', 'Rice', 'Yellow Card'),
                $event(62, 'Card', 'Liverpool', 'Szoboszlai', 'Yellow Card'),
                $event(70, 'Card', 'Liverpool', 'Van Dijk', 'Red Card'),
                $event(75, 'subst', 'Arsenal', 'Trossard', 'Substitution 1'),
                $event(80, 'Goal', 'Liverpool', 'Konate', 'Own Goal'),
                $event(88, 'Goal', 'Arsenal', 'Martinelli', 'Normal Goal'),
            ]),
            'statistics' => json_encode([
                'source' => 'API Football PRO',
                'api_verified' => true,
                'teams' => [
                    'Arsenal' => ['possession' => '58%', 'fouls' => 9, 'shots_on_target' => 6, 'corner_kicks' => 7, 'yellow_cards' => 1, 'red_cards' => 0],
                    'Liverpool' => ['possession' => '42%', 'fouls' => 12, 'shots_on_target' => 3, 'corner_kicks' => 2, 'yellow_cards' => 2, 'red_cards' => 1],
                ],
            ]),
        ]);
    }

    private function evaluate(string $title, array $options, ?FootballMatch $match = null): array
    {
        $match ??= $this->match;
        // Sin eventos del modelo: varias preguntas del mismo partido/grupo (la guarda anti-duplicados no aplica aqui).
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

    /**
     * Plantillas activas (TemplateQuestionSeeder + CreateNewQuestionTypesSeeder + recuento de penales):
     * texto, evaluador esperado, opciones (ya sustituidas) y opciones correctas.
     */
    public static function templates(): array
    {
        $teams = ['Arsenal', 'Liverpool', 'Ninguno'];

        return [
            'resultado' => ['¿Cuál será el resultado del partido?', 'winner', ['Victoria Arsenal', 'Victoria Liverpool', 'Empate'], ['Victoria Arsenal']],
            'posesion' => ['¿Cuál equipo tendrá más posesión en el partido?', 'possession', ['Arsenal', 'Liverpool'], ['Arsenal']],
            'primer gol' => ['¿Cuál equipo anotará el primer gol en el partido?', 'first_goal', $teams, ['Arsenal']],
            // T46: recibe mas faltas el equipo cuyo RIVAL comete mas (Liverpool comete 12, Arsenal 9).
            'faltas' => ['¿Cuál equipo recibirá más faltas en el partido?', 'fouls', $teams, ['Arsenal']],
            'amarillas' => ['¿Cuál equipo recibirá más tarjetas amarillas en el partido?', 'yellow_cards', $teams, ['Liverpool']],
            'rojas' => ['¿Cuál equipo recibirá más tarjetas rojas en el partido?', 'red_cards', $teams, ['Liverpool']],
            'autogol' => ['¿Cuál equipo anotará un autogol?', 'own_goal', $teams, ['Liverpool']],
            'gol de penal' => ['¿Cuál equipo anotará un gol de penal?', 'penalty_goal', $teams, ['Liverpool']],
            'ultimo gol' => ['¿Cuál equipo anotará el último gol del partido?', 'last_goal', $teams, ['Arsenal']],
            'ultimos 15' => ['¿Habrá gol en los últimos 15 minutos del partido?', 'late_goal', ['Sí, habrá gol', 'No, no habrá gol'], ['Sí, habrá gol']],
            'primer tiempo' => ['¿Habrá al menos un gol en el primer tiempo?', 'goal_before_halftime', ['Sí, habrá gol', 'No, no habrá gol'], ['Sí, habrá gol']],
            'tiros al arco' => ['¿Cuál equipo tendrá más tiros al arco?', 'shots_on_target', ['Arsenal', 'Liverpool', 'Igual cantidad'], ['Arsenal']],
            'cuantos penales' => ['¿Cuántos goles de penal habrá en el partido?', 'penalty_count', ['Ninguno', '1', '2 o más'], ['1']],
        ];
    }

    #[DataProvider('templates')]
    public function test_each_active_template_routes_to_its_evaluator_and_gets_the_right_option(string $text, string $evaluator, array $options, array $expected): void
    {
        $this->assertSame($evaluator, $this->service->resolveEvaluator($text));
        $this->assertTrue($this->service->isVerifiableText($text));
        $this->assertSame($expected, $this->evaluate($text, $options));
    }

    public function test_late_goal_wording_with_minutes_does_not_fall_into_goal_before_minute(): void
    {
        $text = '¿Se marcará algún gol en los últimos 15 minutos antes del final?';

        $this->assertSame('late_goal', $this->service->resolveEvaluator($text));
        $this->assertSame('goal_before_minute', $this->service->resolveEvaluator('¿Habrá gol antes del minuto 15?'));
        $this->assertSame('goal_before_minute', $this->service->resolveEvaluator('¿Habrá gol en los primeros 15 minutos?'));
        $this->assertSame(['Sí'], $this->evaluate($text, ['Sí', 'No']));
    }

    public function test_late_goal_no_when_no_goal_after_minute_75(): void
    {
        $match = $this->match->replicate(['external_id']);
        $match->external_id = 880002;
        $match->events = json_encode([['time' => 20, 'type' => 'Goal', 'team' => 'Arsenal', 'player' => 'Saka', 'detail' => 'Normal Goal']]);
        $match->save();

        $this->assertSame(['No, no habrá gol'], $this->evaluate('¿Habrá gol en los últimos 15 minutos del partido?', ['Sí, habrá gol', 'No, no habrá gol'], $match));
    }

    public function test_penalty_count_ignores_missed_penalties_and_needs_events(): void
    {
        $match = $this->match->replicate(['external_id']);
        $match->external_id = 880003;
        $match->events = json_encode([['time' => 50, 'type' => 'Goal', 'team' => 'Arsenal', 'player' => 'Odegaard', 'detail' => 'Missed Penalty']]);
        $match->save();

        $this->assertSame(['Ninguno'], $this->evaluate('¿Cuántos goles de penal habrá en el partido?', ['Ninguno', '1', '2 o más'], $match));

        $match->update(['events' => null]);
        $this->assertSame([], $this->evaluate('¿Cuántos goles de penal habrá en el partido?', ['Ninguno', '1', '2 o más'], $match->fresh()), 'without events it is not verified');
    }

    public function test_free_kick_and_corner_goal_templates_are_not_verifiable(): void
    {
        $this->assertSame('free_kick_goal', $this->service->resolveEvaluator('¿Cuál equipo anotará un gol de tiro libre?'));
        $this->assertSame('corner_goal', $this->service->resolveEvaluator('¿Cuál equipo anotará un gol de tiro de esquina?'));
        $this->assertSame('corner_goal', $this->service->resolveEvaluator('¿Habrá gol de córner?'));
        $this->assertFalse($this->service->isVerifiableText('¿Cuál equipo anotará un gol de tiro libre?'));
        $this->assertFalse($this->service->isVerifiableText('¿Cuál equipo anotará un gol de tiro de esquina?'));
        $this->assertFalse($this->service->isVerifiableText('¿Qué jugador marcará primero?'));
        $this->assertFalse($this->service->isVerifiableText('¿Lloverá durante el partido?'));
    }
}
