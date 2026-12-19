<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupPenalty;
use App\Models\PreMatch;
use App\Models\PreMatchProposition;
use App\Models\PreMatchVote;
use App\Models\User;
use App\Services\PreMatchEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PreMatchController extends Controller
{
    /**
     * Relaciones de index/show con columnas acotadas: del usuario solo id, nombre y avatar
     * (nunca email, google_id ni tokens) y del grupo sin el codigo de invitacion.
     */
    private const SAFE_RELATIONS = [
        'match',
        'group:id,name,category',
        'creator:id,name,avatar',
        'propositions.votes',
    ];

    /**
     * 403 JSON comun (como C5/C7/C9).
     */
    private function forbidden(string $error = 'not_member', ?string $message = null): JsonResponse
    {
        return response()->json([
            'error' => $error,
            'message' => $message ?? __('controllers.questions.not_member'),
        ], 403);
    }

    /**
     * 422 JSON comun para reglas de estado (C10, "Respuestas de escritura").
     */
    private function unprocessable(string $error, string $message): JsonResponse
    {
        return response()->json(['error' => $error, 'message' => $message], 422);
    }

    private function notEnoughPoints(int $required, int $current): JsonResponse
    {
        return response()->json([
            'error' => 'not_enough_points',
            'message' => 'No tienes puntos suficientes en el grupo para este desafío',
            'required' => $required,
            'current' => $current,
        ], 422);
    }

    /**
     * 403 si es miembro pero no participante (C21).
     */
    private function notParticipant(): JsonResponse
    {
        return $this->forbidden('not_participant', 'Debes unirte al desafío para participar');
    }

    /**
     * GET /api/pre-matches
     * Listar todos los desafíos Pre Match de un grupo
     */
    public function index(Request $request): JsonResponse
    {
        $groupId = $request->query('group_id');
        $status = $request->query('status'); // pending, active, completed
        $user = $request->user();

        $query = PreMatch::query();

        if ($groupId) {
            $group = \App\Models\Group::find($groupId);
            if (! $group || ! $group->isMemberOrAdmin($user)) {
                return response()->json(['error' => 'not_member', 'message' => __('controllers.questions.not_member')], 403);
            }
            $query->where('group_id', $group->id);
        } elseif (! $user->is_admin) {
            // Sin group_id: solo los grupos del usuario (antes listaba los de todos los grupos).
            $query->whereIn('group_id', $user->groups()->select('groups.id'));
        }

        if ($status) {
            $query->where('status', $status);
        }

        $preMatches = $query->with(self::SAFE_RELATIONS)
            ->orderByDesc('created_at')
            ->paginate(15);

        return response()->json($preMatches);
    }

    /**
     * POST /api/pre-matches
     * Crear nuevo desafío Pre Match (Admin only)
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'football_match_id' => 'required|exists:football_matches,id',
            'group_id' => 'required|exists:groups,id',
            'penalty_type' => 'required|in:POINTS,SOCIAL',
            'penalty_points' => 'nullable|integer|min:100|max:5000',
            'penalty_description' => 'nullable|string|max:500',
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        // Contrato C4: en grupos publicos solo admins de la app; en el resto, miembros.
        $group = \App\Models\Group::findOrFail($validated['group_id']);

        if (! $group->canCreatePreMatch(auth()->user())) {
            return response()->json(['error' => 'No puedes crear desafíos en este grupo'], 403);
        }

        $user = auth()->user();
        $creatorIsMember = DB::table('group_user')->where('group_id', $group->id)->where('user_id', $user->id)->exists();

        // C21: para crear un desafio de puntos hay que tener esos puntos en el grupo.
        if ($creatorIsMember && ($validated['penalty_type'] ?? null) === 'POINTS') {
            $required = (int) ($validated['penalty_points'] ?? 0);
            $current = (int) DB::table('group_user')->where('group_id', $group->id)->where('user_id', $user->id)->value('points');
            if ($current < $required) {
                return $this->notEnoughPoints($required, $current);
            }
        }

        $validated['created_by'] = auth()->id();
        $validated['status'] = 'pending';

        $preMatch = DB::transaction(function () use ($validated, $creatorIsMember, $user) {
            $preMatch = PreMatch::create($validated);

            // C21: el creador entra automaticamente si es miembro del grupo.
            if ($creatorIsMember) {
                $preMatch->participants()->create(['user_id' => $user->id]);
            }

            return $preMatch;
        });

        return response()->json($preMatch->load(['match', 'group:id,name,category', 'creator:id,name,avatar']), 201);
    }

    /**
     * GET /api/pre-matches/{id}
     * Obtener detalle de desafío Pre Match
     */
    public function show(Request $request, PreMatch $preMatch): JsonResponse
    {
        if (! $preMatch->group || ! $preMatch->group->isMemberOrAdmin($request->user())) {
            return response()->json(['error' => 'not_member', 'message' => __('controllers.questions.not_member')], 403);
        }

        return response()->json(
            $preMatch->load(self::SAFE_RELATIONS)
        );
    }

    /**
     * PATCH /api/pre-matches/{id}
     * Actualizar estado o detalles de desafío (Admin)
     */
    public function update(Request $request, PreMatch $preMatch): JsonResponse
    {
        // Solo el creador del desafio (si sigue en el grupo) o un admin de la app.
        if (! $preMatch->canBeManagedBy(auth()->user())) {
            return $this->forbidden('forbidden', 'No tienes permiso para modificar este desafío');
        }

        $validated = $request->validate([
            'status' => 'in:pending,active,completed,cancelled',
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        $preMatch->update($validated);

        return response()->json($preMatch->fresh());
    }

    /**
     * POST /api/pre-matches/{id}/propositions
     * Crear propuesta de acción
     */
    public function addProposition(Request $request, PreMatch $preMatch): JsonResponse
    {
        $user = auth()->user();
        $isMember = $preMatch->isGroupMember($user);

        if (! $isMember) {
            return $this->forbidden();
        }

        // Reglas compartidas con el detalle (PreMatch::canPropose): abierto, participante y una propuesta por usuario.
        if (! $preMatch->isOpen()) {
            return $this->unprocessable('pre_match_closed', 'Este desafío ya no admite cambios');
        }

        $isParticipant = $preMatch->isParticipant($user);
        if (! $isParticipant) {
            return $this->notParticipant();
        }

        if (! $preMatch->canPropose($user, $isParticipant)) {
            return $this->unprocessable('already_proposed', 'Ya tienes una propuesta en este desafío');
        }

        $validated = $request->validate([
            'action' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        $proposition = $preMatch->propositions()->create([
            ...$validated,
            'user_id' => auth()->id(),
            'validation_status' => 'pending',
            'votes_count' => 1, // Ya tiene mi voto
            'approved_votes' => 1, // Yo lo aprobé automáticamente
            'approval_percentage' => 100,
        ]);

        // Crear automáticamente mi voto de aceptación
        PreMatchVote::create([
            'pre_match_proposition_id' => $proposition->id,
            'user_id' => auth()->id(),
            'approved' => true,
        ]);

        // C21: unanimidad sobre participantes (con 1 participante nace aprobada)
        $preMatch->refreshProposition($proposition);

        // ✨ GENERAR EVENTO: Nueva proposición creada
        PreMatchEventService::propositionCreated($proposition);

        // C19/C21: una propuesta nueva sin unanimidad devuelve el desafio sellado a pending.
        $preMatch->syncSealedStatus();

        // Sin relaciones cargadas (user/preMatch.group.users llevarian email y code).
        return response()->json($proposition->withoutRelations(), 201);
    }

    /**
     * POST /api/pre-match-propositions/{id}/vote
     * Votar en proposición (aprobar/rechazar)
     */
    public function voteOnProposition(Request $request, PreMatchProposition $proposition): JsonResponse
    {
        $preMatch = $proposition->preMatch;

        if (! $preMatch || ! $preMatch->isGroupMember(auth()->user())) {
            return $this->forbidden();
        }

        if (! $preMatch->isOpen()) {
            return $this->unprocessable('pre_match_closed', 'Este desafío ya no admite cambios');
        }

        $validated = $request->validate([
            'approved' => 'required|boolean',
        ]);

        // C21: solo participantes votan.
        if (! $preMatch->isParticipant(auth()->user())) {
            return $this->notParticipant();
        }

        // C19: el autor ya aprobo su propia propuesta; no puede cambiarla.
        if ((int) $proposition->user_id === (int) auth()->id()) {
            return $this->unprocessable('own_proposition', 'No puedes votar tu propia propuesta');
        }

        // C19: se puede cambiar el voto mientras el desafio sigue abierto. Sin eventos del modelo:
        // el servicio emite un unico evento vote.created (con los conteos ya recalculados).
        PreMatchVote::withoutEvents(fn () => PreMatchVote::updateOrCreate(
            [
                'pre_match_proposition_id' => $proposition->id,
                'user_id' => auth()->id(),
            ],
            ['approved' => $validated['approved']]
        ));

        // Recalcular (votos de participantes; unanimidad = todos los participantes)
        $wasApproved = $proposition->validation_status === 'approved';
        $preMatch->refreshProposition($proposition);
        $totalVotes = (int) $proposition->votes_count;

        // ✨ GENERAR EVENTO: Nuevo voto registrado
        PreMatchEventService::voteCreated($proposition, auth()->id(), $validated['approved']);

        // ✨ GENERAR EVENTO: Si fue auto-aprobada por unanimidad
        if ($proposition->validation_status === 'approved' && ! $wasApproved) {
            PreMatchEventService::propositionAutoApproved($proposition);
        }

        // C19/C21: sellar (active) y volver a pending si deja de cumplirse
        $preMatch->syncSealedStatus();

        // ✅ NUEVO: Obtener datos desglosados de votos con avatares
        $approvalVotes = $proposition->votes()
            ->where('approved', true)
            ->with('user:id,name,avatar,avatar_cloudflare_id,avatar_provider')
            ->get();

        $rejectionVotes = $proposition->votes()
            ->where('approved', false)
            ->with('user:id,name,avatar,avatar_cloudflare_id,avatar_provider')
            ->get();

        return response()->json([
            'proposition' => $proposition->withoutRelations(),
            'approval_count' => $approvalVotes->count(),
            'rejection_count' => $rejectionVotes->count(),
            'total_votes' => $totalVotes,
            'approval_percentage' => round($proposition->approval_percentage),
            'approvers' => $approvalVotes->map(fn ($v) => [
                'id' => $v->user->id,
                'name' => $v->user->name,
                'avatar' => $v->user->getAvatarUrl('small'),
            ]),
            'rejectors' => $rejectionVotes->map(fn ($v) => [
                'id' => $v->user->id,
                'name' => $v->user->name,
                'avatar' => $v->user->getAvatarUrl('small'),
            ]),
        ]);
    }

    /**
     * DELETE /api/pre-match-propositions/{id}
     * Eliminar propuesta (solo el creador, si no está completamente aprobada)
     */
    public function deleteProposition(PreMatchProposition $proposition): JsonResponse
    {
        if (! $proposition->preMatch || ! $proposition->preMatch->isGroupMember(auth()->user())) {
            return $this->forbidden();
        }

        // Solo el autor puede eliminar
        if ((int) $proposition->user_id !== (int) auth()->id()) {
            return $this->forbidden('forbidden', 'No tienes permiso para eliminar esta propuesta');
        }

        // Si está aprobada por todos los participantes, no se puede eliminar
        if (! $proposition->preMatch->canDeleteProposition($proposition, auth()->user())) {
            return $this->unprocessable('fully_approved', 'No puedes eliminar una propuesta aprobada por todos');
        }

        $propositionId = $proposition->id;
        $userName = $proposition->user->name;
        $preMatchId = $proposition->pre_match_id;
        $preMatch = $proposition->preMatch;

        $proposition->delete();

        // ✨ GENERAR EVENTO: Proposición eliminada
        PreMatchEventService::propositionDeleted($preMatchId, $propositionId, $userName);

        // C19: sin la propuesta pendiente puede quedar todo aprobado (active) o sin propuestas (pending)
        $preMatch->syncSealedStatus();

        return response()->json(['message' => 'Propuesta eliminada']);
    }

    /**
     * PUT /api/pre-matches/{id}/resolve
     * Resolver desafío (Admin): especificar perdedores y aplicar penalizaciones
     */
    public function resolvePreMatch(Request $request, PreMatch $preMatch): JsonResponse
    {
        // Solo el creador (si sigue en el grupo) o un admin de la app (PreMatch::canBeResolvedBy).
        if (! $preMatch->canBeManagedBy(auth()->user())) {
            return $this->forbidden('forbidden', 'No tienes permiso para resolver este desafío');
        }

        // Solo abierto: resolver dos veces duplicaria penalizaciones y descuentos de puntos.
        if (! $preMatch->isOpen()) {
            return $this->unprocessable('pre_match_closed', 'Este desafío ya está resuelto o cancelado');
        }

        $validated = $request->validate([
            'loser_ids' => 'present|array', // T73: [] = todos cumplieron (completed sin penalizaciones)
            'loser_ids.*' => 'exists:users,id',
            'penalty_points' => 'required|numeric|min:0',
        ]);

        $loserIds = array_values(array_unique(array_map('intval', $validated['loser_ids'])));
        $penaltyPoints = $validated['penalty_points'];

        // T67: todos los perdedores deben ser miembros del grupo; se comprueba antes de escribir nada.
        $memberCount = $preMatch->group->users()->whereIn('users.id', $loserIds)->count();
        if ($memberCount !== count($loserIds)) {
            return response()->json([
                'error' => 'invalid_losers',
                'message' => 'Todos los perdedores deben ser miembros del grupo',
            ], 422);
        }

        // C19: pierde quien propuso algo que SI ocurrio, es decir, el autor de una propuesta approved.
        $authorIds = $preMatch->propositions()
            ->where('validation_status', 'approved')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if (array_diff($loserIds, $authorIds) !== []) {
            return response()->json([
                'error' => 'invalid_losers',
                'message' => 'Solo pueden perder los autores de propuestas aprobadas',
            ], 422);
        }

        // Apply penalties to each loser
        foreach ($loserIds as $loserId) {
            // Apply penalty to loser - deduct from group_user pivot table
            if ($preMatch->penalty_type === 'POINTS') {
                $groupUser = $preMatch->group->users()
                    ->wherePivot('user_id', $loserId)
                    ->first();

                if ($groupUser) {
                    $currentPoints = $groupUser->pivot->points ?? 0;
                    $newPoints = max(0, $currentPoints - $penaltyPoints);

                    $preMatch->group->users()->updateExistingPivot($loserId, [
                        'points' => $newPoints,
                    ]);
                }
            }

            // Create penalty record
            GroupPenalty::create([
                'group_id' => $preMatch->group_id,
                'user_id' => $loserId,
                'pre_match_id' => $preMatch->id,
                'penalty_type' => $preMatch->penalty_type,
                'penalty_data' => [
                    'points' => $penaltyPoints ?? 0,
                ],
                'penalty_description' => $preMatch->penalty_description ?? 'Penitencia del Pre Match',
                // C20: la penitencia SOCIAL queda pendiente hasta que se marque como pagada;
                // los puntos (POINTS) ya se restaron arriba.
                'is_resolved' => $preMatch->penalty_type !== 'SOCIAL',
            ]);
        }

        // Update pre-match status to completed
        $oldStatus = $preMatch->status;
        $preMatch->update(['status' => 'completed']);

        // ✨ GENERAR EVENTO: Pre-Match resuelto
        PreMatchEventService::statusChanged($preMatch, $oldStatus, 'completed');

        return response()->json([
            'message' => 'Desafío resuelto exitosamente',
            'pre_match' => $preMatch->withoutRelations(),
        ]);
    }

    /**
     * PATCH /api/group-penalties/{penalty}/paid (C20)
     * Marcar una penitencia como pagada: creador del desafio (si sigue en el grupo) o admin de la app.
     */
    public function markPenaltyPaid(GroupPenalty $penalty): JsonResponse
    {
        $preMatch = $penalty->preMatch;

        if (! $preMatch || ! $preMatch->canBeManagedBy(auth()->user())) {
            return $this->forbidden('forbidden', 'No tienes permiso para marcar esta penitencia como pagada');
        }

        if ($penalty->is_resolved) {
            return $this->unprocessable('already_paid', 'Esta penitencia ya está pagada');
        }

        // UPDATE condicional: si dos peticiones coinciden, solo una la marca.
        $updated = GroupPenalty::whereKey($penalty->id)->where('is_resolved', false)
            ->update(['is_resolved' => true, 'resolved_at' => now()]);

        if ($updated === 0) {
            return $this->unprocessable('already_paid', 'Esta penitencia ya está pagada');
        }

        $penalty->refresh();

        return response()->json(['penalty' => [
            'id' => $penalty->id,
            'fulfilled' => true,
            'resolved_at' => $penalty->resolved_at?->toIso8601String(),
        ]]);
    }

    /**
     * POST /api/pre-matches/{id}/join (C21)
     */
    public function join(Request $request, PreMatch $preMatch): JsonResponse
    {
        $user = $request->user();

        if (! $preMatch->isGroupMember($user)) {
            return $this->forbidden();
        }

        if ($preMatch->isParticipant($user)) {
            return $this->unprocessable('already_joined', 'Ya participas en este desafío');
        }

        if ($preMatch->status !== 'pending') {
            return $this->unprocessable('pre_match_sealed', 'Este desafío ya está sellado');
        }

        if ($preMatch->lacksPointsToPlay($user)) {
            return $this->notEnoughPoints((int) $preMatch->penalty_points, $preMatch->groupPointsOf($user));
        }

        try {
            $preMatch->participants()->create(['user_id' => $user->id]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Carrera: otra peticion ya lo unio (unique pre_match_id + user_id).
            return $this->unprocessable('already_joined', 'Ya participas en este desafío');
        }

        // Sube votes_needed: las propuestas aprobadas pueden volver a pending.
        $preMatch->recalculatePropositions();
        PreMatchEventService::participantChanged($preMatch, 'joined', $user->id, $user->name);

        return response()->json(['participants_count' => $preMatch->participantsCount()]);
    }

    /**
     * DELETE /api/pre-matches/{id}/participants/me (C21)
     */
    public function leave(Request $request, PreMatch $preMatch): JsonResponse
    {
        $user = $request->user();

        if (! $preMatch->isParticipant($user)) {
            return $this->unprocessable('not_participant', 'No participas en este desafío');
        }

        if ($preMatch->isCreator($user)) {
            return $this->unprocessable('creator_cannot_leave', 'El creador no puede salir del desafío');
        }

        if ($preMatch->status !== 'pending') {
            return $this->unprocessable('pre_match_sealed', 'Este desafío ya está sellado');
        }

        $this->removeParticipant($preMatch, $user->id);
        PreMatchEventService::participantChanged($preMatch, 'left', $user->id, $user->name);

        return response()->json(['participants_count' => $preMatch->participantsCount()]);
    }

    /**
     * DELETE /api/pre-matches/{id}/participants/{user} (C21)
     */
    public function removeParticipantAction(Request $request, PreMatch $preMatch, User $user): JsonResponse
    {
        if (! $preMatch->canBeManagedBy($request->user())) {
            return $this->forbidden('forbidden', 'No tienes permiso para quitar participantes de este desafío');
        }

        if ($preMatch->isCreator($user)) {
            return $this->unprocessable('cannot_remove_creator', 'No se puede quitar al creador del desafío');
        }

        if ($preMatch->status !== 'pending') {
            return $this->unprocessable('pre_match_sealed', 'Este desafío ya está sellado');
        }

        if (! $preMatch->participants()->where('user_id', $user->id)->exists()) {
            return $this->unprocessable('not_participant', 'Esa persona no participa en este desafío');
        }

        $this->removeParticipant($preMatch, $user->id);
        PreMatchEventService::participantChanged($preMatch, 'removed', $user->id, $user->name);

        return response()->json(['participants_count' => $preMatch->participantsCount()]);
    }

    /**
     * Borra participante, su propuesta y sus votos, y recalcula propuestas y estado (todo atomico).
     */
    private function removeParticipant(PreMatch $preMatch, int $userId): void
    {
        DB::transaction(function () use ($preMatch, $userId) {
            $preMatch->participants()->where('user_id', $userId)->delete();
            // Sus propuestas (los votos de esas propuestas caen en cascada) y sus votos en las de otros.
            $preMatch->propositions()->where('user_id', $userId)->delete();
            PreMatchVote::where('user_id', $userId)
                ->whereIn('pre_match_proposition_id', $preMatch->propositions()->select('id'))
                ->delete();

            $preMatch->recalculatePropositions();
        });
    }

    /**
     * GET /api/pre-matches/{id}/penalties
     * Listar penalizaciones asociadas
     */
    public function getPenalties(Request $request, PreMatch $preMatch): JsonResponse
    {
        if (! $preMatch->group || ! $preMatch->group->isMemberOrAdmin($request->user())) {
            return $this->forbidden();
        }

        $penalties = $preMatch->penalties()
            ->with(['user:id,name,avatar', 'group:id,name,category'])
            ->paginate(20);

        return response()->json($penalties);
    }
}
