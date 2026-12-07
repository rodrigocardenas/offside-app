<?php

namespace Tests\Feature\Groups;

use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GroupInviteTest extends TestCase
{
    use RefreshDatabase;

    private function membershipCount(Group $group, User $user): int
    {
        return DB::table('group_user')
            ->where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->count();
    }

    public function test_valid_invitation_joins_only_once(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create(['expires_at' => now()->addWeek()]);

        $this->actingAs($user)
            ->get(route('invite', $group->code))
            ->assertRedirect(route('groups.show', $group));

        $this->actingAs($user)
            ->get(route('groups.invite', $group->code))
            ->assertRedirect(route('groups.show', $group));

        $this->assertSame(1, $this->membershipCount($group, $user));
    }

    public function test_expired_invitation_does_not_join(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create(['expires_at' => now()->subDay()]);

        $this->actingAs($user)
            ->get(route('invite', $group->code))
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('error', __('controllers.groups.group_expired'));

        $this->assertSame(0, $this->membershipCount($group, $user));
    }

    public function test_expired_group_join_by_code_does_not_join(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create(['expires_at' => now()->subDay()]);

        $this->actingAs($user)
            ->post(route('groups.join'), ['code' => $group->code])
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('error', __('controllers.groups.group_expired'));

        $this->assertSame(0, $this->membershipCount($group, $user));
    }

    public function test_existing_member_of_expired_group_is_sent_to_the_group(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create(['expires_at' => now()->subDay()]);
        $group->users()->attach($user->id);

        $this->actingAs($user)
            ->get(route('invite', $group->code))
            ->assertRedirect(route('groups.show', $group));

        $this->assertSame(1, $this->membershipCount($group, $user));
    }

    public function test_unknown_code_redirects_with_error(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('invite', 'NOPE99'))
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('error', __('controllers.groups.invalid_invitation'));
    }
}
