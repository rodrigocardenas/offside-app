<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\GoogleAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;

class MobileOAuthController extends Controller
{
    /**
     * Endpoint para obtener URL de Google OAuth (para Capacitor)
     * Devuelve la URL de consentimiento sin hacer redirect
     */
    public function getGoogleAuthUrl(Request $request)
    {
        try {
            // "state" movil: si la vuelta de Google acaba en el navegador del sistema
            // (no en la app), el callback web lo reconoce y devuelve a la app
            $url = Socialite::driver('google')
                ->stateless()
                ->with(['state' => app(GoogleAccountService::class)->issueMobileState()])
                ->redirect()
                ->getTargetUrl();

            return response()->json([
                'success' => true,
                'url' => $url,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get auth URL: '.$e->getMessage(),
            ], 400);
        }
    }

    /**
     * Endpoint para móvil: recibe credenciales de Google y maneja login directo
     * Este endpoint NO requiere state validation (es para Capacitor)
     */
    public function mobileGoogleLogin(Request $request, GoogleAccountService $accounts)
    {
        try {
            $googleUser = Socialite::driver('google')
                ->stateless()
                ->user();

            // T56: misma logica que los callbacks web (busca por google_id/email o crea)
            $user = $accounts->findOrCreateUser($googleUser, $request->timezone ?? 'UTC');

            // Hacer login del usuario
            Auth::login($user, remember: true);

            return response()->json([
                'success' => true,
                'message' => 'Logged in successfully',
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar' => $user->avatar,
                ],
                'redirect' => '/',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'OAuth login failed: '.$e->getMessage(),
            ], 401);
        }
    }

    /**
     * La app canjea en su WebView el token de un solo uso emitido tras el login con
     * Google en el navegador del sistema (ver GoogleAuthController::mobileCallback).
     */
    public function consumeLoginToken(Request $request, GoogleAccountService $accounts)
    {
        $user = $accounts->consumeLoginToken($request->query('token'));

        if (! $user) {
            return redirect('/login')->with('error', __('auth.google_login_expired'));
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->route('groups.index');
    }
}
