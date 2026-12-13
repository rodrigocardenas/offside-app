<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Facades\CloudflareImages;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'theme',
        'theme_mode',
        'unique_id',
        'is_admin',
        'avatar',
        'avatar_cloudflare_id',
        'avatar_provider',
        'favorite_competition_id',
        'favorite_club_id',
        'favorite_national_team_id',
        'language',
        'timezone',
        'google_id',
        'google_email',
        'apple_id',
        'apple_email',
        'auth_provider',
        'notification_preferences',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_admin' => 'boolean',
        'notification_preferences' => 'array',
        'onboarding_step' => 'integer',
        'onboarding_completed_at' => 'datetime',
        'onboarding_dismissed_at' => 'datetime',
    ];

    public function isNotificationEnabled(string $type): bool
    {
        $preferences = $this->notification_preferences ?? [];

        return $preferences[$type] ?? true;
    }

    /**
     * Get the user's avatar URL.
     * Supports both Cloudflare Images and local storage.
     *
     * @param  string  $size  Size preset: small, medium (default is small)
     */
    public function getAvatarUrl(string $size = 'small'): string
    {
        // Try Cloudflare first if available and configured
        if ($this->avatar_provider === 'cloudflare' && $this->avatar_cloudflare_id) {
            try {
                $transformKey = "avatar_{$size}";
                $url = CloudflareImages::getTransformedUrl(
                    $this->avatar_cloudflare_id,
                    $transformKey
                );
                if ($url) {
                    return $url;
                }
            } catch (\Exception $e) {
                // Fallback to local if Cloudflare fails
            }
        }

        // Fallback to local storage
        if ($this->avatar) {
            if (Storage::disk('public')->exists('avatars/'.$this->avatar)) {
                return asset('storage/avatars/'.$this->avatar);
            }

            $directPath = storage_path('app/public/avatars/'.$this->avatar);
            if (file_exists($directPath)) {
                return asset('storage/avatars/'.$this->avatar);
            }

            // Clean up if file doesn't exist
            $this->update(['avatar' => null]);
        }

        // Default avatar
        $name = urlencode($this->name);

        return "https://ui-avatars.com/api/?name={$name}&background=random";
    }

    /**
     * Get responsive srcset for avatar (Cloudflare only)
     */
    public function getAvatarSrcset(): string
    {
        if ($this->avatar_provider === 'cloudflare' && $this->avatar_cloudflare_id) {
            try {
                return CloudflareImages::getResponsiveSet(
                    $this->avatar_cloudflare_id,
                    'avatar'
                );
            } catch (\Exception $e) {
                return '';
            }
        }

        return '';
    }

    /**
     * Get the user's avatar URL via attribute accessor.
     * Kept for backward compatibility.
     *
     * @return string
     */
    public function getAvatarUrlAttribute()
    {
        return $this->getAvatarUrl('small');
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }

    public function hasRole($role)
    {
        if (is_string($role)) {
            return $this->roles->contains('name', $role);
        }

        return (bool) $role->intersect($this->roles)->count();
    }

    public function assignRole($role)
    {
        if (is_string($role)) {
            $role = Role::where('name', $role)->firstOrFail();
        }

        $this->roles()->syncWithoutDetaching([$role->id]);
    }

    public function removeRole($role)
    {
        if (is_string($role)) {
            $role = Role::where('name', $role)->firstOrFail();
        }

        $this->roles()->detach($role->id);
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($user) {
            // Generar un ID único de 4 caracteres alfanuméricos
            do {
                $uniqueId = strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 4));
                $fullUniqueId = $user->name.'_'.$uniqueId;
                // withTrashed: el indice unico de unique_id tambien incluye las cuentas borradas.
            } while (static::withTrashed()->where('unique_id', $fullUniqueId)->exists());

            $user->unique_id = $fullUniqueId;
        });

        // T56: al borrar (soft delete) una cuenta se liberan su email y su Google, para que
        // la persona pueda volver a registrarse y obtenga una cuenta nueva.
        static::deleted(function (self $user) {
            if (! $user->isForceDeleting()) {
                $user->releaseIdentifiers();
            }
        });
    }

    /** Dominio reservado (.invalid, RFC 2606) para los emails de cuentas borradas. */
    public const DELETED_EMAIL_DOMAIN = 'deleted.offsideclub.invalid';

    /** C12/C13: dominio del email ficticio de las cuentas creadas solo con nombre. */
    public const PLACEHOLDER_EMAIL_DOMAIN = '@offsideclub.com';

    /** Cuenta sin Google cuyo email es el ficticio "<nombre>@offsideclub.com". */
    public function hasPlaceholderEmail(): bool
    {
        return ! $this->google_id && str_ends_with(strtolower((string) $this->email), self::PLACEHOLDER_EMAIL_DOMAIN);
    }

    public function hasReleasedIdentifiers(): bool
    {
        return str_ends_with((string) $this->email, '@'.self::DELETED_EMAIL_DOMAIN)
            && $this->google_id === null
            && $this->google_email === null
            && $this->apple_id === null
            && $this->apple_email === null;
    }

    /**
     * Libera los identificadores unicos de una cuenta borrada: email unico de relleno y
     * google_id/google_email a null. Idempotente. No toca nombre, unique_id ni historial.
     */
    public function releaseIdentifiers(): bool
    {
        if ($this->hasReleasedIdentifiers()) {
            return false;
        }

        $this->forceFill([
            'email' => 'deleted+'.$this->id.'+'.now()->timestamp.'@'.self::DELETED_EMAIL_DOMAIN,
            'google_id' => null,
            'google_email' => null,
            'apple_id' => null,
            'apple_email' => null,
        ])->saveQuietly();

        return true;
    }

    public function groups()
    {
        return $this->belongsToMany(Group::class);
    }

    public function answers()
    {
        return $this->hasMany(Answer::class);
    }

    public function createdGroups()
    {
        return $this->hasMany(Group::class, 'created_by');
    }

    public function chatMessages()
    {
        return $this->hasMany(ChatMessage::class);
    }

    public function userReactions()
    {
        return $this->hasMany(UserReaction::class);
    }

    public function groupRoles()
    {
        return $this->hasMany(GroupRole::class);
    }

    public function feedback()
    {
        return $this->hasMany(Feedback::class);
    }

    public function questions()
    {
        return $this->hasMany(Question::class);
    }

    public function favoriteCompetition()
    {
        return $this->belongsTo(Competition::class, 'favorite_competition_id');
    }

    public function favoriteClub()
    {
        return $this->belongsTo(Team::class, 'favorite_club_id');
    }

    public function favoriteNationalTeam()
    {
        return $this->belongsTo(Team::class, 'favorite_national_team_id');
    }

    public function pushSubscriptions()
    {
        return $this->hasMany(PushSubscription::class, 'user_id');
    }
}
