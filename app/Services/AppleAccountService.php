<?php

namespace App\Services;

use App\Exceptions\AppleAuthException;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** C16: resolucion de cuenta para Apple (mismo criterio que GoogleAccountService). */
class AppleAccountService
{
    /**
     * @param  array  $claims  claims verificados del id_token (sub, email, email_verified)
     * @param  array{given_name?:?string,family_name?:?string}  $name  solo llega en la primera autorizacion
     */
    public function findOrCreateUser(array $claims, array $name = [], string $timezone = 'UTC'): User
    {
        $appleId = (string) $claims['sub'];
        $email = isset($claims['email']) ? strtolower(trim((string) $claims['email'])) : null;
        $verified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $fullName = trim(($name['given_name'] ?? '').' '.($name['family_name'] ?? ''));

        // 1. Por apple_id (las cuentas borradas no se ven: SoftDeletes)
        $user = User::where('apple_id', $appleId)->first();
        if ($user) {
            $user->forceFill(['auth_provider' => 'apple'])->save();

            return $user;
        }

        // 2. Por email verificado: vincula la cuenta activa existente
        if ($email && $verified) {
            $user = User::where('email', $email)->first();
            if ($user) {
                $user->forceFill([
                    'apple_id' => $appleId,
                    'apple_email' => $email,
                    'auth_provider' => 'apple',
                ])->save();

                return $user;
            }
        }

        if (! $email) {
            throw new AppleAuthException('Apple did not provide an email for a new account');
        }

        if (User::where('email', $email)->exists()) {
            throw new AppleAuthException('Apple email is not verified and belongs to an existing account');
        }

        // 3. Cuenta nueva. Una cuenta borrada que conserve email/apple_id se libera antes (nunca se resucita).
        User::onlyTrashed()
            ->where(fn ($q) => $q->where('email', $email)->orWhere('apple_id', $appleId))
            ->get()
            ->each(fn (User $deleted) => $deleted->releaseIdentifiers());

        $user = User::create([
            'name' => $fullName !== '' ? $fullName : trim(explode('@', $email)[0]),
            'email' => $email,
            'apple_id' => $appleId,
            'apple_email' => $email,
            'password' => Hash::make(Str::random(16)),
            'auth_provider' => 'apple',
            'timezone' => $timezone,
        ]);

        event(new Registered($user));

        return $user;
    }
}
