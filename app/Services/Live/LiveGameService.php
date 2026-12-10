<?php

namespace App\Services\Live;

use App\Models\LiveAnswer;
use App\Models\LiveQuestion;
use App\Models\LiveSession;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * C15: Desafio en vivo. La parte comun del estado (pregunta actual, conteos, ranking) se cachea
 * ~1 s por sesion: con ~1000 espectadores sondeando cada 2 s, como mucho 1 calculo por segundo.
 * La parte "me" sale de ese mismo ranking cacheado + 1 query indexada (mi respuesta).
 */
class LiveGameService
{
    public const COMMON_TTL_SECONDS = 1;

    public const LEADERBOARD_SIZE = 10;

    public const WINNERS_SIZE = 20;

    public const BASE_POINTS = 100;

    public const SPEED_BONUS = 50;

    // ---- Estado ------------------------------------------------------------------------------

    /** Estado para el jugador (GET /live/{code}/state). */
    public function playerState(LiveSession $session, User $user): array
    {
        $common = $this->common($session);
        $question = $common['question'];

        $ranking = $common['ranking'];
        $position = $common['positions'][$user->id] ?? null;
        $mine = $position !== null ? $ranking[$position] : null;

        if ($question) {
            $myAnswer = LiveAnswer::where('live_question_id', $question['id'])->where('user_id', $user->id)->first(['option_key', 'points']);
            $question = $this->publicQuestion($question, withLivePct: false);
            $question['my_answer'] = $myAnswer?->option_key;
            $question['my_points'] = $myAnswer && $question['status'] === 'revealed' ? (int) $myAnswer->points : null;
        }

        return [
            'session' => $common['session'],
            'question' => $question,
            'me' => [
                'user_id' => $user->id,
                'name' => $user->name,
                'unique_id' => $user->unique_id,
                'points' => $mine['points'] ?? 0,
                'rank' => $position !== null ? $position + 1 : null,
                'answered' => $mine['answered'] ?? 0,
            ],
            'leaderboard' => $this->leaderboard($ranking, $user->id),
            'participants' => count($ranking),
            'server_time' => now()->toIso8601ZuluString('millisecond'),
        ];
    }

    /** Estado del overlay del stream: sin "me", pct siempre (barra en vivo) y join_url. */
    public function overlayState(LiveSession $session): array
    {
        $common = $this->common($session);

        return [
            'session' => $common['session'],
            'question' => $common['question'] ? $this->publicQuestion($common['question'], withLivePct: true) : null,
            'leaderboard' => $this->leaderboard($common['ranking'], null),
            'participants' => count($common['ranking']),
            'join_url' => url('/live'),
            'server_time' => now()->toIso8601ZuluString('millisecond'),
        ];
    }

    /** Estado del panel de control: overlay + conteos por opcion + lista de preguntas. */
    public function controlState(LiveSession $session): array
    {
        $this->forget($session);
        $state = $this->overlayState($session);
        $common = $this->common($session);

        $answerCounts = DB::table('live_answers')
            ->join('live_questions', 'live_questions.id', '=', 'live_answers.live_question_id')
            ->where('live_questions.live_session_id', $session->id)
            ->groupBy('live_answers.live_question_id')
            ->selectRaw('live_answers.live_question_id as id, COUNT(*) as total')
            ->pluck('total', 'id');

        $state['session']['id'] = $session->id;
        $state['session']['overlay_url'] = route('live.overlay', ['code' => $session->code, 'key' => $session->overlay_key]);
        $state['counts'] = $common['question']['counts'] ?? null;
        $state['questions'] = $session->questions()->get()->map(fn (LiveQuestion $q) => [
            'id' => $q->id,
            'position' => $q->position,
            'text' => $q->text,
            'options' => $q->options,
            'correct_key' => $q->correct_key,
            'auto_reveal' => $q->auto_reveal,
            'status' => $q->effectiveStatus(),
            'duration_s' => $q->duration_s,
            'opened_at' => $q->opened_at?->toIso8601ZuluString('millisecond'),
            'closes_at' => $q->closes_at?->toIso8601ZuluString('millisecond'),
            'answers_count' => (int) ($answerCounts[$q->id] ?? 0),
        ])->all();

        return $state;
    }

    // ---- Acciones del jugador ---------------------------------------------------------------

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function answer(LiveSession $session, LiveQuestion $question, User $user, ?string $optionKey): array
    {
        if (! $session->isLive() || ! $question->acceptsAnswers()) {
            return ['ok' => false, 'error' => 'closed'];
        }

        if (! $question->hasOption($optionKey)) {
            return ['ok' => false, 'error' => 'invalid_option'];
        }

        $responseMs = max(0, now()->getTimestampMs() - $question->opened_at->getTimestampMs());

        try {
            LiveAnswer::create([
                'live_question_id' => $question->id,
                'user_id' => $user->id,
                'option_key' => $optionKey,
                'response_ms' => min($responseMs, 4294967295),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return ['ok' => false, 'error' => 'already_answered'];
        }

        return ['ok' => true, 'error' => null];
    }

    // ---- Acciones del operador --------------------------------------------------------------

    public function start(LiveSession $session): void
    {
        if ($session->status === 'draft') {
            $session->update(['status' => 'live', 'started_at' => now()]);
        }
        $this->forget($session);
    }

    public function end(LiveSession $session): void
    {
        DB::transaction(function () use ($session) {
            LiveQuestion::where('live_session_id', $session->id)->where('status', 'open')
                ->update(['status' => 'closed', 'closes_at' => DB::raw('LEAST(closes_at, '.DB::getPdo()->quote($this->nowMs()).')')]);
            $session->update(['status' => 'ended', 'ended_at' => now()]);
        });
        $this->forget($session);
    }

    /** Abre una pregunta pendiente (cierra cualquier otra abierta de la sesion). */
    public function open(LiveSession $session, LiveQuestion $question): ?string
    {
        if (! $session->isLive()) {
            return 'session_not_live';
        }
        if ($question->status !== 'pending') {
            return 'not_pending';
        }

        DB::transaction(function () use ($session, $question) {
            LiveQuestion::where('live_session_id', $session->id)->where('status', 'open')->where('id', '!=', $question->id)
                ->update(['status' => 'closed', 'closes_at' => DB::raw('LEAST(closes_at, '.DB::getPdo()->quote($this->nowMs()).')')]);

            $now = now();
            $question->update([
                'status' => 'open',
                'opened_at' => $now,
                'closes_at' => $now->copy()->addSeconds($question->duration_s),
            ]);
        });
        $this->forget($session);

        return null;
    }

    public function close(LiveSession $session, LiveQuestion $question): ?string
    {
        if ($question->status !== 'open') {
            return 'not_open';
        }

        $question->update([
            'status' => 'closed',
            'closes_at' => $question->closes_at && $question->closes_at->lt(now()) ? $question->closes_at : now(),
        ]);
        $this->forget($session);

        return null;
    }

    /**
     * Revela la respuesta correcta y puntua (atomico). Re-revelar con otra clave recalcula.
     * Acierto = 100 + round(50 * (1 - response_ms / (duration_s*1000))) (bonus min 0); fallo = 0.
     */
    public function reveal(LiveSession $session, LiveQuestion $question, ?string $correctKey): ?string
    {
        if (! $question->hasOption($correctKey)) {
            return 'invalid_option';
        }
        if ($question->status === 'pending') {
            return 'not_opened';
        }

        DB::transaction(function () use ($question, $correctKey) {
            $this->applyReveal(LiveQuestion::whereKey($question->id)->lockForUpdate()->first(), $correctKey);
        });
        $question->refresh();
        $this->forget($session);

        return null;
    }

    /**
     * C15 Enmienda 1: lanza la siguiente pregunta pendiente por position.
     *
     * @return array{question: ?LiveQuestion, error: ?string}
     */
    public function next(LiveSession $session): array
    {
        if (! $session->isLive()) {
            return ['question' => null, 'error' => 'session_not_live'];
        }

        $question = LiveQuestion::where('live_session_id', $session->id)->where('status', 'pending')
            ->orderBy('position')->orderBy('id')->first();

        if (! $question) {
            return ['question' => null, 'error' => 'no_pending'];
        }

        return ['question' => $question, 'error' => $this->open($session, $question)];
    }

    /**
     * C15 Enmienda 1: revela sola cada pregunta de la sesion con correct_key + auto_reveal cuyo
     * closes_at + gracia ya paso. Lazy (se llama al reconstruir el estado comun, como mucho 1 vez
     * por segundo) y atomico: la fila se bloquea (FOR UPDATE) y se vuelve a comprobar dentro de la
     * transaccion, asi que aunque lleguen cientos de peticiones solo una puntua; las demas ven
     * "revealed" y no hacen nada.
     *
     * @return int preguntas reveladas por esta llamada
     */
    public function autoRevealDue(LiveSession $session): int
    {
        $candidates = LiveQuestion::where('live_session_id', $session->id)
            ->whereIn('status', ['open', 'closed'])
            ->where('auto_reveal', true)
            ->whereNotNull('correct_key')
            ->where('closes_at', '<', now()->subSeconds(LiveQuestion::GRACE_SECONDS)->format('Y-m-d H:i:s.v'))
            ->pluck('id');

        $revealed = 0;
        foreach ($candidates as $id) {
            $revealed += DB::transaction(function () use ($id) {
                $locked = LiveQuestion::whereKey($id)->lockForUpdate()->first();
                if (! $locked || ! $locked->isDueForAutoReveal()) {
                    return 0;
                }
                $this->applyReveal($locked, $locked->correct_key);

                return 1;
            });
        }

        if ($revealed > 0) {
            $this->forget($session);
        }

        return $revealed;
    }

    /** Top 20 de la sesion (solo admin). */
    public function winners(LiveSession $session): array
    {
        $ranking = array_slice($this->ranking($session), 0, self::WINNERS_SIZE);
        $users = User::whereIn('id', array_column($ranking, 'user_id'))
            ->get(['id', 'name', 'unique_id', 'google_email', 'created_at'])->keyBy('id');
        $from = $session->started_at;
        $to = $session->ended_at ?? now();

        return collect($ranking)->map(function (array $row, int $i) use ($users, $from, $to) {
            $user = $users[$row['user_id']] ?? null;

            return [
                'rank' => $i + 1,
                'user_id' => $row['user_id'],
                'name' => $row['name'],
                'unique_id' => $user?->unique_id,
                'points' => $row['points'],
                'correct' => $row['correct'],
                'google_email' => $user?->google_email,
                'account_created_at' => $user?->created_at?->toIso8601String(),
                'created_during_session' => (bool) ($user && $from && $user->created_at->between($from, $to)),
            ];
        })->all();
    }

    public function forget(LiveSession $session): void
    {
        Cache::forget($this->cacheKey($session));
    }

    // ---- Internos ---------------------------------------------------------------------------

    private function common(LiveSession $session): array
    {
        return Cache::remember($this->cacheKey($session), self::COMMON_TTL_SECONDS, function () use ($session) {
            $session = $session->fresh() ?? $session;
            $this->autoRevealDue($session); // C15 Enmienda 1 (antes de leer pregunta y ranking)
            $ranking = $this->ranking($session);

            return [
                'session' => ['code' => $session->code, 'title' => $session->title, 'status' => $session->status],
                'question' => $this->currentQuestion($session),
                'ranking' => $ranking,
                'positions' => array_flip(array_column($ranking, 'user_id')),
            ];
        });
    }

    /** Puntua y marca revelada una pregunta ya bloqueada (FOR UPDATE) dentro de una transaccion. */
    private function applyReveal(LiveQuestion $locked, string $correctKey): void
    {
        $windowMs = max(1, $locked->duration_s * 1000);
        $quoted = DB::getPdo()->quote($correctKey);

        DB::table('live_answers')->where('live_question_id', $locked->id)->update([
            'is_correct' => DB::raw("CASE WHEN option_key = {$quoted} THEN 1 ELSE 0 END"),
            'points' => DB::raw("CASE WHEN option_key = {$quoted} THEN ".self::BASE_POINTS
                .' + GREATEST(0, ROUND('.self::SPEED_BONUS." * (1 - response_ms / {$windowMs}))) ELSE 0 END"),
        ]);

        $locked->update([
            'status' => 'revealed',
            'correct_key' => $correctKey,
            'closes_at' => $locked->closes_at && $locked->closes_at->lt(now()) ? $locked->closes_at : now(),
        ]);
    }

    private function currentQuestion(LiveSession $session): ?array
    {
        $question = LiveQuestion::where('live_session_id', $session->id)
            ->where('status', '!=', 'pending')
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->first();

        if (! $question) {
            return null;
        }

        $counts = DB::table('live_answers')->where('live_question_id', $question->id)
            ->groupBy('option_key')->selectRaw('option_key, COUNT(*) as total')->pluck('total', 'option_key')->all();

        return [
            'id' => $question->id,
            'position' => $question->position,
            'text' => $question->text,
            'options' => $question->options,
            'status' => $question->effectiveStatus(),
            'opened_at' => $question->opened_at?->toIso8601ZuluString('millisecond'),
            'closes_at' => $question->closes_at?->toIso8601ZuluString('millisecond'),
            'correct_key' => $question->status === 'revealed' ? $question->correct_key : null,
            'counts' => collect($question->optionKeys())->mapWithKeys(fn ($key) => [$key => (int) ($counts[$key] ?? 0)])->all(),
        ];
    }

    /**
     * Ranking completo de la sesion: points desc, suma de response_ms de aciertos asc, user_id asc.
     *
     * @return array<int, array{user_id:int,name:string,points:int,correct_ms:int,answered:int,correct:int}>
     */
    private function ranking(LiveSession $session): array
    {
        return DB::table('live_answers')
            ->join('live_questions', 'live_questions.id', '=', 'live_answers.live_question_id')
            ->join('users', 'users.id', '=', 'live_answers.user_id')
            ->where('live_questions.live_session_id', $session->id)
            ->groupBy('live_answers.user_id', 'users.name')
            ->selectRaw('live_answers.user_id, users.name')
            ->selectRaw('COALESCE(SUM(live_answers.points), 0) as points')
            ->selectRaw('COALESCE(SUM(CASE WHEN live_answers.is_correct = 1 THEN live_answers.response_ms ELSE 0 END), 0) as correct_ms')
            ->selectRaw('COUNT(*) as answered')
            ->selectRaw('COALESCE(SUM(CASE WHEN live_answers.is_correct = 1 THEN 1 ELSE 0 END), 0) as correct')
            ->orderByDesc('points')
            ->orderBy('correct_ms')
            ->orderBy('live_answers.user_id')
            ->get()
            ->map(fn ($row) => [
                'user_id' => (int) $row->user_id,
                'name' => $row->name,
                'points' => (int) $row->points,
                'correct_ms' => (int) $row->correct_ms,
                'answered' => (int) $row->answered,
                'correct' => (int) $row->correct,
            ])
            ->all();
    }

    private function leaderboard(array $ranking, ?int $userId): array
    {
        return collect(array_slice($ranking, 0, self::LEADERBOARD_SIZE))
            ->map(fn (array $row, int $i) => [
                'rank' => $i + 1,
                'name' => $row['name'],
                'points' => $row['points'],
                'is_me' => $userId !== null && $row['user_id'] === $userId,
            ])->all();
    }

    /** pct: jugador solo con closed/revealed; overlay siempre. Nunca se exponen los conteos brutos. */
    private function publicQuestion(array $question, bool $withLivePct): array
    {
        $showPct = $withLivePct || in_array($question['status'], ['closed', 'revealed'], true);
        $total = array_sum($question['counts']);

        $question['options'] = array_map(fn (array $option) => [
            'key' => $option['key'],
            'label' => $option['label'],
            'pct' => $showPct ? ($total > 0 ? (int) round(100 * ($question['counts'][$option['key']] ?? 0) / $total) : 0) : null,
        ], $question['options']);

        unset($question['counts']);

        return $question;
    }

    /**
     * Hora de la app (UTC) con milisegundos para SQL. No se usa NOW(3) de MySQL: su zona horaria
     * de sesion puede no ser la de la app, y los bindings de fecha por defecto truncan los ms.
     */
    private function nowMs(): string
    {
        return now()->format('Y-m-d H:i:s.v');
    }

    private function cacheKey(LiveSession $session): string
    {
        return 'live:'.$session->id.':common';
    }
}
