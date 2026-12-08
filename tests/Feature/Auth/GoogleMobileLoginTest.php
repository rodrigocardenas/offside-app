<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\GoogleAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * Login con Google desde la app cuando la vuelta de Google llega al navegador del
 * sistema en lugar de a la app: callback web -> offsideclub:// -> canje en el WebView.
 */
class GoogleMobileLoginTest extends TestCase
{
    use RefreshDatabase;

    private function fakeGoogleUser(string $email = 'player@example.com'): void
    {
        $googleUser = (new SocialiteUser)->map([
            'id' => 'google-123',
            'name' => 'Player One',
            'email' => $email,
            'avatar' => null,
        ]);

        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    public function test_mobile_auth_url_carries_a_mobile_state(): void
    {
        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret', 'services.google.redirect' => 'https://app.offsideclub.es/auth/google/callback']);

        $url = $this->getJson('/api/auth/mobile/google-url')->assertOk()->json('url');

        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith(GoogleAccountService::MOBILE_STATE_PREFIX, $query['state']);
    }

    public function test_browser_callback_returns_to_the_app_and_token_logs_in_once(): void
    {
        $user = User::factory()->create(['email' => 'player@example.com']);
        $state = app(GoogleAccountService::class)->issueMobileState();
        $this->fakeGoogleUser();

        $response = $this->get('/auth/google/callback?code=abc&state='.urlencode($state))->assertOk();
        $this->assertGuest();
        $this->assertMatchesRegularExpression('#offsideclub://auth/google\?token=([A-Za-z0-9]{64})#', $response->getContent());
        preg_match('#token=([A-Za-z0-9]{64})#', $response->getContent(), $m);

        // La app canjea el token en su WebView: sesion iniciada
        $this->get('/auth/mobile/consume?token='.$m[1])->assertRedirect(route('groups.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame('google-123', $user->fresh()->google_id);

        // Un solo uso
        auth()->logout();
        $this->get('/auth/mobile/consume?token='.$m[1])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_mobile_state_is_single_use(): void
    {
        User::factory()->create(['email' => 'player@example.com']);
        $state = app(GoogleAccountService::class)->issueMobileState();
        $this->fakeGoogleUser();

        $this->get('/auth/google/callback?code=abc&state='.urlencode($state))->assertOk();
        $this->get('/auth/google/callback?code=abc&state='.urlencode($state))
            ->assertRedirect('/login')
            ->assertSessionHas('error', 'OAuth validation failed');
    }

    public function test_forged_mobile_state_is_rejected(): void
    {
        $this->fakeGoogleUser();

        $this->get('/auth/google/callback?code=abc&state=mobile.forged')
            ->assertRedirect('/login')
            ->assertSessionHas('error', 'OAuth validation failed');
    }

    public function test_invalid_token_does_not_log_in(): void
    {
        $this->get('/auth/mobile/consume?token='.str_repeat('a', 64))->assertRedirect('/login');
        $this->get('/auth/mobile/consume')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_new_google_user_is_created_through_the_browser_flow(): void
    {
        $state = app(GoogleAccountService::class)->issueMobileState();
        $this->fakeGoogleUser('newcomer@example.com');

        $this->get('/auth/google/callback?code=abc&state='.urlencode($state))->assertOk();

        $this->assertDatabaseHas('users', ['email' => 'newcomer@example.com', 'google_id' => 'google-123']);
    }
}
