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
 * T66: permisos y datos del API de Pre Match (propuestas, votos, update, resolve,
 * penalizaciones, store) y ruta fulfill retirada.
 */
class PreMatchApiPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $member;

    private User $outsider;

    private Group $group;

    private PreMatch $preMatch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creator = User::factory()->create(['email' => 'creator@example.test']);
        $this->member = User::factory()->create(['email' => 'member@example.test']);
        $this->outsider = User::factory()->create();

        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $this->creator->id, 'expires_at' => now()->addMonth()]);
        $this->group->users()->attach([$this->creator->id => ['points' => 1000], $this->member->id => ['points' => 1000]]);

        $match = FootballMatch::create([
            'home_team' => 'Real Madrid', 'away_team' => 'Bayern', 'date' => now()->addDay(), 'league' => 'CL', 'status' => 'Not Started',
        ]);

        $this->preMatch = PreMatch::create([
            'football_match_id' => $match->id,
            'group_id' => $this->group->id,
            'created_by' => $this->creator->id,
            'penalty_type' => 'POINTS',
            'penalty_points' => 500,
            'status' => 'pending',
        ]);
        // C21: creador y miembro participan.
        $this->preMatch->participants()->createMany([['user_id' => $this->creator->id], ['user_id' => $this->member->id]]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function proposition(User $author): PreMatchProposition
    {
        return PreMatchProposition::create([
            'pre_match_id' => $this->preMatch->id,
            'user_id' => $author->id,
            'action' => 'Gol de cabeza',
            'validation_status' => 'pending',
        ]);
    }

    private function approvedProposition(User $author): PreMatchProposition
    {
        $proposition = $this->proposition($author);
        $proposition->update(['validation_status' => 'approved']);

        return $proposition;
    }

    private function assertForbiddenJson($response): void
    {
        $response->assertForbidden()->assertJsonStructure(['error', 'message']);
    }

    // ---- addProposition --------------------------------------------------------

    public function test_add_proposition_requires_membership(): void
    {
        $url = "/api/pre-matches/{$this->preMatch->id}/propositions";

        $this->assertForbiddenJson($this->actingAs($this->outsider)->postJson($url, ['action' => 'X']));
        $this->assertForbiddenJson($this->actingAs($this->admin())->postJson($url, ['action' => 'X']));
        $this->assertSame(0, PreMatchProposition::count());

        $body = $this->actingAs($this->member)->postJson($url, ['action' => 'Gol de cabeza'])->assertCreated()->getContent();
        $this->assertSame(1, PreMatchProposition::count());
        $this->assertStringNotContainsString('example.test', $body);
        $this->assertStringNotContainsString('"code"', $body);
    }

    // ---- voteOnProposition -----------------------------------------------------

    public function test_vote_requires_membership(): void
    {
        $proposition = $this->proposition($this->creator);
        $url = "/api/pre-match-propositions/{$proposition->id}/vote";

        $this->assertForbiddenJson($this->actingAs($this->outsider)->postJson($url, ['approved' => true]));
        $this->assertSame(0, PreMatchVote::where('user_id', $this->outsider->id)->count());

        $response = $this->actingAs($this->member)->postJson($url, ['approved' => true])->assertOk();
        $this->assertSame(1, PreMatchVote::where('user_id', $this->member->id)->count());
        $this->assertStringNotContainsString('example.test', $response->getContent());
        $this->assertStringNotContainsString('"code"', $response->getContent());
        $response->assertJsonPath('approvers.0.id', $this->member->id);
    }

    // ---- deleteProposition -----------------------------------------------------

    public function test_delete_proposition_requires_membership_and_authorship(): void
    {
        $proposition = $this->proposition($this->member);
        $url = "/api/pre-match-propositions/{$proposition->id}";

        $this->assertForbiddenJson($this->actingAs($this->outsider)->deleteJson($url));
        $this->assertForbiddenJson($this->actingAs($this->creator)->deleteJson($url));
        $this->assertDatabaseHas('pre_match_propositions', ['id' => $proposition->id]);

        // El autor que ha salido del grupo ya no puede tocarla.
        $this->group->users()->detach($this->member->id);
        $this->assertForbiddenJson($this->actingAs($this->member)->deleteJson($url));
        $this->group->users()->attach($this->member->id);

        $this->actingAs($this->member)->deleteJson($url)->assertOk();
        $this->assertDatabaseMissing('pre_match_propositions', ['id' => $proposition->id]);
    }

    // ---- update -------------------------------------------------------------------

    public function test_update_only_creator_member_or_admin(): void
    {
        $url = "/api/pre-matches/{$this->preMatch->id}";

        $this->assertForbiddenJson($this->actingAs($this->outsider)->patchJson($url, ['status' => 'cancelled']));
        $this->assertForbiddenJson($this->actingAs($this->member)->patchJson($url, ['status' => 'cancelled']));
        $this->assertSame('pending', $this->preMatch->fresh()->status);

        $this->actingAs($this->creator)->patchJson($url, ['status' => 'active'])->assertOk();
        $this->assertSame('active', $this->preMatch->fresh()->status);

        $this->actingAs($this->admin())->patchJson($url, ['status' => 'cancelled'])->assertOk();
        $this->assertSame('cancelled', $this->preMatch->fresh()->status);
    }

    public function test_creator_who_left_the_group_cannot_update(): void
    {
        $this->group->users()->detach($this->creator->id);

        $this->assertForbiddenJson($this->actingAs($this->creator)->patchJson("/api/pre-matches/{$this->preMatch->id}", ['status' => 'cancelled']));
        $this->assertSame('pending', $this->preMatch->fresh()->status);
    }

    // ---- resolvePreMatch -----------------------------------------------------------

    public function test_resolve_only_creator_member_or_admin(): void
    {
        $url = "/api/pre-matches/{$this->preMatch->id}/resolve";
        $body = ['loser_ids' => [$this->member->id], 'penalty_points' => 200];

        $this->assertForbiddenJson($this->actingAs($this->outsider)->putJson($url, $body));
        $this->assertForbiddenJson($this->actingAs($this->member)->putJson($url, $body));
        $this->assertSame(0, GroupPenalty::count());
        $this->assertSame(1000, (int) DB::table('group_user')->where('user_id', $this->member->id)->value('points'));

        $this->approvedProposition($this->member);
        $resolved = $this->actingAs($this->creator)->putJson($url, $body)->assertOk()->getContent();
        $this->assertStringNotContainsString('example.test', $resolved);
        $this->assertStringNotContainsString('"code"', $resolved);
        $this->assertSame(1, GroupPenalty::count());
        $this->assertSame(800, (int) DB::table('group_user')->where('user_id', $this->member->id)->value('points'));
    }

    public function test_resolve_accepts_several_member_losers(): void
    {
        $this->approvedProposition($this->member);
        $this->approvedProposition($this->creator);
        $this->actingAs($this->creator)
            ->putJson("/api/pre-matches/{$this->preMatch->id}/resolve", ['loser_ids' => [$this->member->id, $this->creator->id, $this->member->id], 'penalty_points' => 100])
            ->assertOk();

        $this->assertSame(2, GroupPenalty::count(), 'duplicated ids create one penalty each user');
        $this->assertSame(900, (int) DB::table('group_user')->where('user_id', $this->member->id)->value('points'));
        $this->assertSame(900, (int) DB::table('group_user')->where('user_id', $this->creator->id)->value('points'));
        $this->assertSame('completed', $this->preMatch->fresh()->status);
    }

    public function test_resolve_without_losers_completes_without_penalties(): void
    {
        $url = "/api/pre-matches/{$this->preMatch->id}/resolve";

        $this->actingAs($this->creator)->putJson($url, ['loser_ids' => [], 'penalty_points' => 200])
            ->assertOk()
            ->assertJsonPath('pre_match.status', 'completed');

        $this->assertSame(0, GroupPenalty::count());
        $this->assertSame(1000, (int) DB::table('group_user')->where('user_id', $this->member->id)->value('points'));
        $this->assertSame('completed', $this->preMatch->fresh()->status);

        // Sigue sin poder resolverse dos veces, y loser_ids sigue siendo obligatorio.
        $this->actingAs($this->creator)->putJson($url, ['loser_ids' => [], 'penalty_points' => 200])
            ->assertStatus(422)->assertJsonPath('error', 'pre_match_closed');
    }

    public function test_resolve_still_requires_the_loser_ids_field(): void
    {
        $this->actingAs($this->creator)
            ->putJson("/api/pre-matches/{$this->preMatch->id}/resolve", ['penalty_points' => 200])
            ->assertStatus(422)->assertJsonValidationErrors('loser_ids');

        $this->actingAs($this->member)
            ->putJson("/api/pre-matches/{$this->preMatch->id}/resolve", ['loser_ids' => [], 'penalty_points' => 200])
            ->assertForbidden();
        $this->assertSame('pending', $this->preMatch->fresh()->status);
    }

    public function test_resolve_with_a_non_member_loser_is_rejected_without_side_effects(): void
    {
        $this->actingAs($this->creator)
            ->putJson("/api/pre-matches/{$this->preMatch->id}/resolve", ['loser_ids' => [$this->member->id, $this->outsider->id], 'penalty_points' => 200])
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_losers')
            ->assertJsonStructure(['error', 'message']);

        $this->assertSame(0, GroupPenalty::count());
        $this->assertSame(1000, (int) DB::table('group_user')->where('user_id', $this->member->id)->value('points'));
        $this->assertSame('pending', $this->preMatch->fresh()->status);
    }

    public function test_admin_can_resolve(): void
    {
        $this->approvedProposition($this->member);
        $this->actingAs($this->admin())
            ->putJson("/api/pre-matches/{$this->preMatch->id}/resolve", ['loser_ids' => [$this->member->id], 'penalty_points' => 100])
            ->assertOk();

        $this->assertSame('completed', $this->preMatch->fresh()->status);
    }

    // ---- getPenalties ---------------------------------------------------------------

    public function test_penalties_require_membership_and_hide_private_fields(): void
    {
        $this->member->forceFill(['google_id' => 'google-secret'])->save();
        GroupPenalty::create([
            'group_id' => $this->group->id,
            'user_id' => $this->member->id,
            'pre_match_id' => $this->preMatch->id,
            'penalty_type' => 'POINTS',
            'penalty_data' => ['points' => 200],
            'penalty_description' => 'Castigo',
            'is_resolved' => true,
        ]);
        $url = "/api/pre-matches/{$this->preMatch->id}/penalties";

        $this->assertForbiddenJson($this->actingAs($this->outsider)->getJson($url));

        foreach ([$this->member, $this->admin()] as $viewer) {
            $response = $this->actingAs($viewer)->getJson($url)->assertOk()->assertJsonCount(1, 'data');
            $body = $response->getContent();

            $this->assertSame($this->member->id, $response->json('data.0.user.id'));
            $this->assertStringNotContainsString('example.test', $body);
            $this->assertStringNotContainsString('google-secret', $body);
            $this->assertStringNotContainsString('"code"', $body);
        }
    }

    // ---- store ------------------------------------------------------------------------

    public function test_store_response_has_no_group_code_or_creator_email(): void
    {
        $body = $this->actingAs($this->member)->postJson('/api/pre-matches', [
            'football_match_id' => $this->preMatch->football_match_id,
            'group_id' => $this->group->id,
            'penalty_type' => 'SOCIAL',
            'penalty_description' => 'Invitar a cenar',
        ])->assertCreated()->assertJsonPath('creator.id', $this->member->id)->getContent();

        $this->assertStringNotContainsString('member@example.test', $body);
        $this->assertStringNotContainsString('"code"', $body);
    }

    // ---- fulfill ----------------------------------------------------------------------

    public function test_fulfill_route_was_removed(): void
    {
        $penalty = GroupPenalty::create([
            'group_id' => $this->group->id,
            'user_id' => $this->member->id,
            'pre_match_id' => $this->preMatch->id,
            'penalty_type' => 'SOCIAL',
            'penalty_description' => 'Castigo',
            'is_resolved' => false,
        ]);

        $this->actingAs($this->creator)->patchJson("/api/penalties/{$penalty->id}/fulfill")->assertNotFound();
    }
}
