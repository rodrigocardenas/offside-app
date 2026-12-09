<?php

namespace App\Http\Middleware;

use App\Services\UserDeviceService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * C12: liga el dispositivo a la cuenta autenticada (cookie oc_device + user_devices).
 *
 * Se evalua DESPUES de la peticion, asi cubre cualquier forma de entrar (nombre, Google web,
 * Google movil por la WebView) y las sesiones abiertas antes de C12 en su siguiente visita.
 * Para no consultar la BD en cada peticion, recuerda en la sesion que el dispositivo ya esta
 * ligado hoy para ese usuario (y asi last_used_at se actualiza como mucho una vez al dia).
 */
class BindUserDevice
{
    private const SESSION_KEY = 'oc_device_checked';

    public function __construct(private UserDeviceService $devices) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = Auth::user();
        if (! $user || ! $request->hasSession()) {
            return $response;
        }

        $token = $this->devices->tokenFrom($request);
        $marker = $user->id.'|'.now()->toDateString();

        if ($token !== null && $request->session()->get(self::SESSION_KEY) === $marker) {
            return $response;
        }

        try {
            if ($token !== null && $this->devices->matches($user, $token)) {
                $this->devices->touch($user, $token);
            } else {
                // Sin cookie: token nuevo. Con cookie de otra cuenta (dispositivo compartido): se
                // reutiliza el token para que las dos cuentas sigan ligadas al mismo dispositivo.
                $newToken = $this->devices->issue($user, $token, $request->userAgent());
                if ($token === null) {
                    $response->headers->setCookie($this->devices->cookie($newToken));
                }
            }
        } catch (QueryException $e) {
            // Nunca romper la pagina por esto (p. ej. codigo desplegado antes de la migracion).
            Log::error('BindUserDevice: no se pudo ligar el dispositivo', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return $response;
        }

        $request->session()->put(self::SESSION_KEY, $marker);

        return $response;
    }
}
