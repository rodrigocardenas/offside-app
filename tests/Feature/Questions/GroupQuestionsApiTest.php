<?php

namespace Tests\Feature\Questions;

use App\Models\Answer;
use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Contrato C5 (T38): reglas de respuesta y GET groups.questions.index.
 */
class GroupQuestionsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Group $group;

    private int $matchSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $this->user->id]);
        $this->group->users()->attach($this->user->id);
    }

    // ---- Helpers ------------------------------------------------------------

    private function member(): User
    {
        $user = User::factory()->create();
        $this->group->users()->attach($user->id);

        return $user;
    }

    private function match(array $attributes = []): FootballMatch
    {
        $this->matchSeq++;

        return FootballMatch::create(array_merge([
            'home_team' => "Home {$this->matchSeq}",
            'away_team' => "Away {$this->matchSeq}",
            'date' => now()->addDay(),
            'league' => 'CL',
            'status' => 'Not Started',
            'matchday' => '5',
        ], $attributes));
    }

    /**
     * @return array{0: Question, 1: \Illuminate\Support\Collection<int, QuestionOption>}
     */
    private function question(string $type, array $attributes = [], int $optionCount = 3): array
    {
        $question = Question::create(array_merge([
            'title' => "Pregunta {$type}",
            'type' => $type,
            'group_id' => $this->group->id,
            'points' => 300,
            'available_until' => now()->addDay(),
        ], $attributes));

        $options = collect(range(1, $optionCount))->map(fn ($i) => QuestionOption::create([
            'question_id' => $question->id,
            'text' => "Opcion {$i}",
            'is_correct' => $i === 1,
        ]));

        return [$question, $options];
    }

    private function predictive(array $matchAttributes = [], array $questionAttributes = [], int $optionCount = 3): array
    {
        $match = $this->match($matchAttributes);

        return $this->question('predictive', array_merge([
            'match_id' => $match->id,
            'available_until' => $match->date,
        ], $questionAttributes), $optionCount);
    }

    private function answerJson(User $user, Question $question, int $optionId)
    {
        return $this->actingAs($user)->postJson(route('questions.answer', $question), ['question_option_id' => $optionId]);
    }

    private function points(User $user): int
    {
        return (int) DB::table('group_user')->where('group_id', $this->group->id)->where('user_id', $user->id)->value('points');
    }

    // ---- POST: reglas ------------------------------------------------------

    public function test_member_answers_with_json(): void
    {
        [$question, $options] = $this->predictive();

        $this->answerJson($this->user, $question, $options[1]->id)
            ->assertOk()
            ->assertJsonPath('question.id', $question->id)
            ->assertJsonPath('question.status', 'open')
            ->assertJsonPath('question.my_answer.option_id', $options[1]->id)
            ->assertJsonPath('question.options.1.votes_pct', 100);

        $this->assertDatabaseHas('answers', ['user_id' => $this->user->id, 'question_id' => $question->id, 'question_option_id' => $options[1]->id]);
    }

    public function test_member_answers_with_the_web_form_and_is_redirected_as_before(): void
    {
        [$question, $options] = $this->predictive();

        $this->actingAs($this->user)
            ->post(route('questions.answer', $question), ['question_option_id' => $options[0]->id])
            ->assertRedirect(route('groups.show', $this->group).'#question'.$question->id);

        $this->assertDatabaseHas('answers', ['user_id' => $this->user->id, 'question_id' => $question->id]);
    }

    public function test_non_member_gets_403_and_nothing_is_saved(): void
    {
        [$question, $options] = $this->predictive();
        $outsider = User::factory()->create();

        $this->answerJson($outsider, $question, $options[0]->id)
            ->assertForbidden()
            ->assertExactJson(['error' => 'not_member', 'message' => __('controllers.questions.not_member')]);

        $this->actingAs($outsider)
            ->post(route('questions.answer', $question), ['question_option_id' => $options[0]->id])
            ->assertRedirect()
            ->assertSessionHas('error', __('controllers.questions.not_member'));

        $this->assertSame(0, Answer::count());
    }

    public function test_app_admin_who_is_not_a_member_can_answer(): void
    {
        [$question, $options] = $this->predictive();
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->answerJson($admin, $question, $options[0]->id)->assertOk();
    }

    public function test_option_from_another_question_gets_422(): void
    {
        [$question] = $this->predictive();
        [, $foreignOptions] = $this->predictive();

        $this->answerJson($this->user, $question, $foreignOptions[0]->id)
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_option');

        $this->assertSame(0, Answer::count());
    }

    public function test_quiz_cannot_be_answered_twice(): void
    {
        [$question, $options] = $this->question('quiz', ['points' => 100]);

        $this->answerJson($this->user, $question, $options[1]->id)->assertOk();
        $this->answerJson($this->user, $question, $options[0]->id)
            ->assertStatus(409)
            ->assertJsonPath('error', 'already_answered');

        $this->assertSame($options[1]->id, Answer::where('question_id', $question->id)->value('question_option_id'));
        $this->assertSame(0, $this->points($this->user));
    }

    public function test_predictive_with_a_started_match_gets_423(): void
    {
        [$question, $options] = $this->predictive(['date' => now()->subMinute()]);

        $this->answerJson($this->user, $question, $options[0]->id)
            ->assertStatus(423)
            ->assertJsonPath('error', 'question_closed');

        $this->assertSame(0, Answer::count());
    }

    public function test_social_after_available_until_gets_423_without_the_old_4h_margin(): void
    {
        [$question, $options] = $this->question('social', ['available_until' => now()->subHour()]);

        $this->answerJson($this->user, $question, $options[0]->id)
            ->assertStatus(423)
            ->assertJsonPath('error', 'question_closed');

        $this->assertSame(0, Answer::count());
    }

    public function test_predictive_answer_can_be_changed_before_the_match_starts(): void
    {
        [$question, $options] = $this->predictive();

        $this->answerJson($this->user, $question, $options[0]->id)->assertOk();
        $this->answerJson($this->user, $question, $options[2]->id)
            ->assertOk()
            ->assertJsonPath('question.my_answer.option_id', $options[2]->id);

        $this->assertSame(1, Answer::where('question_id', $question->id)->count());
    }

    // ---- Puntos: sin cambios ------------------------------------------------

    public function test_points_synced_to_group_user_are_unchanged(): void
    {
        // social: 50 the first time, still 50 after changing the answer
        [$social, $socialOptions] = $this->question('social');
        $this->answerJson($this->user, $social, $socialOptions[0]->id)->assertOk();
        $this->assertSame(50, $this->points($this->user));
        $this->answerJson($this->user, $social, $socialOptions[1]->id)->assertOk();
        $this->assertSame(50, $this->points($this->user));

        // quiz: question points if correct, 0 if wrong
        [$quiz, $quizOptions] = $this->question('quiz', ['points' => 100]);
        $this->answerJson($this->user, $quiz, $quizOptions[0]->id)->assertOk(); // option 1 is correct
        $this->assertSame(150, $this->points($this->user));

        $other = $this->member();
        $this->answerJson($other, $quiz, $quizOptions[1]->id)->assertOk();
        $this->assertSame(0, $this->points($other));

        // predictive: 0 until the result is verified
        [$predictive, $predictiveOptions] = $this->predictive();
        $this->answerJson($this->user, $predictive, $predictiveOptions[0]->id)->assertOk();
        $this->assertSame(150, $this->points($this->user));
        $this->assertSame(0, Answer::where('question_id', $predictive->id)->value('points_earned'));
    }

    // ---- GET groups.questions.index ----------------------------------------

    public function test_get_returns_the_contract_payload(): void
    {
        Team::create(['name' => 'Real Madrid', 'api_name' => 'Real Madrid', 'external_id' => 'rm-1', 'crest_url' => 'https://example.test/rm.png']);
        [$open, $openOptions] = $this->predictive(['home_team' => 'Real Madrid'], ['is_featured' => false]);
        [$featured] = $this->predictive([], ['is_featured' => true]);
        [$finished, $finishedOptions] = $this->predictive(
            ['date' => now()->subHours(2), 'status' => 'Match Finished'],
            ['result_verified_at' => now()]
        );

        // votes: me + 1 member -> option 0, 1 member -> option 1; an outsider's answer does not count
        foreach ([[$this->user, 0], [$this->member(), 0], [$this->member(), 1], [User::factory()->create(), 2]] as [$voter, $index]) {
            Answer::create(['user_id' => $voter->id, 'question_id' => $open->id, 'question_option_id' => $openOptions[$index]->id, 'points_earned' => 0, 'category' => 'predictive']);
        }
        Answer::create(['user_id' => $this->user->id, 'question_id' => $finished->id, 'question_option_id' => $finishedOptions[0]->id, 'points_earned' => 300, 'is_correct' => true, 'category' => 'predictive']);

        $response = $this->actingAs($this->user)
            ->getJson(route('groups.questions.index', $this->group))
            ->assertOk()
            ->assertJsonStructure([
                'server_time',
                'questions' => [[
                    'id', 'title', 'type', 'is_featured', 'points', 'available_until', 'closes_at',
                    'can_answer', 'is_disabled', 'status', 'match',
                    'options' => [['id', 'text', 'votes_pct', 'is_correct']],
                    'my_answer',
                ]],
            ]);

        $questions = collect($response->json('questions'))->keyBy('id');
        $this->assertSame($featured->id, $response->json('questions.0.id'), 'Featured questions come first');
        $this->assertCount(3, $questions);

        $openPayload = $questions[$open->id];
        $this->assertSame('open', $openPayload['status']);
        $this->assertTrue($openPayload['can_answer']);
        $this->assertFalse($openPayload['is_disabled']);
        $this->assertSame([67, 33, 0], array_column($openPayload['options'], 'votes_pct'));
        $this->assertSame([null, null, null], array_column($openPayload['options'], 'is_correct'));
        $this->assertSame(['option_id' => $openOptions[0]->id, 'points_earned' => 0, 'is_correct' => null], $openPayload['my_answer']);
        $this->assertSame($open->football_match->date->toIso8601String(), $openPayload['closes_at']);
        $this->assertSame(5, $openPayload['match']['matchday']);
        $this->assertSame(['name' => 'Real Madrid', 'crest_url' => 'https://example.test/rm.png'], $openPayload['match']['home']);
        $this->assertSame(['name' => $open->football_match->away_team, 'crest_url' => null], $openPayload['match']['away']);

        $this->assertNull($questions[$featured->id]['my_answer']);

        $finishedPayload = $questions[$finished->id];
        $this->assertSame('finished', $finishedPayload['status']);
        $this->assertFalse($finishedPayload['can_answer']);
        $this->assertTrue($finishedPayload['is_disabled']);
        $this->assertSame([true, false, false], array_column($finishedPayload['options'], 'is_correct'));
        $this->assertSame(['option_id' => $finishedOptions[0]->id, 'points_earned' => 300, 'is_correct' => true], $finishedPayload['my_answer']);
    }

    public function test_closed_question_has_closed_status(): void
    {
        [$closed] = $this->predictive(['date' => now()->subHour()]);

        $payload = collect($this->actingAs($this->user)->getJson(route('groups.questions.index', $this->group))->json('questions'))
            ->firstWhere('id', $closed->id);

        $this->assertSame('closed', $payload['status']);
        $this->assertFalse($payload['can_answer']);
    }

    public function test_non_member_cannot_list_questions(): void
    {
        $this->predictive();

        $this->actingAs(User::factory()->create())
            ->getJson(route('groups.questions.index', $this->group))
            ->assertForbidden()
            ->assertJsonPath('error', 'not_member');
    }

    public function test_get_has_no_n_plus_one(): void
    {
        $this->predictive();
        $few = $this->countQueriesForIndex();

        Cache::flush();
        foreach (range(1, 4) as $i) {
            [$question, $options] = $this->predictive([], [], 4);
            foreach ($options->take(3) as $option) {
                Answer::create(['user_id' => $this->member()->id, 'question_id' => $question->id, 'question_option_id' => $option->id, 'points_earned' => 0, 'category' => 'predictive']);
            }
        }
        $many = $this->countQueriesForIndex();

        $this->assertSame($few, $many, 'Query count must not grow with questions, options or answers');
    }

    private function countQueriesForIndex(): int
    {
        // First call fills the group question list (shared cache, same as groups.show).
        $this->actingAs($this->user)->getJson(route('groups.questions.index', $this->group))->assertOk();

        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $this->actingAs($this->user)->getJson(route('groups.questions.index', $this->group))->assertOk();

        return $count;
    }
}
