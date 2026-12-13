<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\AppleAuthException;
use App\Http\Controllers\Controller;
use App\Services\AppleAccountService;
use App\Services\AppleAuthService;
use App\Services\GoogleAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/** C16: Iniciar sesion con Apple (web, navegador del sistema de la app y nativo iOS). */
class AppleAuthController extends Controller
{
    public function redirect(Request $request, AppleAuthService $apple)
    {
        if (! $apple->enabled()) {
            return redirect()->route('login')->with('error', __('auth.apple_unavailable'));
        }

        return redirect()->away($apple->authorizeUrl($request->boolean('mobile')));
    }

    /** POST de Apple (form_post, cross-site: sin CSRF ni dependencia de la cookie de sesion). */
    public function callback(
        Request $request,
        AppleAuthService $apple,
        AppleAccountService $accounts,
        GoogleAccountService $tokens
    ) {
        if (! $apple->enabled()) {
            return redirect()->route('login')->with('error', __('auth.apple_unavailable'));
        }

        if ($request->filled('error')) {
            // p. ej. user_cancelled_authorize: no es un fallo nuestro
            return redirect()->route('login');
        }

        $state = $apple->consumeState($request->input('state'));
        if (! $state) {
            return redirect()->route('login')->with('error', __('auth.apple_login_expired'));
        }

        $step = 'exchange_code';

        try {
            $code = (string) $request->input('code');
            if ($code === '') {
                throw new AppleAuthException('Missing authorization code');
            }

            $idToken = $apple->exchangeCode($code);

            $step = 'verify_id_token';
            $claims = $apple->verifyIdToken($idToken, $apple->audiences(), [$state['nonce']]);

            $step = 'find_or_create_user';
            $user = $accounts->findOrCreateUser($claims, $this->nameFromRequest($request));

            if ($state['mobile']) {
                $step = 'render';

                return response()->view('auth.return-to-app', [
                    'appUrl' => 'offsideclub://auth/apple?token='.$tokens->issueLoginToken($user),
                ]);
            }

            Auth::login($user, remember: true);
            $request->session()->regenerate();

            return redirect()->route('groups.index');
        } catch (\Throwable $e) {
            $this->logFailure('Apple callback failed', $step, $e);

            return redirect()->route('login')->with('error', __('auth.apple_login_failed'));
        }
    }

    /** POST /api/auth/mobile/apple-login (plugin nativo de iOS). */
    public function nativeLogin(Request $request, AppleAuthService $apple, AppleAccountService $accounts)
    {
        if (! $apple->enabled()) {
            return response()->json(['success' => false, 'message' => __('auth.apple_unavailable')], 422);
        }

        $data = $request->validate([
            'identity_token' => ['required', 'string'],
            'nonce' => ['required', 'string'],
            'given_name' => ['nullable', 'string', 'max:100'],
            'family_name' => ['nullable', 'string', 'max:100'],
            'timezone' => ['nullable', 'timezone'],
        ]);

        $step = 'verify_id_token';

        try {
            $claims = $apple->verifyIdToken($data['identity_token'], $apple->audiences(), $apple->nativeNonces($data['nonce']));

            $step = 'find_or_create_user';
            $user = $accounts->findOrCreateUser(
                $claims,
                ['given_name' => $data['given_name'] ?? null, 'family_name' => $data['family_name'] ?? null],
                $data['timezone'] ?? 'UTC'
            );
        } catch (\Throwable $e) {
            $this->logFailure('Apple native login failed', $step, $e);

            return response()->json(['success' => false, 'message' => __('auth.apple_login_failed')], 401);
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return response()->json([
            'success' => true,
            'redirect' => route('groups.index'),
        ]);
    }

    /** Apple solo envia el nombre en la primera autorizacion (campo "user", JSON). */
    private function nameFromRequest(Request $request): array
    {
        $raw = $request->input('user');
        $payload = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return [
            'given_name' => $payload['name']['firstName'] ?? null,
            'family_name' => $payload['name']['lastName'] ?? null,
        ];
    }

    private function logFailure(string $message, string $step, \Throwable $e): void
    {
        Log::build(['driver' => 'single', 'path' => storage_path('logs/oauth.log')])->error($message, [
            'step' => $step,
            'exception' => get_class($e),
            'message' => mb_substr($e->getMessage(), 0, 500),
            'at' => str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()).':'.$e->getLine(),
        ]);
    }
}
