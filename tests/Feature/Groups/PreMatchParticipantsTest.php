<?php

namespace Tests\Feature\Groups;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\PreMatch;
use App\Models\PreMatchEvent;
use App\Models\PreMatchProposition;
use App\Models\PreMatchVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T113 / C21: participantes del Pre Match, minimo de puntos y sellado sobre participantes.
 */
class PreMatchParticipantsTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $b;

    private User $c;

    private User $outsider;

    private Group $group;

    private FootballMatch $match;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creator = User::factory()->create();
        $this->b = User::factory()->create();
        $this->c = User::factory()->create();
        $this->outsider = User::factory()->create();
        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $this->creator->id, 'expires_at' => now()->addMonth()]);
        $this->group->users()->attach([
            $this->creator->id => ['points' => 1000],
            $this->b->id => ['points' => 1000],
            $this->c->id => ['points' => 100],
        ]);
        $this->match = FootballMatch::create([
            'home_team' => 'Real Madrid', 'away_team' => 'Bayern', 'date' => now()->addDay(), 'league' => 'CL', 'status' => 'Not Started',
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function preMatch(string $type = 'POINTS', int $points = 500, string $status = 'pending', bool $creatorJoins = true): PreMatch
    {
        $preMatch = PreMatch::create([
            'football_match_id' => $this->match->id,
            'group_id' => $this->group->id,
            'created_by' => $this->creator->id,
            'penalty_type' => $type,
            'penalty_points' => $type === 'POINTS' ? $points : null,
            'penalty_description' => $type === 'SOCIAL' ? 'Cena' : null,
            'status' => $status,
        ]);
        if ($creatorJoins) {
            $preMatch->participants()->create(['user_id' => $this->creator->id]);
        }

        return $preMatch;
    }

    private function join(User $user, PreMatch $preMatch)
    {
        return $this->actingAs($user)->postJson("/api/pre-matches/{$preMatch->id}/join");
    }

    private function propose(User $user, PreMatch $preMatch, string $action = 'Gol'): PreMatchProposition
    {
        return PreMatchProposition::findOrFail(
            $this->actingAs($user)->postJson("/api/pre-matches/{$preMatch->id}/propositions", ['action' => $action])->assertCreated()->json('id')
        );
    }

    private function vote(User $user, PreMatchProposition $proposition, bool $approved)
    {
        return $this->actingAs($user)->postJson("/api/pre-match-propositions/{$proposition->id}/vote", ['approved' => $approved]);
    }

    // ---- crear -------------------------------------------------------------------------

    public function test_creating_points_pre_match_requires_enough_points_and_adds_the_creator(): void
    {
        $body = [
            'football_match_id' => $this->match->id, 'group_id' => $this->group->id, 'penalty_type' => 'POINTS', 'penalty_points' => 500,
        ];

        // c solo tiene 100 puntos.
        $this->actingAs($this->c)->postJson('/api/pre-matches', $body)
            ->assertStatus(422)
            ->assertJsonPath('error', 'not_enough_points')
            ->assertJsonPath('required', 500)
            ->assertJsonPath('current', 100);
        $this->assertSame(0, PreMatch::count());

        $id = $this->actingAs($this->creator)->postJson('/api/pre-matches', $body)->assertCreated()->json('id');
        $this->assertDatabaseHas('pre_match_participants', ['pre_match_id' => $id, 'user_id' => $this->creator->id]);

        // SOCIAL no exige puntos y tambien mete al creador.
        $social = $this->actingAs($this->c)->postJson('/api/pre-matches', [
            'football_match_id' => $this->match->id, 'group_id' => $this->group->id, 'penalty_type' => 'SOCIAL', 'penalty_description' => 'Cena',
        ])->assertCreated()->json('id');
        $this->assertDatabaseHas('pre_match_participants', ['pre_match_id' => $social, 'user_id' => $this->c->id]);
    }

    // ---- unirse ------------------------------------------------------------------------

    public function test_join_rules(): void
    {
        $preMatch = $this->preMatch();

        $this->join($this->outsider, $preMatch)->assertForbidden()->assertJsonPath('error', 'not_member');

        // Sin puntos suficientes (100 < 500).
        $this->join($this->c, $preMatch)->assertStatus(422)
            ->assertJsonPath('error', 'not_enough_points')->assertJsonPath('required', 500)->assertJsonPath('current', 100);

        $this->join($this->b, $preMatch)->assertOk()->assertJsonPath('participants_count', 2);
        $this->join($this->b, $preMatch)->assertStatus(422)->assertJsonPath('error', 'already_joined');
        $this->assertSame(2, $preMatch->participants()->count());
        $this->assertSame(1, PreMatchEvent::where('event_type', 'participant.joined')->count());

        // Sellado: no se puede unir.
        $preMatch->update(['status' => 'active']);
        $this->group->users()->updateExistingPivot($this->c->id, ['points' => 1000]);
        $this->join($this->c, $preMatch)->assertStatus(422)->assertJsonPath('error', 'pre_match_sealed');
    }

    public function test_social_pre_match_does_not_check_points(): void
    {
        $preMatch = $this->preMatch('SOCIAL');

        $this->join($this->c, $preMatch)->assertOk();
    }

    public function test_propose_and_vote_require_joining(): void
    {
        $preMatch = $this->preMatch();
        $proposition = $this->propose($this->creator, $preMatch);

        $this->actingAs($this->b)->postJson("/api/pre-matches/{$preMatch->id}/propositions", ['action' => 'X'])
            ->assertForbidden()->assertJsonPath('error', 'not_participant');
        $this->vote($this->b, $proposition, true)->assertForbidden()->assertJsonPath('error', 'not_participant');
        $this->assertSame(0, PreMatchVote::where('user_id', $this->b->id)->count());

        $this->join($this->b, $preMatch)->assertOk();
        $this->vote($this->b, $proposition, true)->assertOk();
    }

    // ---- unanimidad y sellado ------------------------------------------------------------

    public function test_unanimity_counts_participants_not_group_members(): void
    {
        $preMatch = $this->preMatch();
        $this->join($this->b, $preMatch)->assertOk(); // c es miembro del grupo pero no participa

        $first = $this->propose($this->creator, $preMatch);
        $this->vote($this->b, $first, true)->assertOk();

        $this->assertSame('approved', $first->fresh()->validation_status, '2 participants, both approved');

        $detail = $this->actingAs($this->b)->getJson(route('groups.pre-matches.detail-data', [$this->group, $preMatch]))->assertOk();
        $this->assertSame(2, $detail->json('propositions.0.votes_needed'));
    }

    public function test_sealing_needs_two_participants_each_with_a_proposition(): void
    {
        $preMatch = $this->preMatch();

        // Un solo participante con propuesta aprobada: no sella.
        $mine = $this->propose($this->creator, $preMatch);
        $this->assertSame('approved', $mine->fresh()->validation_status);
        $this->assertSame('pending', $preMatch->fresh()->status);

        // Se une b sin propuesta: la de creador pasa a pending (hay que aprobarla) y no sella.
        $this->join($this->b, $preMatch)->assertOk();
        $this->assertSame('pending', $mine->fresh()->validation_status);
        $this->vote($this->b, $mine->fresh(), true)->assertOk();
        $this->assertSame('pending', $preMatch->fresh()->status, 'b has no proposition');

        // b propone y el creador aprueba: sellado.
        $theirs = $this->propose($this->b, $preMatch, 'Penal');
        $this->vote($this->creator, $theirs, true)->assertOk();
        $this->assertSame('active', $preMatch->fresh()->status);
    }

    public function test_joining_lowers_approval_of_existing_propositions(): void
    {
        $preMatch = $this->preMatch();
        $this->join($this->b, $preMatch)->assertOk();
        $first = $this->propose($this->creator, $preMatch);
        $this->vote($this->b, $first, true)->assertOk();
        $this->assertSame('approved', $first->fresh()->validation_status);

        $this->group->users()->updateExistingPivot($this->c->id, ['points' => 1000]);
        $this->join($this->c, $preMatch)->assertOk();

        $fresh = $first->fresh();
        $this->assertSame('pending', $fresh->validation_status);
        $this->assertSame(2, (int) $fresh->approved_votes);
    }

    // ---- salir y quitar ------------------------------------------------------------------

    public function test_leaving_removes_proposition_and_votes_and_can_seal(): void
    {
        $preMatch = $this->preMatch('SOCIAL');
        $this->join($this->b, $preMatch)->assertOk();
        $this->join($this->c, $preMatch)->assertOk();

        $a = $this->propose($this->creator, $preMatch, 'A');
        $b = $this->propose($this->b, $preMatch, 'B');
        $c = $this->propose($this->c, $preMatch, 'C');
        // creador y b aprueban todo; c rechaza la de b.
        $this->vote($this->b, $a, true)->assertOk();
        $this->vote($this->c, $a, true)->assertOk();
        $this->vote($this->creator, $b, true)->assertOk();
        $this->vote($this->c, $b, false)->assertOk();
        $this->vote($this->creator, $c, true)->assertOk();
        $this->vote($this->b, $c, true)->assertOk();
        $this->assertSame('pending', $preMatch->fresh()->status);

        // b sale: se borra su propuesta y sus votos; quedan creador y c, todo aprobado -> sellado.
        $this->actingAs($this->b)->deleteJson("/api/pre-matches/{$preMatch->id}/participants/me")
            ->assertOk()->assertJsonPath('participants_count', 2);

        $this->assertDatabaseMissing('pre_match_propositions', ['id' => $b->id]);
        $this->assertSame(0, PreMatchVote::where('user_id', $this->b->id)->count());
        $this->assertSame('approved', $a->fresh()->validation_status);
        $this->assertSame('active', $preMatch->fresh()->status);
        $this->assertSame(1, PreMatchEvent::where('event_type', 'participant.left')->count());
    }

    public function test_leave_restrictions(): void
    {
        $preMatch = $this->preMatch('SOCIAL');
        $url = "/api/pre-matches/{$preMatch->id}/participants/me";

        $this->actingAs($this->creator)->deleteJson($url)->assertStatus(422)->assertJsonPath('error', 'creator_cannot_leave');
        $this->actingAs($this->b)->deleteJson($url)->assertStatus(422)->assertJsonPath('error', 'not_participant');

        $this->join($this->b, $preMatch)->assertOk();
        $preMatch->update(['status' => 'active']);
        $this->actingAs($this->b)->deleteJson($url)->assertStatus(422)->assertJsonPath('error', 'pre_match_sealed');
        $this->assertTrue($preMatch->isParticipant($this->b));
    }

    public function test_only_creator_or_admin_removes_and_never_the_creator(): void
    {
        $preMatch = $this->preMatch('SOCIAL');
        $this->join($this->b, $preMatch)->assertOk();
        $this->join($this->c, $preMatch)->assertOk();
        $removeB = "/api/pre-matches/{$preMatch->id}/participants/{$this->b->id}";

        $this->actingAs($this->c)->deleteJson($removeB)->assertForbidden()->assertJsonPath('error', 'forbidden');
        $this->actingAs($this->outsider)->deleteJson($removeB)->assertForbidden();
        $this->actingAs($this->b)->deleteJson("/api/pre-matches/{$preMatch->id}/participants/{$this->c->id}")->assertForbidden();

        $this->actingAs($this->creator)->deleteJson("/api/pre-matches/{$preMatch->id}/participants/{$this->creator->id}")
            ->assertStatus(422)->assertJsonPath('error', 'cannot_remove_creator');
        $this->actingAs($this->admin())->deleteJson("/api/pre-matches/{$preMatch->id}/participants/{$this->creator->id}")
            ->assertStatus(422)->assertJsonPath('error', 'cannot_remove_creator');

        $this->actingAs($this->creator)->deleteJson($removeB)->assertOk()->assertJsonPath('participants_count', 2);
        $this->assertFalse($preMatch->isParticipant($this->b));
        $this->actingAs($this->creator)->deleteJson($removeB)->assertStatus(422)->assertJsonPath('error', 'not_participant');

        // Admin de la app tambien puede, pero no con el desafio sellado.
        $this->actingAs($this->admin())->deleteJson("/api/pre-matches/{$preMatch->id}/participants/{$this->c->id}")->assertOk();
        $this->join($this->b, $preMatch)->assertOk();
        $preMatch->update(['status' => 'active']);
        $this->actingAs($this->creator)->deleteJson($removeB)->assertStatus(422)->assertJsonPath('error', 'pre_match_sealed');
        $this->assertSame(2, PreMatchEvent::where('event_type', 'participant.removed')->count());
    }

    // ---- payloads ----------------------------------------------------------------------

    public function test_detail_payload_has_participants_and_join_info(): void
    {
        $preMatch = $this->preMatch();
        $this->join($this->b, $preMatch)->assertOk();
        $this->propose($this->b, $preMatch);
        $url = route('groups.pre-matches.detail-data', [$this->group, $preMatch]);

        // Creador: gestiona, ve can_remove sobre b pero no sobre si mismo.
        $creator = $this->actingAs($this->creator)->getJson($url)->assertOk()
            ->assertJsonPath('me.is_participant', true)
            ->assertJsonPath('me.can_join', false)
            ->assertJsonPath('me.can_leave', false)
            ->assertJsonPath('me.points', 1000);
        $participants = collect($creator->json('participants'))->keyBy('user_id');
        $this->assertCount(2, $participants);
        $this->assertTrue($participants[$this->creator->id]['is_creator']);
        $this->assertFalse($participants[$this->creator->id]['can_remove']);
        $this->assertTrue($participants[$this->b->id]['can_remove']);
        $this->assertTrue($participants[$this->b->id]['has_proposition']);
        $this->assertFalse($participants[$this->creator->id]['has_proposition']);
        $this->assertSame(['user_id', 'name', 'avatar_url', 'is_creator', 'has_proposition', 'can_remove'], array_keys($participants[$this->b->id]));

        // b: participante normal.
        $this->actingAs($this->b)->getJson($url)->assertOk()
            ->assertJsonPath('me.can_leave', true)
            ->assertJsonPath('participants.1.can_remove', false);

        // c: miembro sin puntos -> bloqueado; con puntos -> puede.
        $this->actingAs($this->c)->getJson($url)->assertOk()
            ->assertJsonPath('me.is_participant', false)
            ->assertJsonPath('me.can_join', false)
            ->assertJsonPath('me.join_block', 'not_enough_points')
            ->assertJsonPath('me.can_propose', false);
        $this->group->users()->updateExistingPivot($this->c->id, ['points' => 600]);
        $this->actingAs($this->c)->getJson($url)->assertOk()->assertJsonPath('me.can_join', true)->assertJsonPath('me.join_block', null);

        // Admin que no es miembro.
        $this->actingAs($this->admin())->getJson($url)->assertOk()
            ->assertJsonPath('me.join_block', 'not_member')
            ->assertJsonPath('me.can_join', false);

        // Sellado.
        $preMatch->update(['status' => 'active']);
        $this->actingAs($this->c)->getJson($url)->assertOk()->assertJsonPath('me.join_block', 'sealed');
    }

    public function test_list_payload_has_participation_and_points(): void
    {
        $preMatch = $this->preMatch();
        $this->join($this->b, $preMatch)->assertOk();
        $url = route('groups.pre-matches.data', $this->group);

        $this->actingAs($this->b)->getJson($url)->assertOk()
            ->assertJsonPath('me.points', 1000)
            ->assertJsonPath('pre_matches.0.participants_count', 2)
            ->assertJsonPath('pre_matches.0.is_participant', true)
            ->assertJsonPath('pre_matches.0.can_join', false);

        $this->actingAs($this->c)->getJson($url)->assertOk()
            ->assertJsonPath('me.points', 100)
            ->assertJsonPath('pre_matches.0.is_participant', false)
            ->assertJsonPath('pre_matches.0.can_join', false); // 100 < 500

        $this->group->users()->updateExistingPivot($this->c->id, ['points' => 500]);
        $this->actingAs($this->c)->getJson($url)->assertOk()->assertJsonPath('pre_matches.0.can_join', true);
    }

    public function test_views_receive_my_group_points(): void
    {
        $this->actingAs($this->b)->get(route('groups.pre-matches', $this->group))
            ->assertOk()->assertViewHas('myGroupPoints', 1000);
    }
}
