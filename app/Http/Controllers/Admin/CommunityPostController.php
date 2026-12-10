<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CommunityPostRequest;
use App\Models\CommunityPost;
use App\Services\Community\CommunityImageStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * C14: gestor de Comunidad en el panel admin (rutas /admin/community, middleware admin).
 * Las vistas admin.community.* las hace frontend (T84).
 */
class CommunityPostController extends Controller
{
    public function __construct(private CommunityImageStorage $images) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(CommunityPost::STATUSES)],
            'type' => ['nullable', Rule::in(CommunityPost::TYPES)],
        ]);

        $pinned = CommunityPost::where('is_pinned', true)->first();

        $posts = CommunityPost::query()
            ->with('author:id,name')
            ->withCount(['likes', 'reminders'])
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->orderByDesc('is_pinned')
            ->orderByRaw('published_at IS NULL DESC')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.community.index', [
            'posts' => $posts,
            'pinned' => $pinned,
            'filters' => $filters,
            'types' => CommunityPost::TYPES,
            'statuses' => CommunityPost::STATUSES,
            'images' => $this->images,
        ]);
    }

    public function create(): View
    {
        return view('admin.community.create', [
            'post' => new CommunityPost(['type' => 'announcement', 'status' => 'draft']),
            'types' => CommunityPost::TYPES,
            'statuses' => CommunityPost::STATUSES,
            'imageUrl' => null,
            'embed' => null,
        ]);
    }

    public function store(CommunityPostRequest $request): RedirectResponse
    {
        $data = $this->attributes($request);
        $data['created_by'] = $request->user()->id;

        if ($request->hasFile('image')) {
            $data['image_path'] = $this->images->store($request->file('image'));
        }

        $post = CommunityPost::create($data);

        if ($request->boolean('is_pinned')) {
            $post->pin();
        }

        return redirect()->route('admin.community.edit', $post)->with('status', 'community-post-created');
    }

    public function edit(CommunityPost $community): View
    {
        return view('admin.community.edit', [
            'post' => $community,
            'types' => CommunityPost::TYPES,
            'statuses' => CommunityPost::STATUSES,
            'imageUrl' => $this->images->url($community->image_path),
            'embed' => $community->embed(),
        ]);
    }

    public function update(CommunityPostRequest $request, CommunityPost $community): RedirectResponse
    {
        $data = $this->attributes($request, $community);

        if ($request->hasFile('image') || $request->boolean('remove_image')) {
            $this->images->delete($community->image_path);
            $data['image_path'] = $request->hasFile('image') ? $this->images->store($request->file('image')) : null;
        }

        $community->update($data);

        $request->boolean('is_pinned') ? $community->pin() : $community->unpin();

        return redirect()->route('admin.community.edit', $community)->with('status', 'community-post-updated');
    }

    public function destroy(CommunityPost $community): RedirectResponse
    {
        $community->forceFill(['is_pinned' => false])->save();
        $community->delete(); // soft delete; la imagen se conserva por si se restaura

        return redirect()->route('admin.community.index')->with('status', 'community-post-deleted');
    }

    /** Fijar / desfijar (toggle). Fijar desfija la anterior. */
    public function pin(CommunityPost $community): RedirectResponse
    {
        $community->is_pinned ? $community->unpin() : $community->pin();

        return back()->with('status', $community->fresh()->is_pinned ? 'community-post-pinned' : 'community-post-unpinned');
    }

    /** Publicar / pasar a borrador (toggle). */
    public function publish(CommunityPost $community): RedirectResponse
    {
        if ($community->status === 'published') {
            $community->update(['status' => 'draft']);
        } else {
            $community->update(['status' => 'published', 'published_at' => $community->published_at ?? now()]);
        }

        return back()->with('status', $community->status === 'published' ? 'community-post-published' : 'community-post-drafted');
    }

    private function attributes(CommunityPostRequest $request, ?CommunityPost $post = null): array
    {
        $data = $request->safe()->only(['type', 'title', 'body', 'embed_url', 'source_name', 'source_url', 'live_starts_at', 'status']);

        if ($data['type'] !== 'live') {
            $data['live_starts_at'] = null;
        }

        // published_at se fija la primera vez que se publica.
        if ($data['status'] === 'published' && ! $post?->published_at) {
            $data['published_at'] = now();
        }

        return $data;
    }
}
