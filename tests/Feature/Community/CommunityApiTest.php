<?php

namespace Tests\Feature\Community;

use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * C14 (T82): API del muro de Comunidad.
 */
class CommunityApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    private function makePost(array $attributes = []): CommunityPost
    {
        return CommunityPost::create(array_merge([
            'type' => 'announcement',
            'title' => 'Hola',
            'status' => 'published',
            'published_at' => now()->subHour(),
        ], $attributes));
    }

    public function test_requires_login(): void
    {
        $this->getJson(route('community.data'))->assertUnauthorized();
        $post = $this->makePost();
        $this->postJson(route('community.like', $post))->assertUnauthorized();
        $this->postJson(route('community.remind', $post))->assertUnauthorized();
    }

    public function test_feed_shape_pinned_and_privacy(): void
    {
        $pinned = $this->makePost(['type' => 'live', 'title' => 'Directo', 'is_pinned' => true, 'live_starts_at' => now()->addDay(),
            'embed_url' => 'https://www.tiktok.com/@offside.club/video/7301234567890123456', 'source_name' => 'Offside', 'source_url' => 'https://www.tiktok.com/@offside.club']);
        $clip = $this->makePost(['type' => 'clip', 'title' => 'Golazo', 'embed_url' => 'https://youtu.be/dQw4w9WgXcQ', 'published_at' => now()->subMinutes(5)]);
        $this->makePost(['title' => 'Borrador', 'status' => 'draft']);
        $this->makePost(['title' => 'Programado', 'published_at' => now()->addDay()]);
        $deleted = $this->makePost(['title' => 'Borrado']);
        $deleted->delete();

        $response = $this->actingAs($this->user)->getJson(route('community.data'))->assertOk()
            ->assertJsonPath('pinned.id', $pinned->id)
            ->assertJsonPath('pinned.reminder_set', false)
            ->assertJsonPath('pinned.source', ['name' => 'Offside', 'url' => 'https://www.tiktok.com/@offside.club'])
            ->assertJsonPath('pinned.embed.provider', 'tiktok')
            ->assertJsonPath('has_more', false)
            ->assertJsonCount(1, 'posts')
            ->assertJsonPath('posts.0.id', $clip->id)
            ->assertJsonPath('posts.0.embed', [
                'provider' => 'youtube', 'video_id' => 'dQw4w9WgXcQ',
                'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'thumbnail_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            ]);

        $this->assertSame(
            ['id', 'type', 'title', 'body', 'image_url', 'embed', 'source', 'live_starts_at', 'published_at', 'likes_count', 'liked_by_me', 'reminder_set'],
            array_keys($response->json('posts.0'))
        );
        $this->assertNotNull($response->json('server_time'));
        $this->assertStringNotContainsString('created_by', $response->getContent());
    }

    public function test_pagination_with_before_id(): void
    {
        $ids = collect(range(1, 5))->map(fn ($i) => $this->makePost(['title' => "P{$i}", 'published_at' => now()->subMinutes(10 - $i)])->id);
        // Orden esperado: P5, P4, P3, P2, P1

        $first = $this->actingAs($this->user)->getJson(route('community.data', ['limit' => 2]))->assertOk()
            ->assertJsonPath('has_more', true);
        $this->assertSame([$ids[4], $ids[3]], array_column($first->json('posts'), 'id'));

        $second = $this->getJson(route('community.data', ['limit' => 2, 'before_id' => $ids[3]]))->assertOk()
            ->assertJsonPath('has_more', true)->assertJsonPath('pinned', null);
        $this->assertSame([$ids[2], $ids[1]], array_column($second->json('posts'), 'id'));

        $third = $this->getJson(route('community.data', ['limit' => 2, 'before_id' => $ids[1]]))->assertOk()
            ->assertJsonPath('has_more', false);
        $this->assertSame([$ids[0]], array_column($third->json('posts'), 'id'));

        $this->getJson(route('community.data', ['limit' => 51]))->assertStatus(422);
    }

    public function test_feed_has_no_n_plus_one(): void
    {
        foreach (range(1, 3) as $i) {
            $this->makePost(['title' => "P{$i}"]);
        }
        $this->actingAs($this->user);
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(route('community.data'))->assertOk();

            return count(DB::getQueryLog());
        };
        $few = $count();

        foreach (range(4, 20) as $i) {
            $post = $this->makePost(['title' => "P{$i}"]);
            DB::table('community_post_likes')->insert(['post_id' => $post->id, 'user_id' => $this->user->id, 'created_at' => now()]);
        }

        $this->assertSame($few, $count());
    }

    public function test_like_toggle_and_counts(): void
    {
        $post = $this->makePost();
        $other = User::factory()->create();
        DB::table('community_post_likes')->insert(['post_id' => $post->id, 'user_id' => $other->id, 'created_at' => now()]);

        $this->actingAs($this->user)->postJson(route('community.like', $post))->assertOk()
            ->assertExactJson(['liked' => true, 'likes_count' => 2]);

        $this->getJson(route('community.data'))
            ->assertJsonPath('posts.0.likes_count', 2)->assertJsonPath('posts.0.liked_by_me', true);

        $this->postJson(route('community.like', $post))->assertOk()
            ->assertExactJson(['liked' => false, 'likes_count' => 1]);
    }

    public function test_cannot_like_draft_or_deleted_posts(): void
    {
        $draft = $this->makePost(['status' => 'draft']);
        $deleted = $this->makePost();
        $deleted->delete();

        $this->actingAs($this->user)->postJson(route('community.like', $draft))->assertNotFound();
        $this->postJson(route('community.like', $deleted->id))->assertNotFound();
    }

    public function test_remind_toggle_only_for_upcoming_lives(): void
    {
        $live = $this->makePost(['type' => 'live', 'live_starts_at' => now()->addHour()]);
        $past = $this->makePost(['type' => 'live', 'live_starts_at' => now()->subHour()]);
        $clip = $this->makePost(['type' => 'clip', 'embed_url' => 'https://youtu.be/dQw4w9WgXcQ']);

        $this->actingAs($this->user)->postJson(route('community.remind', $live))->assertOk()->assertExactJson(['reminder_set' => true]);
        $posts = collect($this->getJson(route('community.data'))->json('posts'))->keyBy('id');
        $this->assertTrue($posts[$live->id]['reminder_set']);
        $this->assertFalse($posts[$clip->id]['reminder_set']);
        $this->postJson(route('community.remind', $live))->assertOk()->assertExactJson(['reminder_set' => false]);

        $this->postJson(route('community.remind', $past))->assertStatus(422)->assertJsonPath('error', 'not_live');
        $this->postJson(route('community.remind', $clip))->assertStatus(422)->assertJsonPath('error', 'not_live');
        $this->assertDatabaseCount('community_live_reminders', 0);
    }

    public function test_like_is_throttled(): void
    {
        $post = $this->makePost();
        $this->actingAs($this->user);

        foreach (range(1, 60) as $i) {
            $this->postJson(route('community.like', $post))->assertOk();
        }
        $this->postJson(route('community.like', $post))->assertStatus(429);
    }
}
