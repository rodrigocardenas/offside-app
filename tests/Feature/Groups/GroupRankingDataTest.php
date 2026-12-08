<?php

namespace Tests\Feature\Groups;

use App\Models\Answer;
use App\Models\Group;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T50 / contrato C7: GET /groups/{group}/ranking/data.
 */
class GroupRankingDataTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = Group::factory()->create();
    }

    private function member(string $name, int $points): User
    {
        $user = User::factory()->create(['name' => $name, 'is_admin' => false]);
        $this->group->users()->attach($user->id, ['points' => $points]);

        return $user;
    }

    /** Crea $answered respuestas predictivas del usuario en el grupo, $correct de ellas acertadas. */
    private function answers(User $user, int $correct, int $answered, ?Group $group = null, string $type = 'predictive'): void
    {
        $group ??= $this->group;

        for ($i = 0; $i < $answered; $i++) {
            $question = Question::withoutEvents(fn () => Question::create([
                'title' => "Pregunta {$user->id}-{$i}", 'type' => $type, 'group_id' => $group->id,
                'points' => 300, 'available_until' => now()->subDay(),
            ]));
            $option = QuestionOption::create(['question_id' => $question->id, 'text' => 'A', 'is_correct' => $i < $correct]);
            Answer::create([
                'user_id' => $user->id, 'question_id' => $question->id, 'question_option_id' => $option->id,
                'is_correct' => $i < $correct, 'points_earned' => $i < $correct ? 300 : 0,
            ]);
        }
    }

    private function url(array $query = []): string
    {
        return route('groups.ranking.data', $this->group).($query ? '?'.http_build_query($query) : '');
    }

    public function test_order_ties_and_shared_positions(): void
    {
        $ana = $this->member('Ana', 900);
        $zoe = $this->member('Zoe', 600);
        $bea = $this->member('Bea', 600);
        $carl = $this->member('Carl', 600);
        $dani = $this->member('Dani', 100);

        // Zoe y Bea empatan en puntos y aciertos: comparten posicion y se ordenan por nombre.
        $this->answers($zoe, 2, 3);
        $this->answers($bea, 2, 2);
        $this->answers($carl, 1, 4);
        // Respuestas que no cuentan: otro grupo y pregunta social.
        $this->answers($carl, 5, 5, Group::factory()->create());
        $this->answers($carl, 3, 3, null, 'social');

        $response = $this->actingAs($carl)->getJson($this->url())->assertOk();

        $this->assertSame(
            [[1, 'Ana'], [2, 'Bea'], [2, 'Zoe'], [4, 'Carl'], [5, 'Dani']],
            collect($response->json('users'))->map(fn ($u) => [$u['position'], $u['name']])->all()
        );
        $this->assertSame(['correct_answers' => 1, 'answered' => 4, 'is_me' => true],
            collect($response->json('users.3'))->only(['correct_answers', 'answered', 'is_me'])->all());
        $this->assertSame(['correct_answers' => 2, 'answered' => 3], collect($response->json('users.2'))->only(['correct_answers', 'answered'])->all());
        $this->assertSame(['correct_answers' => 0, 'answered' => 0], collect($response->json('users.0'))->only(['correct_answers', 'answered'])->all());

        $response->assertJsonPath('group', ['id' => $this->group->id, 'name' => $this->group->name, 'members_count' => 5])
            ->assertJsonPath('me', ['user_id' => $carl->id, 'position' => 4, 'points' => 600, 'gap_to_next' => 300, 'gap_to_leader' => 300]);
        $this->assertNotNull($response->json('updated_at'));
    }

    public function test_leader_has_no_gap_to_next(): void
    {
        $ana = $this->member('Ana', 900);
        $this->member('Bea', 100);

        $this->actingAs($ana)->getJson($this->url())->assertOk()
            ->assertJsonPath('me', ['user_id' => $ana->id, 'position' => 1, 'points' => 900, 'gap_to_next' => null, 'gap_to_leader' => 0]);
    }

    public function test_pagination_keeps_me_even_outside_the_page(): void
    {
        foreach (range(1, 7) as $i) {
            $this->member("User {$i}", 1000 - $i * 10);
        }
        $last = $this->member('Ultimo', 5);

        $response = $this->actingAs($last)->getJson($this->url(['limit' => 3, 'offset' => 3]))->assertOk();

        $this->assertSame([4, 5, 6], array_column($response->json('users'), 'position'));
        $this->assertSame(['User 4', 'User 5', 'User 6'], array_column($response->json('users'), 'name'));
        $response->assertJsonPath('me.position', 8)->assertJsonPath('me.points', 5)->assertJsonPath('group.members_count', 8);
        $this->assertNotContains(true, array_column($response->json('users'), 'is_me'));
    }

    public function test_limit_is_capped_at_100_and_defaults_to_50(): void
    {
        $me = $this->member('Yo', 0);
        $rows = collect(range(1, 120))->map(fn ($i) => ['name' => "M{$i}", 'email' => "m{$i}@example.test", 'password' => 'x']);
        DB::table('users')->insert($rows->all());
        $ids = DB::table('users')->where('email', 'like', 'm%@example.test')->pluck('id');
        DB::table('group_user')->insert($ids->map(fn ($id) => ['group_id' => $this->group->id, 'user_id' => $id, 'points' => 10])->all());

        $this->actingAs($me)->getJson($this->url())->assertOk()->assertJsonCount(50, 'users');
        $this->actingAs($me)->getJson($this->url(['limit' => 500]))->assertOk()->assertJsonCount(100, 'users');
    }

    public function test_privacy_only_public_fields(): void
    {
        $me = $this->member('Ana', 10);

        $user = $this->actingAs($me)->getJson($this->url())->assertOk()->json('users.0');

        $this->assertSame(['position', 'user_id', 'name', 'avatar_url', 'points', 'correct_answers', 'answered', 'is_me'], array_keys($user));
        $this->assertNull($user['avatar_url']);
        $this->assertStringNotContainsString($me->email, $this->actingAs($me)->getJson($this->url())->getContent());
    }

    public function test_non_member_gets_403_and_app_admin_is_allowed(): void
    {
        $this->member('Ana', 10);
        $outsider = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($outsider)->getJson($this->url())->assertForbidden()->assertJsonPath('error', 'not_member');
        $this->actingAs($admin)->getJson($this->url())->assertOk()
            ->assertJsonPath('me.user_id', $admin->id)->assertJsonPath('me.position', null)->assertJsonCount(1, 'users');
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson($this->url())->assertUnauthorized();
    }

    public function test_html_ranking_page_requires_membership(): void
    {
        $member = $this->member('Ana', 10);
        $outsider = User::factory()->create(['is_admin' => false]);

        $this->actingAs($outsider)->get(route('rankings.group', $this->group))->assertForbidden();
        $this->actingAs($member)->get(route('rankings.group', $this->group))->assertOk();
    }

    public function test_existing_json_branch_of_ranking_page_is_unchanged(): void
    {
        $member = $this->member('Ana', 10);

        $this->actingAs($member)->getJson(route('rankings.group', $this->group))->assertOk()
            ->assertJsonStructure(['groupedAnswers', 'stats']);
    }

    #[DataProvider('memberCounts')]
    public function test_query_count_does_not_grow_with_members(int $members): void
    {
        $me = $this->member('Yo', 50);
        foreach (range(1, $members - 1) as $i) {
            $user = $this->member("M{$i}", $i);
            $this->answers($user, 1, 1);
        }

        $this->actingAs($me);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($this->url())->assertOk()->assertJsonCount(min(50, $members), 'users');
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $ranking = $queries->filter(fn ($q) => str_contains($q, 'answers') || str_contains($q, 'group_user'));
        // 1 para la autorizacion (group_user) + 1 para miembros con agregados.
        $this->assertSame(2, $ranking->count(), $queries->implode("\n"));
    }

    public static function memberCounts(): array
    {
        return ['5 miembros' => [5], '50 miembros' => [50]];
    }
}
