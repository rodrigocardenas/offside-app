<?php

namespace App\Services;

use App\Models\Group;
use App\Models\GroupPenalty;
use App\Models\PreMatch;
use App\Models\PreMatchParticipant;
use App\Models\PreMatchProposition;
use App\Models\PreMatchVote;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Contrato C9: lista de Pre Match del grupo en JSON (GET groups.pre-matches.data).
 *
 * Numero fijo de queries sea cual sea el numero de desafios, propuestas o miembros.
 * Privacidad: de los usuarios solo se devuelven id, nombre y avatar.
 */
class GroupPreMatchesService
{
    public const MAX_PARTICIPANTS = 5;

    public const MAX_PENALTIES = 10;

    private const USER_COLUMNS = ['id', 'name', 'avatar', 'avatar_provider', 'avatar_cloudflare_id'];

    private const STATUS_ORDER = ['active' => 0, 'pending' => 1, 'completed' => 2];

    public function forGroup(Group $group, User $user): array
    {
        $preMatches = PreMatch::query()
            ->where('group_id', $group->id)
            ->with([
                'match.homeTeam:id,name,api_name,crest_url',
                'match.awayTeam:id,name,api_name,crest_url',
                'creator:'.implode(',', self::USER_COLUMNS),
            ])
            ->withCount([
                'propositions',
                'propositions as approved_count' => fn ($query) => $query->where('validation_status', 'approved'),
            ])
            ->get();

        $ids = $preMatches->pluck('id');

        // C21: participantes reales por desafio (los que se unieron), los mas recientes primero.
        $authorRows = $ids->isEmpty() ? collect() : PreMatchParticipant::query()
            ->whereIn('pre_match_id', $ids)
            ->orderByDesc('id')
            ->toBase()
            ->get(['pre_match_id', 'user_id'])
            ->groupBy('pre_match_id');
        $myParticipations = $authorRows->map(fn (Collection $rows) => $rows->pluck('user_id')->map(fn ($id) => (int) $id)->contains((int) $user->id));

        $penalties = GroupPenalty::query()
            ->where('group_id', $group->id)
            ->latest('created_at')
            ->latest('id')
            ->limit(self::MAX_PENALTIES)
            ->get();

        $userIds = $authorRows->flatMap(fn (Collection $rows) => $rows->take(self::MAX_PARTICIPANTS)->pluck('user_id'))
            ->merge($penalties->pluck('user_id'))
            ->unique()
            ->values();
        $users = $userIds->isEmpty() ? collect() : User::whereIn('id', $userIds)->get(self::USER_COLUMNS)->keyBy('id');

        $proposed = $ids->isEmpty() ? collect() : PreMatchProposition::whereIn('pre_match_id', $ids)
            ->where('user_id', $user->id)
            ->distinct()
            ->pluck('pre_match_id')
            ->flip();
        $voted = $ids->isEmpty() ? collect() : PreMatchVote::query()
            ->join('pre_match_propositions', 'pre_match_propositions.id', '=', 'pre_match_votes.pre_match_proposition_id')
            ->whereIn('pre_match_propositions.pre_match_id', $ids)
            ->where('pre_match_votes.user_id', $user->id)
            ->distinct()
            ->pluck('pre_match_propositions.pre_match_id')
            ->flip();

        $sorted = $this->sort($preMatches);
        $preMatchesById = $preMatches->keyBy('id');
        $myRow = DB::table('group_user')->where('group_id', $group->id)->where('user_id', $user->id)->first(['points']);
        $isMember = $myRow !== null;
        $myPoints = (int) ($myRow->points ?? 0);

        return [
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'is_public' => $group->isPublic(),
            ],
            'can_create' => $group->canCreatePreMatch($user),
            'me' => ['points' => $myPoints],
            'counts' => [
                'pending' => $preMatches->where('status', 'pending')->count(),
                'active' => $preMatches->where('status', 'active')->count(),
                'completed' => $preMatches->where('status', 'completed')->count(),
            ],
            'pre_matches' => $sorted->map(fn (PreMatch $preMatch) => $this->preMatchToArray(
                $group,
                $preMatch,
                $authorRows->get($preMatch->id, collect()),
                $users,
                (bool) $myParticipations->get($preMatch->id, false),
                $isMember,
                $myPoints,
                match (true) {
                    $proposed->has($preMatch->id) => 'proposed',
                    $voted->has($preMatch->id) => 'voted',
                    default => 'none',
                }
            ))->values()->all(),
            'penalties' => $penalties
                ->filter(fn (GroupPenalty $penalty) => $users->has($penalty->user_id))
                ->map(fn (GroupPenalty $penalty) => [
                    'can_mark_paid' => ! $penalty->is_resolved
                        && (bool) $preMatchesById->get($penalty->pre_match_id)?->canBeManagedBy($user, $isMember),
                    'id' => $penalty->id,
                    'user' => $this->userToArray($users->get($penalty->user_id)),
                    'type' => $penalty->penalty_type,
                    'points' => isset($penalty->penalty_data['points']) ? (int) $penalty->penalty_data['points'] : null,
                    'description' => $penalty->penalty_description,
                    'fulfilled' => (bool) $penalty->is_resolved,
                    'pre_match_id' => $penalty->pre_match_id,
                    'created_at' => $penalty->created_at?->toIso8601String(),
                ])->values()->all(),
        ];
    }

    /**
     * active, pending, completed, resto; dentro, proximos primero (fecha del partido asc),
     * salvo completados y resto: recientes primero. Sin partido -> al final de su bloque.
     */
    private function sort(Collection $preMatches): Collection
    {
        return $preMatches->sort(function (PreMatch $a, PreMatch $b) {
            $statusA = self::STATUS_ORDER[$a->status] ?? 3;
            $statusB = self::STATUS_ORDER[$b->status] ?? 3;
            if ($statusA !== $statusB) {
                return $statusA <=> $statusB;
            }

            $dateA = $a->match?->date?->getTimestamp();
            $dateB = $b->match?->date?->getTimestamp();
            if ($dateA !== $dateB) {
                if ($dateA === null) {
                    return 1;
                }
                if ($dateB === null) {
                    return -1;
                }

                return $statusA <= 1 ? $dateA <=> $dateB : $dateB <=> $dateA;
            }

            return $b->id <=> $a->id;
        });
    }

    private function preMatchToArray(Group $group, PreMatch $preMatch, Collection $authorRows, Collection $users, bool $isParticipant, bool $isMember, int $myPoints, string $myStatus): array
    {
        $match = $preMatch->match;
        $hasScore = $match && $match->home_team_score !== null && $match->away_team_score !== null;

        return [
            'id' => $preMatch->id,
            'status' => $preMatch->status,
            'url' => route('groups.pre-matches.show', [$group, $preMatch], false),
            'match' => $match ? [
                'id' => $match->id,
                'date' => $match->date?->toIso8601String(),
                'status' => $match->status,
                'home' => ['name' => $match->homeTeam?->name ?? $match->home_team, 'crest_url' => $match->homeTeam?->crest_url],
                'away' => ['name' => $match->awayTeam?->name ?? $match->away_team, 'crest_url' => $match->awayTeam?->crest_url],
                'score' => $hasScore ? ['home' => (int) $match->home_team_score, 'away' => (int) $match->away_team_score] : null,
            ] : null,
            'penalty' => [
                'type' => $preMatch->penalty_type,
                'points' => $preMatch->penalty_points !== null ? (int) $preMatch->penalty_points : null,
                'description' => $preMatch->penalty_description,
            ],
            'creator' => $preMatch->creator ? $this->userToArray($preMatch->creator) : null,
            'propositions_count' => (int) $preMatch->propositions_count,
            'approved_count' => (int) $preMatch->approved_count,
            'participants' => $authorRows
                ->take(self::MAX_PARTICIPANTS)
                ->map(fn ($row) => $users->get($row->user_id))
                ->filter()
                ->map(fn (User $participant) => $this->userToArray($participant))
                ->values()
                ->all(),
            'participants_count' => $authorRows->count(),
            'my_status' => $myStatus,
            'is_participant' => $isParticipant,
            // C21: unirse = miembro, pending, aun no participa y (si es de puntos) llega al minimo.
            'can_join' => $isMember && ! $isParticipant && $preMatch->status === 'pending'
                && ($preMatch->penalty_type !== 'POINTS' || $myPoints >= (int) $preMatch->penalty_points),
            'created_at' => $preMatch->created_at?->toIso8601String(),
        ];
    }

    private function userToArray(User $user): array
    {
        return [
            'user_id' => $user->id,
            'name' => $user->name,
            'avatar_url' => ($user->avatar || $user->avatar_cloudflare_id) ? $user->getAvatarUrl('small') : null,
        ];
    }
}
