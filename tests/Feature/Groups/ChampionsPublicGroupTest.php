<?php

namespace Tests\Feature\Groups;

use App\Models\Competition;
use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\PreMatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Entrega 1.3: descubrir y unirse al grupo publico Champions, y que un miembro
 * cualquiera no pueda administrarlo.
 */
class ChampionsPublicGroupTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private Competition $champions;

    private Group $championsGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creator = User::factory()->create();
        $this->champions = Competition::create(['name' => 'Champions League', 'type' => 'champions', 'logo' => 'x.png']);
        $this->championsGroup = Group::factory()->create([
            'name' => 'Champions 26/27',
            'category' => 'public',
            'competition_id' => $this->champions->id,
            'created_by' => $this->creator->id,
            'expires_at' => now()->addMonth(),
            'reward_or_penalty' => 'Premio original',
        ]);
        $this->championsGroup->users()->attach($this->creator->id);
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $this->championsGroup->users()->attach($user->id);

        return $user;
    }

    private function membershipCount(User $user): int
    {
        return DB::table('group_user')
            ->where('group_id', $this->championsGroup->id)
            ->where('user_id', $user->id)
            ->count();
    }

    // ---- Destacado en el home ---------------------------------------------

    public function test_home_features_the_active_champions_public_group(): void
    {
        Group::factory()->create(['category' => 'public', 'expires_at' => now()->addWeek()]); // newer, not Champions

        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertViewHas('featuredGroup', fn ($group) => $group?->is($this->championsGroup));
    }

    public function test_expired_champions_group_is_not_featured_and_falls_back_to_latest_public(): void
    {
        $this->championsGroup->update(['expires_at' => now()->subDay()]);
        $olderPublic = Group::factory()->create(['category' => 'public', 'expires_at' => now()->addWeek(), 'created_at' => now()->subDays(2)]);
        $latestPublic = Group::factory()->create(['category' => 'public', 'expires_at' => null, 'created_at' => now()->subDay()]);

        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertViewHas('featuredGroup', fn ($group) => $group?->is($latestPublic) && ! $group->is($olderPublic));
    }

    public function test_no_featured_group_when_the_only_public_group_is_expired(): void
    {
        $this->championsGroup->update(['expires_at' => now()->subDay()]);

        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertViewHas('featuredGroup', null);
    }

    public function test_data_is_member_for_member_and_non_member(): void
    {
        $this->actingAs($this->member())
            ->get(route('home'))
            ->assertOk()
            ->assertSee('data-is-member="true"', false);

        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertSee('data-is-member="false"', false);
    }

    // ---- Unirse por codigo ------------------------------------------------

    public function test_join_by_code_only_once(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('groups.join'), ['code' => $this->championsGroup->code])
            ->assertRedirect(route('groups.show', $this->championsGroup))
            ->assertSessionHas('success', __('controllers.groups.joined_successfully'));

        $this->actingAs($user)
            ->post(route('groups.join'), ['code' => $this->championsGroup->code])
            ->assertRedirect(route('groups.show', $this->championsGroup))
            ->assertSessionHas('error', __('controllers.groups.already_member'));

        $this->assertSame(1, $this->membershipCount($user));
    }

    public function test_expired_public_group_join_by_code_does_not_join(): void
    {
        $this->championsGroup->update(['expires_at' => now()->subDay()]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('groups.join'), ['code' => $this->championsGroup->code])
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('error', __('controllers.groups.group_expired'));

        $this->assertSame(0, $this->membershipCount($user));
    }

    // ---- Crear grupos publicos/quiz ---------------------------------------

    public function test_non_admin_cannot_create_public_or_quiz_groups(): void
    {
        $user = User::factory()->create();

        foreach (['public', 'quiz'] as $category) {
            $this->actingAs($user)
                ->post(route('groups.store'), [
                    'name' => "Grupo {$category}",
                    'category' => $category,
                    'expires_at' => now()->addWeek()->format('Y-m-d\TH:i'),
                ])
                ->assertForbidden();

            $this->assertDatabaseMissing('groups', ['name' => "Grupo {$category}"]);
        }
    }

    // ---- Un miembro no puede administrar ----------------------------------

    public function test_member_cannot_edit_or_update_the_group(): void
    {
        $member = $this->member();

        $this->actingAs($member)->get(route('groups.edit', $this->championsGroup))->assertForbidden();
        $this->actingAs($member)
            ->put(route('groups.update', $this->championsGroup), ['name' => 'Hackeado'])
            ->assertForbidden();

        $this->assertSame('Champions 26/27', $this->championsGroup->fresh()->name);
    }

    public function test_group_cannot_be_deleted_by_a_member(): void
    {
        $member = $this->member();

        // GroupController has no destroy action: the route is excluded (405 for everybody).
        $this->actingAs($member)
            ->delete('/groups/'.$this->championsGroup->id)
            ->assertStatus(405);

        $this->assertModelExists($this->championsGroup);
    }

    public function test_member_cannot_change_reward_or_penalty(): void
    {
        $member = $this->member();

        $this->actingAs($member)
            ->postJson(route('groups.updateRewardOrPenalty', $this->championsGroup), ['reward_or_penalty' => 'Cambiado'])
            ->assertForbidden();

        $this->assertSame('Premio original', $this->championsGroup->fresh()->reward_or_penalty);
    }

    public function test_creator_can_still_change_reward_or_penalty(): void
    {
        $this->actingAs($this->creator)
            ->postJson(route('groups.updateRewardOrPenalty', $this->championsGroup), ['reward_or_penalty' => 'Nuevo premio'])
            ->assertOk()
            ->assertJson(['success' => true, 'reward_or_penalty' => 'Nuevo premio']);
    }

    public function test_member_cannot_remove_members_or_toggle_admins(): void
    {
        $member = $this->member();
        $other = $this->member();

        $this->actingAs($member)
            ->delete(route('groups.members.remove', [$this->championsGroup, $other]))
            ->assertForbidden();
        $this->actingAs($member)
            ->post(route('groups.members.toggle-admin', [$this->championsGroup, $other]))
            ->assertForbidden();

        $this->assertSame(1, $this->membershipCount($other));
        $this->assertFalse((bool) DB::table('group_user')
            ->where('group_id', $this->championsGroup->id)->where('user_id', $other->id)->value('is_admin'));
    }

    public function test_member_cannot_view_the_group_summary(): void
    {
        $this->actingAs($this->member())
            ->get(route('groups.summary', $this->championsGroup))
            ->assertForbidden();
    }

    public function test_non_member_cannot_create_a_pre_match_and_member_cannot_update_others(): void
    {
        $match = FootballMatch::create([
            'home_team' => 'Real Madrid', 'away_team' => 'Bayern', 'date' => now()->addDay(), 'league' => 'CL',
        ]);
        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->postJson('/api/pre-matches', [
                'football_match_id' => $match->id,
                'group_id' => $this->championsGroup->id,
                'penalty_type' => 'POINTS',
                'penalty_points' => 500,
            ])
            ->assertForbidden();
        $this->assertSame(0, PreMatch::count());

        $preMatch = PreMatch::create([
            'football_match_id' => $match->id,
            'group_id' => $this->championsGroup->id,
            'created_by' => $this->creator->id,
            'penalty_type' => 'POINTS',
            'penalty_points' => 500,
            'status' => 'active',
        ]);

        $this->actingAs($this->member())
            ->patchJson("/api/pre-matches/{$preMatch->id}", ['status' => 'cancelled'])
            ->assertForbidden();
        $this->actingAs($this->member())
            ->putJson("/api/pre-matches/{$preMatch->id}/resolve", [])
            ->assertForbidden();

        $this->assertSame('active', $preMatch->fresh()->status);

        // The creator keeps the ability to update it.
        $this->actingAs($this->creator)
            ->patchJson("/api/pre-matches/{$preMatch->id}", ['status' => 'completed'])
            ->assertOk();
        $this->assertSame('completed', $preMatch->fresh()->status);
    }
}
