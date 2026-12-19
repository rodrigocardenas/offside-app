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
 * Contrato C10: detalle de un Pre Match en JSON (GET groups.pre-matches.detail-data).
 *
 * Numero fijo de queries sea cual sea el numero de propuestas, votos o miembros. Los can_*
 * salen de las reglas de PreMatch (las mismas que aplica Api\PreMatchController).
 * Privacidad: de los usuarios solo id, nombre y avatar.
 */
class GroupPreMatchDetailService
{
    public const MAX_VOTERS = 5;

    public const POLL_INTERVAL_S = 10;

    private const USER_COLUMNS = ['id', 'name', 'avatar', 'avatar_provider', 'avatar_cloudflare_id'];

    public function forUser(Group $group, PreMatch $preMatch, User $user): array
    {
        $preMatch->load([
            'match.homeTeam:id,name,api_name,crest_url',
            'match.awayTeam:id,name,api_name,crest_url',
            'creator:'.implode(',', self::USER_COLUMNS),
        ]);

        $myRow = DB::table('group_user')->where('group_id', $group->id)->where('user_id', $user->id)->first(['points']);
        $isMember = $myRow !== null;
        $myPoints = (int) ($myRow->points ?? 0);

        // C21: participantes (quienes se unen); la unanimidad se calcula sobre ellos.
        $participantIds = PreMatchParticipant::query()
            ->where('pre_match_id', $preMatch->id)
            ->orderBy('id')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id);
        $membersCount = $participantIds->count();
        $isParticipant = $participantIds->contains((int) $user->id);

        $propositions = PreMatchProposition::query()
            ->where('pre_match_id', $preMatch->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
        $propositionIds = $propositions->pluck('id');

        $counts = collect();
        $topVoters = collect();
        $myVotes = collect();
        if ($propositionIds->isNotEmpty()) {
            // Aprobaciones/rechazos por propuesta.
            $counts = PreMatchVote::query()
                ->whereIn('pre_match_proposition_id', $propositionIds)
                ->groupBy('pre_match_proposition_id', 'approved')
                ->select('pre_match_proposition_id', 'approved', DB::raw('COUNT(*) as total'))
                ->toBase()
                ->get()
                ->groupBy('pre_match_proposition_id');

            // Hasta 5 votantes por propuesta y sentido, los mas recientes primero (MySQL 8, como C8).
            $ranked = PreMatchVote::query()
                ->whereIn('pre_match_proposition_id', $propositionIds)
                ->select(
                    'pre_match_proposition_id',
                    'approved',
                    'user_id',
                    DB::raw('ROW_NUMBER() OVER (PARTITION BY pre_match_proposition_id, approved ORDER BY created_at DESC, id DESC) as voter_rank')
                )
                ->toBase();
            $topVoters = DB::query()->fromSub($ranked, 'ranked')
                ->where('voter_rank', '<=', self::MAX_VOTERS)
                ->orderBy('voter_rank')
                ->get();

            $myVotes = PreMatchVote::query()
                ->whereIn('pre_match_proposition_id', $propositionIds)
                ->where('user_id', $user->id)
                ->pluck('approved', 'pre_match_proposition_id');
        }

        $isCompleted = $preMatch->status === 'completed';
        $penalties = $isCompleted
            ? GroupPenalty::where('pre_match_id', $preMatch->id)->get(['id', 'user_id', 'is_resolved', 'created_at'])
            : collect();

        $userIds = $propositions->pluck('user_id')->merge($topVoters->pluck('user_id'))->merge($participantIds)->unique()->values();
        $users = $userIds->isEmpty() ? collect() : User::whereIn('id', $userIds)->get(self::USER_COLUMNS)->keyBy('id');

        $hasOwnProposition = $propositions->contains(fn ($proposition) => (int) $proposition->user_id === (int) $user->id);
        $votersByProposition = $topVoters->groupBy('pre_match_proposition_id');
        $authorIds = $propositions->pluck('user_id')->map(fn ($id) => (int) $id)->flip();
        $canManage = $preMatch->canBeManagedBy($user, $isMember);
        $joinBlock = $preMatch->joinBlock($user, $isMember, $isParticipant);
        $match = $preMatch->match;
        $hasScore = $match && $match->home_team_score !== null && $match->away_team_score !== null;

        return [
            'pre_match' => [
                'id' => $preMatch->id,
                'status' => $preMatch->status,
                'penalty' => [
                    'type' => $preMatch->penalty_type,
                    'points' => $preMatch->penalty_points !== null ? (int) $preMatch->penalty_points : null,
                    'description' => $preMatch->penalty_description,
                ],
                'creator' => $preMatch->creator ? $this->userToArray($preMatch->creator) : null,
                'created_at' => $preMatch->created_at?->toIso8601String(),
            ],
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'url' => route('groups.show', $group, false),
                'members_count' => $membersCount,
            ],
            'match' => $match ? [
                'id' => $match->id,
                'date' => $match->date?->toIso8601String(),
                'status' => $match->status,
                'home' => ['name' => $match->homeTeam?->name ?? $match->home_team, 'crest_url' => $match->homeTeam?->crest_url],
                'away' => ['name' => $match->awayTeam?->name ?? $match->away_team, 'crest_url' => $match->awayTeam?->crest_url],
                'score' => $hasScore ? ['home' => (int) $match->home_team_score, 'away' => (int) $match->away_team_score] : null,
            ] : null,
            'me' => [
                'user_id' => $user->id,
                'can_propose' => $preMatch->canPropose($user, $isParticipant, $hasOwnProposition),
                'can_resolve' => $preMatch->canBeResolvedBy($user, $isMember),
                'is_creator' => $preMatch->isCreator($user),
                'is_participant' => $isParticipant,
                'can_join' => ! $isParticipant && $joinBlock === null,
                'join_block' => $joinBlock,
                'can_leave' => $preMatch->canLeave($user, $isParticipant),
                'points' => $myPoints,
            ],
            'participants' => $participantIds->map(function (int $participantId) use ($users, $preMatch, $authorIds, $canManage) {
                $participant = $users->get($participantId);
                if (! $participant) {
                    return null;
                }
                $isCreator = (int) $preMatch->created_by === $participantId;

                return $this->userToArray($participant) + [
                    'is_creator' => $isCreator,
                    'has_proposition' => $authorIds->has($participantId),
                    'can_remove' => $canManage && ! $isCreator && $preMatch->status === 'pending',
                ];
            })->filter()->values()->all(),
            'propositions' => $propositions->map(function (PreMatchProposition $proposition) use ($preMatch, $user, $isParticipant, $membersCount, $counts, $votersByProposition, $myVotes, $users) {
                $byVote = $counts->get($proposition->id, collect())->pluck('total', 'approved');
                $voters = $votersByProposition->get($proposition->id, collect());
                $myVote = $myVotes->has($proposition->id) ? (bool) $myVotes->get($proposition->id) : null;

                return [
                    'id' => $proposition->id,
                    'action' => $proposition->action,
                    'description' => $proposition->description,
                    'author' => $users->has($proposition->user_id) ? $this->userToArray($users->get($proposition->user_id)) : null,
                    'validation_status' => $proposition->validation_status,
                    'approvals' => (int) ($byVote[1] ?? 0),
                    'rejections' => (int) ($byVote[0] ?? 0),
                    'votes_needed' => $membersCount,
                    'approvers' => $this->votersToArray($voters, true, $users),
                    'rejectors' => $this->votersToArray($voters, false, $users),
                    'my_vote' => $myVote,
                    'can_vote' => $preMatch->canVote($proposition, $user, $isParticipant, $myVote !== null),
                    'can_delete' => $preMatch->canDeleteProposition($proposition, $user, $isParticipant, $membersCount),
                    'created_at' => $proposition->created_at?->toIso8601String(),
                ];
            })->values()->all(),
            'resolution' => $isCompleted ? [
                'loser_ids' => $penalties->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
                'resolved_at' => ($penalties->max('created_at') ?? $preMatch->updated_at)?->toIso8601String(),
                // C20: penitencias con su estado y si quien mira puede marcarlas como pagadas.
                'penalties' => $penalties->map(fn (GroupPenalty $penalty) => [
                    'id' => $penalty->id,
                    'user_id' => (int) $penalty->user_id,
                    'fulfilled' => (bool) $penalty->is_resolved,
                    'can_mark_paid' => ! $penalty->is_resolved && $preMatch->canBeManagedBy($user, $isMember),
                ])->values()->all(),
            ] : null,
            'polling' => [
                'events_url' => route('pre-matches.events-poll', $preMatch, false),
                'interval_s' => self::POLL_INTERVAL_S,
            ],
        ];
    }

    private function votersToArray(Collection $voters, bool $approved, Collection $users): array
    {
        return $voters
            ->filter(fn ($row) => (bool) $row->approved === $approved && $users->has($row->user_id))
            ->map(fn ($row) => $this->userToArray($users->get($row->user_id)))
            ->values()
            ->all();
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
