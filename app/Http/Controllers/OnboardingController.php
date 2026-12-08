<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OnboardingController extends Controller
{
    /**
     * Update the onboarding wizard state of the authenticated user.
     *
     * Body: { "step": 1..5 } | { "action": "complete" } | { "action": "dismiss" }
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'step' => ['required_without:action', 'integer', 'between:1,5'],
            'action' => ['required_without:step', 'string', 'in:complete,dismiss'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (array_key_exists('step', $validated)) {
            $user->onboarding_step = (int) $validated['step'];
        }

        if (($validated['action'] ?? null) === 'complete') {
            $user->onboarding_completed_at = now();
        }

        if (($validated['action'] ?? null) === 'dismiss') {
            $user->onboarding_dismissed_at = now();
        }

        $user->save();

        return response()->json($this->state($user));
    }

    /**
     * Save the user's favorite team(s) from the onboarding wizard.
     *
     * Body: { favorite_competition_id?, favorite_club_id?, favorite_national_team_id? }
     * (at least a club or a national team).
     */
    public function updateFavoriteTeam(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'favorite_competition_id' => ['nullable', 'integer', 'exists:competitions,id'],
            'favorite_club_id' => [
                'nullable', 'integer', 'required_without:favorite_national_team_id',
                Rule::exists('teams', 'id')->where('type', 'club'),
            ],
            'favorite_national_team_id' => [
                'nullable', 'integer', 'required_without:favorite_club_id',
                Rule::exists('teams', 'id')->where('type', 'national'),
            ],
        ]);

        /** @var User $user */
        $user = $request->user();

        foreach (['favorite_competition_id', 'favorite_club_id', 'favorite_national_team_id'] as $field) {
            if (isset($validated[$field])) {
                $user->{$field} = (int) $validated[$field];
            }
        }

        // Invited users skip steps 3 and 4 (contract C1.2).
        $nextStep = $user->onboarding_source === 'invite' ? 5 : 3;

        if (($user->onboarding_step ?? 1) < $nextStep) {
            $user->onboarding_step = $nextStep;
        }

        $user->save();

        return response()->json([
            'has_favorite_team' => true,
            'step' => $user->onboarding_step,
        ]);
    }

    /**
     * @return array{step: int, completed: bool, dismissed: bool}
     */
    private function state(User $user): array
    {
        return [
            'step' => $user->onboarding_step ?? 1,
            'completed' => $user->onboarding_completed_at !== null,
            'dismissed' => $user->onboarding_dismissed_at !== null,
        ];
    }
}
