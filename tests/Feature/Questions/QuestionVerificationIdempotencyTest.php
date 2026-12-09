<?php

namespace Tests\Feature\Questions;

use App\Jobs\VerifyAllQuestionsJob;
use App\Jobs\VerifyQuestionResultsJob;
use App\Models\Answer;
use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use App\Services\QuestionEvaluationService;
use App\Services\QuestionResultApplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * T64: dos verificaciones de la misma pregunta no pueden sumar los puntos dos veces;
 * una re-verificacion legitima solo aplica la diferencia.
 */
class QuestionVerificationIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Question $question;

    /** @var Collection<int, QuestionOption> */
    private Collection $options;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = User::factory()->create();
        $this->bob = User::factory()->create();
        $this->group = Group::factory()->create();
        $this->group->users()->attach([$this->alice->id => ['points' => 1000], $this->bob->id => ['points' => 1000]]);

        $match = FootballMatch::create([
            'home_team' => 'Arsenal',
            'away_team' => 'Liverpool',
            'date' => now()->subHours(3),
            'status' => 'Match Finished',
            'home_team_score' => 2,
            'away_team_score' => 1,
            'league' => 'PL',
        ]);

        $this->question = Question::create([
            'title' => '¿Quién ganará?',
            'type' => 'predictive',
            'match_id' => $match->id,
            'group_id' => $this->group->id,
            'points' => 300,
            'available_until' => $match->date,
        ]);

        $this->options = collect(['Arsenal', 'Empate', 'Liverpool'])->map(fn ($text) => QuestionOption::create([
            'question_id' => $this->question->id,
            'text' => $text,
            'is_correct' => false,
        ]));

        Answer::create(['user_id' => $this->alice->id, 'question_id' => $this->question->id, 'question_option_id' => $this->options[0]->id, 'points_earned' => 0, 'category' => 'predictive']);
        Answer::create(['user_id' => $this->bob->id, 'question_id' => $this->question->id, 'question_option_id' => $this->options[2]->id, 'points_earned' => 0, 'category' => 'predictive']);
    }

    private function groupPoints(User $user): int
    {
        return (int) DB::table('group_user')->where('group_id', $this->group->id)->where('user_id', $user->id)->value('points');
    }

    private function pointsEarned(User $user): int
    {
        return (int) Answer::where('question_id', $this->question->id)->where('user_id', $user->id)->value('points_earned');
    }

    private function staleQuestion(): Question
    {
        // Como lo cargan los jobs: modelo con respuestas, leido antes de que nadie lo verifique.
        return Question::with('football_match', 'options', 'answers')->find($this->question->id);
    }

    private function mockEvaluator(array $correctIds): void
    {
        $mock = Mockery::mock(QuestionEvaluationService::class);
        $mock->shouldReceive('evaluateQuestion')->andReturn($correctIds);
        $this->app->instance(QuestionEvaluationService::class, $mock);
    }

    public function test_two_concurrent_runs_with_stale_models_award_points_once(): void
    {
        $runA = $this->staleQuestion();
        $runB = $this->staleQuestion();
        $applier = app(QuestionResultApplier::class);

        $first = $applier->apply($runA, [$this->options[0]->id]);
        $second = $applier->apply($runB, [$this->options[0]->id]);

        $this->assertFalse($first['skipped']);
        $this->assertTrue($second['skipped']);
        $this->assertSame(1300, $this->groupPoints($this->alice));
        $this->assertSame(1000, $this->groupPoints($this->bob));
        $this->assertSame(300, $this->pointsEarned($this->alice));
        $this->assertNotNull($this->question->fresh()->result_verified_at);
    }

    public function test_stale_answers_never_double_count_even_without_the_claim(): void
    {
        // Peor caso: la segunda ejecucion tiene answers con points_earned=0 en memoria
        // y la pregunta se ha re-abierto; el diff sale de la BD, no del modelo cargado.
        $stale = $this->staleQuestion();
        $applier = app(QuestionResultApplier::class);
        $applier->apply($this->staleQuestion(), [$this->options[0]->id]);

        Question::whereKey($this->question->id)->update(['result_verified_at' => null]);
        $stale->result_verified_at = null;
        $applier->apply($stale, [$this->options[0]->id]);

        $this->assertSame(1300, $this->groupPoints($this->alice));
        $this->assertSame(300, $this->pointsEarned($this->alice));
    }

    public function test_legitimate_reverification_applies_only_the_difference(): void
    {
        $applier = app(QuestionResultApplier::class);
        $applier->apply($this->staleQuestion(), [$this->options[0]->id]);

        // Resultado corregido: ganaba Liverpool.
        Question::whereKey($this->question->id)->update(['result_verified_at' => null]);
        $result = $applier->apply($this->staleQuestion(), [$this->options[2]->id]);

        $this->assertFalse($result['skipped']);
        $this->assertSame(2, $result['answers_updated']);
        $this->assertSame(1000, $this->groupPoints($this->alice));
        $this->assertSame(1300, $this->groupPoints($this->bob));
        $this->assertSame(0, $this->pointsEarned($this->alice));
        $this->assertSame(300, $this->pointsEarned($this->bob));
        $this->assertTrue($this->options[2]->fresh()->is_correct);
        $this->assertFalse($this->options[0]->fresh()->is_correct);
    }

    public function test_both_jobs_one_after_the_other_award_points_once(): void
    {
        $this->mockEvaluator([$this->options[0]->id]);

        app()->call([new VerifyQuestionResultsJob, 'handle']);
        app()->call([new VerifyAllQuestionsJob, 'handle']);
        app()->call([new VerifyQuestionResultsJob, 'handle']);

        $this->assertSame(1300, $this->groupPoints($this->alice));
        $this->assertSame(1000, $this->groupPoints($this->bob));
        $this->assertTrue((bool) Answer::where('user_id', $this->alice->id)->value('is_correct'));
    }

    public function test_answer_of_a_non_member_is_scored_but_not_synced(): void
    {
        $outsider = User::factory()->create();
        Answer::create(['user_id' => $outsider->id, 'question_id' => $this->question->id, 'question_option_id' => $this->options[0]->id, 'points_earned' => 0, 'category' => 'predictive']);

        $result = app(QuestionResultApplier::class)->apply($this->staleQuestion(), [$this->options[0]->id]);

        $this->assertSame(1, $result['points_synced']);
        $this->assertSame(300, (int) Answer::where('user_id', $outsider->id)->value('points_earned'));
        $this->assertFalse(DB::table('group_user')->where('user_id', $outsider->id)->exists());
    }
}
