<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\UserDevice;
use App\Services\GoogleAccountService;
use App\Services\UserDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * Contrato C12 (T77): login por nombre ligado al dispositivo (cookie oc_device + user_devices).
 */
class NameLoginDeviceBindingTest extends TestCase
{
    use RefreshDatabase;

    private function devices(): UserDeviceService
    {
        return app(UserDeviceService::class);
    }

    private function deviceCookieFrom($response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === UserDeviceService::COOKIE) {
                return $cookie->getValue();
            }
        }

        return null;
    }

    public function test_sign_up_by_name_creates_a_device_and_sets_the_cookie(): void
    {
        $response = $this->post('/login', ['name' => 'Nuevo'])->assertRedirect();
        $user = User::where('name', 'Nuevo')->firstOrFail();
        $this->assertAuthenticatedAs($user);

        $token = $this->deviceCookieFrom($response);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{64}$/', (string) $token);
        $this->assertTrue($this->devices()->matches($user, $token));

        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === UserDeviceService::COOKIE);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertGreaterThan(now()->addYears(4)->getTimestamp(), $cookie->getExpiresTime());

        // Solo se guarda el hash, nunca el token.
        $device = UserDevice::where('user_id', $user->id)->firstOrFail();
        $this->assertNotSame($token, $device->token_hash);
        $this->assertSame(hash('sha256', $user->id.'|'.$token), $device->token_hash);
    }

    public function test_same_device_can_sign_in_again(): void
    {
        $response = $this->post('/login', ['name' => 'Vuelvo']);
        $token = $this->deviceCookieFrom($response);
        $user = User::where('name', 'Vuelvo')->firstOrFail();
        auth()->logout();

        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post('/login', ['name' => 'Vuelvo'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::where('name', 'Vuelvo')->count());
        $this->assertSame(1, UserDevice::where('user_id', $user->id)->count());
    }

    public function test_another_device_cannot_enter_the_account(): void
    {
        $owner = User::factory()->create(['name' => 'Ajeno', 'google_id' => null]);
        $this->devices()->issue($owner);
        $intruder = User::factory()->create(['name' => 'Intruso', 'google_id' => null]);
        $intruderToken = $this->devices()->issue($intruder);

        $this->post('/login', ['name' => 'Ajeno'])
            ->assertSessionHasErrors(['name' => __('auth.name_login_other_device')]);
        $this->assertGuest();

        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $intruderToken)
            ->post('/login', ['name' => 'Ajeno'])
            ->assertSessionHasErrors(['name' => __('auth.name_login_other_device')]);
        $this->assertGuest();

        // Tampoco por unique_id.
        $this->post('/login', ['name' => $owner->unique_id])->assertSessionHasErrors('name');
        $this->assertGuest();
        $this->assertSame(1, User::where('name', 'Ajeno')->count());
    }

    public function test_account_without_devices_cannot_be_claimed(): void
    {
        $orphan = User::factory()->create(['name' => 'Huerfana', 'google_id' => null]);

        $this->withUnencryptedCookie(UserDeviceService::COOKIE, str_repeat('a', 64))
            ->post('/login', ['name' => 'Huerfana'])
            ->assertSessionHasErrors('name');

        $this->assertGuest();
        $this->assertSame(0, UserDevice::where('user_id', $orphan->id)->count());
    }

    public function test_duplicated_names_enter_the_account_bound_to_this_device(): void
    {
        $first = User::factory()->create(['name' => 'Repetido', 'google_id' => null]);
        $second = User::factory()->create(['name' => 'Repetido', 'google_id' => null]);
        $this->devices()->issue($first);
        $token = $this->devices()->issue($second);

        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post('/login', ['name' => 'Repetido'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($second);
    }

    public function test_shared_device_keeps_both_accounts_bound(): void
    {
        $first = User::factory()->create(['name' => 'Hermano', 'google_id' => null]);
        $token = $this->devices()->issue($first);

        // En el mismo dispositivo se crea otra cuenta: reutiliza el token, la cookie no cambia.
        $response = $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post('/login', ['name' => 'Hermana'])->assertRedirect();
        $this->assertNull($this->deviceCookieFrom($response));
        $second = User::where('name', 'Hermana')->firstOrFail();
        $this->assertTrue($this->devices()->matches($second, $token));
        auth()->logout();

        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)->post('/login', ['name' => 'Hermano'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($first);
    }

    public function test_middleware_binds_an_already_open_session_once_a_day(): void
    {
        $user = User::factory()->create(['google_id' => null]);

        $response = $this->actingAs($user)->get('/login');
        $token = $this->deviceCookieFrom($response);
        $this->assertNotNull($token);
        $this->assertTrue($this->devices()->matches($user, $token));

        // Siguiente visita con la cookie: no crea mas filas.
        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)->actingAs($user)->get('/login');
        $this->assertSame(1, UserDevice::where('user_id', $user->id)->count());

        // last_used_at como mucho una vez al dia.
        UserDevice::where('user_id', $user->id)->update(['last_used_at' => now()->subDays(3)]);
        $this->travel(1)->days();
        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)->actingAs($user)->get('/login');
        $this->assertTrue(UserDevice::where('user_id', $user->id)->value('last_used_at') > now()->subHour());
    }

    public function test_guests_get_no_device_cookie(): void
    {
        $response = $this->get('/login');

        $this->assertNull($this->deviceCookieFrom($response));
        $this->assertSame(0, UserDevice::count());
    }

    public function test_google_login_binds_the_device(): void
    {
        $user = User::factory()->create(['email' => 'player@example.com']);
        $state = app(GoogleAccountService::class)->issueMobileState();

        $googleUser = (new SocialiteUser)->map(['id' => 'google-123', 'name' => 'Player One', 'email' => 'player@example.com', 'avatar' => null]);
        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $callback = $this->get('/auth/google/callback?code=abc&state='.urlencode($state))->assertOk();
        preg_match('#token=([A-Za-z0-9]{64})#', $callback->getContent(), $m);

        $response = $this->get('/auth/mobile/consume?token='.$m[1]);
        $this->assertAuthenticatedAs($user);

        $token = $this->deviceCookieFrom($response);
        $this->assertNotNull($token);
        $this->assertTrue($this->devices()->matches($user->fresh(), $token));

        // Aun con el dispositivo ligado, una cuenta Google no entra por nombre.
        auth()->logout();
        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post('/login', ['name' => $user->fresh()->name])
            ->assertSessionHasErrors(['name' => __('auth.name_login_protected')]);
        $this->assertGuest();
    }
}
