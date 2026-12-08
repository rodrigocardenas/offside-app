<?php

namespace App\Console\Commands;

use App\Models\FootballMatch;
use App\Models\Team;
use App\Support\TeamResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * T44: audita la correspondencia entre equipos locales y api-sports.io.
 *
 * Por defecto SOLO informa (no escribe nada). Con --apply hace unicamente cambios seguros:
 *  - asignar api_sports_id cuando hay UNA sola coincidencia exacta de nombre y el id esta libre;
 *  - en partidos FUTUROS sin preguntas: rellenar home_team_id/away_team_id y alinear
 *    home_team/away_team con el api_name del equipo.
 * Los duplicados solo se listan como propuesta de merge.
 */
class AuditTeamApiMapping extends Command
{
    protected $signature = 'teams:audit-api-mapping {--apply : Aplicar solo los cambios seguros}';

    protected $description = 'Informe (y correccion segura con --apply) del mapeo de equipos con api-sports.io';

    /** Ligas auditadas: codigo interno -> league id de api-sports. */
    public const LEAGUES = ['PD' => 140, 'PL' => 39, 'CL' => 2, 'SA' => 135];

    private array $applied = ['api_ids' => 0, 'matches' => 0];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Modo --apply: solo cambios seguros.' : 'Modo informe: no se escribe nada.');

        $apiTeams = $this->fetchApiTeams();
        if ($apiTeams === null) {
            return Command::FAILURE;
        }

        $this->auditApiTeams($apiTeams, $apply);
        $this->auditSuspiciousApiNames($apiTeams);
        $this->auditUpcomingMatches($apply);

        if ($apply) {
            $this->info("Aplicado: {$this->applied['api_ids']} api_sports_id asignados, {$this->applied['matches']} partidos futuros corregidos.");
            Log::info('teams:audit-api-mapping --apply', $this->applied);
        }

        return Command::SUCCESS;
    }

    /**
     * @return Collection<int, array{id: int, name: string, league: string}>|null keyed by api id
     */
    private function fetchApiTeams(): ?Collection
    {
        $apiKey = trim((string) (config('services.football.key') ?? config('services.football_data.api_token')));
        if ($apiKey === '') {
            $this->error('FOOTBALL_API_KEY no configurada');

            return null;
        }

        $season = now()->month >= 7 ? now()->year : now()->year - 1;
        $teams = collect();

        foreach (self::LEAGUES as $code => $leagueId) {
            $response = Http::withoutVerifying()
                ->withHeaders(['x-apisports-key' => $apiKey])
                ->get('https://v3.football.api-sports.io/teams', ['league' => $leagueId, 'season' => $season]);

            if ($response->failed()) {
                $this->error("No se pudieron obtener los equipos de {$code}: HTTP {$response->status()}");

                continue;
            }

            foreach ($response->json('response') ?? [] as $row) {
                $id = $row['team']['id'] ?? null;
                $name = trim((string) ($row['team']['name'] ?? ''));

                if ($id && $name !== '' && ! $teams->has((int) $id)) {
                    $teams->put((int) $id, ['id' => (int) $id, 'name' => $name, 'league' => $code]);
                }
            }
        }

        $this->line("Equipos API (temporada {$season}): {$teams->count()}");

        return $teams;
    }

    private function auditApiTeams(Collection $apiTeams, bool $apply): void
    {
        $byApiId = Team::whereIn('api_sports_id', $apiTeams->keys())->get()->keyBy('api_sports_id');
        $names = $apiTeams->pluck('name');
        $byName = Team::whereIn('api_name', $names)->orWhereIn('name', $names)->get();

        $missing = [];
        $assignable = [];
        $duplicates = [];

        foreach ($apiTeams as $apiTeam) {
            $owner = $byApiId->get($apiTeam['id']);
            $candidates = $byName
                ->filter(fn (Team $t) => $t->api_name === $apiTeam['name'] || $t->name === $apiTeam['name'])
                ->filter(fn (Team $t) => $t->api_sports_id === null || $t->api_sports_id === $apiTeam['id'])
                ->values();

            $all = $candidates->push(...array_filter([$owner]))->unique('id')->values();

            if ($all->count() > 1) {
                $keep = $all->sortBy(fn (Team $t) => [$t->api_sports_id === $apiTeam['id'] ? 0 : 1, $t->is_featured ? 0 : 1, $t->id])->first();
                $duplicates[] = [
                    $apiTeam['id'], $apiTeam['name'],
                    $all->map(fn (Team $t) => "#{$t->id} {$t->name}".($t->is_featured ? ' *' : ''))->implode(', '),
                    "conservar #{$keep->id}",
                ];

                continue;
            }

            if ($owner) {
                continue;
            }

            if ($all->count() === 1) {
                $team = $all->first();
                $assignable[] = [$apiTeam['id'], $apiTeam['name'], "#{$team->id} {$team->name}"];

                if ($apply && ! Team::withTrashed()->where('api_sports_id', $apiTeam['id'])->exists()) {
                    $team->api_sports_id = $apiTeam['id'];
                    $team->save();
                    $this->applied['api_ids']++;
                }

                continue;
            }

            $suggestion = TeamResolver::findByComparableName($apiTeam['name']);
            $missing[] = [$apiTeam['id'], $apiTeam['name'], $apiTeam['league'], $suggestion ? "#{$suggestion->id} {$suggestion->name} (sugerencia)" : '-'];
        }

        $this->section('Equipos API sin api_sports_id local, con coincidencia exacta UNICA (asignables)', ['api id', 'nombre API', 'equipo local'], $assignable);
        $this->section('Duplicados: varios equipos locales casan con el mismo id API (propuesta de merge, no se aplica)', ['api id', 'nombre API', 'equipos locales', 'propuesta'], $duplicates);
        $this->section('Equipos API sin equipo local (el fuzzy es solo sugerencia)', ['api id', 'nombre API', 'liga', 'sugerencia'], $missing);
    }

    private function auditSuspiciousApiNames(Collection $apiTeams): void
    {
        $rows = Team::whereIn('api_sports_id', $apiTeams->keys())->get()
            ->filter(fn (Team $t) => $t->api_name !== $apiTeams[$t->api_sports_id]['name'])
            ->map(fn (Team $t) => ["#{$t->id} {$t->name}", (string) $t->api_name, $t->api_sports_id, $apiTeams[$t->api_sports_id]['name']])
            ->values()
            ->all();

        $this->section('api_name sospechosos (no coincide con el nombre API de su id)', ['equipo', 'api_name', 'api id', 'nombre API'], $rows);
    }

    private function auditUpcomingMatches(bool $apply): void
    {
        $matches = FootballMatch::where('date', '>=', now())->withCount('questions')->orderBy('date')->get();

        $ids = $matches->pluck('home_team_id')->merge($matches->pluck('away_team_id'))->filter()->unique();
        $names = $matches->pluck('home_team')->merge($matches->pluck('away_team'))->filter()->unique();
        $teamsById = Team::whereIn('id', $ids)->get()->keyBy('id');
        $teamsByName = Team::whereIn('api_name', $names)->orWhereIn('name', $names)->get();

        $unmatched = [];
        $withoutApiId = [];

        foreach ($matches as $match) {
            $changes = [];

            foreach (['home', 'away'] as $side) {
                $nameColumn = "{$side}_team";
                $idColumn = "{$side}_team_id";
                $name = $match->{$nameColumn};
                $team = $match->{$idColumn} ? $teamsById->get($match->{$idColumn}) : null;

                if (! $team) {
                    $byApiName = $teamsByName->where('api_name', $name);
                    $candidates = $byApiName->isNotEmpty() ? $byApiName : $teamsByName->where('name', $name);
                    $team = $candidates->count() === 1 ? $candidates->first() : null;

                    if (! $team) {
                        $unmatched[] = [$match->id, $match->date->format('Y-m-d H:i'), $match->league, $side, (string) $name, $candidates->count() > 1 ? 'varios candidatos' : 'ninguno'];

                        continue;
                    }

                    $changes[$idColumn] = $team->id;
                }

                if ($team->api_sports_id === null) {
                    $withoutApiId[$team->id] = ["#{$team->id} {$team->name}", (string) $team->api_name];
                }

                if ($team->api_name && $name !== $team->api_name) {
                    $changes[$nameColumn] = $team->api_name;
                }
            }

            if ($apply && $changes !== [] && $match->questions_count === 0) {
                $match->update($changes);
                $this->applied['matches']++;
            }
        }

        $this->section('Partidos futuros cuyo equipo no casa con ningun equipo (o con varios)', ['partido', 'fecha', 'liga', 'lado', 'nombre', 'motivo'], $unmatched);
        $this->section('Equipos de partidos futuros sin api_sports_id', ['equipo', 'api_name'], array_values($withoutApiId));
    }

    private function section(string $title, array $headers, array $rows): void
    {
        $this->newLine();
        $this->info($title.': '.count($rows));

        if ($rows !== []) {
            $this->table($headers, $rows);
        }
    }
}
