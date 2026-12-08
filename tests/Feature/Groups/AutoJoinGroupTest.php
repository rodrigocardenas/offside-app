<?php

namespace Tests\Feature\Groups;

use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * T37: the auto-join group comes from config('groups.auto_join_group_id'); null disables it.
 */
class AutoJoinGroupTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $creator = User::factory()->create();
        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $creator->id]);
        $this->group->users()->attach($creator->id);
    }

    private function memberships(User $user): int
    {
        return DB::table('group_user')
            ->where('group_id', $this->group->id)
            ->where('user_id', $user->id)
            ->count();
    }

    public function test_default_config_keeps_the_production_group(): void
    {
        $this->assertSame(83, config('groups.auto_join_group_id'));
    }

    public function test_non_member_is_joined_once_and_sees_the_configured_group(): void
    {
        config(['groups.auto_join_group_id' => $this->group->id]);
        $visitor = User::factory()->create();

        $this->actingAs($visitor)
            ->get(route('groups.show', $this->group))
            ->assertOk()
            ->assertViewIs('groups.show');

        $this->actingAs($visitor)
            ->get(route('groups.show', $this->group))
            ->assertOk()
            ->assertViewIs('groups.show');

        $this->assertSame(1, $this->memberships($visitor));
    }

    public function test_null_config_disables_auto_join(): void
    {
        config(['groups.auto_join_group_id' => null]);
        $visitor = User::factory()->create();

        $this->actingAs($visitor)
            ->get(route('groups.show', $this->group))
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('error');

        $this->assertSame(0, $this->memberships($visitor));
    }

    public function test_other_groups_are_not_auto_joined(): void
    {
        config(['groups.auto_join_group_id' => $this->group->id + 1000]);
        $visitor = User::factory()->create();

        $this->actingAs($visitor)
            ->get(route('groups.show', $this->group))
            ->assertRedirect(route('groups.index'));

        $this->assertSame(0, $this->memberships($visitor));
    }
}
