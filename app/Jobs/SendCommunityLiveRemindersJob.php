<?php

namespace App\Jobs;

use App\Models\CommunityPost;
use App\Models\User;
use App\Traits\HandlesPushNotifications;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * C14: push "¡Empieza el directo!" a quien pidio recordatorio de un live publicado que empieza
 * en <= 5 min. Idempotente: cada recordatorio se reclama (notified_at) ANTES de enviar con un
 * UPDATE condicional, asi dos ejecuciones solapadas nunca envian dos veces el mismo aviso.
 */
class SendCommunityLiveRemindersJob implements ShouldQueue
{
    use Dispatchable, HandlesPushNotifications, InteractsWithQueue, Queueable;

    public const LEAD_MINUTES = 5;

    /** Lives que empezaron hace mas de esto ya no se avisan (p. ej. el scheduler estuvo parado). */
    public const GRACE_MINUTES = 30;

    public function handle(): void
    {
        $posts = CommunityPost::published()
            ->where('type', 'live')
            ->whereBetween('live_starts_at', [now()->subMinutes(self::GRACE_MINUTES), now()->addMinutes(self::LEAD_MINUTES)])
            ->whereExists(fn ($q) => $q->from('community_live_reminders')
                ->whereColumn('community_live_reminders.post_id', 'community_posts.id')
                ->whereNull('notified_at'))
            ->get();

        if ($posts->isEmpty()) {
            return;
        }

        try {
            $messaging = $this->getFirebaseMessaging();
        } catch (\Throwable $e) {
            Log::error('Community live reminders: Firebase init failed', ['error' => $e->getMessage()]);

            return; // no se marca nada: se reintenta en la siguiente ejecucion
        }

        foreach ($posts as $post) {
            $this->notifyPost($messaging, $post);
        }
    }

    private function notifyPost($messaging, CommunityPost $post): void
    {
        $userIds = DB::table('community_live_reminders')
            ->where('post_id', $post->id)
            ->whereNull('notified_at')
            ->pluck('user_id');

        $link = $post->source_url ?: ($post->embed()['url'] ?? url('/community'));
        $sent = 0;

        User::whereIn('id', $userIds)->with('pushSubscriptions')->chunkById(200, function ($users) use ($messaging, $post, $link, &$sent) {
            foreach ($users as $user) {
                // Reclamar antes de enviar: si otra ejecucion ya lo reclamo, no se repite.
                $claimed = DB::table('community_live_reminders')
                    ->where('post_id', $post->id)
                    ->where('user_id', $user->id)
                    ->whereNull('notified_at')
                    ->update(['notified_at' => now()]);

                if (! $claimed) {
                    continue;
                }

                $locale = in_array($user->language, ['es', 'en'], true) ? $user->language : 'es';

                try {
                    $sent += $this->sendPushNotificationToUser(
                        $messaging,
                        $user,
                        __('controllers.community.live_push_title', [], $locale),
                        __('controllers.community.live_push_body', ['title' => $post->title], $locale),
                        [
                            'type' => 'community_live',
                            'link' => $link,
                            'post_id' => (string) $post->id,
                        ]
                    );
                } catch (\Throwable $e) {
                    Log::warning('Community live reminder push failed', ['post_id' => $post->id, 'user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        });

        Log::info('Community live reminders sent', ['post_id' => $post->id, 'users' => $userIds->count(), 'pushes' => $sent]);
    }
}
