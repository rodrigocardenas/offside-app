<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\GoogleAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;

class GoogleAuthController extends Controller
{
    /**
     * Redirigir a Google para autenticación
     */
    public function redirect()
    {
        return Socialite::driver('google')->redirect();
    }

    /**
     * Manejar callback de Google OAuth
     */
    public function callback(Request $request, GoogleAccountService $accounts)
    {
        // C13: vincular Google a la cuenta con sesion (flujo web)
        if ($accounts->isLinkState($request->input('state'))) {
            return $this->linkCallback($request, $accounts);
        }

        // Login desde la app: la vuelta de Google ha llegado al navegador del sistema
        if ($accounts->isMobileState($request->input('state'))) {
            return $this->mobileCallback($request, $accounts);
        }

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (InvalidStateException $e) {
            return redirect('/login')->with('error', 'OAuth validation failed');
        }

        try {
            // T56: misma logica que el flujo movil (busca por google_id/email o crea)
            $user = $accounts->findOrCreateUser($googleUser);
        } catch (\Throwable $e) {
            $this->logOAuthFailure('Google web callback failed', 'find_or_create_user', $e);

            return redirect('/login')->with('error', __('auth.google_login_failed'));
        }

        // Hacer login del usuario
        Auth::login($user, remember: true);

        return redirect('/')->with('success', 'Logged in with Google!');
    }

    /**
     * C13: GET /profile/google/link. Solo cuentas sin Google; state "link.<nonce>" propio
     * (stateless: el state de Socialite en sesion no se usa).
     */
    public function link(Request $request, GoogleAccountService $accounts)
    {
        if ($request->user()->google_id) {
            return redirect('/profile?google='.GoogleAccountService::LINK_RESULT_ALREADY_LINKED);
        }

        return Socialite::driver('google')
            ->stateless()
            ->with(['state' => $accounts->issueLinkState($request->user())])
            ->redirect();
    }

    /**
     * Vuelta de Google al vincular: el state debe ser de un solo uso, no caducado y del mismo
     * usuario que tiene la sesion. Nunca crea cuenta ni cambia la sesion.
     */
    private function linkCallback(Request $request, GoogleAccountService $accounts)
    {
        $userId = $accounts->consumeLinkState($request->input('state'));

        if (! $userId) {
            return redirect('/profile?google=expired');
        }

        if (! Auth::check() || (int) Auth::id() !== $userId) {
            Log::warning('Vinculacion de Google rechazada: la sesion no es del usuario que la pidio', [
                'state_user_id' => $userId,
                'session_user_id' => Auth::id(),
            ]);

            return Auth::check() ? redirect('/profile?google=failed') : redirect('/login');
        }

        try {
            $googleUser = Socialite::driver('google')->stateless()->user();
            $result = $accounts->linkGoogle(Auth::user(), $googleUser);
        } catch (\Throwable $e) {
            $this->logOAuthFailure('Google link callback failed', 'link', $e);

            return redirect('/profile?google=failed');
        }

        return redirect('/profile?google='.$result);
    }

    /**
     * Vuelta de Google en el navegador del sistema durante el login desde la app:
     * valida el state movil y devuelve a la app con un token de un solo uso, que la
     * app canjea en su WebView (donde debe quedar la sesion).
     */
    private function mobileCallback(Request $request, GoogleAccountService $accounts)
    {
        if (! $accounts->consumeMobileState($request->input('state'))) {
            return redirect('/login')->with('error', 'OAuth validation failed');
        }

        $step = 'google_user';

        try {
            $googleUser = Socialite::driver('google')->stateless()->user();

            $step = 'find_or_create_user';
            $user = $accounts->findOrCreateUser($googleUser);

            $step = 'render';
            $appUrl = 'offsideclub://auth/google?token='.$accounts->issueLoginToken($user);

            return response()->view('auth.return-to-app', ['appUrl' => $appUrl]);
        } catch (\Throwable $e) {
            $this->logOAuthFailure('Google mobile callback failed', $step, $e);

            return redirect('/login')->with('error', __('auth.google_login_failed'));
        }
    }

    /** Registro en archivo propio: el canal de log por defecto puede ser externo. */
    private function logOAuthFailure(string $message, string $step, \Throwable $e): void
    {
        Log::build(['driver' => 'single', 'path' => storage_path('logs/oauth.log')])->error($message, [
            'step' => $step,
            'exception' => get_class($e),
            'message' => mb_substr($e->getMessage(), 0, 500),
            'at' => str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()).':'.$e->getLine(),
        ]);
    }
}
