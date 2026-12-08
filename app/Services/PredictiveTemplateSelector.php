<?php

namespace App\Services;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\TemplateQuestion;
use Illuminate\Support\Collection;

/**
 * T45: elige la plantilla predictiva para cada partido de un lote de un grupo.
 *
 * - Solo plantillas predictivas activas.
 * - La menos usada en el grupo en los ultimos N dias (config questions.rotation_window_days).
 * - Nunca repite plantilla en el mismo partido del grupo; dentro del lote solo repite si ya se usaron todas.
 * - En partidos destacados la plantilla de resultado (#44) cuenta la mitad de usos.
 * - Desempate aleatorio, o determinista si config questions.rotation_seed tiene valor.
 */
class PredictiveTemplateSelector
{
    private Collection $templates;

    /** @var array<int, int> template_id => usos en la ventana */
    private array $usage = [];

    /** @var array<int, true> */
    private array $batchUsed = [];

    private Group $group;

    public function startBatch(Group $group): self
    {
        $this->group = $group;
        $this->batchUsed = [];

        $this->templates = TemplateQuestion::query()
            ->where('type', 'predictive')
            ->active()
            ->orderBy('id')
            ->get();

        $this->usage = Question::query()
            ->where('group_id', $group->id)
            ->whereNotNull('template_question_id')
            ->where('created_at', '>=', now()->subDays((int) config('questions.rotation_window_days', 30)))
            ->selectRaw('template_question_id, COUNT(*) as uses')
            ->groupBy('template_question_id')
            ->pluck('uses', 'template_question_id')
            ->map(fn ($uses) => (int) $uses)
            ->all();

        return $this;
    }

    public function pick(FootballMatch $match): ?TemplateQuestion
    {
        $usedForMatch = Question::query()
            ->where('group_id', $this->group->id)
            ->where('match_id', $match->id)
            ->whereNotNull('template_question_id')
            ->pluck('template_question_id')
            ->flip()
            ->all();

        $available = $this->templates->reject(fn (TemplateQuestion $t) => isset($usedForMatch[$t->id]));
        $fresh = $available->reject(fn (TemplateQuestion $t) => isset($this->batchUsed[$t->id]));
        $candidates = $fresh->isNotEmpty() ? $fresh : $available;

        if ($candidates->isEmpty()) {
            return null;
        }

        $featuredTemplateId = (int) config('questions.featured_match_template_id', 44);
        $score = function (TemplateQuestion $t) use ($match, $featuredTemplateId): float {
            $uses = (float) ($this->usage[$t->id] ?? 0);

            return ($match->is_featured && $t->id === $featuredTemplateId) ? $uses / 2 : $uses;
        };

        $best = $candidates->min($score);
        $ties = $candidates->filter(fn (TemplateQuestion $t) => $score($t) === $best)->values();

        return $this->breakTie($ties, $match);
    }

    public function markUsed(TemplateQuestion $template): void
    {
        $this->batchUsed[$template->id] = true;
        $this->usage[$template->id] = ($this->usage[$template->id] ?? 0) + 1;
    }

    private function breakTie(Collection $ties, FootballMatch $match): TemplateQuestion
    {
        if ($ties->count() === 1) {
            return $ties->first();
        }

        $seed = config('questions.rotation_seed');

        if ($seed === null) {
            return $ties->random();
        }

        return $ties->sortBy(fn (TemplateQuestion $t) => crc32("{$seed}|{$this->group->id}|{$match->id}|{$t->id}"))->first();
    }
}
