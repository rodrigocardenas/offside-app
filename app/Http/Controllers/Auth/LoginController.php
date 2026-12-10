<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NameLoginService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class LoginController extends Controller
{
    public function showLoginForm()
    {
        return view('auth.login');
    }

    public function login(Request $request, NameLoginService $nameLogin)
    {
        $request->validate([
            'name' => 'required|string',
            'timezone' => 'nullable|string|timezone',
        ]);

        // Reglas del login por nombre (hotfix admins/Google + C12 dispositivo): NameLoginService.
        $result = $nameLogin->resolve($request, $request->name, $request->timezone);

        if ($result['error']) {
            return back()->withInput($request->only('name'))
                ->withErrors(['name' => __($result['error'])]);
        }

        $user = $result['user'];
        $wasCreated = $result['created'];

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
