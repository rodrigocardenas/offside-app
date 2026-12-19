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
 * Contrato C10 (T69): GET groups.pre-matches.detail-data y reglas compartidas con el API.
 */
class GroupPreMatchDetailDataTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $member;

    private Group $group;

    private PreMatch $preMatch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creator = User::factory()->create(['email' => 'creator@example.test']);
        $this->member = User::factory()->create(['email' => 'member@example.test', 'google_id' => 'google-secret']);
        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $this->creator->id, 'expires_at' => now()->addMonth()]);
        $this->group->users()->attach([$this->creator->id => ['points' => 1000], $this->member->id => ['points' => 1000]]);
        $this->preMatch = $this->makePreMatch($this->group, 'pending');
    }

    private function makePreMatch(Group $group, string $status): PreMatch
    {
        $match = FootballMatch::create([
            'home_team' => 'Real Madrid', 'away_team' => 'Bayern', 'date' => now()->addDay(), 'league' => 'CL', 'status' => 'Not Started',
        ]);

        $preMatch = PreMatch::create([
            'football_match_id' => $match->id,
            'group_id' => $group->id,
            'created_by' => $this->creator->id,
            'penalty_type' => 'POINTS',
            'penalty_points' => 500,
            'penalty_description' => 'Cena',
            'status' => $status,
        ]);
        // C21: creador y miembro participan.
        $preMatch->participants()->createMany([['user_id' => $this->creator->id], ['user_id' => $this->member->id]]);

        return $preMatch;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function memberUser(): User
    {
        $user = User::factory()->create();
        $this->group->users()->attach($user->id);

        return $user;
    }

    private function proposition(User $author, string $action = 'Gol de cabeza'): PreMatchProposition
    {
        $this->preMatch->participants()->firstOrCreate(['user_id' => $author->id]); // C21
        $proposition = PreMatchProposition::create([
            'pre_match_id' => $this->preMatch->id,
            'user_id' => $author->id,
            'action' => $action,
            'validation_status' => 'pending',
            'approved_votes' => 1,
            'votes_count' => 1,
        ]);
        $this->vote($proposition, $author, true);

        return $proposition;
    }

    private function vote(PreMatchProposition $proposition, User $user, bool $approved): void
    {
        PreMatchVote::create(['pre_match_proposition_id' => $proposition->id, 'user_id' => $user->id, 'approved' => $approved]);
    }

    private function url(?PreMatch $preMatch = null, ?Group $group = null): string
    {
        return route('groups.pre-matches.detail-data', [$group ?? $this->group, $preMatch ?? $this->preMatch]);
    }

    public function test_member_gets_the_contract_payload(): void
    {
        $proposition = $this->proposition($this->creator);
        $this->vote($proposition, $this->member, false);

        $response = $this->actingAs($this->member)->getJson($this->url())->assertOk()
            ->assertJsonPath('pre_match.id', $this->preMatch->id)
            ->assertJsonPath('pre_match.status', 'pending')
            ->assertJsonPath('pre_match.penalty', ['type' => 'POINTS', 'points' => 500, 'description' => 'Cena'])
            ->assertJsonPath('pre_match.creator.user_id', $this->creator->id)
            ->assertJsonPath('group.url', "/groups/{$this->group->id}")
            ->assertJsonPath('group.members_count', 2)
            ->assertJsonPath('match.home.name', 'Real Madrid')
            ->assertJsonPath('match.score', null)
            ->assertJsonPath('me', [
                'user_id' => $this->member->id, 'can_propose' => true, 'can_resolve' => false, 'is_creator' => false,
                'is_participant' => true, 'can_join' => false, 'join_block' => null, 'can_leave' => true, 'points' => 1000,
            ])
            ->assertJsonPath('propositions.0.id', $proposition->id)
            ->assertJsonPath('propositions.0.author.user_id', $this->creator->id)
            ->assertJsonPath('propositions.0.approvals', 1)
            ->assertJsonPath('propositions.0.rejections', 1)
            ->assertJsonPath('propositions.0.votes_needed', 2)
            ->assertJsonPath('propositions.0.approvers.0.user_id', $this->creator->id)
            ->assertJsonPath('propositions.0.rejectors.0.user_id', $this->member->id)
            ->assertJsonPath('propositions.0.my_vote', false)
            ->assertJsonPath('propositions.0.can_vote', true) // C19: puede cambiar su voto
            ->assertJsonPath('propositions.0.can_delete', false)
            ->assertJsonPath('resolution', null)
            ->assertJsonPath('polling', ['events_url' => "/api/pre-matches/{$this->preMatch->id}/events-poll", 'interval_s' => 10]);

        $this->assertSame(['user_id', 'name', 'avatar_url'], array_keys($response->json('propositions.0.author')));
        $body = $response->getContent();
        $this->assertStringNotContainsString('example.test', $body);
        $this->assertStringNotContainsString('google-secret', $body);
    }

    public function test_access_non_member_admin_and_foreign_pre_match(): void
    {
        $this->actingAs(User::factory()->create())->getJson($this->url())
            ->assertForbidden()->assertJsonPath('error', 'not_member');

        $this->actingAs($this->admin())->getJson($this->url())->assertOk()
            ->assertJsonPath('me.can_propose', false)
            ->assertJsonPath('me.can_resolve', true);

        $otherGroup = Group::factory()->create(['created_by' => $this->creator->id]);
        $foreign = $this->makePreMatch($otherGroup, 'pending');
        $this->actingAs($this->member)->getJson($this->url($foreign))->assertNotFound();
    }

    public function test_can_flags_by_role(): void
    {
        $mine = $this->proposition($this->member, 'Mia');
        $theirs = $this->proposition($this->creator, 'Suya');

        $asMember = collect($this->actingAs($this->member)->getJson($this->url())->assertOk()
            ->assertJsonPath('me.can_propose', false) // ya tiene propuesta
            ->json('propositions'))->keyBy('id');
        $this->assertTrue($asMember[$mine->id]['can_delete']);
        $this->assertFalse($asMember[$mine->id]['can_vote']);
        $this->assertSame(true, $asMember[$mine->id]['my_vote']);
        $this->assertTrue($asMember[$theirs->id]['can_vote']);
        $this->assertNull($asMember[$theirs->id]['my_vote']);
        $this->assertFalse($asMember[$theirs->id]['can_delete']);

        $this->actingAs($this->creator)->getJson($this->url())->assertOk()
            ->assertJsonPath('me.can_resolve', true)
            ->assertJsonPath('me.is_creator', true);
    }

    public function test_fully_approved_proposition_cannot_be_deleted(): void
    {
        $mine = $this->proposition($this->member);
        $this->vote($mine, $this->creator, true);
        $mine->update(['approved_votes' => 2]);

        $this->actingAs($this->member)->getJson($this->url())->assertOk()
            ->assertJsonPath('propositions.0.can_delete', false);
    }

    public function test_can_flags_by_status_and_resolution(): void
    {
        $this->proposition($this->creator);
        $this->preMatch->update(['status' => 'completed']);
        GroupPenalty::create([
            'group_id' => $this->group->id, 'user_id' => $this->member->id, 'pre_match_id' => $this->preMatch->id,
            'penalty_type' => 'POINTS', 'penalty_data' => ['points' => 500], 'penalty_description' => 'x', 'is_resolved' => true,
        ]);

        $this->actingAs($this->member)->getJson($this->url())->assertOk()
            ->assertJsonPath('me.can_propose', false)
            ->assertJsonPath('propositions.0.can_vote', false)
            ->assertJsonPath('resolution.loser_ids', [$this->member->id]);

        $this->actingAs($this->creator)->getJson($this->url())->assertOk()
            ->assertJsonPath('me.can_resolve', false);
    }

    public function test_creator_who_left_cannot_resolve(): void
    {
        $this->group->users()->detach($this->creator->id);
        $this->group->users()->attach($this->creator->id); // vuelve: puede
        $this->actingAs($this->creator)->getJson($this->url())->assertOk()->assertJsonPath('me.can_resolve', true);

        $this->group->users()->detach($this->creator->id);
        $this->actingAs($this->creator)->getJson($this->url())->assertForbidden();
    }

    public function test_voters_are_capped_at_five(): void
    {
        $proposition = $this->proposition($this->creator);
        foreach (range(1, 7) as $i) {
            $this->vote($proposition, $this->memberUser(), true);
        }

        $response = $this->actingAs($this->member)->getJson($this->url())->assertOk()
            ->assertJsonPath('propositions.0.approvals', 8);
        $this->assertCount(5, $response->json('propositions.0.approvers'));
    }

    public function test_no_n_plus_one(): void
    {
        $this->proposition($this->creator);
        $few = $this->countQueries();

        foreach (range(1, 5) as $i) {
            $author = $this->memberUser();
            $proposition = $this->proposition($author, "Accion {$i}");
            foreach (range(1, 3) as $j) {
                $this->vote($proposition, $this->memberUser(), $j % 2 === 0);
            }
        }
        $many = $this->countQueries();

        $this->assertSame($few, $many, 'Query count must not grow with propositions or votes');
    }

    private function countQueries(): int
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $this->actingAs($this->member)->getJson($this->url())->assertOk();

        return $count;
    }

    // ---- Reglas compartidas aplicadas en el API ---------------------------------

    public function test_api_rejects_a_second_proposition_and_closed_pre_matches(): void
    {
        $url = "/api/pre-matches/{$this->preMatch->id}/propositions";

        $this->actingAs($this->member)->postJson($url, ['action' => 'Primera'])->assertCreated();
        $this->actingAs($this->member)->postJson($url, ['action' => 'Segunda'])
            ->assertStatus(422)->assertJsonPath('error', 'already_proposed');

        $proposition = PreMatchProposition::where('user_id', $this->member->id)->first();
        $this->preMatch->update(['status' => 'cancelled']);

        $this->actingAs($this->creator)->postJson($url, ['action' => 'Tarde'])
            ->assertStatus(422)->assertJsonPath('error', 'pre_match_closed');
        $this->actingAs($this->creator)->postJson("/api/pre-match-propositions/{$proposition->id}/vote", ['approved' => true])
            ->assertStatus(422)->assertJsonPath('error', 'pre_match_closed');
        $this->assertSame(1, PreMatchProposition::count());
    }

    public function test_api_cannot_resolve_twice(): void
    {
        $url = "/api/pre-matches/{$this->preMatch->id}/resolve";
        $body = ['loser_ids' => [$this->member->id], 'penalty_points' => 200];
        $this->proposition($this->member)->update(['validation_status' => 'approved']);

        $this->actingAs($this->creator)->putJson($url, $body)->assertOk();
        $this->actingAs($this->creator)->putJson($url, $body)
            ->assertStatus(422)->assertJsonPath('error', 'pre_match_closed');

        $this->assertSame(1, GroupPenalty::count());
        $this->assertSame(800, (int) DB::table('group_user')->where('user_id', $this->member->id)->value('points'));
    }
}
