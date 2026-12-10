<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LiveQuestionRequest;
use App\Http\Requests\Admin\LiveSessionRequest;
use App\Models\CommunityPost;
use App\Models\LiveQuestion;
use App\Models\LiveSession;
use App\Services\Live\LiveGameService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * C15: panel admin del Desafio en vivo (prefijo /admin/live, middleware admin).
 * CRUD de sesiones y preguntas + acciones JSON para usar desde el movil durante el directo.
 * Las vistas admin.live.* las hace frontend (T87).
 */
class LiveSessionController extends Controller
{
    public function __construct(private LiveGameService $game) {}

    // ---- Sesiones -------------------------------------------------------------------------

    public function index(): View
    {
        return view('admin.live.index', [
            'sessions' => LiveSession::withCount('questions')->latest('id')->paginate(20),
        ]);
    }

    public function create(): View
    {
        return view('admin.live.create', [
            'session' => new LiveSession,
            'communityPosts' => $this->livePosts(),
        ]);
    }

    public function store(LiveSessionRequest $request): RedirectResponse|JsonResponse
    {
        $session = LiveSession::create($request->validated() + ['created_by' => $request->user()->id]);

        return $request->wantsJson()
            ? response()->json(['session' => $this->sessionToArray($session)], 201)
            : redirect()->route('admin.live.edit', $session)->with('status', 'live-session-created');
    }

    public function edit(LiveSession $session): View
    {
        return view('admin.live.edit', [
            'session' => $session,
            'questions' => $session->questions()->withCount('answers')->get(),
            'communityPosts' => $this->livePosts(),
            'overlayUrl' => route('live.overlay', ['code' => $session->code, 'key' => $session->overlay_key]),
            'playerUrl' => route('live.show', $session->code),
            'controlStateUrl' => route('admin.live.control-state', $session),
            'winnersUrl' => route('admin.live.winners', $session),
        ]);
    }

    public function update(LiveSessionRequest $request, LiveSession $session): RedirectResponse|JsonResponse
    {
        $session->update($request->validated());
        $this->game->forget($session);

        return $request->wantsJson()
            ? response()->json(['session' => $this->sessionToArray($session)])
            : redirect()->route('admin.live.edit', $session)->with('status', 'live-session-updated');
    }

    /** Solo sesiones en borrador (las jugadas se conservan para los premios). */
    public function destroy(Request $request, LiveSession $session): RedirectResponse|JsonResponse
    {
        if ($session->status !== 'draft') {
            return $this->fail($request, 'not_draft');
        }

        $session->delete();

        return $request->wantsJson()
            ? response()->json(['deleted' => true])
            : redirect()->route('admin.live.index')->with('status', 'live-session-deleted');
    }

    // ---- Preguntas (solo pendientes se editan/borran) ----------------------------------------

    public function storeQuestion(LiveQuestionRequest $request, LiveSession $session): RedirectResponse|JsonResponse
    {
        $data = $request->validated();
        $correctKey = $data['correct_key'] ?? null;
        $question = $session->questions()->create([
            'text' => $data['text'],
            'options' => LiveQuestion::optionsFromLabels($data['options']),
            'duration_s' => $data['duration_s'] ?? 20,
            'position' => $data['position'] ?? ((int) $session->questions()->max('position') + 1),
            'correct_key' => $correctKey,
            // C15 Enmienda 1: por defecto se revela sola si tiene respuesta fijada.
            'auto_reveal' => $correctKey !== null && ($data['auto_reveal'] ?? true),
        ]);

        return $request->wantsJson()
            ? response()->json(['question' => $question->only(['id', 'position', 'text', 'options', 'correct_key', 'auto_reveal', 'duration_s', 'status'])], 201)
            : redirect()->route('admin.live.edit', $session)->with('status', 'live-question-created');
    }

    public function updateQuestion(LiveQuestionRequest $request, LiveSession $session, LiveQuestion $question): RedirectResponse|JsonResponse
    {
        if ($question->status !== 'pending') {
            return $this->fail($request, 'not_pending');
        }

        $data = $request->validated();
        $correctKey = array_key_exists('correct_key', $data) ? $data['correct_key'] : $question->correct_key;
        // Si cambian las opciones, una respuesta fijada que ya no existe se descarta.
        if ($correctKey !== null && array_search($correctKey, LiveQuestion::KEYS, true) >= count($data['options'])) {
            $correctKey = null;
        }
        $question->update([
            'text' => $data['text'],
            'options' => LiveQuestion::optionsFromLabels($data['options']),
            'duration_s' => $data['duration_s'] ?? $question->duration_s,
            'position' => $data['position'] ?? $question->position,
            'correct_key' => $correctKey,
            'auto_reveal' => $correctKey !== null && ($data['auto_reveal'] ?? (array_key_exists('correct_key', $data) ? true : $question->auto_reveal)),
        ]);

        return $request->wantsJson()
            ? response()->json(['question' => $question->only(['id', 'position', 'text', 'options', 'correct_key', 'auto_reveal', 'duration_s', 'status'])])
            : redirect()->route('admin.live.edit', $session)->with('status', 'live-question-updated');
    }

    public function destroyQuestion(Request $request, LiveSession $session, LiveQuestion $question): RedirectResponse|JsonResponse
    {
        if ($question->status !== 'pending') {
            return $this->fail($request, 'not_pending');
        }

        $question->delete();

        return $request->wantsJson()
            ? response()->json(['deleted' => true])
            : redirect()->route('admin.live.edit', $session)->with('status', 'live-question-deleted');
    }

    // ---- Acciones del directo (JSON) -------------------------------------------------------

    public function start(LiveSession $session): JsonResponse
    {
        if ($session->status === 'ended') {
            return $this->error('session_ended');
        }
        $this->game->start($session);

        return response()->json($this->game->controlState($session->fresh()));
    }

    public function end(LiveSession $session): JsonResponse
    {
        $this->game->end($session);

        return response()->json($this->game->controlState($session->fresh()));
    }

    public function open(LiveSession $session, LiveQuestion $question): JsonResponse
    {
        $error = $this->game->open($session, $question);

        return $error ? $this->error($error) : response()->json($this->game->controlState($session->fresh()));
    }

    /** C15 Enmienda 1: lanza la siguiente pregunta pendiente por position. */
    public function next(LiveSession $session): JsonResponse
    {
        $result = $this->game->next($session);

        return $result['error'] ? $this->error($result['error']) : response()->json($this->game->controlState($session->fresh()));
    }

    public function close(LiveSession $session, LiveQuestion $question): JsonResponse
    {
        $error = $this->game->close($session, $question);

        return $error ? $this->error($error) : response()->json($this->game->controlState($session->fresh()));
    }

    public function reveal(Request $request, LiveSession $session, LiveQuestion $question): JsonResponse
    {
        $key = $request->input('correct_key');
        $error = $this->game->reveal($session, $question, is_string($key) ? $key : null);

        return $error ? $this->error($error) : response()->json($this->game->controlState($session->fresh()));
    }

    public function controlState(LiveSession $session): JsonResponse
    {
        return response()->json($this->game->controlState($session));
    }

    public function winners(LiveSession $session): JsonResponse
    {
        return response()->json([
            'session' => $this->sessionToArray($session),
            'winners' => $this->game->winners($session),
        ]);
    }

    // ---- Internos -------------------------------------------------------------------------

    private function livePosts()
    {
        return CommunityPost::where('type', 'live')->latest('id')->limit(50)->get(['id', 'title', 'live_starts_at']);
    }

    private function sessionToArray(LiveSession $session): array
    {
        return $session->only(['id', 'title', 'code', 'status', 'community_post_id']) + [
            'starts_at' => $session->starts_at?->toIso8601String(),
            'started_at' => $session->started_at?->toIso8601String(),
            'ended_at' => $session->ended_at?->toIso8601String(),
        ];
    }

    private function error(string $code): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => __('controllers.live.'.$code)], 422);
    }

    private function fail(Request $request, string $code): RedirectResponse|JsonResponse
    {
        return $request->wantsJson() ? $this->error($code) : back()->withErrors(['live' => __('controllers.live.'.$code)]);
    }
}
