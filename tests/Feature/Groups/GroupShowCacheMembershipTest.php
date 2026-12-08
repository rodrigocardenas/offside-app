<?php

namespace Tests\Feature\Groups;

use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * T33: groups.show decides access with the cached member list ("group_{id}_show_data", 5 min).
 * Every membership change must drop that cache.
 */
class GroupShowCacheMembershipTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        // phpunit.xml uses the array driver: the cache persists across requests within one test.
        $this->assertSame('array', config('cache.default'));

        $this->creator = User::factory()->create();
        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $this->creator->id]);
        $this->group->users()->attach($this->creator->id);
    }

    private function cacheKey(): string
    {
        return "group_{$this->group->id}_show_data";
    }

    private function warmGroupCache(): void
    {
        $this->actingAs($this->creator)->get(route('groups.show', $this->group))->assertOk();
        $this->assertTrue(Cache::has($this->cacheKey()), 'The group page cache should be warm');
    }

    private function memberOfGroup(): User
    {
        $user = User::factory()->create();
        $this->group->users()->attach($user->id);

        return $user;
    }

    public function test_new_member_who_joins_by_code_sees_the_group_with_a_warm_cache(): void
    {
        $this->warmGroupCache();
        $newcomer = User::factory()->create();

        $this->actingAs($newcomer)
            ->post(route('groups.join'), ['code' => $this->group->code])
            ->assertRedirect(route('groups.show', $this->group));

        $this->actingAs($newcomer)
            ->get(route('groups.show', $this->group))
            ->assertOk()
            ->assertViewIs('groups.show');
    }

    public function test_removed_member_loses_access_immediately(): void
    {
        $member = $this->memberOfGroup();
        $this->warmGroupCache();

        $this->actingAs($this->creator)
            ->delete(route('groups.members.remove', [$this->group, $member]))
            ->assertRedirect(route('groups.edit', $this->group));

        $this->assertFalse(Cache::has($this->cacheKey()));

        $response = $this->actingAs($member)->get(route('groups.show', $this->group));
        $this->assertNotSame(200, $response->getStatusCode(), 'A removed member must not see the group page');
    }

    public function test_leaving_the_group_drops_the_group_cache(): void
    {
        $member = $this->memberOfGroup();
        $this->warmGroupCache();

        $this->actingAs($member)
            ->delete(route('groups.leave', $this->group))
            ->assertRedirect(route('groups.index'));

        $this->assertFalse(Cache::has($this->cacheKey()));

        $response = $this->actingAs($member)->get(route('groups.show', $this->group));
        $this->assertNotSame(200, $response->getStatusCode(), 'A member who left must not see the group page');
    }

    public function test_toggle_admin_drops_the_group_cache(): void
    {
        $member = $this->memberOfGroup();
        $this->warmGroupCache();

        $this->actingAs($this->creator)
            ->post(route('groups.members.toggle-admin', [$this->group, $member]))
            ->assertRedirect(route('groups.edit', $this->group));

        $this->assertFalse(Cache::has($this->cacheKey()));
    }
}
