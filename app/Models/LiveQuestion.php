<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * C15: pregunta del Desafio en vivo. options = [{key:"a", label:"..."}] (2-4).
 */
class LiveQuestion extends Model
{
    public const STATUSES = ['pending', 'open', 'closed', 'revealed'];

    public const KEYS = ['a', 'b', 'c', 'd'];

    /** Segundos de gracia tras closes_at (latencia de la red movil). */
    public const GRACE_SECONDS = 1;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $attributes = ['status' => 'pending', 'duration_s' => 20, 'position' => 1, 'auto_reveal' => false];

    protected $fillable = ['live_session_id', 'position', 'text', 'options', 'correct_key', 'auto_reveal', 'status', 'duration_s', 'opened_at', 'closes_at'];

    protected $casts = [
        'options' => 'array',
        'auto_reveal' => 'boolean',
        'opened_at' => 'datetime',
        'closes_at' => 'datetime',
        'duration_s' => 'integer',
        'position' => 'integer',
    ];

    public function session()
    {
        return $this->belongsTo(LiveSession::class, 'live_session_id');
    }

    public function answers()
    {
        return $this->hasMany(LiveAnswer::class);
    }

    public function optionKeys(): array
    {
        return array_column($this->options ?? [], 'key');
    }

    public function hasOption(?string $key): bool
    {
        return is_string($key) && in_array($key, $this->optionKeys(), true);
    }

    /** Estado visible: una abierta cuyo tiempo ya paso se muestra cerrada (cierre por tiempo en servidor). */
    public function effectiveStatus(): string
    {
        if ($this->status === 'open' && $this->closes_at && now()->gt($this->closes_at)) {
            return 'closed';
        }

        return $this->status;
    }

    public function acceptsAnswers(): bool
    {
        return $this->status === 'open' && $this->closes_at
            && now()->lte($this->closes_at->copy()->addSeconds(self::GRACE_SECONDS));
    }

    /** C15 Enmienda 1: abierta o cerrada, con correct_key + auto_reveal, y ya paso closes_at + gracia. */
    public function isDueForAutoReveal(): bool
    {
        return $this->auto_reveal && $this->hasOption($this->correct_key)
            && in_array($this->status, ['open', 'closed'], true)
            && $this->closes_at && now()->gt($this->closes_at->copy()->addSeconds(self::GRACE_SECONDS));
    }

    /** @param  array<int,string>  $labels */
    public static function optionsFromLabels(array $labels): array
    {
        return collect(array_values($labels))
            ->map(fn ($label, $i) => ['key' => self::KEYS[$i], 'label' => trim((string) $label)])
            ->all();
    }
}
