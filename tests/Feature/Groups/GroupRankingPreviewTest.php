<?php

namespace Tests\Feature\Groups;

use App\Models\Competition;
use App\Models\Group;
use App\Models\User;
use App\Services\GroupRankingPreviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GroupRankingPreviewTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $competition = Competition::create(['name' => 'La Liga', 'type' => 'laliga', 'logo' => 'x.png']);
        $this->group = Group::factory()->create(['category' => 'amateur', 'competition_id' => $competition->id]);
        Cache::flush();
    }

    private function member(int $points, ?string $name = null): User
    {
        $user = User::factory()->create($name ? ['name' => $name] : []);
        $this->group->users()->attach($user->id, ['points' => $points]);

        return $user;
    }

    private function showAs(User $user)
    {
        return $this->actingAs($user)->get(route('groups.show', $this->group))->assertOk();
    }

    public function test_preview_is_ordered_with_positions_and_marks_me(): void
    {
        $third = $this->member(10, 'Tercero');
        $first = $this->member(50, 'Primero');
        $second = $this->member(30, 'Segundo');

        $response = $this->showAs($second);

        $preview = $response->viewData('rankingPreview');
        $this->assertSame([1, 2, 3], array_column($preview, 'position'));
        $this->assertSame([$first->id, $second->id, $third->id], array_column($preview, 'user_id'));
        $this->assertSame([50, 30, 10], array_column($preview, 'points'));
        $this->assertSame([false, true, false], array_column($preview, 'is_me'));
        $this->assertSame(['Primero', 'Segundo', 'Tercero'], array_column($preview, 'name'));
        $this->assertNull($preview[0]['avatar_url']);
        $this->assertSame(
            ['position', 'user_id', 'name', 'avatar_url', 'points', 'is_me'],
            array_keys($preview[0])
        );

        $this->assertSame(['position' => 2, 'points' => 30], $response->viewData('myRank'));
        $this->assertSame(3, $response->viewData('membersCount'));
    }

    public function test_ties_are_broken_by_user_id_like_ranked_users(): void
    {
        $a = $this->member(20);
        $b = $this->member(20);

        $preview = $this->showAs($b)->viewData('rankingPreview');

        $this->assertSame([$a->id, $b->id], array_column($preview, 'user_id'));
        $this->assertSame(
            $this->group->rankedUsers()->pluck('users.id')->all(),
            array_column($preview, 'user_id')
        );
    }

    public function test_my_rank_when_outside_top_ten(): void
    {
        foreach (range(1, 11) as $i) {
            $this->member(100 + $i);
        }
        $me = $this->member(5);
        $this->member(1);

        $response = $this->showAs($me);

        $preview = $response->viewData('rankingPreview');
        $this->assertCount(10, $preview);
        $this->assertNotContains(true, array_column($preview, 'is_me'));
        $this->assertSame(['position' => 12, 'points' => 5], $response->viewData('myRank'));
        $this->assertSame(13, $response->viewData('membersCount'));
    }

    public function test_cache_generated_by_one_user_shows_the_viewer_data(): void
    {
        $userA = $this->member(40);
        $userB = $this->member(10);

        $this->showAs($userA);
        $this->assertTrue(Cache::has("group_{$this->group->id}_show_data"));

        $response = $this->showAs($userB);

        $preview = $response->viewData('rankingPreview');
        $this->assertSame([false, true], array_column($preview, 'is_me'));
        $this->assertSame(['position' => 2, 'points' => 10], $response->viewData('myRank'));
    }

    public function test_service_uses_constant_number_of_queries(): void
    {
        foreach (range(1, 30) as $i) {
            $this->member($i);
        }
        $me = $this->member(0);
        $service = app(GroupRankingPreviewService::class);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $result = $service->forUser($this->group, $me->id);

        // top 10 + members count + my rank aggregate
        $this->assertSame(3, $queries);
        $this->assertSame(['position' => 31, 'points' => 0], $result['myRank']);
    }
}
