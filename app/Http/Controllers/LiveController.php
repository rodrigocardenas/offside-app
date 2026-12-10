<?php

namespace App\Http\Controllers;

use App\Models\CommunityPost;
use App\Models\LiveQuestion;
use App\Models\LiveSession;
use App\Services\Live\LiveGameService;
use App\Services\NameLoginService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * C15: Desafio en vivo, lado jugador y overlay del stream.
 */
class LiveController extends Controller
{
    public function __construct(private LiveGameService $game) {}

    /** GET /live: la sesion en directo, si no la proxima programada; si no, "No hay directo ahora". */
    public function index(): RedirectResponse|View
    {
        $session = LiveSession::where('status', 'live')->latest('started_at')->first()
            ?? LiveSession::where('status', 'draft')->where('starts_at', '>', now())->orderBy('starts_at')->first();

        if ($session) {
            return redirect()->route('live.show', $session->code);
        }

        // T89: proximo directo anunciado en Comunidad (live publicado con inicio futuro), o null.
        $nextLive = CommunityPost::published()
            ->where('type', 'live')
            ->where('live_starts_at', '>', now())
            ->orderBy('live_starts_at')
            ->first();

        return view('live.none', ['communityUrl' => url('/community'), 'nextLive' => $nextLive]);
    }

    /** GET /live/{code}: sin login muestra el formulario de nombre; con login, el juego. */
    public function show(string $code): View
    {
        $session = $this->session($code);

        return view('live.show', [
            'session' => $session,
            'user' => Auth::user(),
            'stateUrl' => route('live.state', $session->code),
            'joinUrl' => route('live.join', $session->code),
        ]);
    }

    /** POST /live/{code}/join {name}: mismas reglas que /login (NameLoginService). */
    public function join(Request $request, string $code, NameLoginService $nameLogin): RedirectResponse
    {
        $session = $this->session($code);

        $request->validate([
            'name' => ['required', 'string', 'max:30'],
            'timezone' => ['nullable', 'string', 'timezone'],
        ]);

        if (Auth::check()) {
            return redirect()->route('live.show', $session->code);
        }

        $result = $nameLogin->resolve($request, $request->input('name'), $request->input('timezone'));

        if ($result['error']) {
            return redirect()->route('live.show', $session->code)
                ->withInput($request->only('name'))
                ->withErrors(['name' => __($result['error'])]);
        }

        Auth::login($result['user'], remember: true);
        $request->session()->regenerate();

        if ($result['created']) {
            event(new Registered($result['user']));
        }

        return redirect()->route('live.show', $session->code);
    }

    public function state(Request $request, string $code): JsonResponse
    {
        return response()->json($this->game->playerState($this->session($code), $request->user()));
    }

    public function answer(Request $request, string $code, LiveQuestion $question): JsonResponse
    {
        $session = $this->session($code);
        abort_unless($question->live_session_id === $session->id, 404);

        $optionKey = $request->input('option_key');
        $result = $this->game->answer($session, $question, $request->user(), is_string($optionKey) ? $optionKey : null);

        if (! $result['ok']) {
            return response()->json([
                'error' => $result['error'],
                'message' => __('controllers.live.'.$result['error']),
            ], 422);
        }

        return response()->json(['my_answer' => $optionKey], 201);
    }

    public function overlay(Request $request, string $code): View
    {
        $session = $this->overlaySession($request, $code);

        return view('live.overlay', [
            'session' => $session,
            'overlayStateUrl' => route('live.overlay.state', ['code' => $session->code, 'key' => $request->query('key')]),
            'joinUrl' => url('/live'),
        ]);
    }

    public function overlayState(Request $request, string $code): JsonResponse
    {
        return response()->json($this->game->overlayState($this->overlaySession($request, $code)));
    }

    private function session(string $code): LiveSession
    {
        return LiveSession::findByCode($code) ?? abort(404);
    }

    private function overlaySession(Request $request, string $code): LiveSession
    {
        $session = LiveSession::findByCode($code);
        abort_unless($session && $session->overlayKeyMatches($request->query('key')), 404);

        return $session;
    }
}
