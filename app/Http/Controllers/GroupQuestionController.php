<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Services\GroupQuestionsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GroupQuestionController extends Controller
{
    /**
     * GET /groups/{group}/questions (contrato C5): preguntas predictivas del grupo en JSON.
     */
    public function index(Group $group, GroupQuestionsService $questions): JsonResponse
    {
        $isMember = DB::table('group_user')
            ->where('group_id', $group->id)
            ->where('user_id', auth()->id())
            ->exists();

        if (! $isMember) {
            return response()->json([
                'error' => 'not_member',
                'message' => __('controllers.questions.not_member'),
            ], 403);
        }

        return response()->json($questions->forGroup($group, auth()->user()));
    }
}
