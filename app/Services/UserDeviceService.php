<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Contrato C12: el login por nombre queda ligado al dispositivo (cookie oc_device).
 *
 * - La cookie lleva un token aleatorio de 64 caracteres; en BD solo se guarda
 *   sha256("{user_id}|{token}"). Incluir el user_id permite que un mismo dispositivo (una
 *   sola cookie) este ligado a varias cuentas (dispositivo compartido) sin romper el unique
 *   de token_hash, y que el hash de una cuenta no sirva para otra.
 * - La cookie NO se cifra (esta en EncryptCookies::$except): el token ya es aleatorio y en BD
 *   solo hay su hash; cifrarla no anade seguridad y una rotacion de APP_KEY dejaria a todos
 *   los usuarios "solo nombre" sin poder volver a entrar.
 */
class UserDeviceService
{
    public const COOKIE = 'oc_device';

    public const TOKEN_LENGTH = 64;

    /** ~5 anos, en minutos. */
    public const COOKIE_MINUTES = 60 * 24 * 365 * 5;

    /** Token de la cookie si tiene el formato esperado; si no, null. */
    public function tokenFrom(Request $request): ?string
    {
        $token = $request->cookies->get(self::COOKIE);

        return is_string($token) && preg_match('/^[A-Za-z0-9]{'.self::TOKEN_LENGTH.'}$/', $token) ? $token : null;
    }

    public function newToken(): string
    {
        return Str::random(self::TOKEN_LENGTH);
    }

    public function hash(User|int $user, string $token): string
    {
        $userId = $user instanceof User ? $user->id : $user;

        return hash('sha256', $userId.'|'.$token);
    }

    /**
     * Liga el dispositivo a la cuenta. Reutiliza el token si ya hay cookie (dispositivo
     * compartido) y es idempotente. Devuelve el token que debe llevar la cookie.
     */
    public function issue(User $user, ?string $token = null, ?string $userAgent = null): string
    {
        $token ??= $this->newToken();

        UserDevice::query()->insertOrIgnore([
            'user_id' => $user->id,
            'token_hash' => $this->hash($user, $token),
            'user_agent' => $userAgent !== null ? Str::limit($userAgent, 250, '') : null,
            'last_used_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    public function matches(User $user, ?string $token): bool
    {
        return $this->deviceFor($user, $token) !== null;
    }

    /**
     * De varias cuentas candidatas (mismo nombre), la que tiene este dispositivo. Una query.
     *
     * @param  Collection<int, User>  $users
     */
    public function findMatching(Collection $users, ?string $token): ?User
    {
        if ($token === null || $users->isEmpty()) {
            return null;
        }

        $hashes = $users->mapWithKeys(fn (User $user) => [$this->hash($user, $token) => $user]);
        $found = UserDevice::whereIn('token_hash', $hashes->keys())->first(['user_id', 'token_hash']);

        if (! $found) {
            return null;
        }

        $user = $hashes->get($found->token_hash);

        return $user && hash_equals($this->hash($user, $token), $found->token_hash) ? $user : null;
    }

    /** Actualiza last_used_at como mucho una vez al dia. */
    public function touch(User $user, string $token): void
    {
        UserDevice::where('token_hash', $this->hash($user, $token))
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subDay()))
            ->update(['last_used_at' => now()]);
    }

    public function cookie(string $token): Cookie
    {
        return Cookie::create(self::COOKIE)
            ->withValue($token)
            ->withExpires(now()->addMinutes(self::COOKIE_MINUTES))
            ->withPath('/')
            ->withSecure(app()->isProduction() || request()->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    private function deviceFor(User $user, ?string $token): ?UserDevice
    {
        if ($token === null) {
            return null;
        }

        $hash = $this->hash($user, $token);
        $device = UserDevice::where('user_id', $user->id)->where('token_hash', $hash)->first(['id', 'token_hash']);

        return $device && hash_equals($hash, $device->token_hash) ? $device : null;
    }
}
