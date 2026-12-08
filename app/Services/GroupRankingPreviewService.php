<?php

namespace App\Services;

use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Compact ranking for the group page (contract C3).
 *
 * Always computed per request for the authenticated user, outside the shared
 * `group_{id}_show_data` cache, so `is_me` / `myRank` never leak between users.
 */
class GroupRankingPreviewService
{
    public const PREVIEW_SIZE = 10;

    /**
     * @return array{rankingPreview: array<int, array>, myRank: array{position: int, points: int}|null, membersCount: int}
     */
    public function forUser(Group $group, ?int $userId): array
    {
        // Query 1: top 10 with the same order as Group::rankedUsers() (points desc, users.id asc).
        $topUsers = $group->rankedUsers()
            ->select('users.id', 'users.name', 'users.avatar', 'users.avatar_provider', 'users.avatar_cloudflare_id', 'group_user.points as total_points')
            ->limit(self::PREVIEW_SIZE)
            ->get();

        $rankingPreview = $topUsers->values()->map(function (User $user, int $index) use ($userId) {
            return [
                'position' => $index + 1,
                'user_id' => $user->id,
                'name' => $user->name,
                'avatar_url' => ($user->avatar || $user->avatar_cloudflare_id) ? $user->getAvatarUrl('small') : null,
                'points' => (int) $user->total_points,
                'is_me' => $userId !== null && $user->id === $userId,
            ];
        })->all();

        // Query 2: members count.
        $membersCount = DB::table('group_user')->where('group_id', $group->id)->count();

        return [
            'rankingPreview' => $rankingPreview,
            'myRank' => $this->myRank($group, $userId, $rankingPreview),
            'membersCount' => $membersCount,
        ];
    }

    private function myRank(Group $group, ?int $userId, array $rankingPreview): ?array
    {
        if ($userId === null) {
            return null;
        }

        foreach ($rankingPreview as $row) {
            if ($row['is_me']) {
                return ['position' => $row['position'], 'points' => $row['points']];
            }
        }

        // Query 3 (only when outside the top 10): one aggregate, no members loaded.
        // position = 1 + members ahead (more points, or same points and lower user id).
        $row = DB::table('group_user as me')
            ->where('me.group_id', $group->id)
            ->where('me.user_id', $userId)
            ->selectRaw('me.points as points')
            ->selectRaw(
                '(select count(*) from group_user as other
                  where other.group_id = me.group_id
                    and (other.points > me.points or (other.points = me.points and other.user_id < me.user_id))) as ahead'
            )
            ->first();

        if (! $row) {
            return null;
        }

        return ['position' => (int) $row->ahead + 1, 'points' => (int) $row->points];
    }
}
