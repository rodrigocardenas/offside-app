<?php

namespace App\Support;

use App\Models\Team;
use Illuminate\Support\Facades\Log;

/**
 * T44: resuelve un equipo de api-sports.io a un Team local sin adivinar.
 *
 * Orden: api_sports_id -> nombre exacto (api_name o name) -> equipo nuevo.
 * La comparacion difusa (TeamResolver::findByComparableName) solo se usa como sugerencia
 * en el log y en suggestions(), nunca para asignar. external_id no se modifica nunca.
 */
class ApiTeamResolver
{
    /** @var array<int, array{api_id: int|null, api_name: string, suggested_team_id: int, suggested_team_name: string, created_team_id: int}> */
    private array $suggestions = [];

    /**
     * @param  array{id?: int|string|null, name?: string|null, logo?: string|null}  $teamData  teams.home / teams.away de la API
     * @param  string  $teamType  'club' o 'national' para equipos nuevos
     */
    public function resolve(array $teamData, string $teamType = 'club'): Team
    {
        $apiName = trim((string) ($teamData['name'] ?? ''));
        $apiId = isset($teamData['id']) && $teamData['id'] !== '' ? (int) $teamData['id'] : null;

        if ($apiName === '') {
            throw new \InvalidArgumentException('Nombre de equipo no disponible en la respuesta de la API');
        }

        // 1. Por id de api-sports.
        if ($apiId !== null) {
            $team = Team::where('api_sports_id', $apiId)->first();

            if ($team) {
                $this->fixClearlyWrongTeamType($team, $apiId, $teamType, true);

                return $team;
            }
        }

        // 2. Por nombre exacto. Se descartan equipos que ya tienen OTRO api_sports_id: son otro equipo.
        $team = $this->bestExactNameMatch($apiName, $apiId);

        if ($team) {
            if ($apiId !== null && $team->api_sports_id === null && $this->apiIdIsFree($apiId)) {
                $team->api_sports_id = $apiId;
                $team->save();
            }

            $this->fixClearlyWrongTeamType($team, $apiId, $teamType, false);

            return $team;
        }

        // 3. Equipo nuevo. El fuzzy solo se anota como sugerencia para revisar a mano.
        $team = Team::create([
            'name' => $apiName,
            'api_name' => $apiName,
            'api_sports_id' => $apiId !== null && $this->apiIdIsFree($apiId) ? $apiId : null,
            'external_id' => $this->newExternalId($apiId, $apiName),
            'short_name' => TeamResolver::generateShortName($apiName),
            'crest_url' => $teamData['logo'] ?? null,
            'type' => $teamType,
        ]);

        $suggestion = TeamResolver::findByComparableName($apiName);

        if ($suggestion && $suggestion->id !== $team->id) {
            $this->suggestions[] = [
                'api_id' => $apiId,
                'api_name' => $apiName,
                'suggested_team_id' => $suggestion->id,
                'suggested_team_name' => $suggestion->name,
                'created_team_id' => $team->id,
            ];

            Log::warning('ApiTeamResolver: equipo nuevo creado; hay un equipo de nombre parecido (NO asignado, revisar)', end($this->suggestions));
        }

        TeamResolver::rememberTeam($team);

        return $team;
    }

    /**
     * Sugerencias difusas generadas al crear equipos (solo informativo).
     */
    public function suggestions(): array
    {
        return $this->suggestions;
    }

    /**
     * Varios equipos con el mismo nombre exacto: el que ya tiene este api_sports_id no puede estar
     * (se habria encontrado en el paso 1), asi que se prefiere el destacado y despues el mas antiguo.
     */
    public function bestExactNameMatch(string $apiName, ?int $apiId): ?Team
    {
        return Team::query()
            ->where(function ($query) use ($apiName) {
                $query->where('api_name', $apiName)->orWhere('name', $apiName);
            })
            ->when($apiId !== null, fn ($query) => $query->where(function ($inner) use ($apiId) {
                $inner->whereNull('api_sports_id')->orWhere('api_sports_id', $apiId);
            }))
            ->orderByDesc('is_featured')
            ->orderBy('id')
            ->first();
    }

    /**
     * Un equipo existente solo se re-tipa a 'national' cuando es claramente el mismo equipo de la API:
     * encontrado por api_sports_id, o por nombre exacto con el mismo external_id (criterio de T19).
     */
    private function fixClearlyWrongTeamType(Team $team, ?int $apiId, string $teamType, bool $matchedByApiId): void
    {
        if ($teamType !== 'national' || $team->type !== 'club' || $apiId === null) {
            return;
        }

        if (! $matchedByApiId && (string) $team->external_id !== (string) $apiId) {
            return;
        }

        $team->type = 'national';
        $team->save();

        Log::info('ApiTeamResolver: equipo corregido a national', [
            'team_id' => $team->id,
            'name' => $team->name,
            'api_sports_id' => $apiId,
        ]);
    }

    /**
     * api_sports_id es unico tambien entre equipos borrados (soft delete).
     */
    private function apiIdIsFree(int $apiId): bool
    {
        return ! Team::withTrashed()->where('api_sports_id', $apiId)->exists();
    }

    /**
     * external_id es unico y no fiable: se usa el id de la API solo si nadie lo tiene ya.
     */
    private function newExternalId(?int $apiId, string $apiName): string
    {
        if ($apiId !== null && ! Team::withTrashed()->where('external_id', (string) $apiId)->exists()) {
            return (string) $apiId;
        }

        return TeamResolver::fallbackExternalId($apiName);
    }
}
