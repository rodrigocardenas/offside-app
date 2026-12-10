<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Login por nombre (sin contraseña): UNICA implementacion, la usan /login y la landing del
 * Mundial (/wc/{match}/auth). Reglas:
 *  - Hotfix 9 dic: admins y cuentas Google nunca entran por nombre.
 *  - C12: una cuenta "solo nombre" solo entra desde un dispositivo ligado (cookie oc_device);
 *    sin TOFU. Si el nombre esta libre, se crea la cuenta (el middleware BindUserDevice liga
 *    el dispositivo en esa misma respuesta). El llamante hace Auth::login y, si created,
 *    dispara Registered.
 */
class NameLoginService
{
    public function __construct(private UserDeviceService $devices) {}

    /**
     * @return array{user: ?User, created: bool, error: ?string} error = clave de traduccion
     */
    public function resolve(Request $request, string $typed, ?string $timezone = null): array
    {
        $typed = trim($typed);

        // Candidatas por nombre y, si no hay, por unique_id (puede haber varias con el mismo nombre).
        $candidates = User::where('name', $typed)->get();
        if ($candidates->isEmpty()) {
            $candidates = User::where('unique_id', $typed)->get();
        }

        if ($candidates->isNotEmpty()) {
            $nameOnly = $candidates->reject(fn (User $candidate) => $candidate->is_admin || $candidate->google_id);

            if ($nameOnly->isEmpty()) {
                Log::warning('Login por nombre bloqueado en cuenta protegida', ['user_ids' => $candidates->pluck('id')->all(), 'path' => $request->path()]);

                return ['user' => null, 'created' => false, 'error' => 'auth.name_login_protected'];
            }

            $user = $this->devices->findMatching($nameOnly->values(), $this->devices->tokenFrom($request));

            if (! $user) {
                Log::warning('Login por nombre bloqueado: dispositivo no ligado a la cuenta', [
                    'user_ids' => $nameOnly->pluck('id')->all(),
                    'has_device_cookie' => $this->devices->tokenFrom($request) !== null,
                    'ip' => $request->ip(),
                    'path' => $request->path(),
                ]);

                return ['user' => null, 'created' => false, 'error' => 'auth.name_login_other_device'];
            }

            if ($timezone) {
                $user->update(['timezone' => $timezone]);
            }

            return ['user' => $user, 'created' => false, 'error' => null];
        }

        // Nombre libre: alta nueva con email unico ficticio.
        $email = $typed.'@offsideclub.com';
        $counter = 1;
        while (User::where('email', $email)->exists()) {
            $email = $typed.'_'.$counter.'@offsideclub.com';
            $counter++;
        }

        $user = User::create([
            'name' => $typed,
            'email' => $email,
            'password' => Hash::make(Str::random(16)),
            'timezone' => $timezone ?? config('app.timezone'),
        ]);

        return ['user' => $user, 'created' => true, 'error' => null];
    }
}
