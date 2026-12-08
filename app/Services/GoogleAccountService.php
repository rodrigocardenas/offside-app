<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Login con Google desde la app (Capacitor).
 *
 * La app abre Google en el navegador del sistema (Custom Tab), que no comparte
 * cookies con el WebView. Si la vuelta de Google no la captura la app (App Link),
 * llega al callback web dentro del navegador: alli se valida el "state" movil,
 * se emite un token de un solo uso y se devuelve a la app con offsideclub://,
 * que lo canjea en su WebView para crear alli la sesion.
 */
class GoogleAccountService
{
    public const MOBILE_STATE_PREFIX = 'mobile.';

    private const NONCE_TTL_SECONDS = 600;

    private const LOGIN_TOKEN_TTL_SECONDS = 120;

    /** Crea el "state" para la URL de Google del flujo movil. */
    public function issueMobileState(): string
    {
        $nonce = Str::random(40);
        Cache::put($this->nonceKey($nonce), true, self::NONCE_TTL_SECONDS);

        return self::MOBILE_STATE_PREFIX.$nonce;
    }

    public function isMobileState(?string $state): bool
    {
        return is_string($state) && str_starts_with($state, self::MOBILE_STATE_PREFIX);
    }

    /** Valida y consume el "state" movil (un solo uso). */
    public function consumeMobileState(string $state): bool
    {
        $nonce = substr($state, strlen(self::MOBILE_STATE_PREFIX));

        return $nonce !== '' && (bool) Cache::pull($this->nonceKey($nonce));
    }

    /** Token de un solo uso para iniciar sesion en el WebView de la app. */
    public function issueLoginToken(User $user): string
    {
        $token = Str::random(64);
        Cache::put($this->loginTokenKey($token), $user->id, self::LOGIN_TOKEN_TTL_SECONDS);

        return $token;
    }

    public function consumeLoginToken(?string $token): ?User
    {
        if (! is_string($token) || strlen($token) !== 64) {
            return null;
        }

        $userId = Cache::pull($this->loginTokenKey($token));

        return $userId ? User::find($userId) : null;
    }

    /** Busca el usuario por google_id o email, o lo crea. */
    public function findOrCreateUser($googleUser, string $timezone = 'UTC'): User
    {
        $user = User::where('google_id', $googleUser->id)->first();

        if ($user) {
            if (! $user->avatar && $googleUser->avatar) {
                $user->update(['avatar' => $googleUser->avatar]);
            }
            $user->update(['auth_provider' => 'google']);

            return $user;
        }

        $user = User::where('email', $googleUser->email)->first();

        if ($user) {
            $user->update([
                'google_id' => $googleUser->id,
                'google_email' => $googleUser->email,
                'auth_provider' => 'google',
            ]);

            if (! $user->avatar && $googleUser->avatar) {
                $user->update(['avatar' => $googleUser->avatar]);
            }

            return $user;
        }

        // T56: una cuenta borrada antes del cambio puede conservar este email o google_id
        // (indices unicos). Se liberan aqui y la persona obtiene una cuenta nueva.
        $this->releaseDeletedAccountsUsing($googleUser);

        $baseName = trim(explode('@', $googleUser->email)[0]);

        $user = User::create([
            'name' => $googleUser->name ?? $baseName,
            'email' => $googleUser->email,
            'google_id' => $googleUser->id,
            'google_email' => $googleUser->email,
            'avatar' => $googleUser->avatar,
            'password' => Hash::make(Str::random(16)),
            'auth_provider' => 'google',
            'timezone' => $timezone,
        ]);

        event(new Registered($user));

        return $user;
    }

    private function releaseDeletedAccountsUsing($googleUser): void
    {
        User::onlyTrashed()
            ->where(fn ($query) => $query->where('email', $googleUser->email)->orWhere('google_id', $googleUser->id))
            ->get()
            ->each(fn (User $deleted) => $deleted->releaseIdentifiers());
    }

    private function nonceKey(string $nonce): string
    {
        return 'oauth:mobile:nonce:'.hash('sha256', $nonce);
    }

    private function loginTokenKey(string $token): string
    {
        return 'oauth:mobile:login:'.hash('sha256', $token);
    }
}
