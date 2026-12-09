<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\UserDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hotfix 9 dic: con solo el nombre no se puede entrar en cuentas de admin ni de Google.
 */
class NameLoginProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_name_login_cannot_enter_an_admin_account(): void
    {
        $admin = User::factory()->create(['name' => 'Jefe', 'is_admin' => true]);

        $this->post('/login', ['name' => 'Jefe'])->assertSessionHasErrors('name');

        $this->assertGuest();
        $this->assertSame(1, User::where('name', 'Jefe')->count());
    }

    public function test_name_login_cannot_enter_a_google_account(): void
    {
        $user = User::factory()->create(['name' => 'Gmailero', 'google_id' => 'g-123']);

        $this->post('/login', ['name' => 'Gmailero'])->assertSessionHasErrors('name');
        $this->post('/login', ['name' => $user->unique_id])->assertSessionHasErrors('name');

        $this->assertGuest();
    }

    public function test_name_login_still_works_for_name_only_accounts_and_new_names(): void
    {
        // C12 (T77): una cuenta "solo nombre" entra por nombre solo desde su dispositivo.
        $user = User::factory()->create(['name' => 'Invitado', 'is_admin' => false, 'google_id' => null]);
        $token = app(UserDeviceService::class)->issue($user);

        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post('/login', ['name' => 'Invitado'])->assertRedirect();
        $this->assertAuthenticatedAs($user);

        auth()->logout();

        $this->post('/login', ['name' => 'Nuevo Usuario'])->assertRedirect();
        $this->assertAuthenticated();
        $this->assertSame(1, User::where('name', 'Nuevo Usuario')->count());
    }

    public function test_admin_with_a_bound_device_is_still_blocked_by_name(): void
    {
        $admin = User::factory()->create(['name' => 'Jefe', 'is_admin' => true]);
        $token = app(UserDeviceService::class)->issue($admin);

        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post('/login', ['name' => 'Jefe'])->assertSessionHasErrors(['name' => __('auth.name_login_protected')]);

        $this->assertGuest();
    }
}
