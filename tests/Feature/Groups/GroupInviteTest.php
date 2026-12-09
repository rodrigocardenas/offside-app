<?php

namespace Tests\Feature\Groups;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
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

    // ---- GET: solo confirmacion -------------------------------------------

    public function test_get_invitation_shows_confirmation_and_never_joins(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create(['expires_at' => now()->addWeek()]);

        foreach (['invite', 'groups.invite', 'invite'] as $routeName) {
            $this->actingAs($user)
                ->get(route($routeName, $group->code))
                ->assertOk()
                ->assertViewIs('groups.invite-confirm')
                ->assertViewHas('isMember', false)
                ->assertViewHas('isExpired', false);
        }

        $this->assertSame(0, $this->membershipCount($group, $user));
    }

    public function test_get_invitation_passes_exactly_the_contract_variables(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create();
        $group->users()->attach(User::factory()->create()->id);

        $response = $this->actingAs($user)->get(route('invite', $group->code));

        $response->assertOk()
            ->assertViewHas('code', $group->code)
            ->assertViewHas('coverUrl', $group->coverBackgroundUrl())
            ->assertViewHas('group', function (Group $viewGroup) use ($group) {
                return $viewGroup->is($group)
                    && $viewGroup->relationLoaded('creator')
                    && $viewGroup->relationLoaded('competition')
                    && (int) $viewGroup->users_count === 1;
            });

        $contractVariables = ['group', 'code', 'isMember', 'isExpired', 'coverUrl'];
        $this->assertEqualsCanonicalizing($contractVariables, array_keys($response->original->getData()));
    }

    public function test_get_invitation_of_existing_member_shows_is_member(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create();
        $group->users()->attach($user->id);

        $this->actingAs($user)
            ->get(route('invite', $group->code))
            ->assertOk()
            ->assertViewHas('isMember', true);

        $this->assertSame(1, $this->membershipCount($group, $user));
    }

    public function test_get_invitation_of_expired_group_shows_is_expired(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create(['expires_at' => now()->subDay()]);

        $this->actingAs($user)
            ->get(route('invite', $group->code))
            ->assertOk()
            ->assertViewHas('isExpired', true);

        $this->assertSame(0, $this->membershipCount($group, $user));
    }

    public function test_unknown_code_redirects_with_error(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('invite', 'NOPE99'))
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('error', __('controllers.groups.invalid_invitation'));
    }

    public function test_guest_goes_to_login_and_comes_back_to_confirmation_without_joining(): void
    {
        $user = User::factory()->create(['name' => 'invitado_test']);
        $group = Group::factory()->create();
        $inviteUrl = route('invite', $group->code);

        $this->get($inviteUrl)->assertRedirect(route('login'));
        $this->assertSame($inviteUrl, session('url.intended'));

        // The test client does not carry the session cookie between requests:
        // hand the stored intended URL to the login request explicitly.
        // C12 (T77): una cuenta existente solo entra por nombre desde su dispositivo.
        $token = app(\App\Services\UserDeviceService::class)->issue($user);

        $this->withSession(['url.intended' => session('url.intended')])
            ->withUnencryptedCookie(\App\Services\UserDeviceService::COOKIE, $token)
            ->post('/login', ['name' => 'invitado_test'])
            ->assertRedirect($inviteUrl);

        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, $this->membershipCount($group, $user));
    }

    // ---- POST: union --------------------------------------------------------

    public function test_post_accept_joins_only_once(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create(['expires_at' => now()->addWeek()]);

        $this->actingAs($user)
            ->post(route('invite.accept', $group->code))
            ->assertRedirect(route('groups.show', $group))
            ->assertSessionHas('success', __('controllers.groups.joined_successfully'));

        $this->actingAs($user)
            ->post(route('invite.accept', $group->code))
            ->assertRedirect(route('groups.show', $group))
            ->assertSessionHas('info', __('controllers.groups.already_member'));

        $this->assertSame(1, $this->membershipCount($group, $user));
    }

    public function test_post_accept_to_expired_group_does_not_join(): void
    {
        $user = User::factory()->create();
        $group = Group::factory()->create(['expires_at' => now()->subDay()]);

        $this->actingAs($user)
            ->post(route('invite.accept', $group->code))
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('error', __('controllers.groups.group_expired'));

        $this->assertSame(0, $this->membershipCount($group, $user));
    }

    public function test_post_accept_with_unknown_code_redirects_with_error(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('invite.accept', 'NOPE99'))
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('error', __('controllers.groups.invalid_invitation'));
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

    /**
     * VerifyCsrfToken is skipped while running unit tests, so a real 419 cannot be
     * produced here. Instead, check that the route goes through the `web` group
     * (which includes VerifyCsrfToken) and is not in the CSRF exception list.
     */
    public function test_post_accept_is_csrf_protected(): void
    {
        $route = Route::getRoutes()->getByName('invite.accept');

        $this->assertContains('POST', $route->methods());
        $this->assertContains('web', $route->gatherMiddleware());

        $except = (new \ReflectionClass(VerifyCsrfToken::class))->getProperty('except');
        $except->setAccessible(true);
        $patterns = $except->getValue($this->app->make(VerifyCsrfToken::class));
        $request = Request::create('/invite/ABC123', 'POST');

        foreach ($patterns as $pattern) {
            $this->assertFalse(
                $request->is($pattern !== '/' ? trim($pattern, '/') : $pattern),
                "invite.accept matches the CSRF exception [{$pattern}]"
            );
        }
    }
}
