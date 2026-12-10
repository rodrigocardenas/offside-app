<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * C15: sesion del Desafio en vivo.
 */
class LiveSession extends Model
{
    public const STATUSES = ['draft', 'live', 'ended'];

    /** Sin 0/O/1/I para que se lea bien en el stream. */
    public const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected $fillable = ['title', 'code', 'status', 'overlay_key', 'community_post_id', 'starts_at', 'started_at', 'ended_at', 'created_by'];

    protected $hidden = ['overlay_key'];

    protected $attributes = ['status' => 'draft'];

    protected $casts = [
        'starts_at' => 'datetime',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (LiveSession $session) {
            $session->code ??= static::generateCode();
            $session->overlay_key ??= Str::random(40);
            $session->status ??= 'draft';
        });
    }

    public static function generateCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (static::where('code', $code)->exists());

        return $code;
    }

    public static function findByCode(string $code): ?self
    {
        $code = strtoupper(trim($code));

        return preg_match('/^[A-Z0-9]{6}$/', $code) ? static::where('code', $code)->first() : null;
    }

    public function questions()
    {
        return $this->hasMany(LiveQuestion::class)->orderBy('position')->orderBy('id');
    }

    public function communityPost()
    {
        return $this->belongsTo(CommunityPost::class);
    }

    public function isLive(): bool
    {
        return $this->status === 'live';
    }

    public function overlayKeyMatches(?string $key): bool
    {
        return is_string($key) && $key !== '' && hash_equals($this->overlay_key, $key);
    }
}
