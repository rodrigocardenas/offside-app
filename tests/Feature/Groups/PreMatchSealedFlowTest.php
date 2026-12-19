<?php

namespace Tests\Feature\Groups;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\GroupPenalty;
use App\Models\PreMatch;
use App\Models\PreMatchEvent;
use App\Models\PreMatchProposition;
use App\Models\PreMatchVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T109 / C19: voto cambiable, sellado (active) por unanimidad, vuelta a pending y perdedores
 * solo entre autores de propuestas aprobadas.
 */
class PreMatchSealedFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $a;

    private User $b;

    private User $c;

    private Group $group;

    private PreMatch $preMatch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = User::factory()->create();
        $this->b = User::factory()->create();
        $this->c = User::factory()->create();
        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $this->a->id, 'expires_at' => now()->addMonth()]);
        $this->group->users()->attach([$this->a->id => ['points' => 1000], $this->b->id => ['points' => 1000], $this->c->id => ['points' => 1000]]);

        $match = FootballMatch::create([
            'home_team' => 'Real Madrid', 'away_team' => 'Bayern', 'date' => now()->addDay(), 'league' => 'CL', 'status' => 'Not Started',
        ]);
        $this->preMatch = PreMatch::create([
            'football_match_id' => $match->id,
            'group_id' => $this->group->id,
            'created_by' => $this->a->id,
            'penalty_type' => 'POINTS',
            'penalty_points' => 500,
            'status' => 'pending',
        ]);
    }

    private function propose(User $user, string $action = 'Gol de cabeza'): PreMatchProposition
    {
        $id = $this->actingAs($user)
            ->postJson("/api/pre-matches/{$this->preMatch->id}/propositions", ['action' => $action])
            ->assertCreated()->json('id');

        return PreMatchProposition::findOrFail($id);
    }

    private function vote(User $user, PreMatchProposition $proposition, bool $approved)
    {
        return $this->actingAs($user)->postJson("/api/pre-match-propositions/{$proposition->id}/vote", ['approved' => $approved]);
    }

    private function seal(PreMatchProposition $proposition): void
    {
        $this->vote($this->b, $proposition, true)->assertOk();
        $this->vote($this->c, $proposition, true)->assertOk();
    }

    public function test_member_can_change_vote_and_counters_are_recalculated(): void
    {
        $proposition = $this->propose($this->a);

        $this->vote($this->b, $proposition, false)->assertOk()
            ->assertJsonPath('approval_count', 1)->assertJsonPath('rejection_count', 1);

        $this->vote($this->b, $proposition, true)->assertOk()
            ->assertJsonPath('approval_count', 2)->assertJsonPath('rejection_count', 0);

        $this->assertSame(1, PreMatchVote::where('user_id', $this->b->id)->count());
        $fresh = $proposition->fresh();
        $this->assertSame(2, (int) $fresh->approved_votes);
        $this->assertSame(2, (int) $fresh->votes_count);
        $this->assertSame('pending', $fresh->validation_status);
    }

    public function test_author_cannot_vote_own_proposition(): void
    {
        $proposition = $this->propose($this->a);

        $this->vote($this->a, $proposition, false)->assertStatus(422)->assertJsonPath('error', 'own_proposition');
        $this->assertTrue((bool) PreMatchVote::where('user_id', $this->a->id)->value('approved'));
    }

    public function test_unanimity_seals_and_a_changed_vote_reopens(): void
    {
        $proposition = $this->propose($this->a);
        $this->assertSame('pending', $this->preMatch->fresh()->status);

        $this->seal($proposition);
        $this->assertSame('approved', $proposition->fresh()->validation_status);
        $this->assertSame('active', $this->preMatch->fresh()->status);

        // Un miembro cambia a rechazar: deja de haber unanimidad.
        $this->vote($this->c, $proposition, false)->assertOk();
        $this->assertSame('pending', $proposition->fresh()->validation_status);
        $this->assertSame('pending', $this->preMatch->fresh()->status);

        // Vuelve a aprobar: sellado otra vez.
        $this->vote($this->c, $proposition, true)->assertOk();
        $this->assertSame('active', $this->preMatch->fresh()->status);
    }

    public function test_new_proposition_on_active_pre_match_returns_to_pending(): void
    {
        $this->seal($this->propose($this->a));
        $this->assertSame('active', $this->preMatch->fresh()->status);

        $this->propose($this->b, 'Penal');
        $this->assertSame('pending', $this->preMatch->fresh()->status);
    }

    public function test_deleting_the_only_pending_proposition_seals_the_rest(): void
    {
        $first = $this->propose($this->a);
        $this->seal($first);
        $second = $this->propose($this->b, 'Penal');
        $this->assertSame('pending', $this->preMatch->fresh()->status);

        $this->actingAs($this->b)->deleteJson("/api/pre-match-propositions/{$second->id}")->assertOk();
        $this->assertSame('active', $this->preMatch->fresh()->status);

        // Sin propuestas no hay sellado.
        $this->preMatch->update(['status' => 'active']);
        PreMatchProposition::whereKey($first->id)->update(['approved_votes' => 1, 'validation_status' => 'pending']);
        $this->actingAs($this->a)->deleteJson("/api/pre-match-propositions/{$first->id}")->assertOk();
        $this->assertSame('pending', $this->preMatch->fresh()->status);
    }

    public function test_a_vote_change_emits_a_single_vote_event(): void
    {
        $proposition = $this->propose($this->a);

        $this->vote($this->b, $proposition, true)->assertOk();
        $this->assertSame(1, PreMatchEvent::where('event_type', 'vote.created')
            ->get()->filter(fn ($e) => (int) (is_array($e->payload) ? $e->payload['user_id'] ?? 0 : (json_decode($e->payload, true)['user_id'] ?? 0)) === $this->b->id)->count());

        $before = PreMatchEvent::where('event_type', 'vote.created')->count();
        $this->vote($this->b, $proposition, false)->assertOk();
        $this->assertSame($before + 1, PreMatchEvent::where('event_type', 'vote.created')->count());
    }

    public function test_status_change_emits_one_event(): void
    {
        $proposition = $this->propose($this->a);
        $this->vote($this->b, $proposition, true)->assertOk();
        $before = PreMatchEvent::where('event_type', 'status.pending_to_active')->count();

        $this->vote($this->c, $proposition, true)->assertOk();

        $this->assertSame($before + 1, PreMatchEvent::where('event_type', 'status.pending_to_active')->count());
    }

    public function test_detail_can_vote_stays_true_after_voting_and_false_for_author(): void
    {
        $proposition = $this->propose($this->a);
        $this->vote($this->b, $proposition, false)->assertOk();

        $url = route('groups.pre-matches.detail-data', [$this->group, $this->preMatch]);

        $this->actingAs($this->b)->getJson($url)->assertOk()
            ->assertJsonPath('propositions.0.my_vote', false)
            ->assertJsonPath('propositions.0.can_vote', true);

        $this->actingAs($this->a)->getJson($url)->assertOk()
            ->assertJsonPath('propositions.0.can_vote', false);
    }

    public function test_resolve_only_accepts_authors_of_approved_propositions(): void
    {
        $approved = $this->propose($this->a);
        $this->seal($approved);
        $this->propose($this->b, 'Penal'); // pendiente: su autor no puede perder
        $url = "/api/pre-matches/{$this->preMatch->id}/resolve";

        // Pending no es perdedor posible; el miembro sin propuesta tampoco.
        foreach ([$this->b->id, $this->c->id] as $invalid) {
            $this->actingAs($this->a)->putJson($url, ['loser_ids' => [$invalid], 'penalty_points' => 100])
                ->assertStatus(422)->assertJsonPath('error', 'invalid_losers');
        }
        // Mezcla valido + invalido: no escribe nada.
        $this->actingAs($this->a)->putJson($url, ['loser_ids' => [$this->a->id, $this->c->id], 'penalty_points' => 100])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_losers');
        $this->assertSame(0, GroupPenalty::count());
        $this->assertNotSame('completed', $this->preMatch->fresh()->status);

        $this->actingAs($this->a)->putJson($url, ['loser_ids' => [$this->a->id], 'penalty_points' => 100])->assertOk();
        $this->assertSame(1, GroupPenalty::count());
        $this->assertSame('Penitencia del Pre Match', GroupPenalty::first()->penalty_description);
        $this->assertSame('completed', $this->preMatch->fresh()->status);
    }

    public function test_resolve_with_empty_losers_still_closes_without_penalties(): void
    {
        $this->propose($this->a);

        $this->actingAs($this->a)->putJson("/api/pre-matches/{$this->preMatch->id}/resolve", ['loser_ids' => [], 'penalty_points' => 100])
            ->assertOk();

        $this->assertSame(0, GroupPenalty::count());
        $this->assertSame('completed', $this->preMatch->fresh()->status);
    }
}
