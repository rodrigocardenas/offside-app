<?php

namespace App\Services;

use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ranking completo del grupo en JSON (contrato C7, GET groups.ranking.data).
 *
 * Orden: points desc -> correct_answers desc -> nombre asc (y user_id asc para que sea determinista).
 * Posiciones con empates compartidos (1,2,2,4): empatan quienes tienen los mismos points y
 * correct_answers (el nombre solo decide el orden de presentacion).
 *
 * Queries fijas sin importar el numero de miembros: 1 para miembros + agregados de respuestas.
 */
class GroupRankingService
{
    public const DEFAULT_LIMIT = 50;

    public const MAX_LIMIT = 100;

    public function forUser(Group $group, User $me, int $limit = self::DEFAULT_LIMIT, int $offset = 0): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, $offset);

        // Respuestas a preguntas predictivas del grupo, agregadas por usuario (una subquery, sin N+1).
        $answers = DB::table('answers')
            ->join('questions', 'questions.id', '=', 'answers.question_id')
            ->where('questions.group_id', $group->id)
            ->where('questions.type', 'predictive')
            ->groupBy('answers.user_id')
            ->select('answers.user_id')
            ->selectRaw('SUM(CASE WHEN answers.is_correct = 1 THEN 1 ELSE 0 END) as correct_answers')
            ->selectRaw('COUNT(*) as answered');

        $members = User::query()
            ->join('group_user', 'group_user.user_id', '=', 'users.id')
            ->leftJoinSub($answers, 'agg', 'agg.user_id', '=', 'users.id')
            ->where('group_user.group_id', $group->id)
            ->select('users.id', 'users.name', 'users.avatar', 'users.avatar_provider', 'users.avatar_cloudflare_id')
            ->selectRaw('group_user.points as ranking_points')
            ->selectRaw('COALESCE(agg.correct_answers, 0) as ranking_correct')
            ->selectRaw('COALESCE(agg.answered, 0) as ranking_answered')
            ->get();

        $sorted = $members->sort(function (User $a, User $b) {
            return [(int) $b->ranking_points, (int) $b->ranking_correct, mb_strtolower((string) $a->name), $a->id]
                <=> [(int) $a->ranking_points, (int) $a->ranking_correct, mb_strtolower((string) $b->name), $b->id];
        })->values();

        // Posiciones con empates compartidos.
        $positions = [];
        $previousKey = null;
        $position = 0;
        foreach ($sorted as $index => $user) {
            $key = (int) $user->ranking_points.'|'.(int) $user->ranking_correct;
            if ($key !== $previousKey) {
                $position = $index + 1;
                $previousKey = $key;
            }
            $positions[$user->id] = $position;
        }

        $users = $sorted->slice($offset, $limit)->map(fn (User $user) => [
            'position' => $positions[$user->id],
            'user_id' => $user->id,
            'name' => $user->name,
            'avatar_url' => ($user->avatar || $user->avatar_cloudflare_id) ? $user->getAvatarUrl('small') : null,
            'points' => (int) $user->ranking_points,
            'correct_answers' => (int) $user->ranking_correct,
            'answered' => (int) $user->ranking_answered,
            'is_me' => $user->id === $me->id,
        ])->values()->all();

        return [
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'members_count' => $sorted->count(),
            ],
            'me' => $this->me($sorted, $positions, $me),
            'users' => $users,
            'updated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * `me` siempre presente. gap_to_next = puntos que faltan para alcanzar al siguiente por encima
     * (primer usuario con mas puntos); null si nadie tiene mas puntos. gap_to_leader = puntos del lider - mios.
     */
    private function me($sorted, array $positions, User $me): array
    {
        $myPoints = (int) optional($sorted->firstWhere('id', $me->id))->ranking_points;
        $leaderPoints = (int) optional($sorted->first())->ranking_points;

        $ahead = $sorted->filter(fn (User $user) => (int) $user->ranking_points > $myPoints);
        $next = $ahead->isEmpty() ? null : (int) $ahead->min(fn (User $user) => (int) $user->ranking_points);

        return [
            'user_id' => $me->id,
            'position' => $positions[$me->id] ?? null,
            'points' => $myPoints,
            'gap_to_next' => $next === null ? null : $next - $myPoints,
            'gap_to_leader' => max(0, $leaderPoints - $myPoints),
        ];
    }
}
