<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use App\Models\FootballMatch;
use App\Models\Team;
use App\Models\Competition;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Support\TeamResolver;

class UpdateFootballData extends Command
{
    /**
     * Competition codes whose participants are national teams (see $leagueMap).
     * Teams created while importing these competitions get type 'national'.
     */
    public const NATIONAL_TEAM_COMPETITIONS = ['WC', 'CA', 'EURO', 'AFCON', 'AC', 'GC', 'OLY'];

    protected $signature = 'app:update-football-data {league?} {--days-ahead=7}';

    protected $description = 'Actualizar fixtures de una liga usando Football-Data.org API';

    public function handle()
    {
        $league = $this->argument('league') ?? 'la-liga';
        $daysAhead = $this->option('days-ahead');

        $this->info("📥 Obteniendo fixtures para: {$league}");
        $this->newLine();

        try {
            $competitionMap = [
                // Ligas Locales
                'la-liga' => 'PD',
                'premier-league' => 'PL',
                'champions-league' => 'CL',
                'serie-a' => 'SA',
                'copa-del-rey' => 'CDR',
                // 'league-cup' => 'LC',
                // Competencias Internacionales
                'world-cup' => 'WC',
                'friendlies' => 'FR'
            ];

            $competitionCode = $competitionMap[$league] ?? $league;
            $saved = $this->updateLeagueFixtures($competitionCode, $daysAhead);

            $this->info("✅ Se guardaron {$saved} partidos exitosamente");
            $this->newLine();

        } catch (\Exception $e) {
            $this->error('Error: ' . $e->getMessage());
            Log::error('UpdateFootballData error', ['error' => $e->getMessage()]);
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function updateLeagueFixtures($competitionCode, $daysAhead)
    {
        $apiKey = config('services.football.key')
            ?? config('services.football_data.api_token');

        $apiKey = $apiKey ? trim($apiKey) : null;

        if (!$apiKey) {
            throw new \Exception('FOOTBALL_API_KEY no configurada');
        }

        Log::info('UpdateFootballData using api-sports.io', [
            'apiKey' => substr($apiKey, 0, 10) . '...',
            'length' => strlen($apiKey),
        ]);

        // Mapear competitionCode a leagueId de api-sports.io
        $leagueMap = [
            // Ligas Locales
            'PD' => 140,     // La Liga
            'PL' => 39,      // Premier League
            'CL' => 2,       // Champions League
            'SA' => 135,     // Serie A
            // Competencias Internacionales
            'WC' => 1,       // FIFA World Cup
            'CA' => 131,     // Copa América
            'EURO' => 4,     // UEFA Euro
            'AFCON' => 33,   // Africa Cup of Nations
            'AC' => 45,      // AFC Asian Cup
            'GC' => 7,       // CONCACAF Gold Cup
            'OLY' => 56,     // Olympic Tournament
        ];

        $leagueId = $leagueMap[$competitionCode] ?? 39;

        // Determinar season según el inicio de temporada habitual
        $season = now()->month >= 7 ? now()->year : now()->year - 1;

        $this->line("   Liga: {$competitionCode} (ID: {$leagueId})");
        $this->line("   Temporada: {$season}");
        $this->newLine();

        $params = [
            'league' => $leagueId,
            'season' => $season,
        ];

        if ($daysAhead) {
            $params['from'] = now()->format('Y-m-d');
            $params['to'] = now()->addDays($daysAhead)->format('Y-m-d');
        }

        // Obtener fixtures de api-sports.io
        $response = Http::withoutVerifying()
            ->withHeaders(['x-apisports-key' => $apiKey])
            ->get('https://v3.football.api-sports.io/fixtures', $params);

        if ($response->failed()) {
            Log::error('API Response Failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            $error = $response->json()['errors'] ?? $response->json()['message'] ?? $response->body();
            throw new \Exception("API Error: " . json_encode($error));
        }

        $data = $response->json();
        $matches = $data['response'] ?? [];

        $this->line("🔍 Encontrados " . count($matches) . " partidos");
        $this->newLine();

        $saved = 0;

        $competitions = Competition::all();

        foreach ($matches as $match) {
            try {
                // En api-sports.io, los equipos están en teams.home y teams.away
                $homeTeamData = $match['teams']['home'] ?? [];
                $awayTeamData = $match['teams']['away'] ?? [];
                $homeTeamNameFromApi = $homeTeamData['name'] ?? null;
                $awayTeamNameFromApi = $awayTeamData['name'] ?? null;

                // Convertir fixture.date a Carbon
                $date = Carbon::parse($match['fixture']['date'])->utc();

                if (!$homeTeamNameFromApi || !$awayTeamNameFromApi) {
                    $this->line("⚠ Partido sin equipos válidos");
                    continue;
                }

                $teamType = in_array($competitionCode, self::NATIONAL_TEAM_COMPETITIONS, true) ? 'national' : 'club';

                $homeTeam = $this->resolveTeamFromApi($homeTeamData, $teamType);
                $awayTeam = $this->resolveTeamFromApi($awayTeamData, $teamType);

                // Crear o actualizar partido
                $status = $this->normalizeMatchStatus($match['fixture']['status']['short'] ?? 'NS');

                $competition = $competitions->first(function ($comp) use ($competitionCode) {
                    return $comp->type === $competitionCode || $comp->league_code === $competitionCode;
                });

                $attributes = [
                    'home_team' => $homeTeam->api_name ?? $homeTeam->name,
                    'away_team' => $awayTeam->api_name ?? $awayTeam->name,
                    'date' => $date,
                    'status' => $status,
                    'home_team_score' => $match['goals']['home'] ?? null,
                    'away_team_score' => $match['goals']['away'] ?? null,
                    'matchday' => $match['league']['round'] ? preg_replace('/\D/', '', $match['league']['round']) : null,
                    'league' => $competitionCode,
                    'competition_id' => $competition->id ?? null,
                ];

                if ($competitionCode === 'WC') {
                    $attributes['is_featured'] = true;
                    $attributes['verification_priority'] = 1;
                }

                $footballMatch = FootballMatch::updateOrCreate(
                    ['external_id' => $match['fixture']['id']],
                    $attributes
                );

                $homeName = $homeTeam->api_name ?? $homeTeam->name;
                $awayName = $awayTeam->api_name ?? $awayTeam->name;

                if ($footballMatch->wasRecentlyCreated) {
                    $saved++;
                    $this->line("✓ NUEVO: {$homeName} vs {$awayName} ({$date->format('d/m H:i')})");
                } else {
                    $this->line("↻ UPDATE: {$homeName} vs {$awayName} ({$date->format('d/m H:i')})");
                }

            } catch (\Exception $e) {
                $this->error("✗ Error: " . $e->getMessage());
                Log::error("Error procesando partido", ['error' => $e->getMessage(), 'match' => $match['id']]);
                continue;
            }
        }

        return $saved;
    }

    /**
     * @param  string  $teamType  'national' for national-team competitions, 'club' otherwise
     */
    private function resolveTeamFromApi(array $teamData, string $teamType = 'club'): Team
    {
        $apiName = trim($teamData['name'] ?? '');
        $externalId = $teamData['id'] ?? null;

        if ($apiName === '') {
            throw new \InvalidArgumentException('Nombre de equipo no disponible en la respuesta de la API');
        }

        $team = Team::where(function ($query) use ($apiName) {
            $query->where('api_name', $apiName)
                ->orWhere('name', $apiName);
        })->first();

        if ($team) {
            $this->fixClearlyWrongTeamType($team, $externalId, $teamType);

            return $team;
        }

        // Fuzzy match: never touch the type here, the match may be a different team.
        $team = TeamResolver::findByComparableName($apiName);

        if ($team) {
            return $team;
        }

        $team = Team::create([
            'name' => $apiName,
            'api_name' => $apiName,
            'external_id' => $externalId ?? TeamResolver::fallbackExternalId($apiName),
            'short_name' => TeamResolver::generateShortName($apiName),
            'type' => $teamType,
        ]);

        TeamResolver::rememberTeam($team);

        return $team;
    }

    /**
     * An existing team is only re-typed when it is clearly the same API team: found by
     * exact name/api_name AND with the same API id, stored as 'club' (the column default)
     * while it plays a national-team competition. Clubs are never turned into anything else.
     */
    private function fixClearlyWrongTeamType(Team $team, $externalId, string $teamType): void
    {
        if ($teamType !== 'national' || $team->type !== 'club' || $externalId === null) {
            return;
        }

        if ((string) $team->external_id !== (string) $externalId) {
            return;
        }

        $team->type = 'national';
        $team->save();

        Log::info('UpdateFootballData: equipo corregido a national', [
            'team_id' => $team->id,
            'name' => $team->name,
            'external_id' => $team->external_id,
        ]);
    }

    private function normalizeMatchStatus(?string $apiStatus): string
    {
        if (!$apiStatus) {
            return 'Not Started';
        }

        // Mapear códigos de api-sports.io a estados internos
        $statusMap = [
            'NS'  => 'Not Started',  // Not Started
            'TBD' => 'Not Started',  // To Be Defined
            'PST' => 'Postponed',    // Postponed
            '1H'  => 'In Play',      // First Half
            'HT'  => 'Halftime',     // Halftime
            '2H'  => 'In Play',      // Second Half
            'ET'  => 'Extra Time',   // Extra Time
            'BT'  => 'Penalty',      // Breaktime (before penalties)
            'P'   => 'Penalty',      // Penalty
            'FT'  => 'Finished',     // Finished
            'AET' => 'Finished',     // After Extra Time
            'PEN' => 'Finished',     // Penalty
            'ABD' => 'Abandoned',    // Abandoned
            'AWD' => 'Awarded',      // Awarded
            'WO'  => 'Walkover',     // Walkover
        ];

        $status = strtoupper($apiStatus);
        return $statusMap[$status] ?? $apiStatus;
    }
}
