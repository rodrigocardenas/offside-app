<?php

namespace Tests\Feature\Groups;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\GroupPenalty;
use App\Models\PreMatch;
use App\Models\PreMatchProposition;
use App\Models\PreMatchVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Contrato C9 (T59): GET groups.pre-matches.data y cierre de la fuga de GET /api/pre-matches.
 */
class GroupPreMatchesDataTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private Group $group;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member = User::factory()->create(['email' => 'member@example.test']);
        $this->group = $this->groupWith($this->member);
    }

    private function groupWith(User ...$users): Group
    {
        $group = Group::factory()->create(['category' => 'official', 'created_by' => $users[0]->id, 'expires_at' => now()->addMonth()]);
        foreach ($users as $user) {
            $group->users()->attach($user->id);
        }

        return $group;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function preMatch(string $status, $date, array $attributes = [], ?Group $group = null): PreMatch
    {
        $this->seq++;
        $match = FootballMatch::create([
            'home_team' => "Home {$this->seq}",
            'away_team' => "Away {$this->seq}",
            'date' => $date,
            'league' => 'CL',
            'status' => 'Not Started',
        ]);

        $preMatch = PreMatch::create(array_merge([
            'football_match_id' => $match->id,
            'group_id' => ($group ?? $this->group)->id,
            'created_by' => $this->member->id,
            'penalty_type' => 'POINTS',
            'penalty_points' => 500,
            'status' => $status,
        ], $attributes));
        // C21: el creador entra automaticamente como participante.
        $preMatch->participants()->create(['user_id' => $this->member->id]);

        return $preMatch;
    }

    private function proposition(PreMatch $preMatch, User $user, string $status = 'pending'): PreMatchProposition
    {
        // C21: quien propone es participante.
        $preMatch->participants()->firstOrCreate(['user_id' => $user->id]);

        return PreMatchProposition::create([
            'pre_match_id' => $preMatch->id,
            'user_id' => $user->id,
            'action' => 'Gol de cabeza',
            'validation_status' => $status,
        ]);
    }

    private function memberUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $this->group->users()->attach($user->id);

        return $user;
    }

    // ---- GET groups.pre-matches.data ---------------------------------------

    public function test_member_gets_the_contract_payload(): void
    {
        $preMatch = $this->preMatch('pending', now()->addDay(), ['penalty_description' => 'Pagar cena']);
        $other = $this->memberUser();
        $this->proposition($preMatch, $other, 'approved');
        $this->proposition($preMatch, $this->member);

        $response = $this->actingAs($this->member)
            ->getJson(route('groups.pre-matches.data', $this->group))
            ->assertOk()
            ->assertJsonPath('group.id', $this->group->id)
            ->assertJsonPath('group.is_public', false)
            ->assertJsonPath('can_create', true)
            ->assertJsonPath('counts', ['pending' => 1, 'active' => 0, 'completed' => 0])
            ->assertJsonPath('pre_matches.0.id', $preMatch->id)
            ->assertJsonPath('pre_matches.0.url', "/groups/{$this->group->id}/pre-matches/{$preMatch->id}")
            ->assertJsonPath('pre_matches.0.penalty', ['type' => 'POINTS', 'points' => 500, 'description' => 'Pagar cena'])
            ->assertJsonPath('pre_matches.0.creator.user_id', $this->member->id)
            ->assertJsonPath('pre_matches.0.propositions_count', 2)
            ->assertJsonPath('pre_matches.0.approved_count', 1)
            ->assertJsonPath('pre_matches.0.participants_count', 2)
            ->assertJsonPath('pre_matches.0.my_status', 'proposed')
            ->assertJsonPath('pre_matches.0.match.home.name', 'Home 1')
            ->assertJsonPath('pre_matches.0.match.score', null);

        $this->assertSame(['user_id', 'name', 'avatar_url'], array_keys($response->json('pre_matches.0.creator')));
        $this->assertCount(2, $response->json('pre_matches.0.participants'));
    }

    public function test_non_member_gets_403_and_admin_can_read(): void
    {
        $this->preMatch('pending', now()->addDay());

        $this->actingAs(User::factory()->create())
            ->getJson(route('groups.pre-matches.data', $this->group))
            ->assertForbidden()
            ->assertJsonPath('error', 'not_member');

        $this->actingAs($this->admin())
            ->getJson(route('groups.pre-matches.data', $this->group))
            ->assertOk()
            ->assertJsonCount(1, 'pre_matches')
            ->assertJsonPath('pre_matches.0.my_status', 'none');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('groups.pre-matches.data', $this->group))->assertRedirect(route('login'));
    }

    public function test_order_and_counts(): void
    {
        $completedOld = $this->preMatch('completed', now()->subDays(5));
        $pendingLate = $this->preMatch('pending', now()->addDays(3));
        $cancelled = $this->preMatch('cancelled', now()->addDay());
        $activeSoon = $this->preMatch('active', now()->addHours(2));
        $completedRecent = $this->preMatch('completed', now()->subDay());
        $pendingSoon = $this->preMatch('pending', now()->addDay());
        $activeLate = $this->preMatch('active', now()->addDays(2));

        $response = $this->actingAs($this->member)
            ->getJson(route('groups.pre-matches.data', $this->group))
            ->assertOk()
            ->assertJsonPath('counts', ['pending' => 2, 'active' => 2, 'completed' => 2]);

        $this->assertSame(
            [$activeSoon->id, $activeLate->id, $pendingSoon->id, $pendingLate->id, $completedRecent->id, $completedOld->id, $cancelled->id],
            array_column($response->json('pre_matches'), 'id')
        );
    }

    public function test_participants_are_capped_at_five_and_my_status_voted(): void
    {
        $preMatch = $this->preMatch('active', now()->addDay());
        $authors = collect(range(1, 7))->map(fn () => $this->memberUser());
        $propositions = $authors->map(fn (User $author) => $this->proposition($preMatch, $author));
        $this->proposition($preMatch, $authors[0]); // segunda propuesta del mismo autor: no cuenta doble

        $voter = $this->memberUser();
        PreMatchVote::create(['pre_match_proposition_id' => $propositions[0]->id, 'user_id' => $voter->id, 'approved' => true]);

        $response = $this->actingAs($voter)
            ->getJson(route('groups.pre-matches.data', $this->group))
            ->assertOk()
            ->assertJsonPath('pre_matches.0.participants_count', 8) // 7 autores + creador
            ->assertJsonPath('pre_matches.0.propositions_count', 8)
            ->assertJsonPath('pre_matches.0.my_status', 'voted');

        $this->assertCount(5, $response->json('pre_matches.0.participants'));
    }

    public function test_penalties_are_latest_ten_and_private(): void
    {
        $preMatch = $this->preMatch('completed', now()->subDay());
        $loser = $this->memberUser(['email' => 'loser@example.test', 'google_id' => 'google-secret']);
        foreach (range(1, 12) as $i) {
            $penalty = GroupPenalty::create([
                'group_id' => $this->group->id,
                'user_id' => $loser->id,
                'pre_match_id' => $preMatch->id,
                'penalty_type' => 'POINTS',
                'penalty_data' => ['points' => 100 * $i],
                'penalty_description' => "Castigo {$i}",
                'is_resolved' => $i % 2 === 0,
            ]);
            DB::table('group_penalties')->where('id', $penalty->id)->update(['created_at' => now()->subMinutes(100 - $i)]);
        }

        $response = $this->actingAs($this->member)
            ->getJson(route('groups.pre-matches.data', $this->group))
            ->assertOk()
            ->assertJsonCount(10, 'penalties')
            ->assertJsonPath('penalties.0.description', 'Castigo 12')
            ->assertJsonPath('penalties.0.points', 1200)
            ->assertJsonPath('penalties.0.fulfilled', true)
            ->assertJsonPath('penalties.0.user.user_id', $loser->id)
            ->assertJsonPath('penalties.0.pre_match_id', $preMatch->id);

        $body = $response->getContent();
        $this->assertStringNotContainsString('example.test', $body);
        $this->assertStringNotContainsString('google-secret', $body);
    }

    public function test_public_group_can_create_only_for_admin(): void
    {
        $this->group->update(['category' => 'public']);

        $this->actingAs($this->member)
            ->getJson(route('groups.pre-matches.data', $this->group))
            ->assertOk()
            ->assertJsonPath('group.is_public', true)
            ->assertJsonPath('can_create', false);
    }

    public function test_no_n_plus_one(): void
    {
        $preMatch = $this->preMatch('pending', now()->addDay());
        $this->proposition($preMatch, $this->memberUser());
        $few = $this->countQueries();

        foreach (range(1, 5) as $i) {
            $preMatch = $this->preMatch($i % 2 ? 'active' : 'completed', now()->addDays($i));
            foreach (range(1, 3) as $j) {
                $author = $this->memberUser();
                $proposition = $this->proposition($preMatch, $author);
                PreMatchVote::create(['pre_match_proposition_id' => $proposition->id, 'user_id' => $this->member->id, 'approved' => true]);
                GroupPenalty::create(['group_id' => $this->group->id, 'user_id' => $author->id, 'pre_match_id' => $preMatch->id, 'penalty_type' => 'SOCIAL', 'penalty_description' => 'x', 'is_resolved' => false]);
            }
        }
        $many = $this->countQueries();

        $this->assertSame($few, $many, 'Query count must not grow with pre-matches, propositions or penalties');
    }

    private function countQueries(): int
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $this->actingAs($this->member)->getJson(route('groups.pre-matches.data', $this->group))->assertOk();

        return $count;
    }

    // ---- GET /api/pre-matches ------------------------------------------------

    public function test_api_index_rejects_a_foreign_group(): void
    {
        $outsider = User::factory()->create();
        $this->preMatch('pending', now()->addDay());

        $this->actingAs($outsider)
            ->getJson('/api/pre-matches?group_id='.$this->group->id)
            ->assertForbidden();

        $this->actingAs($this->member)
            ->getJson('/api/pre-matches?group_id='.$this->group->id)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_api_index_without_group_only_lists_my_groups_unless_admin(): void
    {
        $mine = $this->preMatch('pending', now()->addDay());
        $stranger = User::factory()->create();
        $foreignGroup = $this->groupWith($stranger);
        $foreign = $this->preMatch('pending', now()->addDay(), ['created_by' => $stranger->id], $foreignGroup);

        $ids = array_column($this->actingAs($this->member)->getJson('/api/pre-matches')->assertOk()->json('data'), 'id');
        $this->assertSame([$mine->id], $ids);

        $adminIds = array_column($this->actingAs($this->admin())->getJson('/api/pre-matches')->assertOk()->json('data'), 'id');
        $this->assertEqualsCanonicalizing([$mine->id, $foreign->id], $adminIds);
    }

    public function test_api_index_and_show_do_not_leak_private_fields(): void
    {
        $this->member->forceFill(['google_id' => 'google-secret'])->save();
        $preMatch = $this->preMatch('pending', now()->addDay());
        $this->proposition($preMatch, $this->member);

        foreach (['/api/pre-matches?group_id='.$this->group->id, '/api/pre-matches/'.$preMatch->id] as $url) {
            $body = $this->actingAs($this->member)->getJson($url)->assertOk()->getContent();

            $this->assertStringNotContainsString('member@example.test', $body, $url);
            $this->assertStringNotContainsString('google-secret', $body, $url);
            $this->assertStringNotContainsString('"code"', $body, $url);
        }
    }

    public function test_api_show_rejects_non_members(): void
    {
        $preMatch = $this->preMatch('pending', now()->addDay());

        $this->actingAs(User::factory()->create())->getJson('/api/pre-matches/'.$preMatch->id)->assertForbidden();
        $this->actingAs($this->admin())->getJson('/api/pre-matches/'.$preMatch->id)->assertOk()->assertJsonPath('id', $preMatch->id);
    }
}
