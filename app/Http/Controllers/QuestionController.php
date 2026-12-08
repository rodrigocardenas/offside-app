<?php
namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\TemplateQuestion;
use App\Models\Answer;
use App\Models\Group;
use App\Services\GroupQuestionsService;
use App\Services\QuestionEvaluationService;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Exceptions\QuestionException;

class QuestionController extends Controller
{
    public function index()
    {
        $questions = Question::where('available_from', '<=', Carbon::now())
            ->where('available_until', '>=', Carbon::now())
            ->with(['answers' => function($query) {
                $query->where('user_id', auth()->id());
            }])
            ->get();

        return view('questions.index', compact('questions'));
    }

    public function show(Question $question)
    {
        if ($question->available_from > Carbon::now()) {
            return back()->with('error', __('controllers.questions.not_available_yet'));
        }

        if ($question->available_until < Carbon::now()) {
            return back()->with('error', __('controllers.questions.no_longer_available'));
        }

        $userAnswer = $question->answers()
            ->where('user_id', auth()->id())
            ->first();

        return view('questions.show', compact('question', 'userAnswer'));
    }

    /**
     * Handle like/dislike reactions for a question
     */
    public function react(Request $request, TemplateQuestion $question)
    {
        $request->validate([
            'reaction' => 'required|in:like,dislike'
        ]);

        $user = auth()->user();
        $currentReaction = $question->getUserReaction($user);

        if ($currentReaction === $request->reaction) {
            // Si el usuario ya tiene la misma reacción, la eliminamos
            DB::table('template_question_user_reaction')
                ->where('user_id', $user->id)
                ->where('template_question_id', $question->id)
                ->delete();
        } else {
            // Si el usuario tiene una reacción diferente o ninguna, actualizamos o creamos
            DB::table('template_question_user_reaction')
                ->updateOrInsert(
                    [
                        'user_id' => $user->id,
                        'template_question_id' => $question->id
                    ],
                    [
                        'reaction' => $request->reaction,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]
                );
        }

        // Limpiar cache relacionado con las preguntas que usan este template
        $questions = Question::where('template_question_id', $question->id)->get();
        foreach ($questions as $q) {
            Cache::forget("group_{$q->group_id}_match_questions");
            Cache::forget("group_{$q->group_id}_social_question");
            Cache::forget("group_{$q->group_id}_user_answers");
            Cache::forget("group_{$q->group_id}_show_data");
        }

        return response()->json([
            'success' => true,
            'likes' => $question->getLikesCount(),
            'dislikes' => $question->getDislikesCount(),
            'user_reaction' => $question->getUserReaction($user)
        ]);
    }

    public function answer(Request $request, Question $question)
    {
        // Asegurar que el usuario está autenticado
        if (!auth()->check()) {
            return redirect()->route('login')->with('error', 'Debes estar autenticado para responder preguntas.');
        }

        $user = auth()->user();
        $questionsService = app(GroupQuestionsService::class);

        // C5 regla 1: solo miembros del grupo de la pregunta (o admin de la app).
        if ($question->group_id
            && ! $user->is_admin
            && ! DB::table('group_user')->where('group_id', $question->group_id)->where('user_id', $user->id)->exists()) {
            $this->failAnswer($question, 'not_member');
        }

        // En web se mantiene el error de validacion de siempre para una opcion inexistente;
        // en JSON cualquier opcion que no sea de esta pregunta da 422 invalid_option (C5).
        $request->validate([
            'question_option_id' => $request->expectsJson()
                ? ['required', 'integer']
                : ['required', 'integer', 'exists:question_options,id'],
        ]);

        // C5 regla 2: la opcion debe pertenecer a esta pregunta.
        if (! $question->options()->whereKey((int) $request->question_option_id)->exists()) {
            $this->failAnswer($question, 'invalid_option');
        }

        // C5 regla 3: el quiz solo se responde una vez.
        if ($question->type === 'quiz'
            && Answer::where('user_id', $user->id)->where('question_id', $question->id)->exists()) {
            $this->failAnswer($question, 'already_answered');
        }

        // C5 regla 4: predictive con partido -> hasta el inicio del partido; resto -> hasta
        // available_until (sin el antiguo margen de +4h).
        if ($questionsService->isClosed($question)) {
            Log::info('Intento de responder una pregunta cerrada', [
                'user_id' => $user->id,
                'question_id' => $question->id,
                'closes_at' => $questionsService->closesAt($question),
            ]);
            $this->failAnswer($question, 'question_closed');
        }

        // 🎮 QUIZ HANDLING: Evaluar respuesta de quiz
        $isCorrect = null;
        $pointsEarned = 0;

        if ($question->type === 'quiz') {
            $evaluationService = new QuestionEvaluationService();
            $isCorrect = $evaluationService->evaluateQuizQuestion(
                $question,
                intval($request->question_option_id)
            );
            $pointsEarned = $isCorrect ? ($question->points ?? 100) : 0;
            $answeredAt = now();
        } else {
            // Para preguntas social/predictive, usar lógica existente
            $isCorrect = $question->type === 'social' ? true : null;
            $pointsEarned = $question->type === 'social' ? 50 : 0;
            $answeredAt = null;
        }

        // 🔧 SYNC TO group_user: Obtener puntos anteriores para calcular diferencia
        $existingAnswer = Answer::where('user_id', auth()->id())
            ->where('question_id', $question->id)
            ->first();
        $oldPointsEarned = $existingAnswer?->points_earned ?? 0;

        // Usar updateOrCreate para crear o actualizar la respuesta
        $answer = Answer::updateOrCreate(
            [
                'user_id' => auth()->id(),
                'question_id' => $question->id,
            ],
            [
                'question_option_id' => intval($request->question_option_id),
                'is_correct' => $isCorrect,
                'points_earned' => $pointsEarned,
                'category' => $question->type,
                'answered_at' => $answeredAt,
            ]
        );

        // 🔧 SYNC TO group_user: Sincronizar la diferencia de puntos inmediatamente
        $pointsDiff = $pointsEarned - $oldPointsEarned;
        if ($pointsDiff !== 0) {
            $this->syncGroupUserPoints(
                auth()->id(),
                $question->group_id,
                $pointsDiff,
                $question->id
            );
        }

        // limpiar cache de respuestas en ese grupo
        Cache::forget('user_answers_' . $question->group_id);
        Cache::forget("group_{$question->group_id}_match_questions");
        Cache::forget("group_{$question->group_id}_user_answers");
        Cache::forget("group_{$question->group_id}_show_data");
        Cache::forget("group_{$question->group_id}_quiz_ranking");  // 🎮 Clear quiz ranking cache
        // NOTE: group_quiz_questions no se cachea para mantener respuestas actualizadas

        Log::info('Respuesta guardada o actualizada', [
            'question_id' => $question->id,
            'option_id' => $request->question_option_id,
            'type' => $question->type,
            'is_correct' => $isCorrect,
            'points_earned' => $pointsEarned,
            'user_id' => auth()->id(),
            'points_synced_diff' => $pointsDiff,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'question' => $questionsService->questionPayload($question, $user),
            ]);
        }

        return redirect()->route('groups.show', $question->group)->withFragment('question' . $question->id);
    }

    /**
     * Errores de las reglas de C5: JSON {error, message} con su codigo, o redirect con `error` en web.
     */
    private function failAnswer(Question $question, string $reason): never
    {
        throw new QuestionException(
            __("controllers.questions.{$reason}"),
            $question->id,
            auth()->id(),
            $reason
        );
    }

    public function results(Question $question)
    {
        if ($question->available_until > Carbon::now()) {
            throw new QuestionException(
                'Los resultados aún no están disponibles.',
                $question->id,
                auth()->id(),
                'results_not_available'
            );
        }

        $answers = $question->answers()
            ->with('user')
            ->get()
            ->groupBy('option_id');

        return view('questions.results', compact('question', 'answers'));
    }

    /**
     * 🔧 SYNC TO group_user: Sincronizar cambios de puntos en answers → group_user.points
     *
     * @param int $userId
     * @param int $groupId
     * @param int $pointsDiff Diferencia de puntos (positiva o negativa)
     * @param int $questionId
     * @return void
     */
    private function syncGroupUserPoints(int $userId, int $groupId, int $pointsDiff, int $questionId = null): void
    {
        try {
            $group = Group::find($groupId);
            if (!$group) {
                Log::warning('Grupo no encontrado para sincronización de puntos', [
                    'group_id' => $groupId,
                    'user_id' => $userId,
                ]);
                return;
            }

            // Validar que el usuario sea miembro del grupo
            $isMember = $group->users()->where('user_id', $userId)->exists();
            if (!$isMember) {
                Log::warning('Usuario no es miembro del grupo para sincronización de puntos', [
                    'group_id' => $groupId,
                    'user_id' => $userId,
                ]);
                return;
            }

            // Operación ATÓMICA: evita race conditions entre requests concurrentes
            if ($pointsDiff > 0) {
                DB::table('group_user')
                    ->where('group_id', $groupId)
                    ->where('user_id', $userId)
                    ->increment('points', $pointsDiff);
            } elseif ($pointsDiff < 0) {
                DB::table('group_user')
                    ->where('group_id', $groupId)
                    ->where('user_id', $userId)
                    ->update(['points' => DB::raw('GREATEST(0, points - ' . abs($pointsDiff) . ')')]);
            }

            Log::info('✅ Puntos sincronizados a group_user (QuestionController)', [
                'user_id'     => $userId,
                'group_id'    => $groupId,
                'question_id' => $questionId,
                'points_diff' => $pointsDiff,
            ]);

        } catch (\Exception $e) {
            Log::error('❌ Error sincronizando puntos a group_user', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
                'group_id' => $groupId,
                'question_id' => $questionId,
                'points_diff' => $pointsDiff,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
}
