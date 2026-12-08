<?php

namespace App\Services\Features;

use App\Models\Competition;
use App\Models\FootballMatch;
use App\Models\Question;
use App\Models\Team;
use App\Support\TeamResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Marca partidos destacados (T44). Un partido es destacado si:
 *  - es del Mundial (league WC: el importador ya los marcaba, se conserva), o
 *  - ambos equipos son destacados (teams.is_featured), o
 *  - es un clasico/derbi de la lista, o
 *  - es una eliminatoria de Champions.
 * Se quito isTopTeamMatch (marcaba cualquier partido con un grande).
 * Los equipos se resuelven por home_team_id/away_team_id y, si no hay, por nombre.
 */
class FeaturedMatchService
{
    public const FEATURED_QUESTION_POINTS = 600;

    /**
     * Clasicos y derbis (el orden local/visitante da igual).
     */
    protected $classicMatches = [
        ['home' => 'Barcelona', 'away' => 'Real Madrid'],
        ['home' => 'Barcelona', 'away' => 'Espanyol'],
        ['home' => 'Real Madrid', 'away' => 'Atletico Madrid'],
        ['home' => 'Barcelona', 'away' => 'Atletico Madrid'],
        ['home' => 'Real Madrid', 'away' => 'Sevilla'],
        ['home' => 'Barcelona', 'away' => 'Sevilla'],
        ['home' => 'Atletico Madrid', 'away' => 'Valencia'],
        ['home' => 'Barcelona', 'away' => 'Valencia'],
        ['home' => 'Atletico Madrid', 'away' => 'Sevilla'],
        ['home' => 'Athletic Club', 'away' => 'Real Sociedad'],
        ['home' => 'Sevilla', 'away' => 'Real Betis'],
        ['home' => 'Valencia', 'away' => 'Villarreal'],
        // premier league:
        ['home' => 'Manchester City', 'away' => 'Liverpool'],
        ['home' => 'Manchester City', 'away' => 'Manchester United'],
        ['home' => 'Manchester City', 'away' => 'Chelsea'],
        ['home' => 'Manchester City', 'away' => 'Arsenal'],
        ['home' => 'Manchester United', 'away' => 'Liverpool'],
        ['home' => 'Manchester United', 'away' => 'Chelsea'],
        ['home' => 'Manchester United', 'away' => 'Arsenal'],
        ['home' => 'Liverpool', 'away' => 'Chelsea'],
        ['home' => 'Liverpool', 'away' => 'Arsenal'],
        ['home' => 'Chelsea', 'away' => 'Arsenal'],
    ];

    /**
     * Recalcula is_featured. Sin argumento: todos los partidos futuros.
     */
    public function updateFeaturedMatches(?iterable $matches = null): bool
    {
        try {
            $matches = $matches !== null
                ? collect($matches)
                : FootballMatch::where('date', '>=', now())->get();

            $changed = $this->refresh($matches);

            Log::info('Partidos destacados actualizados correctamente', ['matches' => $matches->count(), 'changed' => $changed]);

            return true;
        } catch (\Exception $e) {
            Log::error('Error al actualizar partidos destacados: '.$e->getMessage());

            return false;
        }
    }

    /**
     * @return int partidos cuyo is_featured cambio
     */
    public function refresh(Collection $matches): int
    {
        if ($matches->isEmpty()) {
            return 0;
        }

        $teams = $this->loadTeams($matches);
        $championsIds = Competition::where('type', 'champions')->pluck('id')->all();
        $changed = 0;

        foreach ($matches as $match) {
            $home = $this->teamFor($match->home_team_id, $match->home_team, $teams);
            $away = $this->teamFor($match->away_team_id, $match->away_team, $teams);

            $isFeatured = $this->shouldBeFeatured($match, $home, $away, $championsIds);

            if ((bool) $match->is_featured !== $isFeatured) {
                $match->update(['is_featured' => $isFeatured]);
                $changed++;
            }

            if ($isFeatured) {
                $this->promoteOpenQuestions($match);
            }
        }

        return $changed;
    }

    public function shouldBeFeatured(FootballMatch $match, ?Team $home = null, ?Team $away = null, array $championsIds = []): bool
    {
        if ($match->league === 'WC') {
            return true;
        }

        if ($home && $away && $home->is_featured && $away->is_featured) {
            return true;
        }

        if ($this->isClassicMatch($match, $home, $away)) {
            return true;
        }

        return $this->isChampionsKnockout($match, $championsIds);
    }

    /**
     * Preguntas predictivas aun abiertas del partido: 600 puntos y destacadas.
     * No toca los grupos del Mundial (puntos fijos de 300).
     */
    protected function promoteOpenQuestions(FootballMatch $match): void
    {
        $updated = Question::query()
            ->where('match_id', $match->id)
            ->where('type', 'predictive')
            ->where('available_until', '>', now())
            ->where(function ($query) {
                $query->where('points', '!=', self::FEATURED_QUESTION_POINTS)
                    ->orWhereNull('points')
                    ->orWhere('is_featured', false)
                    ->orWhereNull('is_featured');
            })
            ->whereDoesntHave('group', fn ($group) => $group->where('is_world_cup', true))
            ->update(['points' => self::FEATURED_QUESTION_POINTS, 'is_featured' => true]);

        if ($updated > 0) {
            Log::info('FeaturedMatchService: preguntas promovidas a destacadas', ['match_id' => $match->id, 'questions' => $updated]);
        }
    }

    protected function isClassicMatch(FootballMatch $match, ?Team $home, ?Team $away): bool
    {
        $homeNames = $this->comparableNames($match->home_team, $home);
        $awayNames = $this->comparableNames($match->away_team, $away);

        if ($homeNames === [] || $awayNames === []) {
            return false;
        }

        foreach ($this->classicMatches as $classic) {
            $a = $this->normalize($classic['home']);
            $b = $this->normalize($classic['away']);

            if ((in_array($a, $homeNames, true) && in_array($b, $awayNames, true))
                || (in_array($b, $homeNames, true) && in_array($a, $awayNames, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ronda eliminatoria de Champions (api-sports: "Round of 16", "Quarter-finals", "Semi-finals",
     * "Final", "Knockout Round Play-offs"). La fase de liga/grupos no cuenta.
     */
    protected function isChampionsKnockout(FootballMatch $match, array $championsIds): bool
    {
        $isChampions = $match->league === 'CL' || in_array($match->competition_id, $championsIds, false);

        if (! $isChampions) {
            return false;
        }

        $round = strtolower((string) ($match->stage ?: $match->group));

        if ($round === '' || preg_match('/league|group/', $round)) {
            return false;
        }

        return (bool) preg_match('/round of|quarter|semi|final|play-?off|knockout|1\/8|1\/4/', $round);
    }

    private function comparableNames(?string $matchName, ?Team $team): array
    {
        return collect([$matchName, $team?->name, $team?->api_name])
            ->filter()
            ->map(fn ($name) => $this->normalize($name))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * "Atletico de Madrid" == "Atlético Madrid", "Barcelona" == "FC Barcelona".
     */
    private function normalize(string $name): string
    {
        $simplified = preg_replace('/\bde\b/', ' ', TeamResolver::simplifyName($name));

        return preg_replace('/\s+/', '', (string) $simplified);
    }

    /**
     * Carga en 2 consultas los equipos de todos los partidos (por id y por nombre).
     *
     * @return array{byId: Collection, byName: Collection}
     */
    private function loadTeams(Collection $matches): array
    {
        $ids = $matches->pluck('home_team_id')->merge($matches->pluck('away_team_id'))->filter()->unique()->values();
        $names = $matches->pluck('home_team')->merge($matches->pluck('away_team'))->filter()->unique()->values();

        $byId = $ids->isEmpty() ? collect() : Team::whereIn('id', $ids)->get()->keyBy('id');
        $byName = $names->isEmpty() ? collect() : Team::whereIn('api_name', $names)->orWhereIn('name', $names)
            ->orderByDesc('is_featured')->orderBy('id')->get();

        return ['byId' => $byId, 'byName' => $byName];
    }

    private function teamFor(?int $teamId, ?string $teamName, array $teams): ?Team
    {
        if ($teamId && $teams['byId']->has($teamId)) {
            return $teams['byId']->get($teamId);
        }

        if (! $teamName) {
            return null;
        }

        return $teams['byName']->first(fn (Team $team) => $team->api_name === $teamName)
            ?? $teams['byName']->first(fn (Team $team) => $team->name === $teamName);
    }
}
