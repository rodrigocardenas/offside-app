<?php

namespace Tests\Feature\Community;

use App\Jobs\SendCommunityLiveRemindersJob;
use App\Models\CommunityPost;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Kreait\Firebase\Contract\Messaging;
use Mockery;
use Tests\TestCase;

/**
 * C14 (T82): recordatorios de directo. Firebase Messaging siempre mockeado (nada sale a FCM).
 */
class CommunityLiveRemindersJobTest extends TestCase
{
    use RefreshDatabase;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('send')->andReturnUsing(function (array $message) {
            $this->sent[] = $message;

            return ['name' => 'projects/test/messages/1'];
        });
        $this->app->instance(Messaging::class, $messaging);
    }

    private function live(int $startsInMinutes, array $attributes = []): CommunityPost
    {
        return CommunityPost::create(array_merge([
            'type' => 'live', 'title' => 'Gran directo', 'status' => 'published', 'published_at' => now()->subDay(),
            'live_starts_at' => now()->addMinutes($startsInMinutes), 'source_url' => 'https://www.tiktok.com/@offside.club/live',
            'source_name' => 'Offside',
        ], $attributes));
    }

    private function userWithDevice(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        PushSubscription::create([
            'user_id' => $user->id, 'endpoint' => 'https://fcm.test/'.$user->id,
            'device_token' => 'token-'.$user->id.'-'.str_repeat('x', 60), 'platform' => 'android',
        ]);

        return $user;
    }

    private function remind(CommunityPost $post, User $user): void
    {
        DB::table('community_live_reminders')->insert(['post_id' => $post->id, 'user_id' => $user->id, 'created_at' => now()]);
    }

    public function test_notifies_reminders_of_lives_starting_within_five_minutes_once(): void
    {
        $soon = $this->live(4);
        $later = $this->live(30);
        $a = $this->userWithDevice(['language' => 'es']);
        $b = $this->userWithDevice(['language' => 'en']);
        $this->remind($soon, $a);
        $this->remind($soon, $b);
        $this->remind($later, $a);

        (new SendCommunityLiveRemindersJob)->handle();

        $this->assertCount(2, $this->sent);
        $titles = array_column(array_column($this->sent, 'notification'), 'title');
        $this->assertContains('¡Empieza el directo!', $titles);
        $this->assertContains('The live stream is starting!', $titles);
        $this->assertSame('https://www.tiktok.com/@offside.club/live', $this->sent[0]['data']['link']);
        $this->assertSame('community_live', $this->sent[0]['data']['type']);

        $this->assertSame(2, DB::table('community_live_reminders')->where('post_id', $soon->id)->whereNotNull('notified_at')->count());
        $this->assertNull(DB::table('community_live_reminders')->where('post_id', $later->id)->value('notified_at'));

        // Idempotente: una segunda ejecucion no repite.
        (new SendCommunityLiveRemindersJob)->handle();
        $this->assertCount(2, $this->sent);
    }

    public function test_marks_users_without_devices_and_skips_drafts_old_and_deleted_lives(): void
    {
        $soon = $this->live(2);
        $noDevice = User::factory()->create();
        $this->remind($soon, $noDevice);

        $draft = $this->live(2, ['status' => 'draft']);
        $old = $this->live(-120);
        $deleted = $this->live(2);
        $user = $this->userWithDevice();
        $this->remind($draft, $user);
        $this->remind($old, $user);
        $this->remind($deleted, $user);
        $deleted->delete();

        (new SendCommunityLiveRemindersJob)->handle();

        $this->assertCount(0, $this->sent);
        $this->assertNotNull(DB::table('community_live_reminders')->where('post_id', $soon->id)->value('notified_at'));
        $this->assertSame(0, DB::table('community_live_reminders')->whereIn('post_id', [$draft->id, $old->id, $deleted->id])->whereNotNull('notified_at')->count());
    }

    public function test_link_falls_back_to_embed_then_community(): void
    {
        $withEmbed = $this->live(1, ['source_url' => null, 'source_name' => null, 'embed_url' => 'https://youtu.be/dQw4w9WgXcQ']);
        $bare = $this->live(1, ['source_url' => null, 'source_name' => null]);
        $user = $this->userWithDevice();
        $this->remind($withEmbed, $user);
        $this->remind($bare, $user);

        (new SendCommunityLiveRemindersJob)->handle();

        $links = array_map(fn ($m) => $m['data']['link'], $this->sent);
        $this->assertContains('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $links);
        $this->assertContains(url('/community'), $links);
    }

    public function test_job_is_scheduled_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'community-live-reminders');

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
    }
}
