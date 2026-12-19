<?php

namespace Tests\Feature\Groups;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\GroupPenalty;
use App\Models\PreMatch;
use App\Models\PreMatchProposition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T111 / C20: penitencias sociales pendientes y marcarlas como pagadas.
 */
class PreMatchPenaltyPaidTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $loser;

    private User $other;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creator = User::factory()->create();
        $this->loser = User::factory()->create();
        $this->other = User::factory()->create();
        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $this->creator->id, 'expires_at' => now()->addMonth()]);
        $this->group->users()->attach([$this->creator->id => ['points' => 1000], $this->loser->id => ['points' => 1000], $this->other->id => ['points' => 1000]]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function preMatch(string $type): PreMatch
    {
        $match = FootballMatch::create([
            'home_team' => 'Real Madrid', 'away_team' => 'Bayern', 'date' => now()->addDay(), 'league' => 'CL', 'status' => 'Not Started',
        ]);

        return PreMatch::create([
            'football_match_id' => $match->id,
            'group_id' => $this->group->id,
            'created_by' => $this->creator->id,
            'penalty_type' => $type,
            'penalty_points' => $type === 'POINTS' ? 500 : null,
            'penalty_description' => $type === 'SOCIAL' ? 'Invitar a cenar' : null,
            'status' => 'pending',
        ]);
    }

    private function resolve(PreMatch $preMatch): void
    {
        PreMatchProposition::create([
            'pre_match_id' => $preMatch->id, 'user_id' => $this->loser->id, 'action' => 'Gol', 'validation_status' => 'approved',
        ]);

        $this->actingAs($this->creator)
            ->putJson("/api/pre-matches/{$preMatch->id}/resolve", ['loser_ids' => [$this->loser->id], 'penalty_points' => 100])
            ->assertOk();
    }

    public function test_social_penalty_is_created_pending_and_points_penalty_resolved(): void
    {
        $social = $this->preMatch('SOCIAL');
        $this->resolve($social);
        $this->assertFalse(GroupPenalty::where('pre_match_id', $social->id)->first()->is_resolved);

        $points = $this->preMatch('POINTS');
        $this->resolve($points);
        $this->assertTrue(GroupPenalty::where('pre_match_id', $points->id)->first()->is_resolved);
    }

    public function test_creator_and_admin_can_mark_paid(): void
    {
        foreach ([$this->creator, $this->admin()] as $actor) {
            $preMatch = $this->preMatch('SOCIAL');
            $this->resolve($preMatch);
            $penalty = GroupPenalty::where('pre_match_id', $preMatch->id)->first();

            $this->actingAs($actor)->patchJson("/api/group-penalties/{$penalty->id}/paid")
                ->assertOk()
                ->assertJsonPath('penalty.id', $penalty->id)
                ->assertJsonPath('penalty.fulfilled', true)
                ->assertJsonStructure(['penalty' => ['id', 'fulfilled', 'resolved_at']]);

            $fresh = $penalty->fresh();
            $this->assertTrue($fresh->is_resolved);
            $this->assertNotNull($fresh->resolved_at);
        }
    }

    public function test_loser_and_other_members_cannot_mark_paid(): void
    {
        $preMatch = $this->preMatch('SOCIAL');
        $this->resolve($preMatch);
        $penalty = GroupPenalty::where('pre_match_id', $preMatch->id)->first();

        foreach ([$this->loser, $this->other, User::factory()->create()] as $actor) {
            $this->actingAs($actor)->patchJson("/api/group-penalties/{$penalty->id}/paid")
                ->assertForbidden()->assertJsonPath('error', 'forbidden');
        }
        $this->assertFalse($penalty->fresh()->is_resolved);

        // El creador que ha salido del grupo tampoco.
        $this->group->users()->detach($this->creator->id);
        $this->actingAs($this->creator)->patchJson("/api/group-penalties/{$penalty->id}/paid")->assertForbidden();
        $this->assertFalse($penalty->fresh()->is_resolved);
    }

    public function test_already_paid_and_missing_penalty(): void
    {
        $preMatch = $this->preMatch('SOCIAL');
        $this->resolve($preMatch);
        $penalty = GroupPenalty::where('pre_match_id', $preMatch->id)->first();
        $url = "/api/group-penalties/{$penalty->id}/paid";

        $this->actingAs($this->creator)->patchJson($url)->assertOk();
        $paidAt = $penalty->fresh()->resolved_at;

        $this->actingAs($this->creator)->patchJson($url)->assertStatus(422)->assertJsonPath('error', 'already_paid');
        $this->assertEquals($paidAt, $penalty->fresh()->resolved_at);

        $this->actingAs($this->creator)->patchJson('/api/group-penalties/999999/paid')->assertNotFound();
    }

    public function test_guest_is_rejected(): void
    {
        $this->patchJson('/api/group-penalties/1/paid')->assertUnauthorized();
    }

    public function test_can_mark_paid_in_list_and_detail(): void
    {
        $preMatch = $this->preMatch('SOCIAL');
        $this->resolve($preMatch);
        $penalty = GroupPenalty::where('pre_match_id', $preMatch->id)->first();
        $listUrl = route('groups.pre-matches.data', $this->group);
        $detailUrl = route('groups.pre-matches.detail-data', [$this->group, $preMatch]);

        $this->actingAs($this->creator)->getJson($listUrl)->assertOk()
            ->assertJsonPath('penalties.0.can_mark_paid', true)
            ->assertJsonPath('penalties.0.fulfilled', false);
        $this->actingAs($this->creator)->getJson($detailUrl)->assertOk()
            ->assertJsonPath('resolution.penalties', [['id' => $penalty->id, 'user_id' => $this->loser->id, 'fulfilled' => false, 'can_mark_paid' => true]]);

        foreach ([$this->loser, $this->other] as $viewer) {
            $this->actingAs($viewer)->getJson($listUrl)->assertOk()->assertJsonPath('penalties.0.can_mark_paid', false);
            $this->actingAs($viewer)->getJson($detailUrl)->assertOk()->assertJsonPath('resolution.penalties.0.can_mark_paid', false);
        }

        $this->actingAs($this->admin())->getJson($listUrl)->assertOk()->assertJsonPath('penalties.0.can_mark_paid', true);

        $this->actingAs($this->creator)->patchJson("/api/group-penalties/{$penalty->id}/paid")->assertOk();
        $this->actingAs($this->creator)->getJson($listUrl)->assertOk()
            ->assertJsonPath('penalties.0.can_mark_paid', false)
            ->assertJsonPath('penalties.0.fulfilled', true);
        $this->actingAs($this->creator)->getJson($detailUrl)->assertOk()
            ->assertJsonPath('resolution.penalties.0.can_mark_paid', false)
            ->assertJsonPath('resolution.penalties.0.fulfilled', true);
    }
}
