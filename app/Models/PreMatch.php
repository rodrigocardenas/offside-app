<?php

namespace App\Models;

use App\Services\PreMatchEventService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class PreMatch extends Model
{
    use HasFactory;

    protected $fillable = ['football_match_id', 'group_id', 'created_by', 'penalty_type', 'penalty_points', 'penalty_description', 'status', 'admin_notes'];

    protected $casts = ['created_at' => 'datetime', 'updated_at' => 'datetime'];

    public function match(): BelongsTo
    {
        return $this->belongsTo(FootballMatch::class, 'football_match_id', 'id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function propositions(): HasMany
    {
        return $this->hasMany(PreMatchProposition::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(PreMatchVote::class);
    }

    public function resolutions(): HasMany
    {
        return $this->hasMany(PreMatchResolution::class);
    }

    public function penalties(): HasMany
    {
        return $this->hasMany(GroupPenalty::class);
    }

    // ---- Reglas de permisos (T66/T69). Las usan Api\PreMatchController y GroupPreMatchDetailService.
    // Los parametros opcionales permiten pasar datos ya cargados para no repetir queries.

    /** Estados en los que se puede proponer, votar y resolver. */
    public const OPEN_STATUSES = ['pending', 'active'];

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /**
     * Miembro REAL del grupo (sin excepcion para is_admin): las propuestas y votos cuentan para
     * la unanimidad del grupo.
     */
    public function isGroupMember(?User $user): bool
    {
        return $user !== null
            && DB::table('group_user')->where('group_id', $this->group_id)->where('user_id', $user->id)->exists();
    }

    public function isCreator(?User $user): bool
    {
        return $user !== null && (int) $this->created_by === (int) $user->id;
    }

    /** Modificar el desafio: admin de la app, o su creador si sigue siendo miembro. */
    public function canBeManagedBy(?User $user, ?bool $isMember = null): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->is_admin) {
            return true;
        }

        return $this->isCreator($user) && ($isMember ?? $this->isGroupMember($user));
    }

    /** Resolver: quien puede gestionarlo y solo mientras esta abierto (evita resolver dos veces). */
    public function canBeResolvedBy(?User $user, ?bool $isMember = null): bool
    {
        return $this->isOpen() && $this->canBeManagedBy($user, $isMember);
    }

    /** Proponer: miembro, desafio abierto y sin propuesta propia (como la vista Blade). */
    public function canPropose(?User $user, ?bool $isMember = null, ?bool $hasOwnProposition = null): bool
    {
        if (! $user || ! $this->isOpen() || ! ($isMember ?? $this->isGroupMember($user))) {
            return false;
        }

        return ! ($hasOwnProposition ?? $this->propositions()->where('user_id', $user->id)->exists());
    }

    /**
     * Votar una propuesta (C19): miembro, desafio abierto y no es el autor. Puede cambiar su voto
     * mientras se negocia, por eso ya no se exige no haber votado ($hasVoted se ignora; se conserva
     * en la firma por compatibilidad).
     */
    public function canVote(PreMatchProposition $proposition, ?User $user, ?bool $isMember = null, ?bool $hasVoted = null): bool
    {
        if (! $user || ! $this->isOpen() || (int) $proposition->user_id === (int) $user->id) {
            return false;
        }

        return $isMember ?? $this->isGroupMember($user);
    }

    /**
     * C19: sella el desafio (`active`) cuando hay al menos una propuesta y todas estan `approved`;
     * si deja de cumplirse y estaba `active`, vuelve a `pending`. Solo actua sobre desafios abiertos.
     * Devuelve true si el estado cambio (emite un unico evento statusChanged).
     */
    public function syncSealedStatus(): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        $totals = $this->propositions()
            ->toBase()
            ->selectRaw("COUNT(*) as total, SUM(CASE WHEN validation_status = 'approved' THEN 1 ELSE 0 END) as approved")
            ->first();

        $total = (int) ($totals->total ?? 0);
        $sealed = $total > 0 && (int) ($totals->approved ?? 0) === $total;
        $newStatus = $sealed ? 'active' : 'pending';

        if ($newStatus === $this->status) {
            return false;
        }

        $oldStatus = $this->status;
        // Silencioso: el evento lo emite PreMatchEventService (un unico evento por cambio).
        $this->forceFill(['status' => $newStatus])->saveQuietly();
        PreMatchEventService::statusChanged($this, $oldStatus, $newStatus);

        return true;
    }

    /** Borrar una propuesta: su autor, miembro, mientras no la hayan aprobado todos los miembros. */
    public function canDeleteProposition(PreMatchProposition $proposition, ?User $user, ?bool $isMember = null, ?int $membersCount = null): bool
    {
        if (! $user || (int) $proposition->user_id !== (int) $user->id || ! ($isMember ?? $this->isGroupMember($user))) {
            return false;
        }

        $membersCount ??= DB::table('group_user')->where('group_id', $this->group_id)->count();

        return (int) $proposition->approved_votes < $membersCount;
    }

    /**
     * Boot model - Disparar eventos cuando cambia el estado
     */
    protected static function booted(): void
    {
        /**
         * Evento: Cambio de Estado del Pre-Match
         */
        static::updating(function (self $preMatch) {
            if ($preMatch->isDirty('status')) {
                $oldStatus = $preMatch->getOriginal('status');
                $newStatus = $preMatch->status;

                PreMatchEvent::create([
                    'pre_match_id' => $preMatch->id,
                    'event_type' => 'status.changed',
                    'payload' => json_encode([
                        'old_status' => $oldStatus,
                        'new_status' => $newStatus,
                        'group_id' => $preMatch->group_id,
                    ]),
                ]);

                // Log especial para cuando pasa a ACTIVE
                if ($newStatus === 'active' && $oldStatus === 'pending') {
                    PreMatchEvent::create([
                        'pre_match_id' => $preMatch->id,
                        'event_type' => 'status.pending_to_active',
                        'payload' => json_encode([
                            'message' => 'Todas las propuestas fueron aprobadas',
                            'propositions_approved' => $preMatch->propositions()->where('validation_status', 'approved')->count(),
                        ]),
                    ]);
                }

                // Log especial para cuando pasa a RESOLVED
                if ($newStatus === 'resolved') {
                    PreMatchEvent::create([
                        'pre_match_id' => $preMatch->id,
                        'event_type' => 'status.resolved',
                        'payload' => json_encode([
                            'message' => 'Pre-match resuelto',
                            'resolved_at' => now()->toIso8601String(),
                        ]),
                    ]);
                }
            }
        });
    }
}
