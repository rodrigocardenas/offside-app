<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Models\FootballMatch;
use App\Services\Features\FeaturedMatchService;
use App\Support\ApiTeamResolver;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class UpdateFootballData extends Command
{
    /**
     * Competition codes whose participants are national teams (see LEAGUE_IDS).
     * Teams created while importing these competitions get type 'national'.
     * FR = amistosos internacionales de selecciones (api-sports league 10).
     */
    public const NATIONAL_TEAM_COMPETITIONS = ['WC', 'CA', 'EURO', 'AFCON', 'AC', 'GC', 'OLY', 'FR'];

    /**
     * Codigo interno -> league id de api-sports.io. Un codigo que no este aqui es un error:
     * antes caia en la Premier League (39) e importaba sus partidos con otro codigo.
     */
    public const LEAGUE_IDS = [
        // Ligas Locales
        'PD' => 140,     // La Liga
        'PL' => 39,      // Premier League
        'CL' => 2,       // Champions League
        'SA' => 135,     // Serie A
        'CDR' => 143,    // Copa del Rey
        // Competencias Internacionales
        'WC' => 1,       // FIFA World Cup
        'FR' => 10,      // Friendlies (selecciones)
        'CA' => 131,     // Copa América
        'EURO' => 4,     // UEFA Euro
        'AFCON' => 33,   // Africa Cup of Nations
        'AC' => 45,      // AFC Asian Cup
        'GC' => 7,       // CONCACAF Gold Cup
        'OLY' => 56,     // Olympic Tournament
    ];

    /**
     * Codigo interno -> competitions.type (para competition_id). Si no esta, se busca type = codigo.
     */
    public const COMPETITION_TYPES = [
        'PD' => 'laliga',
        'PL' => 'premier',
        'CL' => 'champions',
        'SA' => ['serie-a', 'seria-a'], // en produccion el tipo es 'seria-a'
        'CDR' => 'copa-del-rey',
    ];

    /**
     * Competicion por tipo (admite alias) y, si no, por el codigo de liga del modelo
     * (Competition::LEAGUE_MAPPING por id), que es como se resolvia antes en produccion.
     */
    public static function resolveCompetition(string $competitionCode): ?Competition
    {
        $types = (array) (self::COMPETITION_TYPES[$competitionCode] ?? $competitionCode);

        return Competition::whereIn('type', $types)->orderBy('id')->first()
            ?? Competition::all()->first(fn (Competition $competition) => $competition->league_code === $competitionCode);
    }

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
                'friendlies' => 'FR',
            ];

            $competitionCode = $competitionMap[$league] ?? $league;
            $saved = $this->updateLeagueFixtures($competitionCode, $daysAhead);

            $this->info("✅ Se guardaron {$saved} partidos exitosamente");
            $this->newLine();

        } catch (\Exception $e) {
            $this->error('Error: '.$e->getMessage());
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

        if (! $apiKey) {
            throw new \Exception('FOOTBALL_API_KEY no configurada');
        }

        Log::info('UpdateFootballData using api-sports.io', [
            'apiKey' => substr($apiKey, 0, 10).'...',
            'length' => strlen($apiKey),
        ]);

        if (! isset(self::LEAGUE_IDS[$competitionCode])) {
            throw new \Exception("Competicion desconocida: {$competitionCode} (no esta en LEAGUE_IDS)");
        }

        $leagueId = self::LEAGUE_IDS[$competitionCode];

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
            $params['to'] = now()->addDays((int) $daysAhead)->format('Y-m-d');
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
            throw new \Exception('API Error: '.json_encode($error));
        }

        $data = $response->json();
        $matches = $data['response'] ?? [];

        $this->line('🔍 Encontrados '.count($matches).' partidos');
        $this->newLine();

        $saved = 0;
        $touched = collect();
        $resolver = new ApiTeamResolver;

        $competition = self::resolveCompetition($competitionCode);
        $teamType = in_array($competitionCode, self::NATIONAL_TEAM_COMPETITIONS, true) ? 'national' : 'club';

        foreach ($matches as $match) {
            try {
                // En api-sports.io, los equipos están en teams.home y teams.away
                $homeTeamData = $match['teams']['home'] ?? [];
                $awayTeamData = $match['teams']['away'] ?? [];
                $homeTeamNameFromApi = $homeTeamData['name'] ?? null;
                $awayTeamNameFromApi = $awayTeamData['name'] ?? null;

                // Convertir fixture.date a Carbon
                $date = Carbon::parse($match['fixture']['date'])->utc();

                if (! $homeTeamNameFromApi || ! $awayTeamNameFromApi) {
                    $this->line('⚠ Partido sin equipos válidos');

                    continue;
                }

                $homeTeam = $resolver->resolve($homeTeamData, $teamType);
                $awayTeam = $resolver->resolve($awayTeamData, $teamType);

                // Crear o actualizar partido
                $status = $this->normalizeMatchStatus($match['fixture']['status']['short'] ?? 'NS');
                $round = $match['league']['round'] ?? null;

                $attributes = [
                    // home_team/away_team = api_name: las relaciones homeTeam/awayTeam van por teams.api_name
                    'home_team' => $homeTeam->api_name ?? $homeTeam->name,
                    'away_team' => $awayTeam->api_name ?? $awayTeam->name,
                    'home_team_id' => $homeTeam->id,
                    'away_team_id' => $awayTeam->id,
                    'date' => $date,
                    'status' => $status,
                    'home_team_score' => $match['goals']['home'] ?? null,
                    'away_team_score' => $match['goals']['away'] ?? null,
                    'matchday' => $round ? (preg_replace('/\D/', '', $round) ?: null) : null,
                    'stage' => $round,
                    'league' => $competitionCode,
                    // Sin competicion resuelta no se pisa la que ya tuviera el partido
                    ...($competition ? ['competition_id' => $competition->id] : []),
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
                $touched->push($footballMatch);

                if ($footballMatch->wasRecentlyCreated) {
                    $saved++;
                    $this->line("✓ NUEVO: {$homeName} vs {$awayName} ({$date->format('d/m H:i')})");
                } else {
                    $this->line("↻ UPDATE: {$homeName} vs {$awayName} ({$date->format('d/m H:i')})");
                }

            } catch (\Exception $e) {
                $this->error('✗ Error: '.$e->getMessage());
                Log::error('Error procesando partido', ['error' => $e->getMessage(), 'fixture' => $match['fixture']['id'] ?? null]);

                continue;
            }
        }

        foreach ($resolver->suggestions() as $suggestion) {
            $this->warn("⚠ Equipo nuevo '{$suggestion['api_name']}' (api {$suggestion['api_id']}) creado como #{$suggestion['created_team_id']}; "
                ."se parece a #{$suggestion['suggested_team_id']} '{$suggestion['suggested_team_name']}' (NO asignado, revisar con teams:audit-api-mapping)");
        }

        // Destacados de los partidos importados (y puntos de sus preguntas abiertas).
        $upcoming = $touched->filter(fn (FootballMatch $m) => $m->date && $m->date->isFuture());
        if ($upcoming->isNotEmpty()) {
            app(FeaturedMatchService::class)->updateFeaturedMatches($upcoming);
        }

        return $saved;
    }

    private function normalizeMatchStatus(?string $apiStatus): string
    {
        if (! $apiStatus) {
            return 'Not Started';
        }

        // Mapear códigos de api-sports.io a estados internos
        $statusMap = [
            'NS' => 'Not Started',  // Not Started
            'TBD' => 'Not Started',  // To Be Defined
            'PST' => 'Postponed',    // Postponed
            '1H' => 'In Play',      // First Half
            'HT' => 'Halftime',     // Halftime
            '2H' => 'In Play',      // Second Half
            'ET' => 'Extra Time',   // Extra Time
            'BT' => 'Penalty',      // Breaktime (before penalties)
            'P' => 'Penalty',      // Penalty
            'FT' => 'Finished',     // Finished
            'AET' => 'Finished',     // After Extra Time
            'PEN' => 'Finished',     // Penalty
            'ABD' => 'Abandoned',    // Abandoned
            'AWD' => 'Awarded',      // Awarded
            'WO' => 'Walkover',     // Walkover
        ];

        $status = strtoupper($apiStatus);

        return $statusMap[$status] ?? $apiStatus;
    }
}
