<?php

namespace Tests\Feature\Groups;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\PreMatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Contrato C4: en grupos publicos solo un admin de la app crea desafios Pre Match;
 * en el resto de grupos, cualquier miembro (o admin).
 */
class PreMatchCreationPermissionTest extends TestCase
{
    use RefreshDatabase;

    private FootballMatch $match;

    protected function setUp(): void
    {
        parent::setUp();

        $this->match = FootballMatch::create([
            'home_team' => 'Real Madrid', 'away_team' => 'Bayern', 'date' => now()->addDay(), 'league' => 'CL',
        ]);
    }

    private function group(string $category): Group
    {
        return Group::factory()->create(['category' => $category, 'expires_at' => now()->addMonth()]);
    }

    private function memberOf(Group $group): User
    {
        $user = User::factory()->create();
        $group->users()->attach($user->id, ['points' => 1000]); // C21: puntos para el minimo

        return $user;
    }

    private function appAdmin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => true])->save();

        return $user;
    }

    private function createPreMatch(User $user, Group $group)
    {
        return $this->actingAs($user)->postJson('/api/pre-matches', [
            'football_match_id' => $this->match->id,
            'group_id' => $group->id,
            'penalty_type' => 'POINTS',
            'penalty_points' => 500,
        ]);
    }

    // ---- Group::canCreatePreMatch -----------------------------------------

    public function test_can_create_pre_match_rules(): void
    {
        $public = $this->group('public');
        $private = $this->group('amateur');

        $publicMember = $this->memberOf($public);
        $privateMember = $this->memberOf($private);
        $outsider = User::factory()->create();
        $admin = $this->appAdmin();

        $this->assertFalse($public->canCreatePreMatch(null));
        $this->assertFalse($public->canCreatePreMatch($publicMember));
        $this->assertFalse($public->canCreatePreMatch($outsider));
        $this->assertTrue($public->canCreatePreMatch($admin));

        $this->assertFalse($private->canCreatePreMatch(null));
        $this->assertTrue($private->canCreatePreMatch($privateMember));
        $this->assertFalse($private->canCreatePreMatch($outsider));
        $this->assertFalse($private->canCreatePreMatch($publicMember));
        $this->assertTrue($private->canCreatePreMatch($admin));
    }

    // ---- POST /api/pre-matches --------------------------------------------

    public function test_public_group_member_who_is_not_admin_cannot_create(): void
    {
        $public = $this->group('public');

        $this->createPreMatch($this->memberOf($public), $public)
            ->assertForbidden()
            ->assertJsonStructure(['error']);

        $this->assertSame(0, PreMatch::count());
    }

    public function test_public_group_app_admin_can_create(): void
    {
        $public = $this->group('public');
        $admin = $this->appAdmin();

        $this->createPreMatch($admin, $public)->assertCreated();

        $this->assertDatabaseHas('pre_matches', ['group_id' => $public->id, 'created_by' => $admin->id]);
    }

    public function test_non_public_group_member_can_create(): void
    {
        $private = $this->group('amateur');
        $member = $this->memberOf($private);

        $this->createPreMatch($member, $private)->assertCreated();

        $this->assertDatabaseHas('pre_matches', ['group_id' => $private->id, 'created_by' => $member->id]);
    }

    public function test_non_public_group_non_member_cannot_create(): void
    {
        $private = $this->group('amateur');

        $this->createPreMatch(User::factory()->create(), $private)
            ->assertForbidden()
            ->assertJsonStructure(['error']);

        $this->assertSame(0, PreMatch::count());
    }
}
