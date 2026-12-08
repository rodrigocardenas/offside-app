<?php

namespace Tests\Feature\Questions;

use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\Team;
use App\Models\TemplateQuestion;
use App\Services\PredictiveTemplateSelector;
use App\Traits\HandlesQuestions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T45: rotacion de plantillas predictivas y auditoria (questions:audit-templates).
 */
class TemplateRotationTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        config(['questions.rotation_seed' => 1234]);
        $this->group = Group::factory()->create();
    }

    private function templates(int $active, int $inactive = 0): array
    {
        $make = fn (int $i, bool $isActive) => TemplateQuestion::create([
            'type' => 'predictive',
            'text' => "Pregunta de prueba {$i} sobre {{home_team}}?",
            'options' => [['text' => '{{home_team}}', 'is_correct' => false], ['text' => '{{away_team}}', 'is_correct' => false]],
            'is_featured' => $i === 1,
            'is_active' => $isActive,
        ]);

        $created = ['active' => [], 'inactive' => []];
        for ($i = 1; $i <= $active; $i++) {
            $created['active'][] = $make($i, true)->id;
        }
        for ($i = 1; $i <= $inactive; $i++) {
            $created['inactive'][] = $make(100 + $i, false)->id;
        }

        return $created;
    }

    private function createMatches(int $count): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $home = Team::create(['name' => "Home {$i}", 'api_name' => "Home {$i}", 'external_id' => "h{$i}", 'is_featured' => true]);
            $away = Team::create(['name' => "Away {$i}", 'api_name' => "Away {$i}", 'external_id' => "a{$i}"]);
            $ids[] = FootballMatch::create([
                'home_team' => $home->api_name, 'away_team' => $away->api_name,
                'date' => now()->addDays($i), 'status' => 'Not Started', 'league' => 'PD',
            ])->id;
        }

        return $ids;
    }

    private function fill(): \Illuminate\Support\Collection
    {
        $filler = new class
        {
            use HandlesQuestions;
        };

        return $filler->fillGroupPredictiveQuestions($this->group);
    }

    /**
     * Cierra las preguntas del grupo y las saca de la ventana de 24 h, para que la siguiente ronda cree nuevas.
     */
    private function closeRound(): void
    {
        Question::where('group_id', $this->group->id)->update([
            'available_until' => now()->subHour(),
            'created_at' => now()->subDays(2),
        ]);
    }

    private function usedTemplateIds(): array
    {
        return Question::where('group_id', $this->group->id)->pluck('template_question_id')->all();
    }

    public function test_rounds_use_different_templates_until_all_active_ones_are_used_and_never_inactive_ones(): void
    {
        $templates = $this->templates(10, 3);
        $this->createMatches(5);

        $this->fill();
        $round1 = $this->usedTemplateIds();
        $this->assertCount(5, $round1);
        $this->assertCount(5, array_unique($round1), 'no repeats inside a batch');

        $this->closeRound();
        $this->fill();
        $round2 = array_values(array_diff_key($this->usedTemplateIds(), array_flip(array_keys($round1))));
        $this->assertCount(5, $round2);
        $this->assertSame([], array_intersect($round1, $round2), 'second round uses the least used templates');

        $all = $this->usedTemplateIds();
        $this->assertEqualsCanonicalizing($templates['active'], array_unique($all), 'all 10 active templates used');

        $this->closeRound();
        $this->fill();
        $this->closeRound();
        $this->fill();

        $all = $this->usedTemplateIds();
        $this->assertCount(20, $all);
        $this->assertSame([], array_intersect($templates['inactive'], $all), 'inactive templates are never used');

        // Nunca la misma plantilla dos veces en el mismo partido del grupo.
        $pairs = Question::where('group_id', $this->group->id)->get()->map(fn ($q) => "{$q->match_id}-{$q->template_question_id}");
        $this->assertSame($pairs->count(), $pairs->unique()->count());

        // Uso equilibrado: 20 preguntas / 10 plantillas (eleccion voraz: como mucho 1 de desvio).
        $counts = array_count_values($all);
        $this->assertCount(10, $counts);
        $this->assertLessThanOrEqual(1, max($counts) - 2);
        $this->assertGreaterThanOrEqual(1, min($counts));
    }

    public function test_selection_is_deterministic_with_a_seed(): void
    {
        $this->templates(6);
        $matchIds = $this->createMatches(3);
        $matches = FootballMatch::whereIn('id', $matchIds)->orderBy('id')->get();

        $pick = function () use ($matches) {
            $selector = app(PredictiveTemplateSelector::class)->startBatch($this->group);

            return $matches->map(function ($match) use ($selector) {
                $template = $selector->pick($match);
                $selector->markUsed($template);

                return $template->id;
            })->all();
        };

        $this->assertSame($pick(), $pick());
    }

    public function test_result_template_weighs_more_in_featured_matches(): void
    {
        $result = TemplateQuestion::create(['type' => 'predictive', 'text' => '¿Cuál será el resultado del partido?', 'options' => [['text' => 'Empate']], 'is_active' => true]);
        $other = TemplateQuestion::create(['type' => 'predictive', 'text' => '¿Cuál equipo tendrá más posesión?', 'options' => [['text' => '{{home_team}}']], 'is_active' => true]);
        config(['questions.featured_match_template_id' => $result->id]);

        [$pastId, $featuredId, $normalId] = $this->createMatches(3);
        // Historial: la de resultado se uso 2 veces, la otra 1.
        foreach ([[$result->id, 2], [$other->id, 1]] as [$templateId, $times]) {
            for ($i = 0; $i < $times; $i++) {
                Question::withoutEvents(fn () => Question::create(['title' => 'old', 'type' => 'predictive', 'group_id' => $this->group->id, 'match_id' => $pastId, 'template_question_id' => $templateId, 'points' => 300, 'available_until' => now()->subDay()]));
            }
        }

        $featured = FootballMatch::find($featuredId);
        $featured->is_featured = true;
        $normal = FootballMatch::find($normalId);

        $selector = app(PredictiveTemplateSelector::class)->startBatch($this->group);
        $this->assertSame($other->id, $selector->pick($normal)->id, 'normal match: least used wins');

        Question::withoutEvents(fn () => Question::where('template_question_id', $other->id)->first()->replicate()->save()); // other = 2 usos, result = 2
        $selector = app(PredictiveTemplateSelector::class)->startBatch($this->group);
        $this->assertSame($result->id, $selector->pick($featured)->id, 'featured match: result template counts half (1 < 2)');
    }

    public function test_audit_report_writes_nothing_and_apply_only_deactivates(): void
    {
        $options = [['text' => '{{home_team}}'], ['text' => '{{away_team}}'], ['text' => 'Ninguno']];
        $result = TemplateQuestion::create(['type' => 'predictive', 'text' => '¿Cuál será el resultado del partido?', 'options' => $options]);
        $duplicate = TemplateQuestion::create(['type' => 'predictive', 'text' => '¿Cuál será el resultado del partido? ', 'options' => $options]);
        $freeKick = TemplateQuestion::create(['type' => 'predictive', 'text' => '¿Cuál equipo anotará un gol de tiro libre?', 'options' => $options]);
        $corner = TemplateQuestion::create(['type' => 'predictive', 'text' => '¿Cuál equipo anotará un gol de córner?', 'options' => $options]);
        $late = TemplateQuestion::create(['type' => 'predictive', 'text' => '¿Habrá gol en los últimos 15 minutos del partido?', 'options' => $options]);
        $social = TemplateQuestion::create(['type' => 'social', 'text' => '¿Quién llega tarde siempre?', 'options' => []]);

        $before = TemplateQuestion::orderBy('id')->get()->toArray();

        $this->artisan('questions:audit-templates')
            ->expectsOutputToContain('Modo informe')
            ->expectsOutputToContain('A desactivar: 3')
            ->assertExitCode(0);

        $this->assertSame($before, TemplateQuestion::orderBy('id')->get()->toArray());

        $this->artisan('questions:audit-templates', ['--apply' => true])->assertExitCode(0);

        $this->assertTrue($result->fresh()->is_active, 'the oldest of the duplicates is kept');
        $this->assertFalse($duplicate->fresh()->is_active);
        $this->assertFalse($freeKick->fresh()->is_active);
        $this->assertFalse($corner->fresh()->is_active);
        $this->assertTrue($late->fresh()->is_active);
        $this->assertTrue($social->fresh()->is_active, 'social templates are not audited');
        $this->assertSame(6, TemplateQuestion::count(), 'nothing is deleted');
    }
}
