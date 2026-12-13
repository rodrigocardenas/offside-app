<?php

namespace App\Services;

use App\Exceptions\AppleAuthException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * C16: Iniciar sesion con Apple, sin paquete externo: client secret ES256 firmado con el .p8
 * y verificacion del id_token contra las JWKS de Apple, con firebase/php-jwt (ya instalado).
 */
class AppleAuthService
{
    public const ISSUER = 'https://appleid.apple.com';

    public const JWKS_URL = 'https://appleid.apple.com/auth/keys';

    public const TOKEN_URL = 'https://appleid.apple.com/auth/token';

    public const AUTHORIZE_URL = 'https://appleid.apple.com/auth/authorize';

    public const MOBILE_STATE_PREFIX = 'mobile.';

    private const STATE_TTL_SECONDS = 600;

    private const JWKS_CACHE_KEY = 'oauth:apple:jwks';

    private const JWKS_TTL_SECONDS = 3600;

    public function enabled(): bool
    {
        return (bool) config('services.apple.enabled');
    }

    /** URL de Apple (response_mode=form_post). State y nonce de un solo uso en cache, no en sesion. */
    public function authorizeUrl(bool $mobile = false): string
    {
        $state = ($mobile ? self::MOBILE_STATE_PREFIX : '').Str::random(40);
        $nonce = Str::random(40);
        Cache::put($this->stateKey($state), ['nonce' => $nonce, 'mobile' => $mobile], self::STATE_TTL_SECONDS);

        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => config('services.apple.client_id'),
            'redirect_uri' => config('services.apple.redirect'),
            'response_type' => 'code',
            'response_mode' => 'form_post',
            'scope' => 'name email',
            'state' => $state,
            'nonce' => $nonce,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Valida y consume el state: devuelve ['nonce' => ..., 'mobile' => bool] o null. */
    public function consumeState(?string $state): ?array
    {
        if (! is_string($state) || $state === '') {
            return null;
        }

        $data = Cache::pull($this->stateKey($state));

        return is_array($data) ? $data : null;
    }

    /** JWT ES256 firmado con el .p8 (valido 5 min; no se guarda). */
    public function clientSecret(): string
    {
        $path = (string) config('services.apple.private_key_path');
        $key = is_file($path) ? file_get_contents($path) : false;

        if ($key === false || $key === '') {
            throw new AppleAuthException('Apple private key not readable');
        }

        $now = time();

        return JWT::encode([
            'iss' => config('services.apple.team_id'),
            'iat' => $now,
            'exp' => $now + 300,
            'aud' => self::ISSUER,
            'sub' => config('services.apple.client_id'),
        ], $key, 'ES256', config('services.apple.key_id'));
    }

    /** Canjea el code (flujo web) y devuelve el id_token. */
    public function exchangeCode(string $code): string
    {
        $response = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
            'client_id' => config('services.apple.client_id'),
            'client_secret' => $this->clientSecret(),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => config('services.apple.redirect'),
        ]);

        $idToken = $response->json('id_token');

        if (! $response->successful() || ! is_string($idToken) || $idToken === '') {
            throw new AppleAuthException('Apple token exchange failed: '.($response->json('error') ?? $response->status()));
        }

        return $idToken;
    }

    /**
     * Verifica firma (JWKS), iss, aud, exp y nonce. Devuelve los claims.
     *
     * @param  array<int,string>  $audiences  client ids validos (Services ID y/o bundle id)
     * @param  array<int,string>  $nonces  valores de nonce aceptados (tal cual o sha256)
     */
    public function verifyIdToken(string $idToken, array $audiences, array $nonces): array
    {
        $claims = $this->decode($idToken);

        if (($claims['iss'] ?? null) !== self::ISSUER) {
            throw new AppleAuthException('Invalid issuer');
        }

        $aud = (array) ($claims['aud'] ?? []);
        if (! array_intersect($aud, array_filter($audiences))) {
            throw new AppleAuthException('Invalid audience');
        }

        $tokenNonce = $claims['nonce'] ?? null;
        if (! is_string($tokenNonce) || ! in_array($tokenNonce, array_filter($nonces), true)) {
            throw new AppleAuthException('Invalid nonce');
        }

        if (empty($claims['sub'])) {
            throw new AppleAuthException('Missing subject');
        }

        return $claims;
    }

    /** Nonces aceptados para el nativo: el enviado tal cual o su sha256 en hex. */
    public function nativeNonces(string $nonce): array
    {
        return [$nonce, hash('sha256', $nonce)];
    }

    /** Audiencias validas: Services ID (web) y bundle id (iOS). */
    public function audiences(): array
    {
        return array_values(array_filter([
            config('services.apple.client_id'),
            config('services.apple.bundle_id'),
        ]));
    }

    private function decode(string $idToken): array
    {
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = 60;

        try {
            return (array) JWT::decode($idToken, JWK::parseKeySet($this->jwks()));
        } catch (\UnexpectedValueException $e) {
            // Apple pudo rotar las claves: un reintento con JWKS frescas antes de rechazar.
            Cache::forget(self::JWKS_CACHE_KEY);

            try {
                return (array) JWT::decode($idToken, JWK::parseKeySet($this->jwks()));
            } catch (\Throwable $retry) {
                throw new AppleAuthException('Invalid id_token: '.$retry->getMessage(), 0, $retry);
            }
        } catch (\Throwable $e) {
            throw new AppleAuthException('Invalid id_token: '.$e->getMessage(), 0, $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }
    }

    private function jwks(): array
    {
        return Cache::remember(self::JWKS_CACHE_KEY, self::JWKS_TTL_SECONDS, function () {
            $response = Http::timeout(10)->get(self::JWKS_URL);
            $keys = $response->json('keys');

            if (! $response->successful() || ! is_array($keys) || $keys === []) {
                throw new AppleAuthException('Apple JWKS unavailable');
            }

            return ['keys' => $keys];
        });
    }

    private function stateKey(string $state): string
    {
        return 'oauth:apple:state:'.hash('sha256', $state);
    }
}
