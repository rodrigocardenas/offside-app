<?php

namespace Tests\Feature;

use App\Http\Controllers\MatchActionController;
use App\Models\LiveSession;
use App\Models\User;
use App\Support\LiveQuestionBank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T108: "penal" (no "penalti") en los textos visibles que salen del backend. */
class PenalWordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_match_actions_use_penal(): void
    {
        $method = new \ReflectionMethod(MatchActionController::class, 'getDemoActions');
        $method->setAccessible(true);
        $json = json_encode($method->invoke(new MatchActionController), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsStringIgnoringCase('penalti', $json);
        $this->assertStringContainsString('Gol de penal', $json);
        $this->assertStringContainsString('Penal pitado', $json);
        $this->assertStringContainsString('Penal no convertido', $json);
    }

    public function test_live_question_bank_uses_penal_and_does_not_duplicate_legacy_text(): void
    {
        $session = LiveSession::create([
            'title' => 'Live', 'code' => 'ABC123', 'status' => 'draft', 'overlay_key' => 'k',
            'created_by' => User::factory()->create()->id,
        ]);

        $first = LiveQuestionBank::seed($session);
        $texts = $session->questions()->pluck('text');
        $this->assertTrue($texts->contains('¿Habrá penal en el partido?'));
        $this->assertFalse($texts->contains(fn ($t) => stripos($t, 'penalti') !== false));

        // Una sesion sembrada antes con el texto antiguo no recibe un duplicado
        $session->questions()->where('text', '¿Habrá penal en el partido?')->update(['text' => '¿Habrá penalti en el partido?']);
        $second = LiveQuestionBank::seed($session);

        $this->assertSame(0, $second['created']);
        $this->assertSame($first['created'], $second['skipped']);
    }

    public function test_verifier_understands_both_spellings(): void
    {
        $service = app(\App\Services\QuestionEvaluationService::class);
        $method = new \ReflectionMethod($service, 'isQuestionAbout');
        $method->setAccessible(true);

        foreach (['¿Habrá un penal fallado?', '¿Habrá un penalti fallado?'] as $text) {
            $this->assertTrue($method->invoke($service, mb_strtolower($text), 'penal fallado|penalti fallado'));
        }
    }
}
