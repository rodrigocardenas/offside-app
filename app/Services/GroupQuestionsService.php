<?php

namespace App\Services;

use App\Models\Answer;
use App\Models\Group;
use App\Models\Question;
use App\Models\User;
use App\Traits\HandlesQuestions;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Contrato C5: preguntas del grupo en JSON y reglas de cierre de respuestas.
 *
 * El filtro y el orden de las preguntas predictivas salen de HandlesQuestions::getMatchQuestions
 * (lo mismo que pinta groups.show); los datos del usuario (my_answer, votos, estado) se leen
 * siempre frescos, nunca de la cache compartida del grupo.
 */
class GroupQuestionsService
{
    use HandlesQuestions;

    /**
     * Regla 4: predictive con partido -> inicio del partido; resto -> available_until.
     * null = sin cierre.
     */
    public function closesAt(Question $question): ?Carbon
    {
        if ($question->type === 'predictive' && $question->football_match) {
            return $question->football_match->date;
        }

        return $question->available_until;
    }

    public function isClosed(Question $question): bool
    {
        $closesAt = $this->closesAt($question);

        return $closesAt !== null && $closesAt->lte(now());
    }

    /**
     * Payload de GET groups.questions.index.
     */
    public function forGroup(Group $group, User $user): array
    {
        $ids = $this->getMatchQuestions($group, null)->pluck('id')->values();

        return [
            'server_time' => now()->toIso8601String(),
            'questions' => $this->payloadFor($ids, $user),
        ];
    }

    /**
     * Objeto pregunta de C5 para una sola pregunta (respuesta JSON del POST).
     */
    public function questionPayload(Question $question, User $user): array
    {
        return $this->payloadFor(collect([$question->id]), $user)[0];
    }

    /**
     * Construye los objetos de C5 con un numero fijo de queries, sea cual sea el numero
     * de preguntas u opciones.
     */
    private function payloadFor(Collection $ids, User $user): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        $questions = Question::whereIn('id', $ids)
            ->with(['options', 'football_match.homeTeam', 'football_match.awayTeam'])
            ->get()
            ->keyBy('id');

        // Votos de miembros del grupo de cada pregunta, por opcion.
        $votes = Answer::query()
            ->join('questions', 'questions.id', '=', 'answers.question_id')
            ->join('group_user', function ($join) {
                $join->on('group_user.group_id', '=', 'questions.group_id')
                    ->on('group_user.user_id', '=', 'answers.user_id');
            })
            ->whereIn('answers.question_id', $ids)
            ->groupBy('answers.question_id', 'answers.question_option_id')
            ->select('answers.question_id', 'answers.question_option_id', DB::raw('COUNT(*) as total'))
            ->get()
            ->groupBy('question_id');

        $myAnswers = Answer::where('user_id', $user->id)
            ->whereIn('question_id', $ids)
            ->get()
            ->keyBy('question_id');

        // C8: los votantes solo se muestran si el usuario ya respondio o la pregunta no esta abierta.
        $visibleIds = $questions
            ->filter(fn (Question $question) => $myAnswers->has($question->id) || $this->statusOf($question)[1] !== 'open')
            ->keys();
        $voters = $this->votersFor($visibleIds);

        return $ids
            ->map(fn ($id) => $questions->get($id))
            ->filter()
            ->map(fn (Question $question) => $this->questionToArray(
                $question,
                $votes->get($question->id, collect()),
                $myAnswers->get($question->id),
                $visibleIds->contains($question->id),
                $voters
            ))
            ->values()
            ->all();
    }

    /**
     * C8: hasta 3 votantes por opcion (miembros del grupo, respuesta mas reciente primero),
     * con dos queries fijas: top 3 por opcion (ROW_NUMBER, MySQL 8) y los usuarios.
     *
     * @return Collection<int, Collection<int, array{user_id: int, name: string, avatar_url: string|null}>> por option_id
     */
    private function votersFor(Collection $questionIds): Collection
    {
        if ($questionIds->isEmpty()) {
            return collect();
        }

        $ranked = Answer::query()
            ->join('questions', 'questions.id', '=', 'answers.question_id')
            ->join('group_user', function ($join) {
                $join->on('group_user.group_id', '=', 'questions.group_id')
                    ->on('group_user.user_id', '=', 'answers.user_id');
            })
            ->whereIn('answers.question_id', $questionIds)
            ->select(
                'answers.question_option_id',
                'answers.user_id',
                DB::raw('ROW_NUMBER() OVER (PARTITION BY answers.question_option_id ORDER BY answers.updated_at DESC, answers.id DESC) as voter_rank')
            )
            ->toBase();

        $rows = DB::query()
            ->fromSub($ranked, 'ranked')
            ->where('voter_rank', '<=', 3)
            ->orderBy('question_option_id')
            ->orderBy('voter_rank')
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $users = User::whereIn('id', $rows->pluck('user_id')->unique())
            ->get(['id', 'name', 'avatar', 'avatar_provider', 'avatar_cloudflare_id'])
            ->keyBy('id');

        return $rows
            ->filter(fn ($row) => $users->has($row->user_id))
            ->groupBy('question_option_id')
            ->map(fn (Collection $optionRows) => $optionRows->map(function ($row) use ($users) {
                $voter = $users->get($row->user_id);

                return [
                    'user_id' => $voter->id,
                    'name' => $voter->name,
                    'avatar_url' => ($voter->avatar || $voter->avatar_cloudflare_id) ? $voter->getAvatarUrl('small') : null,
                ];
            })->values());
    }

    /**
     * @return array{0: bool, 1: string} [is_disabled, status]
     */
    private function statusOf(Question $question): array
    {
        $match = $question->football_match;

        // Mismo criterio que HandlesQuestions::processQuestions.
        $isDisabled = $match
            ? $match->status !== 'Not Started'
            : (bool) $question->available_until?->isPast();

        $status = match (true) {
            $question->result_verified_at !== null => 'finished',
            $this->isClosed($question) || $isDisabled => 'closed',
            default => 'open',
        };

        return [$isDisabled, $status];
    }

    private function questionToArray(Question $question, Collection $votes, ?Answer $myAnswer, bool $showVoters, Collection $voters): array
    {
        $match = $question->football_match;
        $closesAt = $this->closesAt($question);
        [$isDisabled, $status] = $this->statusOf($question);

        $totalVotes = (int) $votes->sum('total');
        $votesByOption = $votes->pluck('total', 'question_option_id');

        $canAnswer = $status === 'open' && ! ($question->type === 'quiz' && $myAnswer);

        return [
            'id' => $question->id,
            'title' => $question->title,
            'type' => $question->type,
            'is_featured' => (bool) $question->is_featured,
            'points' => $question->points !== null ? (int) $question->points : null,
            'available_until' => $question->available_until?->toIso8601String(),
            'closes_at' => $closesAt?->toIso8601String(),
            'can_answer' => $canAnswer,
            'is_disabled' => $isDisabled,
            'status' => $status,
            'match' => $match ? [
                'id' => $match->id,
                'matchday' => is_numeric($match->matchday) ? (int) $match->matchday : $match->matchday,
                'date' => $match->date?->toIso8601String(),
                'home' => ['name' => $match->homeTeam?->name ?? $match->home_team, 'crest_url' => $match->homeTeam?->crest_url],
                'away' => ['name' => $match->awayTeam?->name ?? $match->away_team, 'crest_url' => $match->awayTeam?->crest_url],
            ] : null,
            'options' => $question->options->map(fn ($option) => [
                'id' => $option->id,
                'text' => $option->text,
                'votes_pct' => $totalVotes > 0 ? (int) round(100 * (int) ($votesByOption[$option->id] ?? 0) / $totalVotes) : 0,
                'votes_count' => $showVoters ? (int) ($votesByOption[$option->id] ?? 0) : 0,
                'voters' => $showVoters ? $voters->get($option->id, collect())->all() : [],
                'is_correct' => $status === 'finished' ? (bool) $option->is_correct : null,
            ])->values()->all(),
            'my_answer' => $myAnswer ? [
                'option_id' => $myAnswer->question_option_id,
                'points_earned' => $myAnswer->points_earned !== null ? (int) $myAnswer->points_earned : null,
                'is_correct' => $myAnswer->is_correct,
            ] : null,
        ];
    }
}
