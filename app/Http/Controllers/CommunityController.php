<?php

namespace App\Http\Controllers;

use App\Models\CommunityPost;
use App\Services\Community\CommunityFeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * C14: API del muro de Comunidad para la app (web + auth).
 */
class CommunityController extends Controller
{
    public function data(Request $request, CommunityFeedService $feed): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.CommunityFeedService::MAX_LIMIT],
        ]);

        return response()->json($feed->feed(
            $request->user(),
            isset($validated['before_id']) ? (int) $validated['before_id'] : null,
            isset($validated['limit']) ? (int) $validated['limit'] : null,
        ));
    }

    public function like(Request $request, CommunityPost $post, CommunityFeedService $feed): JsonResponse
    {
        abort_unless($post->isPublished(), 404);

        $userId = $request->user()->id;
        $liked = DB::transaction(function () use ($post, $userId) {
            $deleted = DB::table('community_post_likes')->where('post_id', $post->id)->where('user_id', $userId)->delete();
            if ($deleted) {
                return false;
            }
            DB::table('community_post_likes')->insertOrIgnore(['post_id' => $post->id, 'user_id' => $userId, 'created_at' => now()]);

            return true;
        });

        return response()->json(['liked' => $liked, 'likes_count' => $feed->likesCount($post->id)]);
    }

    public function remind(Request $request, CommunityPost $post): JsonResponse
    {
        abort_unless($post->isPublished(), 404);

        $userId = $request->user()->id;
        $existing = DB::table('community_live_reminders')->where('post_id', $post->id)->where('user_id', $userId);

        // Quitar un recordatorio siempre se permite; ponerlo solo en un live futuro.
        if ($existing->exists()) {
            $existing->delete();

            return response()->json(['reminder_set' => false]);
        }

        if (! $post->isUpcomingLive()) {
            return response()->json([
                'error' => 'not_live',
                'message' => __('controllers.community.not_live'),
            ], 422);
        }

        DB::table('community_live_reminders')->insertOrIgnore(['post_id' => $post->id, 'user_id' => $userId, 'created_at' => now()]);

        return response()->json(['reminder_set' => true]);
    }
}
