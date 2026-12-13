<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** T95 / C16: Iniciar sesion con Apple, con Apple simulado (clave EC de test y JWKS falsas). */
class AppleSignInTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'club.offside.web';

    private const BUNDLE_ID = 'club.offside.app';

    private const KID = 'test-kid';

    private $signingKey;

    private string $p8Path;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->signingKey = $this->newEcKey();

        $this->p8Path = tempnam(sys_get_temp_dir(), 'p8');
        file_put_contents($this->p8Path, $this->exportKey($this->newEcKey()));

        config()->set('services.apple', [
            'client_id' => self::CLIENT_ID,
            'bundle_id' => self::BUNDLE_ID,
            'team_id' => 'TEAM123456',
            'key_id' => 'KEY1234567',
            'private_key_path' => $this->p8Path,
            'redirect' => 'http://localhost/auth/apple/callback',
            'enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->p8Path);
        parent::tearDown();
    }

    /** En Windows/Laragon openssl puede no encontrar openssl.cnf: se busca el de PHP. */
    private function opensslOptions(): array
    {
        $options = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];

        if (! getenv('OPENSSL_CONF')) {
            $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
            if (is_file($cnf)) {
                $options['config'] = $cnf;
            }
        }

        return $options;
    }

    private function newEcKey()
    {
        $key = openssl_pkey_new($this->opensslOptions());

        if ($key === false) {
            $this->markTestSkipped('openssl no puede generar claves EC en este entorno');
        }

        return $key;
    }

    private function exportKey($key): string
    {
        $options = $this->opensslOptions();
        openssl_pkey_export($key, $pem, null, isset($options['config']) ? ['config' => $options['config']] : []);

        return $pem;
    }

    private function fakeJwks(?array $extra = null): void
    {
        $d = openssl_pkey_get_details($this->signingKey);

        $jwks = ['keys' => [[
            'kty' => 'EC', 'crv' => 'P-256', 'use' => 'sig', 'alg' => 'ES256', 'kid' => self::KID,
            'x' => rtrim(strtr(base64_encode($d['ec']['x']), '+/', '-_'), '='),
            'y' => rtrim(strtr(base64_encode($d['ec']['y']), '+/', '-_'), '='),
        ]]];

        Http::fake(array_merge(['appleid.apple.com/auth/keys' => Http::response($jwks)], $extra ?? []));
    }

    private function idToken(array $override = [], $key = null): string
    {
        $pem = $this->exportKey($key ?? $this->signingKey);

        return JWT::encode(array_merge([
            'iss' => 'https://appleid.apple.com',
            'aud' => self::CLIENT_ID,
            'sub' => 'apple-001',
            'iat' => time(),
            'exp' => time() + 600,
            'nonce' => 'n',
            'email' => 'fan@example.com',
            'email_verified' => 'true',
        ], $override), $pem, 'ES256', self::KID);
    }

    /** Inicia el flujo y devuelve [state, nonce] de la URL de Apple. */
    private function startFlow(bool $mobile = false): array
    {
        $response = $this->get(route('auth.apple', $mobile ? ['mobile' => 1] : []));
        $response->assertRedirectContains('https://appleid.apple.com/auth/authorize');
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $q);

        return [$q['state'], $q['nonce'], $q];
    }

    private function postCallback(string $state, string $idToken, array $extra = [])
    {
        $this->fakeJwks(['appleid.apple.com/auth/token' => Http::response(['id_token' => $idToken])]);

        return $this->post(route('auth.apple.callback'), array_merge(['state' => $state, 'code' => 'c1'], $extra));
    }

    public function test_redirect_builds_apple_url_with_form_post(): void
    {
        [, $nonce, $q] = $this->startFlow();

        $this->assertSame('form_post', $q['response_mode']);
        $this->assertSame('name email', $q['scope']);
        $this->assertSame(self::CLIENT_ID, $q['client_id']);
        $this->assertNotEmpty($nonce);
    }

    public function test_disabled_redirects_to_login_without_500(): void
    {
        config()->set('services.apple.enabled', false);

        $this->get(route('auth.apple'))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->post(route('auth.apple.callback'), ['state' => 'x', 'code' => 'y'])
            ->assertRedirect(route('login'))->assertSessionHas('error');
    }

    public function test_new_account_is_created_and_logged_in_with_first_auth_name(): void
    {
        [$state, $nonce] = $this->startFlow();

        $this->postCallback($state, $this->idToken(['nonce' => $nonce]), [
            'user' => json_encode(['name' => ['firstName' => 'Ana', 'lastName' => 'Gol']]),
        ])->assertRedirect(route('groups.index'));

        $user = User::where('apple_id', 'apple-001')->firstOrFail();
        $this->assertSame('Ana Gol', $user->name);
        $this->assertSame('fan@example.com', $user->email);
        $this->assertSame('apple', $user->auth_provider);
        $this->assertAuthenticatedAs($user);
    }

    public function test_links_existing_account_by_verified_email(): void
    {
        $existing = User::factory()->create(['email' => 'fan@example.com']);
        [$state, $nonce] = $this->startFlow();

        $this->postCallback($state, $this->idToken(['nonce' => $nonce]))->assertRedirect(route('groups.index'));

        $this->assertSame(1, User::where('email', 'fan@example.com')->count());
        $this->assertSame('apple-001', $existing->fresh()->apple_id);
        $this->assertAuthenticatedAs($existing);
    }

    public function test_unverified_email_does_not_link_nor_duplicate(): void
    {
        User::factory()->create(['email' => 'fan@example.com']);
        [$state, $nonce] = $this->startFlow();

        $this->postCallback($state, $this->idToken(['nonce' => $nonce, 'email_verified' => 'false']))
            ->assertRedirect(route('login'))->assertSessionHas('error');

        $this->assertGuest();
        $this->assertNull(User::where('apple_id', 'apple-001')->first());
    }

    public function test_login_by_apple_id_without_email_in_token(): void
    {
        $user = User::factory()->create(['apple_id' => 'apple-001']);
        [$state, $nonce] = $this->startFlow();

        $this->postCallback($state, $this->idToken(['nonce' => $nonce, 'email' => null, 'email_verified' => null]))
            ->assertRedirect(route('groups.index'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_deleted_account_is_not_resurrected(): void
    {
        $old = User::factory()->create(['email' => 'fan@example.com', 'apple_id' => 'apple-001']);
        $old->delete();
        [$state, $nonce] = $this->startFlow();

        $this->postCallback($state, $this->idToken(['nonce' => $nonce]))->assertRedirect(route('groups.index'));

        $new = User::where('apple_id', 'apple-001')->firstOrFail();
        $this->assertNotSame($old->id, $new->id);
        $this->assertNull(User::withTrashed()->find($old->id)->apple_id);
        $this->assertAuthenticatedAs($new);
    }

    public function test_invalid_unknown_or_reused_state_is_rejected(): void
    {
        [$state, $nonce] = $this->startFlow();
        $token = $this->idToken(['nonce' => $nonce]);

        $this->postCallback('forged', $token)->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();

        $this->postCallback($state, $token)->assertRedirect(route('groups.index'));
        auth()->logout();

        $this->postCallback($state, $token)->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_expired_state_is_rejected(): void
    {
        [$state, $nonce] = $this->startFlow();
        Cache::flush();

        $this->postCallback($state, $this->idToken(['nonce' => $nonce]))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_wrong_aud_iss_nonce_signature_or_expired_token_are_rejected(): void
    {
        $cases = [
            'aud' => ['aud' => 'other.app'],
            'iss' => ['iss' => 'https://evil.example.com'],
            'nonce' => ['nonce' => 'not-mine'],
            'exp' => ['exp' => time() - 3600],
        ];

        foreach ($cases as $label => $override) {
            [$state, $nonce] = $this->startFlow();
            $token = $this->idToken($override + ['nonce' => $nonce]);

            $this->postCallback($state, $token)->assertRedirect(route('login'));
            $this->assertGuest(); // caso: $label
        }

        [$state, $nonce] = $this->startFlow();
        $forged = $this->idToken(['nonce' => $nonce], $this->newEcKey());
        $this->postCallback($state, $forged)->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(0, User::where('apple_id', 'apple-001')->count());
    }

    public function test_mobile_flow_returns_deep_link_and_token_is_consumed_once(): void
    {
        [$state, $nonce] = $this->startFlow(mobile: true);
        $this->assertStringStartsWith('mobile.', $state);

        $response = $this->postCallback($state, $this->idToken(['nonce' => $nonce]));
        $response->assertOk()->assertViewIs('auth.return-to-app');
        $this->assertGuest();

        $appUrl = $response->viewData('appUrl');
        $this->assertStringStartsWith('offsideclub://auth/apple?token=', $appUrl);
        $token = substr($appUrl, strlen('offsideclub://auth/apple?token='));

        $this->get(route('auth.mobile.consume', ['token' => $token]))->assertRedirect(route('groups.index'));
        $this->assertAuthenticated();

        auth()->logout();
        $this->get(route('auth.mobile.consume', ['token' => $token]))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_native_login_ok_with_hashed_or_raw_nonce(): void
    {
        $this->fakeJwks();

        $this->postJson(route('api.mobile.apple.login'), [
            'identity_token' => $this->idToken(['aud' => self::BUNDLE_ID, 'nonce' => hash('sha256', 'raw-nonce')]),
            'nonce' => 'raw-nonce',
            'given_name' => 'Leo',
            'family_name' => 'Gol',
            'timezone' => 'Europe/Madrid',
        ])->assertOk()->assertJson(['success' => true, 'redirect' => route('groups.index')]);

        $user = User::where('apple_id', 'apple-001')->firstOrFail();
        $this->assertSame('Leo Gol', $user->name);
        $this->assertSame('Europe/Madrid', $user->timezone);
        $this->assertAuthenticatedAs($user);

        auth()->logout();
        $this->postJson(route('api.mobile.apple.login'), [
            'identity_token' => $this->idToken(['aud' => self::BUNDLE_ID, 'nonce' => 'raw-nonce']),
            'nonce' => 'raw-nonce',
        ])->assertOk();
    }

    public function test_native_login_failures(): void
    {
        $this->fakeJwks();

        $this->postJson(route('api.mobile.apple.login'), [])->assertStatus(422);

        $this->postJson(route('api.mobile.apple.login'), [
            'identity_token' => $this->idToken(['aud' => self::BUNDLE_ID, 'nonce' => 'other']),
            'nonce' => 'raw-nonce',
        ])->assertStatus(401)->assertJson(['success' => false]);

        $this->postJson(route('api.mobile.apple.login'), [
            'identity_token' => 'garbage',
            'nonce' => 'raw-nonce',
        ])->assertStatus(401);

        $this->assertGuest();
        $this->assertSame(0, User::where('apple_id', 'apple-001')->count());
    }

    public function test_client_secret_is_an_es256_jwt_with_apple_claims(): void
    {
        $jwt = app(\App\Services\AppleAuthService::class)->clientSecret();
        [$header, $payload] = array_map(fn ($p) => json_decode(base64_decode(strtr($p, '-_', '+/')), true), array_slice(explode('.', $jwt), 0, 2));

        $this->assertSame('ES256', $header['alg']);
        $this->assertSame('KEY1234567', $header['kid']);
        $this->assertSame('TEAM123456', $payload['iss']);
        $this->assertSame(self::CLIENT_ID, $payload['sub']);
        $this->assertSame('https://appleid.apple.com', $payload['aud']);
    }

    public function test_native_endpoint_disabled_returns_json_not_500(): void
    {
        config()->set('services.apple.enabled', false);

        $this->postJson(route('api.mobile.apple.login'), ['identity_token' => 'x', 'nonce' => 'y'])
            ->assertStatus(422)->assertJson(['success' => false]);
    }
}
