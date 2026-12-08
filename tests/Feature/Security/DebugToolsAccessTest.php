<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Telescope\Telescope;
use Tests\TestCase;

/**
 * Telescope y Horizon deben exigir un admin incluso con APP_ENV=local,
 * que es como llego a correr produccion.
 */
class DebugToolsAccessTest extends TestCase
{
    use RefreshDatabase;

    public static function paths(): array
    {
        return [
            'horizon' => ['/horizon'],
            'horizon api' => ['/horizon/api/stats'],
        ];
    }

    /** @dataProvider paths */
    public function test_guest_is_rejected_even_in_local_environment(string $path): void
    {
        $this->app['env'] = 'local';

        $this->get($path)->assertForbidden();
    }

    /** @dataProvider paths */
    public function test_regular_user_is_rejected_even_in_local_environment(string $path): void
    {
        $this->app['env'] = 'local';

        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get($path)
            ->assertForbidden();
    }

    public function test_admin_can_open_horizon(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get('/horizon')
            ->assertOk();
    }

    /**
     * Telescope esta desactivado en tests (sin rutas), asi que se prueba su
     * comprobacion de acceso directamente.
     */
    public function test_telescope_requires_admin_even_in_local_environment(): void
    {
        $this->app['env'] = 'local';

        $request = fn (?User $user) => tap(Request::create('/telescope'), fn ($r) => $r->setUserResolver(fn () => $user));

        $this->assertFalse(Telescope::check($request(null)));
        $this->assertFalse(Telescope::check($request(User::factory()->create(['is_admin' => false]))));
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
        $this->assertTrue(Telescope::check($request($admin)));
    }

    public function test_debug_og_script_is_gone(): void
    {
        $this->assertFileDoesNotExist(public_path('debug-og.php'));
    }
}
