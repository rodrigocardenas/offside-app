<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserDeviceService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    public function showLoginForm()
    {
        return view('auth.login');
    }

    public function login(Request $request, UserDeviceService $devices)
    {
        $request->validate([
            'name' => 'required|string',
            'timezone' => 'nullable|string|timezone',
        ]);

        $wasCreated = false;

        // Candidatas: por nombre ('name') y, si no hay, por unique_id. Puede haber varias
        // cuentas con el mismo nombre (C12: se entra en la que tenga este dispositivo).
        $typed = trim($request->name);
        $candidates = User::where('name', $typed)->get();
        if ($candidates->isEmpty()) {
            $candidates = User::where('unique_id', $request->name)->get();
        }

        $user = null;
        if ($candidates->isNotEmpty()) {
            // Hotfix 9 dic: admins y cuentas Google nunca entran por nombre.
            $nameOnly = $candidates->reject(fn (User $candidate) => $candidate->is_admin || $candidate->google_id);

            if ($nameOnly->isEmpty()) {
                Log::warning('Login por nombre bloqueado en cuenta protegida', ['user_ids' => $candidates->pluck('id')->all()]);

                return back()->withInput($request->only('name'))
                    ->withErrors(['name' => __('auth.name_login_protected')]);
            }

            // C12: solo desde un dispositivo ligado a la cuenta (sin TOFU: una cuenta sin
            // dispositivos no se puede reclamar por nombre).
            $user = $devices->findMatching($nameOnly->values(), $devices->tokenFrom($request));

            if (! $user) {
                Log::warning('Login por nombre bloqueado: dispositivo no ligado a la cuenta', [
                    'user_ids' => $nameOnly->pluck('id')->all(),
                    'has_device_cookie' => $devices->tokenFrom($request) !== null,
                    'ip' => $request->ip(),
                ]);

                return back()->withInput($request->only('name'))
                    ->withErrors(['name' => __('auth.name_login_other_device')]);
            }
        }

        // Si no se encuentra, crear un nuevo usuario
        if (! $user) {
            // Generar un username único basado en el nombre ingresado
            $baseName = trim($request->name);

            // Generar un correo único reutilizando el nombre base
            $emailDomain = '@offsideclub.com';
            $email = $baseName.$emailDomain;
            $counter = 1;

            while (User::where('email', $email)->exists()) {
                $email = $baseName.'_'.$counter.$emailDomain;
                $counter++;
            }

            // Determinar timezone
            $timezone = $request->timezone ?? config('app.timezone');

            // Crear nuevo usuario manteniendo el nombre original y correo único
            $user = User::create([
                'name' => $baseName,
                'email' => $email,
                'password' => Hash::make(Str::random(16)),
                'timezone' => $timezone,
            ]);

            $wasCreated = true;
        } else {
            // Si el usuario existe, SIEMPRE actualizar el timezone si viene en la request
            // Esto asegura que se actualice aunque ya tenga un valor
            if ($request->filled('timezone')) {
                $user->update(['timezone' => $request->timezone]);
            }
        }

        Auth::login($user);
        // El middleware BindUserDevice liga el dispositivo (alta nueva o sesion) en esta respuesta.

        if ($wasCreated) {
            event(new Registered($user));
        }

        // Log para debug
        Log::info('Usuario autenticado: '.$user->name.' (ID: '.$user->id.')');
        $intended = session('url.intended');
        Log::info('Intended URL: '.$intended);
        $redirectUrl = $intended ?: '/';
        Log::info('Redirigiendo a: '.$redirectUrl);

        return redirect($redirectUrl)
            ->with('success', '¡Bienvenido '.$user->name.'! Tu ID completo es: '.$user->unique_id);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
