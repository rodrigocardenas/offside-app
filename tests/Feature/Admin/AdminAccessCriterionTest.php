<?php

namespace Tests\Feature\Admin;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T105: el unico criterio de admin de la app es users.is_admin (el rol de la tabla roles ya no cuenta). */
class AdminAccessCriterionTest extends TestCase
{
    use RefreshDatabase;

    private const PATHS = ['/admin/dashboard', '/admin/teams', '/admin/template-questions'];

    public function test_is_admin_without_role_can_enter_the_admin_panel(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->assertCount(0, $admin->roles);

        foreach (self::PATHS as $path) {
            $this->actingAs($admin)->get($path)->assertOk();
        }
    }

    public function test_old_role_without_is_admin_gets_403(): void
    {
        Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'description' => 'Admin']);
        $user = User::factory()->create(['is_admin' => false]);
        $user->assignRole('admin');

        foreach (self::PATHS as $path) {
            $this->actingAs($user)->get($path)->assertForbidden();
        }

        $this->actingAs($user)->post(route('admin.teams.store'), ['name' => 'X', 'type' => 'club'])->assertForbidden();
    }

    public function test_regular_user_gets_403_and_guest_goes_to_login(): void
    {
        foreach (self::PATHS as $path) {
            $this->actingAs(User::factory()->create())->get($path)->assertForbidden();
        }

        auth()->logout();
        foreach (self::PATHS as $path) {
            $this->get($path)->assertRedirect(route('login'));
        }
    }
}
