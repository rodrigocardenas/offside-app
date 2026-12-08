<?php

namespace App\Console\Commands;

use App\Models\Question;
use App\Models\TemplateQuestion;
use App\Services\QuestionEvaluationService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * T45: informe de plantillas predictivas (usos, duplicados, evaluador, verificable).
 * Con --apply desactiva (is_active = false) los duplicados por texto, conservando el mas antiguo,
 * y las no verificables con api-sports. No borra nada.
 */
class AuditQuestionTemplates extends Command
{
    protected $signature = 'questions:audit-templates {--apply : Desactivar duplicados y plantillas no verificables}';

    protected $description = 'Informe de plantillas predictivas: usos, duplicados, evaluador y si es verificable';

    public function handle(QuestionEvaluationService $evaluator): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Modo --apply: solo se desactivan plantillas (no se borra nada).' : 'Modo informe: no se escribe nada.');

        $templates = TemplateQuestion::where('type', 'predictive')->orderBy('id')->get();

        $usage = Question::whereIn('template_question_id', $templates->pluck('id'))
            ->selectRaw('template_question_id, COUNT(*) as uses, SUM(created_at >= ?) as recent', [now()->subDays((int) config('questions.rotation_window_days', 30))])
            ->groupBy('template_question_id')
            ->get()
            ->keyBy('template_question_id');

        $duplicateOf = $this->duplicates($templates);
        $rows = [];
        $toDeactivate = [];

        foreach ($templates as $template) {
            $route = $evaluator->resolveEvaluator((string) $template->text);
            $verifiable = $evaluator->isVerifiableText((string) $template->text);
            $original = $duplicateOf[$template->id] ?? null;

            $reasons = array_filter([
                $original ? "duplicada de #{$original}" : null,
                $verifiable ? null : 'no verificable',
            ]);

            if ($reasons !== [] && $template->is_active !== false) {
                $toDeactivate[$template->id] = implode(', ', $reasons);
            }

            $rows[] = [
                $template->id,
                Str::limit((string) $template->text, 60),
                $template->is_active === false ? 'no' : 'si',
                (int) ($usage[$template->id]->uses ?? 0),
                (int) ($usage[$template->id]->recent ?? 0),
                $original ? "#{$original}" : '-',
                $route,
                $verifiable ? 'si' : 'NO',
            ];
        }

        $this->table(['id', 'texto', 'activa', 'usos', 'usos 30d', 'duplicada de', 'evaluador', 'verificable'], $rows);

        $this->newLine();
        $this->info('A desactivar: '.count($toDeactivate));
        foreach ($toDeactivate as $id => $reason) {
            $this->line("  #{$id}: {$reason}");
        }

        if ($apply && $toDeactivate !== []) {
            TemplateQuestion::whereIn('id', array_keys($toDeactivate))->update(['is_active' => false]);
            Log::info('questions:audit-templates --apply: plantillas desactivadas', $toDeactivate);
            $this->info('Desactivadas: '.count($toDeactivate));
        }

        return Command::SUCCESS;
    }

    /**
     * @return array<int, int> template_id => id de la plantilla mas antigua con el mismo texto
     */
    private function duplicates(Collection $templates): array
    {
        $result = [];

        foreach ($templates->groupBy(fn (TemplateQuestion $t) => $this->normalize((string) $t->text)) as $group) {
            $oldest = $group->sortBy('id')->first();

            foreach ($group as $template) {
                if ($template->id !== $oldest->id) {
                    $result[$template->id] = $oldest->id;
                }
            }
        }

        return $result;
    }

    private function normalize(string $text): string
    {
        $text = mb_strtolower(Str::ascii($text));
        $text = preg_replace('/\{\{\s*(\w+)\s*\}\}/', '{{$1}}', $text);
        $text = preg_replace('/[^a-z0-9{}\s]/', '', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }
}
