<?php

namespace App\Models;

use App\Support\CommunityEmbed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * C14: publicacion del muro de Comunidad.
 */
class CommunityPost extends Model
{
    use HasFactory, SoftDeletes;

    public const TYPES = ['announcement', 'live', 'clip', 'repost'];

    public const STATUSES = ['draft', 'published'];

    protected $fillable = [
        'type', 'title', 'body', 'image_path', 'embed_url', 'source_name', 'source_url',
        'live_starts_at', 'is_pinned', 'status', 'published_at', 'created_by',
    ];

    protected $casts = [
        'is_pinned' => 'boolean',
        'live_starts_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function likes()
    {
        return $this->hasMany(CommunityPostLike::class, 'post_id');
    }

    public function reminders()
    {
        return $this->hasMany(CommunityLiveReminder::class, 'post_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published')->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    public function isPublished(): bool
    {
        return $this->status === 'published' && $this->published_at && $this->published_at->lte(now());
    }

    /** Live que aun no ha empezado (se puede pedir recordatorio). */
    public function isUpcomingLive(): bool
    {
        return $this->type === 'live' && $this->live_starts_at && $this->live_starts_at->isFuture();
    }

    public function embed(): ?array
    {
        return CommunityEmbed::parse($this->embed_url);
    }

    /**
     * Fija esta publicacion y desfija cualquier otra (solo una fijada a la vez): lock de cache para
     * serializar dos "fijar" simultaneos + transaccion para que nunca queden dos (o una a medias).
     */
    public function pin(): void
    {
        Cache::lock('community:pin', 10)->block(5, function () {
            DB::transaction(function () {
                static::withTrashed()->where('is_pinned', true)->where('id', '!=', $this->id)->update(['is_pinned' => false]);
                $this->forceFill(['is_pinned' => true])->save();
            });
        });
    }

    public function unpin(): void
    {
        $this->forceFill(['is_pinned' => false])->save();
    }
}
