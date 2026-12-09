<?php

namespace App\Models;

use App\Facades\CloudflareImages;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Group extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'created_by',
        'competition_id',
        'category',
        'is_world_cup',
        'reward_or_penalty',
        'expires_at',
        'cover_image',
        'cover_cloudflare_id',
        'cover_provider',
        'total_points',
        'total_points_updated_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'total_points_updated_at' => 'datetime',
        'is_world_cup' => 'boolean',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function users()
    {
        return $this->belongsToMany(User::class)->withPivot('is_admin', 'points');
    }

    public function questions()
    {
        return $this->hasMany(Question::class);
    }

    public function chatMessages()
    {
        return $this->hasMany(ChatMessage::class);
    }

    public function competition()
    {
        return $this->belongsTo(Competition::class);
    }

    public function groupRoles()
    {
        return $this->hasMany(GroupRole::class);
    }

    public function answers()
    {
        return $this->hasMany(Answer::class);
    }

    public function templateQuestions()
    {
        return $this->hasMany(TemplateQuestion::class);
    }

    /**
     * Get the group's cover image URL.
     * Supports both Cloudflare Images and local storage.
     *
     * @param  string  $size  Size preset: small, medium, large (default is medium)
     */
    /**
     * Background image for the group: its own cover, or the default background
     * (same criterion as components/groups/group-card.blade.php).
     */
    public function coverBackgroundUrl(): string
    {
        $coverImageUrl = $this->getCoverImageUrl('large');

        if ($coverImageUrl && ! str_contains($coverImageUrl, 'group-default-cover')) {
            return $coverImageUrl;
        }

        return (require resource_path('views/components/groups/default-backgrounds.php'))((int) $this->id);
    }

    public function getCoverImageUrl(string $size = 'medium'): string
    {
        // Try Cloudflare first if available and configured
        if ($this->cover_provider === 'cloudflare' && $this->cover_cloudflare_id) {
            try {
                $transformKey = "group_cover_{$size}";
                $url = CloudflareImages::getTransformedUrl(
                    $this->cover_cloudflare_id,
                    $transformKey
                );
                if ($url) {
                    return $url;
                }
            } catch (\Exception $e) {
                // Fallback to local if Cloudflare fails
            }
        }

        // Fallback to local storage - safely access cover_image attribute
        $coverImage = $this->getAttribute('cover_image');
        if ($coverImage) {
            if (Storage::disk('public')->exists('covers/'.$coverImage)) {
                return asset('storage/covers/'.$coverImage);
            }

            $directPath = storage_path('app/public/covers/'.$coverImage);
            if (file_exists($directPath)) {
                return asset('storage/covers/'.$coverImage);
            }

            // Clean up if file doesn't exist
            $this->update(['cover_image' => null]);
        }

        // Default cover image
        return asset('images/group-default-cover.png');
    }

    /**
     * Get responsive srcset for cover image (Cloudflare only)
     */
    public function getCoverImageSrcset(): string
    {
        if ($this->cover_provider === 'cloudflare' && $this->cover_cloudflare_id) {
            try {
                return CloudflareImages::getResponsiveSet(
                    $this->cover_cloudflare_id,
                    'group_cover'
                );
            } catch (\Exception $e) {
                return '';
            }
        }

        return '';
    }

    /**
     * Get the group's cover image URL via attribute accessor.
     * Kept for backward compatibility.
     *
     * @return string|null
     */
    public function getCoverImageAttribute()
    {
        // Simply return the raw value from attributes without processing
        // This prevents infinite loops and undefined property errors
        return $this->attributes['cover_image'] ?? null;
    }

    /**
     * Get user's rank in the group
     *
     * @param  int  $userId
     * @return int|null
     */
    public function getUserRank($userId)
    {
        // Get all users with their points in this group
        $rankedUsers = $this->users()
            ->select('users.id')
            ->selectRaw('COALESCE(SUM(answers.points_earned), 0) as total_points')
            ->leftJoin('answers', 'users.id', '=', 'answers.user_id')
            ->leftJoin('questions', function ($join) {
                $join->on('answers.question_id', '=', 'questions.id')
                    ->where('questions.group_id', '=', $this->id);
            })
            ->groupBy('users.id')
            ->orderBy('total_points', 'desc')
            ->pluck('users.id')
            ->toArray();

        $rank = array_search($userId, $rankedUsers);

        return $rank !== false ? $rank + 1 : null;
    }

    /**
     * Check if user has pending predictions in this group
     *
     * @param  int  $userId
     * @return bool
     */
    public function hasPendingPredictions($userId)
    {
        return $this->questions()
            ->where('available_until', '>', now())
            ->whereDoesntHave('answers', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            })
            ->exists();
    }

    /**
     * Get ranked users with points
     *
     * NOTE: Phase 4 Optimization - Uses cached group_user.points instead of recalculating
     * This method depends on VerifyAllQuestionsJob (Phase 1) syncing points to group_user.points
     * Historical data must be synced via migration (Phase 2)
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function rankedUsers()
    {
        return $this->users()
            ->select('users.*', 'group_user.points as total_points')
            ->orderBy('group_user.points', 'desc')
            // Deterministic tie-break (GroupRankingPreviewService relies on it).
            ->orderBy('users.id');
    }

    /**
     * Check if the group has expired
     */
    public function isExpired(): bool
    {
        return $this->expires_at && $this->expires_at->isPast();
    }

    /**
     * Check if the group is public
     */
    public function isPublic(): bool
    {
        return $this->category === 'public';
    }

    /**
     * Miembro del grupo o admin de la app (is_admin). Una query como maximo.
     */
    public function isMemberOrAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return (bool) $user->is_admin || $this->users()->where('users.id', $user->id)->exists();
    }

    /**
     * Contrato C4: en grupos publicos solo un admin de la app crea desafios Pre Match;
     * en el resto, cualquier miembro (o admin).
     */
    public function canCreatePreMatch(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->is_admin) {
            return true;
        }

        return ! $this->isPublic()
            && $this->users()->where('users.id', $user->id)->exists();
    }

    /**
     * Check if this is the World Cup group
     */
    public function isWorldCup(): bool
    {
        return (bool) $this->is_world_cup;
    }

    /**
     * Scope: Get only World Cup groups
     */
    public function scopeWorldCup($query)
    {
        return $query->where('is_world_cup', true);
    }

    /**
     * Scope: Get only active (non-expired) groups
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('expires_at')
                ->orWhere('expires_at', '>', now());
        });
    }

    /**
     * Scope: Get only public groups
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopePublic($query)
    {
        return $query->where('category', 'public');
    }

    /**
     * Scope: Order groups by total_points
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $direction  Ascending or descending
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeOrderByTotalPoints($query, $direction = 'desc')
    {
        return $query->orderBy('total_points', $direction);
    }

    /**
     * Get pre-matches for this group
     */
    public function preMatches()
    {
        return $this->hasMany(\App\Models\PreMatch::class);
    }
}
