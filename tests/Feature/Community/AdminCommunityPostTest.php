<?php

namespace Tests\Feature\Community;

use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * C14 (T82): gestor de Comunidad en el panel admin. Las vistas son de T84: aqui se sustituyen
 * por vistas vacias para probar el controlador.
 */
class AdminCommunityPostTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);

        $dir = storage_path('framework/testing/views-community');
        @mkdir($dir.'/admin/community', 0777, true);
        foreach (['index', 'create', 'edit'] as $view) {
            file_put_contents("{$dir}/admin/community/{$view}.blade.php", $view);
        }
        View::getFinder()->prependLocation($dir);
    }

    private function valid(array $overrides = []): array
    {
        return array_merge([
            'type' => 'clip',
            'title' => 'Golazo',
            'body' => 'Texto',
            'embed_url' => 'https://youtu.be/dQw4w9WgXcQ',
            'status' => 'published',
        ], $overrides);
    }

    public function test_only_admins(): void
    {
        $user = User::factory()->create();
        $post = CommunityPost::create(['type' => 'announcement', 'title' => 'X', 'status' => 'draft']);

        $this->actingAs($user)->get(route('admin.community.index'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.community.store'), $this->valid())->assertForbidden();
        $this->actingAs($user)->post(route('admin.community.pin', $post))->assertForbidden();
        $this->actingAs($user)->delete(route('admin.community.destroy', $post))->assertForbidden();
        $this->assertDatabaseCount('community_posts', 1);

        auth()->logout();
        $this->get(route('admin.community.index'))->assertRedirect();
    }

    public function test_pages_render_with_their_variables(): void
    {
        $post = CommunityPost::create(['type' => 'clip', 'title' => 'X', 'status' => 'draft', 'embed_url' => 'https://youtu.be/dQw4w9WgXcQ']);

        $this->actingAs($this->admin)->get(route('admin.community.index', ['status' => 'draft', 'type' => 'clip']))->assertOk()
            ->assertViewHas(['posts', 'pinned', 'filters', 'types', 'statuses', 'images']);
        $this->get(route('admin.community.create'))->assertOk()->assertViewHas(['post', 'types', 'statuses', 'imageUrl', 'embed']);
        $this->get(route('admin.community.edit', $post))->assertOk()
            ->assertViewHas('embed', fn ($embed) => $embed['video_id'] === 'dQw4w9WgXcQ');
    }

    public function test_store_with_image_and_publish(): void
    {
        Storage::fake('public');
        config(['cloudflare.enabled' => false]);

        $this->actingAs($this->admin)->post(route('admin.community.store'), $this->valid([
            'image' => UploadedFile::fake()->image('cover.jpg', 100, 100),
        ]))->assertRedirect();

        $post = CommunityPost::firstOrFail();
        $this->assertSame('published', $post->status);
        $this->assertNotNull($post->published_at);
        $this->assertSame($this->admin->id, $post->created_by);
        Storage::disk('public')->assertExists($post->image_path);
        $this->assertStringStartsWith('community/', $post->image_path);
    }

    public function test_embed_and_field_validation(): void
    {
        $this->actingAs($this->admin);

        foreach (['https://vimeo.com/1', 'http://youtu.be/dQw4w9WgXcQ', 'https://youtube.com.evil.com/watch?v=dQw4w9WgXcQ', 'javascript:alert(1)'] as $bad) {
            $this->postJson(route('admin.community.store'), $this->valid(['embed_url' => $bad]))
                ->assertStatus(422)->assertJsonValidationErrors('embed_url');
        }

        $this->postJson(route('admin.community.store'), $this->valid(['embed_url' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('embed_url'); // clip sin video
        $this->postJson(route('admin.community.store'), $this->valid(['type' => 'live', 'embed_url' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('live_starts_at');
        $this->postJson(route('admin.community.store'), $this->valid(['type' => 'shop', 'status' => 'live', 'title' => str_repeat('a', 121)]))
            ->assertStatus(422)->assertJsonValidationErrors(['type', 'status', 'title']);
        $this->postJson(route('admin.community.store'), $this->valid(['source_url' => 'javascript:alert(1)', 'source_name' => 'X']))
            ->assertStatus(422)->assertJsonValidationErrors('source_url');
        $this->postJson(route('admin.community.store'), $this->valid(['source_url' => 'https://www.tiktok.com/@x']))
            ->assertStatus(422)->assertJsonValidationErrors('source_name');

        $this->assertDatabaseCount('community_posts', 0);
    }

    public function test_only_one_pinned_post(): void
    {
        $this->actingAs($this->admin);
        $a = CommunityPost::create(['type' => 'announcement', 'title' => 'A', 'status' => 'published', 'published_at' => now()]);
        $b = CommunityPost::create(['type' => 'announcement', 'title' => 'B', 'status' => 'published', 'published_at' => now()]);

        $this->post(route('admin.community.pin', $a))->assertRedirect();
        $this->assertTrue($a->fresh()->is_pinned);

        $this->post(route('admin.community.pin', $b))->assertRedirect();
        $this->assertFalse($a->fresh()->is_pinned);
        $this->assertTrue($b->fresh()->is_pinned);

        // Crear fijada tambien desfija la anterior.
        $this->post(route('admin.community.store'), $this->valid(['is_pinned' => '1']))->assertRedirect();
        $this->assertSame(1, CommunityPost::where('is_pinned', true)->count());
        $this->assertFalse($b->fresh()->is_pinned);

        // Pin de nuevo sobre la fijada = desfijar.
        $c = CommunityPost::where('is_pinned', true)->first();
        $this->post(route('admin.community.pin', $c))->assertRedirect();
        $this->assertSame(0, CommunityPost::where('is_pinned', true)->count());
    }

    public function test_update_publish_toggle_and_soft_delete(): void
    {
        Storage::fake('public');
        config(['cloudflare.enabled' => false]);
        $this->actingAs($this->admin);
        $this->post(route('admin.community.store'), $this->valid([
            'status' => 'draft', 'image' => UploadedFile::fake()->image('a.jpg'),
        ]));
        $post = CommunityPost::firstOrFail();
        $this->assertNull($post->published_at);
        $oldImage = $post->image_path;

        $this->put(route('admin.community.update', $post), $this->valid(['title' => 'Nuevo', 'status' => 'draft', 'remove_image' => '1']))
            ->assertRedirect(route('admin.community.edit', $post));
        $this->assertSame('Nuevo', $post->fresh()->title);
        $this->assertNull($post->fresh()->image_path);
        Storage::disk('public')->assertMissing($oldImage);

        $this->post(route('admin.community.publish', $post))->assertRedirect();
        $this->assertSame('published', $post->fresh()->status);
        $publishedAt = $post->fresh()->published_at;
        $this->assertNotNull($publishedAt);

        $this->post(route('admin.community.publish', $post))->assertRedirect();
        $this->assertSame('draft', $post->fresh()->status);

        $this->delete(route('admin.community.destroy', $post))->assertRedirect(route('admin.community.index'));
        $this->assertSoftDeleted('community_posts', ['id' => $post->id]);
    }
}
