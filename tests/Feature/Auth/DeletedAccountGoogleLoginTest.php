<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\GoogleAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * T56: una persona que borro su cuenta vuelve a entrar con Google y obtiene una
 * cuenta nueva (sin historial), en los tres caminos de login con Google.
 */
class DeletedAccountGoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'player@example.com';

    private const GOOGLE_ID = 'google-123';

    private function fakeGoogleUser(): void
    {
        $googleUser = (new SocialiteUser)->map([
            'id' => self::GOOGLE_ID,
            'name' => 'Player One',
            'email' => self::EMAIL,
            'avatar' => null,
        ]);

        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function googleUser(): User
    {
        return User::factory()->create([
            'email' => self::EMAIL,
            'google_id' => self::GOOGLE_ID,
            'google_email' => self::EMAIL,
            'auth_provider' => 'google',
        ]);
    }

    /** Cuenta borrada antes de T56: soft delete sin liberar (sin eventos de modelo). */
    private function legacyDeletedUser(): User
    {
        $user = $this->googleUser();
        DB::table('users')->where('id', $user->id)->update(['deleted_at' => now()]);

        return $user;
    }

    private function assertNewAccount(User $old): User
    {
        $new = User::where('email', self::EMAIL)->firstOrFail();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(self::GOOGLE_ID, $new->google_id);
        $this->assertSame(0, $new->groups()->count());
        $this->assertTrue($old->fresh()->trashed());

        return $new;
    }

    public function test_deleting_the_account_releases_email_and_google(): void
    {
        $user = $this->googleUser();

        $this->actingAs($user)->delete('/profile', ['confirm_delete' => 'DELETE'])->assertRedirect('/');

        $deleted = User::withTrashed()->findOrFail($user->id);
        $this->assertTrue($deleted->trashed());
        $this->assertMatchesRegularExpression('/^deleted\+'.$user->id.'\+\d+@deleted\.offsideclub\.invalid$/', $deleted->email);
        $this->assertNull($deleted->google_id);
        $this->assertNull($deleted->google_email);
        $this->assertSame($user->name, $deleted->name);
        $this->assertSame($user->unique_id, $deleted->unique_id);
    }

    public function test_web_callback_after_deleting_creates_a_new_account(): void
    {
        $old = $this->googleUser();
        $this->actingAs($old)->delete('/profile', ['confirm_delete' => 'DELETE']);
        $this->fakeGoogleUser();

        $this->get('/auth/google/callback?code=abc&state=x')->assertRedirect('/');

        $new = $this->assertNewAccount($old);
        $this->assertAuthenticatedAs($new);
    }

    public function test_web_callback_with_a_legacy_deleted_account_creates_a_new_account(): void
    {
        $old = $this->legacyDeletedUser();
        $this->fakeGoogleUser();

        $this->get('/auth/google/callback?code=abc&state=x')->assertRedirect('/');

        $new = $this->assertNewAccount($old);
        $this->assertAuthenticatedAs($new);
        $this->assertTrue($old->fresh()->hasReleasedIdentifiers());
    }

    public function test_mobile_browser_callback_with_a_legacy_deleted_account_returns_to_the_app(): void
    {
        $old = $this->legacyDeletedUser();
        $state = app(GoogleAccountService::class)->issueMobileState();
        $this->fakeGoogleUser();

        $response = $this->get('/auth/google/callback?code=abc&state='.urlencode($state))->assertOk();

        $this->assertStringContainsString('offsideclub://auth/google?token=', $response->getContent());
        $this->assertNewAccount($old);
    }

    public function test_mobile_google_login_with_a_legacy_deleted_account_creates_a_new_account(): void
    {
        $old = $this->legacyDeletedUser();
        $this->fakeGoogleUser();

        $response = $this->postJson('/api/auth/mobile/google-login', ['timezone' => 'Europe/Madrid'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $new = $this->assertNewAccount($old);
        $this->assertSame($new->id, $response->json('user.id'));
        $this->assertSame('Europe/Madrid', $new->timezone);
    }

    public function test_mobile_google_login_still_links_an_existing_account_by_email(): void
    {
        $user = User::factory()->create(['email' => self::EMAIL]);
        $this->fakeGoogleUser();

        $this->postJson('/api/auth/mobile/google-login')->assertOk()->assertJsonPath('user.id', $user->id);

        $this->assertSame(self::GOOGLE_ID, $user->fresh()->google_id);
        $this->assertSame(1, User::withTrashed()->count());
    }

    public function test_command_dry_run_changes_nothing_and_apply_releases(): void
    {
        $legacy = $this->legacyDeletedUser();
        $active = User::factory()->create(['email' => 'active@example.com', 'google_id' => 'google-active']);

        $this->artisan('users:release-deleted-identifiers')
            ->expectsOutputToContain('Dry-run: 1 cuenta')
            ->assertSuccessful();
        $this->assertSame(self::EMAIL, $legacy->fresh()->email);
        $this->assertSame(self::GOOGLE_ID, $legacy->fresh()->google_id);

        $this->artisan('users:release-deleted-identifiers --apply')
            ->expectsOutputToContain('de 1 cuenta')
            ->assertSuccessful();
        $this->assertTrue($legacy->fresh()->hasReleasedIdentifiers());
        $this->assertSame('active@example.com', $active->fresh()->email);
        $this->assertSame('google-active', $active->fresh()->google_id);

        // Idempotente
        $this->artisan('users:release-deleted-identifiers --apply')
            ->expectsOutputToContain('de 0 cuenta')
            ->assertSuccessful();
        $this->artisan('users:release-deleted-identifiers')
            ->expectsOutputToContain('Dry-run: 0 cuenta')
            ->assertSuccessful();
    }
}
