<?php

namespace App\Services\Community;

use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C14: muro de Comunidad (GET /community/data). Likes y recordatorios agregados en una
 * query por tabla para toda la pagina (sin N+1).
 */
class CommunityFeedService
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 50;

    public function __construct(private CommunityImageStorage $images) {}

    public function feed(User $user, ?int $beforeId, ?int $limit): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit ?: self::DEFAULT_LIMIT));

        // La fijada solo va en la primera pagina.
        $pinned = $beforeId ? null : CommunityPost::published()->where('is_pinned', true)->latest('published_at')->first();

        $posts = CommunityPost::published()
            ->where('is_pinned', false)
            ->when($beforeId, function ($query) use ($beforeId) {
                // Cursor estable por (published_at, id) del post de referencia.
                $ref = CommunityPost::withTrashed()->find($beforeId);
                if (! $ref || ! $ref->published_at) {
                    return $query->where('id', '<', $beforeId);
                }

                return $query->where(fn ($q) => $q->where('published_at', '<', $ref->published_at)
                    ->orWhere(fn ($q2) => $q2->where('published_at', $ref->published_at)->where('id', '<', $ref->id)));
            })
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $posts->count() > $limit;
        $posts = $posts->take($limit);

        $all = $pinned ? $posts->concat([$pinned]) : $posts;
        $meta = $this->metaFor($user, $all->pluck('id'));

        return [
            'pinned' => $pinned ? $this->postToArray($pinned, $meta) : null,
            'posts' => $posts->map(fn (CommunityPost $post) => $this->postToArray($post, $meta))->values()->all(),
            'has_more' => $hasMore,
            'server_time' => now()->toIso8601String(),
        ];
    }

    public function likesCount(int $postId): int
    {
        return DB::table('community_post_likes')->where('post_id', $postId)->count();
    }

    /** @param  Collection<int,int>  $ids */
    private function metaFor(User $user, Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return ['counts' => [], 'liked' => [], 'reminders' => []];
        }

        return [
            'counts' => DB::table('community_post_likes')->whereIn('post_id', $ids)
                ->groupBy('post_id')->selectRaw('post_id, COUNT(*) as total')->pluck('total', 'post_id')->all(),
            'liked' => array_flip(DB::table('community_post_likes')->whereIn('post_id', $ids)
                ->where('user_id', $user->id)->pluck('post_id')->all()),
            'reminders' => array_flip(DB::table('community_live_reminders')->whereIn('post_id', $ids)
                ->where('user_id', $user->id)->pluck('post_id')->all()),
        ];
    }

    private function postToArray(CommunityPost $post, array $meta): array
    {
        return [
            'id' => $post->id,
            'type' => $post->type,
            'title' => $post->title,
            'body' => $post->body,
            'image_url' => $this->images->url($post->image_path),
            'embed' => $post->embed(),
            'source' => $post->source_name && $post->source_url
                ? ['name' => $post->source_name, 'url' => $post->source_url]
                : null,
            'live_starts_at' => $post->live_starts_at?->toIso8601String(),
            'published_at' => $post->published_at?->toIso8601String(),
            'likes_count' => (int) ($meta['counts'][$post->id] ?? 0),
            'liked_by_me' => isset($meta['liked'][$post->id]),
            'reminder_set' => $post->type === 'live' && isset($meta['reminders'][$post->id]),
        ];
    }
}
