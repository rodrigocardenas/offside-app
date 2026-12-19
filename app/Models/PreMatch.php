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

    public function participants(): HasMany
    {
        return $this->hasMany(PreMatchParticipant::class);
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

    // ---- Participantes (C21) -------------------------------------------------------------

    /** Participante: quien se ha unido al desafio. Solo ellos proponen, votan y cuentan para la unanimidad. */
    public function isParticipant(?User $user): bool
    {
        return $user !== null && $this->participants()->where('user_id', $user->id)->exists();
    }

    public function participantsCount(): int
    {
        return $this->participants()->count();
    }

    /** Puntos del usuario en el grupo del desafio (0 si no es miembro). */
    public function groupPointsOf(?User $user): int
    {
        if (! $user) {
            return 0;
        }

        return (int) DB::table('group_user')->where('group_id', $this->group_id)->where('user_id', $user->id)->value('points');
    }

    /** True si la penitencia es de puntos y el usuario no llega al minimo para participar. */
    public function lacksPointsToPlay(?User $user): bool
    {
        return $this->penalty_type === 'POINTS'
            && $this->groupPointsOf($user) < (int) $this->penalty_points;
    }

    /**
     * Motivo por el que el usuario no puede unirse: 'not_member' | 'sealed' | 'not_enough_points' | null.
     * Ya ser participante no es un bloqueo (can_join sera false, join_block null).
     */
    public function joinBlock(?User $user, ?bool $isMember = null, ?bool $isParticipant = null): ?string
    {
        if (! $user || ! ($isMember ?? $this->isGroupMember($user))) {
            return 'not_member';
        }

        if ($isParticipant ?? $this->isParticipant($user)) {
            return null;
        }

        if ($this->status !== 'pending') {
            return 'sealed';
        }

        return $this->lacksPointsToPlay($user) ? 'not_enough_points' : null;
    }

    public function canJoin(?User $user, ?bool $isMember = null, ?bool $isParticipant = null): bool
    {
        return $user !== null
            && ! ($isParticipant ?? $this->isParticipant($user))
            && $this->joinBlock($user, $isMember, false) === null;
    }

    /** Salir: participante que no es el creador, solo con el desafio pending. */
    public function canLeave(?User $user, ?bool $isParticipant = null): bool
    {
        return $user !== null
            && $this->status === 'pending'
            && ! $this->isCreator($user)
            && ($isParticipant ?? $this->isParticipant($user));
    }

    /** Quitar a otro participante: creador (miembro) o admin de la app, nunca al creador, solo con el desafio pending. */
    public function canRemoveParticipant(?User $actor, int $targetUserId, ?bool $actorIsMember = null): bool
    {
        return $this->status === 'pending'
            && (int) $this->created_by !== $targetUserId
            && $this->canBeManagedBy($actor, $actorIsMember);
    }

    /** Proponer: participante, desafio abierto y sin propuesta propia. */
    public function canPropose(?User $user, ?bool $isParticipant = null, ?bool $hasOwnProposition = null): bool
    {
        if (! $user || ! $this->isOpen() || ! ($isParticipant ?? $this->isParticipant($user))) {
            return false;
        }

        return ! ($hasOwnProposition ?? $this->propositions()->where('user_id', $user->id)->exists());
    }

    /**
     * Votar una propuesta (C19/C21): participante, desafio abierto y no es el autor. Puede cambiar
     * su voto mientras se negocia ($hasVoted se ignora; se conserva en la firma por compatibilidad).
     */
    public function canVote(PreMatchProposition $proposition, ?User $user, ?bool $isParticipant = null, ?bool $hasVoted = null): bool
    {
        if (! $user || ! $this->isOpen() || (int) $proposition->user_id === (int) $user->id) {
            return false;
        }

        return $isParticipant ?? $this->isParticipant($user);
    }

    /** Borrar una propuesta: su autor (participante), mientras no la hayan aprobado todos los participantes. */
    public function canDeleteProposition(PreMatchProposition $proposition, ?User $user, ?bool $isParticipant = null, ?int $participantsCount = null): bool
    {
        if (! $user || (int) $proposition->user_id !== (int) $user->id || ! ($isParticipant ?? $this->isParticipant($user))) {
            return false;
        }

        $participantsCount ??= $this->participantsCount();

        return (int) $proposition->approved_votes < $participantsCount;
    }

    /**
     * C21: recalcula una propuesta contando solo votos de participantes; `approved` si todos los
     * participantes la aprueban (votes_needed = participantes).
     */
    public function refreshProposition(PreMatchProposition $proposition, ?int $participantsCount = null): PreMatchProposition
    {
        $participantsCount ??= $this->participantsCount();
        $participantIds = $this->participants()->select('user_id');

        $votes = $proposition->votes()->whereIn('user_id', $participantIds);
        $total = (clone $votes)->count();
        $approved = (clone $votes)->where('approved', true)->count();

        $proposition->update([
            'votes_count' => $total,
            'approved_votes' => $approved,
            'approval_percentage' => $total > 0 ? ($approved / $total) * 100 : 0,
            'validation_status' => $participantsCount > 0 && $approved >= $participantsCount ? 'approved' : 'pending',
        ]);

        return $proposition;
    }

    /** Recalcula todas las propuestas (cuando cambia el numero de participantes) y despues el estado. */
    public function recalculatePropositions(): bool
    {
        $count = $this->participantsCount();

        foreach ($this->propositions()->get() as $proposition) {
            $this->refreshProposition($proposition, $count);
        }

        return $this->syncSealedStatus();
    }

    /**
     * C21: sella el desafio (`active`) con al menos 2 participantes, una propuesta de CADA participante
     * y todas `approved`; si deja de cumplirse y estaba `active`, vuelve a `pending`. Solo actua sobre
     * desafios abiertos. Devuelve true si el estado cambio (emite un unico evento statusChanged).
     */
    public function syncSealedStatus(): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        $participantIds = $this->participants()->pluck('user_id');
        $authors = $this->propositions()
            ->whereIn('user_id', $participantIds)
            ->toBase()
            ->selectRaw("COUNT(DISTINCT user_id) as authors, SUM(CASE WHEN validation_status = 'approved' THEN 1 ELSE 0 END) as approved, COUNT(*) as total")
            ->first();

        $participants = $participantIds->count();
        $sealed = $participants >= 2
            && (int) ($authors->authors ?? 0) === $participants
            && (int) ($authors->approved ?? 0) === (int) ($authors->total ?? 0);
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
