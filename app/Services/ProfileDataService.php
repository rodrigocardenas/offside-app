<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\Team;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Support\Facades\DB;

/**
 * Contrato C13: datos del perfil en JSON (GET profile.data). Queries agregadas, sin N+1.
 */
class ProfileDataService
{
    public function forUser(User $user): array
    {
        return [
            'user' => $this->userToArray($user),
            'account' => [
                'type' => $user->google_id ? 'google' : 'name',
                'google_email' => $user->google_email,
                'can_link_google' => ! $user->google_id,
                'devices_count' => UserDevice::where('user_id', $user->id)->count(),
            ],
            'stats' => $this->stats($user),
            'options' => [
                'competitions' => Competition::orderBy('name')->get(['id', 'name'])
                    ->map(fn ($competition) => ['id' => $competition->id, 'name' => $competition->name])->all(),
                'national_teams' => Team::where('type', 'national')->orderBy('name')->get(['id', 'name', 'crest_url'])
                    ->map(fn ($team) => ['id' => $team->id, 'name' => $team->name, 'crest_url' => $team->crest_url])->all(),
            ],
            'links' => [
                'clubs_url_template' => '/profile/clubs/{id}',
                // Solo web: en la app (Capacitor) el front oculta la opcion (ver reporte T79).
                'google_link_url' => $user->google_id ? null : route('profile.google.link', [], false),
            ],
        ];
    }

    public function userToArray(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'unique_id' => $user->unique_id,
            'avatar_url' => ($user->avatar || $user->avatar_cloudflare_id) ? $user->getAvatarUrl('small') : null,
            'email' => $user->hasPlaceholderEmail() ? null : $user->email,
            'timezone' => $user->timezone,
            'theme_mode' => $user->theme_mode,
            'favorite_competition_id' => $user->favorite_competition_id,
            'favorite_club_id' => $user->favorite_club_id,
            'favorite_national_team_id' => $user->favorite_national_team_id,
        ];
    }

    /**
     * groups_count; predicciones (preguntas predictive) respondidas y acertadas; accuracy_pct
     * sobre las ya verificadas; total_points = suma de group_user.points.
     */
    private function stats(User $user): array
    {
        $groups = DB::table('group_user')
            ->where('user_id', $user->id)
            ->selectRaw('COUNT(*) as groups_count, COALESCE(SUM(points), 0) as total_points')
            ->first();

        $predictions = DB::table('answers')
            ->join('questions', 'questions.id', '=', 'answers.question_id')
            ->where('answers.user_id', $user->id)
            ->where('questions.type', 'predictive')
            ->selectRaw('COUNT(*) as answered')
            ->selectRaw('COALESCE(SUM(CASE WHEN answers.is_correct = 1 THEN 1 ELSE 0 END), 0) as correct')
            ->selectRaw('COALESCE(SUM(CASE WHEN questions.result_verified_at IS NOT NULL THEN 1 ELSE 0 END), 0) as verified')
            ->first();

        $verified = (int) $predictions->verified;

        return [
            'groups_count' => (int) $groups->groups_count,
            'predictions_answered' => (int) $predictions->answered,
            'predictions_correct' => (int) $predictions->correct,
            'accuracy_pct' => $verified > 0 ? (int) round(100 * (int) $predictions->correct / $verified) : 0,
            'total_points' => (int) $groups->total_points,
        ];
    }
}
