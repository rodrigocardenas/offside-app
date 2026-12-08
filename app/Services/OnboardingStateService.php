<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\Group;
use App\Models\Question;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Builds the `$onboarding` payload for the home view (contract C1).
 */
class OnboardingStateService
{
    /**
     * @param  Collection<int, Group>  $userGroups  groups the user belongs to (already loaded by the caller)
     */
    public function forUser(User $user, Collection $userGroups, ?Group $featuredGroup): array
    {
        $groupIds = $userGroups->pluck('id');
        $show = $user->onboarding_completed_at === null && $user->onboarding_dismissed_at === null;
        $source = $user->onboarding_source === 'invite' ? 'invite' : null;

        $state = [
            'show' => $show,
            'step' => $user->onboarding_step ?? 1,
            'has_favorite_team' => $user->favorite_club_id !== null || $user->favorite_national_team_id !== null,
            'is_member_featured' => $featuredGroup !== null && $groupIds->contains($featuredGroup->id),
            'has_own_group' => false,
            'first_prediction' => null,
            'competitions' => [],
            'has_national_teams' => false,
            'favorite_team_available' => false,
            'source' => $source,
            'steps' => $this->steps($source, false),
            'invite_group' => null,
        ];

        // The wizard is not shown: skip every query (contract C1.1).
        if (! $show) {
            return $state;
        }

        $competitions = $this->competitionsWithClubs();
        $hasNationalTeams = Team::query()->where('type', 'national')->exists();
        $favoriteTeamAvailable = count($competitions) > 0 || $hasNationalTeams;
        $inviteGroup = $source === 'invite' ? $this->inviteGroup($user) : null;

        return array_merge($state, [
            'has_own_group' => $this->hasOwnGroup($user),
            'first_prediction' => $this->firstPrediction($user, $groupIds, $inviteGroup['id'] ?? null),
            'competitions' => $competitions,
            'has_national_teams' => $hasNationalTeams,
            'favorite_team_available' => $favoriteTeamAvailable,
            'steps' => $this->steps($source, $favoriteTeamAvailable),
            'invite_group' => $inviteGroup,
        ]);
    }

    /**
     * Visible wizard steps (contract C1.2). Step 2 only when a favorite team can be chosen.
     *
     * @return array<int, int>
     */
    private function steps(?string $source, bool $favoriteTeamAvailable): array
    {
        $steps = $source === 'invite' ? [1, 2, 5] : [1, 2, 3, 4, 5];

        if (! $favoriteTeamAvailable) {
            $steps = array_values(array_diff($steps, [2]));
        }

        return $steps;
    }

    /**
     * Most recently joined non-public, non-quiz group the user did not create.
     *
     * @return array{id: int, name: string}|null
     */
    private function inviteGroup(User $user): ?array
    {
        $group = Group::query()
            ->join('group_user', 'group_user.group_id', '=', 'groups.id')
            ->where('group_user.user_id', $user->id)
            ->where(function ($query) {
                $query->whereNull('groups.category')->orWhereNotIn('groups.category', ['public', 'quiz']);
            })
            ->where(function ($query) use ($user) {
                $query->whereNull('groups.created_by')->orWhere('groups.created_by', '!=', $user->id);
            })
            ->orderByDesc('group_user.created_at')
            ->orderByDesc('group_user.id')
            ->first(['groups.id', 'groups.name']);

        return $group ? ['id' => $group->id, 'name' => $group->name] : null;
    }

    /**
     * Competitions with at least one club, through the same pivot (competition_team)
     * that the `profile.clubs` endpoint uses to list them.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function competitionsWithClubs(): array
    {
        return Competition::query()
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('competition_team')
                    ->join('teams', 'teams.id', '=', 'competition_team.team_id')
                    ->whereColumn('competition_team.competition_id', 'competitions.id')
                    ->where('teams.type', 'club')
                    ->whereNull('teams.deleted_at');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Competition $competition) => ['id' => $competition->id, 'name' => $competition->name])
            ->values()
            ->all();
    }

    private function hasOwnGroup(User $user): bool
    {
        return Group::query()
            ->where('created_by', $user->id)
            ->where(function ($query) {
                $query->whereNull('category')->orWhere('category', '!=', 'public');
            })
            ->exists();
    }

    /**
     * The open question closest to closing, in the user's groups, not yet answered by the user.
     * For invited users the invite group goes first; if it has none, the general criterion applies.
     */
    private function firstPrediction(User $user, Collection $groupIds, ?int $preferredGroupId = null): ?array
    {
        if ($groupIds->isEmpty()) {
            return null;
        }

        if ($preferredGroupId !== null && $groupIds->contains($preferredGroupId)) {
            $preferred = $this->firstOpenQuestion($user, collect([$preferredGroupId]));

            if ($preferred !== null) {
                return $preferred;
            }
        }

        return $this->firstOpenQuestion($user, $groupIds);
    }

    private function firstOpenQuestion(User $user, Collection $groupIds): ?array
    {
        $question = Question::query()
            ->whereIn('group_id', $groupIds)
            ->where('available_until', '>', now())
            ->whereDoesntHave('answers', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })
            ->with('group:id,name')
            ->orderBy('available_until')
            ->orderBy('id')
            ->first(['id', 'title', 'group_id', 'available_until']);

        if (! $question) {
            return null;
        }

        return [
            'question_id' => $question->id,
            'title' => $question->title,
            'group_id' => $question->group_id,
            'group_name' => $question->group->name,
            'available_until' => $question->available_until->toIso8601String(),
            'url' => route('groups.show', $question->group_id).'#question-'.$question->id,
        ];
    }
}
