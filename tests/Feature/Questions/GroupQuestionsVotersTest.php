<?php

namespace Tests\Feature\Questions;

use App\Models\Answer;
use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Contrato C8 (T57): votes_count y voters por opcion en el JSON de preguntas del grupo.
 */
class GroupQuestionsVotersTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Group $group;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->group = $this->makeGroup('official');
    }

    private function makeGroup(string $category): Group
    {
        $group = Group::factory()->create(['category' => $category, 'created_by' => $this->user->id]);
        $group->users()->attach($this->user->id);

        return $group;
    }

    private function member(?Group $group = null, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        ($group ?? $this->group)->users()->attach($user->id);

        return $user;
    }

    /**
     * @return array{0: Question, 1: Collection<int, QuestionOption>}
     */
    private function predictive(?Group $group = null, array $matchAttributes = []): array
    {
        $this->seq++;
        $match = FootballMatch::create(array_merge([
            'home_team' => "Home {$this->seq}",
            'away_team' => "Away {$this->seq}",
            'date' => now()->addDay(),
            'league' => 'CL',
            'status' => 'Not Started',
            'matchday' => '5',
        ], $matchAttributes));

        $question = Question::create([
            'title' => "Pregunta {$this->seq}",
            'type' => 'predictive',
            'group_id' => ($group ?? $this->group)->id,
            'points' => 300,
            'match_id' => $match->id,
            'available_until' => $match->date,
        ]);

        $options = collect(range(1, 3))->map(fn ($i) => QuestionOption::create([
            'question_id' => $question->id,
            'text' => "Opcion {$i}",
            'is_correct' => $i === 1,
        ]));

        return [$question, $options];
    }

    private function vote(User $user, Question $question, int $optionId, ?string $at = null): Answer
    {
        $answer = Answer::create([
            'user_id' => $user->id,
            'question_id' => $question->id,
            'question_option_id' => $optionId,
            'points_earned' => 0,
            'category' => 'predictive',
        ]);

        if ($at) {
            DB::table('answers')->where('id', $answer->id)->update(['updated_at' => $at, 'created_at' => $at]);
        }

        return $answer;
    }

    private function questionPayload(Question $question, ?Group $group = null): array
    {
        return collect($this->actingAs($this->user)
            ->getJson(route('groups.questions.index', $group ?? $this->group))
            ->assertOk()
            ->json('questions'))
            ->firstWhere('id', $question->id);
    }

    public function test_voters_are_hidden_while_open_and_not_answered(): void
    {
        [$question, $options] = $this->predictive();
        $this->vote($this->member(), $question, $options[0]->id);

        $option = $this->questionPayload($question)['options'][0];

        $this->assertSame(0, $option['votes_count']);
        $this->assertSame([], $option['voters']);
        $this->assertSame(100, $option['votes_pct'], 'votes_pct keeps C5 behaviour');
    }

    public function test_voters_are_shown_after_answering_with_max_three_most_recent_first(): void
    {
        [$question, $options] = $this->predictive();
        $voters = collect(range(1, 5))->map(fn ($i) => $this->member(null, ['name' => "Votante {$i}"]));
        foreach ($voters as $i => $voter) {
            $this->vote($voter, $question, $options[0]->id, now()->subMinutes(10 - $i)->toDateTimeString());
        }
        $this->vote($this->user, $question, $options[1]->id);

        $payload = $this->questionPayload($question);
        $first = $payload['options'][0];

        $this->assertSame(5, $first['votes_count']);
        $this->assertSame(['Votante 5', 'Votante 4', 'Votante 3'], array_column($first['voters'], 'name'));
        $this->assertSame($voters[4]->id, $first['voters'][0]['user_id']);
        $this->assertSame(['user_id', 'name', 'avatar_url'], array_keys($first['voters'][0]));
        $this->assertNull($first['voters'][0]['avatar_url']);

        $this->assertSame(1, $payload['options'][1]['votes_count']);
        $this->assertSame($this->user->id, $payload['options'][1]['voters'][0]['user_id']);
        $this->assertSame(0, $payload['options'][2]['votes_count']);
        $this->assertSame([], $payload['options'][2]['voters']);

        $this->assertStringNotContainsString('@', json_encode($payload['options']), 'no email in voters');
    }

    public function test_voters_are_shown_when_the_question_is_closed_even_without_my_answer(): void
    {
        [$question, $options] = $this->predictive(null, ['date' => now()->subHour(), 'status' => 'Match Finished']);
        $voter = $this->member();
        $this->vote($voter, $question, $options[2]->id);

        $option = $this->questionPayload($question)['options'][2];

        $this->assertSame(1, $option['votes_count']);
        $this->assertSame($voter->id, $option['voters'][0]['user_id']);
    }

    public function test_public_group_shows_voters_after_answering(): void
    {
        $public = $this->makeGroup('public');
        [$question, $options] = $this->predictive($public);
        $voter = $this->member($public);
        $this->vote($voter, $question, $options[0]->id);
        $this->vote($this->user, $question, $options[0]->id);

        $option = $this->questionPayload($question, $public)['options'][0];

        $this->assertSame(2, $option['votes_count']);
        $this->assertEqualsCanonicalizing([$voter->id, $this->user->id], array_column($option['voters'], 'user_id'));
    }

    public function test_non_members_and_deleted_users_are_not_listed(): void
    {
        [$question, $options] = $this->predictive();
        $outsider = User::factory()->create(['is_admin' => true]);
        $this->vote($outsider, $question, $options[0]->id);
        $deleted = $this->member();
        $this->vote($deleted, $question, $options[0]->id);
        $deleted->delete();
        $this->vote($this->user, $question, $options[0]->id);

        $ids = array_column($this->questionPayload($question)['options'][0]['voters'], 'user_id');

        $this->assertNotContains($outsider->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
        $this->assertContains($this->user->id, $ids);
    }

    public function test_avatar_url_is_returned_when_the_user_has_an_avatar(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('avatars/face.jpg', 'x');
        [$question, $options] = $this->predictive();
        $voter = $this->member(null, ['avatar' => 'face.jpg']);
        $this->vote($voter, $question, $options[0]->id);
        $this->vote($this->user, $question, $options[1]->id);

        $voters = $this->questionPayload($question)['options'][0]['voters'];

        $this->assertStringEndsWith('storage/avatars/face.jpg', $voters[0]['avatar_url']);
    }

    public function test_post_answer_response_includes_voters(): void
    {
        [$question, $options] = $this->predictive();
        $voter = $this->member();
        $this->vote($voter, $question, $options[0]->id);

        $this->actingAs($this->user)
            ->postJson(route('questions.answer', $question), ['question_option_id' => $options[0]->id])
            ->assertOk()
            ->assertJsonPath('question.options.0.votes_count', 2)
            ->assertJsonCount(2, 'question.options.0.voters')
            ->assertJsonPath('question.options.0.voters.0.user_id', $this->user->id);
    }

    public function test_voters_add_no_n_plus_one(): void
    {
        [$question, $options] = $this->predictive();
        $this->vote($this->user, $question, $options[0]->id);
        $few = $this->countQueries();

        Cache::flush();
        foreach (range(1, 4) as $i) {
            [$question, $options] = $this->predictive();
            $this->vote($this->user, $question, $options[0]->id);
            foreach ($options as $option) {
                foreach (range(1, 4) as $j) {
                    $this->vote($this->member(), $question, $option->id);
                }
            }
        }
        $many = $this->countQueries();

        $this->assertSame($few, $many, 'Query count must not grow with questions, options or voters');
    }

    private function countQueries(): int
    {
        $this->actingAs($this->user)->getJson(route('groups.questions.index', $this->group))->assertOk();

        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $this->actingAs($this->user)->getJson(route('groups.questions.index', $this->group))->assertOk();

        return $count;
    }
}
