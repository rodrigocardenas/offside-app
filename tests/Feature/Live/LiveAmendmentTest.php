<?php

namespace Tests\Feature\Live;

use App\Models\LiveAnswer;
use App\Models\LiveQuestion;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Live\LiveGameService;
use App\Support\LiveQuestionBank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * C15 Enmienda 1 (T88): respuesta fijada, revelado automatico, "siguiente", throttle, comandos.
 */
class LiveAmendmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private LiveSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las vistas no dependen de que los assets esten compilados
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->session = LiveSession::create(['title' => 'Domingo', 'status' => 'live', 'started_at' => now()->subMinutes(5)]);
    }

    private function question(array $attributes = []): LiveQuestion
    {
        return $this->session->questions()->create(array_merge([
            'text' => 'Trivia', 'position' => 1, 'duration_s' => 15,
            'options' => LiveQuestion::optionsFromLabels(['A', 'B', 'C']),
        ], $attributes));
    }

    private function answer(User $user, LiveQuestion $question, string $key)
    {
        return $this->actingAs($user)->postJson(route('live.answer', [$this->session->code, $question]), ['option_key' => $key]);
    }

    private function state(User $user): array
    {
        Cache::flush();

        return $this->actingAs($user)->getJson(route('live.state', $this->session->code))->assertOk()->json();
    }

    // ---- correct_key / auto_reveal al preparar -----------------------------------------

    public function test_create_question_with_correct_key_defaults_auto_reveal(): void
    {
        $this->actingAs($this->admin);

        $this->postJson(route('admin.live.questions.store', $this->session), ['text' => 'T', 'options' => ['A', 'B', 'C'], 'correct_key' => 'B'])
            ->assertCreated()->assertJsonPath('question.correct_key', 'b')->assertJsonPath('question.auto_reveal', true);

        $this->postJson(route('admin.live.questions.store', $this->session), ['text' => 'T2', 'options' => ['A', 'B'], 'correct_key' => 'a', 'auto_reveal' => false])
            ->assertCreated()->assertJsonPath('question.auto_reveal', false);

        $this->postJson(route('admin.live.questions.store', $this->session), ['text' => 'Prediccion', 'options' => ['Si', 'No'], 'auto_reveal' => true])
            ->assertCreated()->assertJsonPath('question.correct_key', null)->assertJsonPath('question.auto_reveal', false);

        // Clave fuera de las opciones o invalida.
        $this->postJson(route('admin.live.questions.store', $this->session), ['text' => 'X', 'options' => ['A', 'B'], 'correct_key' => 'c'])
            ->assertStatus(422)->assertJsonValidationErrors('correct_key');
        $this->postJson(route('admin.live.questions.store', $this->session), ['text' => 'X', 'options' => ['A', 'B'], 'correct_key' => 'z'])
            ->assertStatus(422)->assertJsonValidationErrors('correct_key');
    }

    public function test_edit_question_correct_key(): void
    {
        $question = $this->question();
        $this->actingAs($this->admin);

        $this->putJson(route('admin.live.questions.update', [$this->session, $question]), ['text' => 'T', 'options' => ['A', 'B', 'C'], 'correct_key' => 'c'])
            ->assertOk()->assertJsonPath('question.correct_key', 'c')->assertJsonPath('question.auto_reveal', true);

        // Quitar opciones deja sin respuesta fijada una clave que ya no existe.
        $this->putJson(route('admin.live.questions.update', [$this->session, $question]), ['text' => 'T', 'options' => ['A', 'B']])
            ->assertOk()->assertJsonPath('question.correct_key', null)->assertJsonPath('question.auto_reveal', false);
    }

    public function test_fixed_correct_key_is_not_leaked_before_reveal(): void
    {
        $question = $this->question(['correct_key' => 'b', 'auto_reveal' => true]);
        app(LiveGameService::class)->open($this->session, $question);

        $player = $this->state(User::factory()->create());
        $this->assertNull($player['question']['correct_key']);
        $this->assertStringNotContainsString('auto_reveal', json_encode($player));

        $overlay = $this->getJson(route('live.overlay.state', [$this->session->code, 'key' => $this->session->overlay_key]))->json();
        $this->assertNull($overlay['question']['correct_key']);
    }

    // ---- Revelado automatico --------------------------------------------------------------

    public function test_auto_reveal_after_closes_at_plus_grace_scores_once(): void
    {
        $question = $this->question(['correct_key' => 'b', 'auto_reveal' => true]);
        app(LiveGameService::class)->open($this->session, $question);
        [$right, $wrong] = User::factory()->count(2)->create();
        $this->answer($right, $question, 'b')->assertCreated();
        $this->answer($wrong, $question, 'a')->assertCreated();

        // Dentro de la gracia aun no se revela.
        $this->travel(15500)->milliseconds();
        $this->assertSame('closed', $this->state($right)['question']['status']);
        $this->assertSame('open', $question->fresh()->status);

        $this->travel(1)->seconds();
        $state = $this->state($right);
        $this->assertSame('revealed', $state['question']['status']);
        $this->assertSame('b', $state['question']['correct_key']);
        $this->assertSame(150, $state['question']['my_points']); // respondio al instante
        $this->assertSame(1, $state['me']['rank']);
        $this->assertSame('revealed', $question->fresh()->status);

        // Idempotente: otra lectura (y cualquier peticion posterior) no vuelve a puntuar.
        LiveAnswer::where('user_id', $right->id)->update(['points' => 999]);
        $this->assertSame(0, app(LiveGameService::class)->autoRevealDue($this->session));
        $this->state($wrong);
        $this->assertSame(999, LiveAnswer::where('user_id', $right->id)->value('points'));
    }

    public function test_auto_reveal_from_overlay_and_control_state(): void
    {
        $q1 = $this->question(['correct_key' => 'a', 'auto_reveal' => true]);
        app(LiveGameService::class)->open($this->session, $q1);
        $this->travel(17)->seconds();
        Cache::flush();
        $this->getJson(route('live.overlay.state', [$this->session->code, 'key' => $this->session->overlay_key]))
            ->assertOk()->assertJsonPath('question.status', 'revealed')->assertJsonPath('question.correct_key', 'a');

        $q2 = $this->question(['position' => 2, 'correct_key' => 'c', 'auto_reveal' => true]);
        app(LiveGameService::class)->open($this->session, $q2);
        $this->travel(17)->seconds();
        $this->actingAs($this->admin)->getJson(route('admin.live.control-state', $this->session))
            ->assertOk()->assertJsonPath('question.status', 'revealed')->assertJsonPath('questions.1.status', 'revealed');
    }

    public function test_auto_reveal_also_reveals_an_earlier_question_closed_by_next(): void
    {
        $q1 = $this->question(['correct_key' => 'a', 'auto_reveal' => true]);
        $q2 = $this->question(['position' => 2]);
        app(LiveGameService::class)->open($this->session, $q1);
        $this->travel(3)->seconds();
        app(LiveGameService::class)->open($this->session, $q2); // cierra q1 antes de tiempo
        $this->travel(2)->seconds();

        $this->state(User::factory()->create());
        $this->assertSame('revealed', $q1->fresh()->status);
        $this->assertSame('open', $q2->fresh()->status);
    }

    public function test_no_auto_reveal_without_correct_key_or_when_disabled(): void
    {
        $prediction = $this->question();
        $manual = $this->question(['position' => 2, 'correct_key' => 'a', 'auto_reveal' => false]);
        app(LiveGameService::class)->open($this->session, $prediction);
        $this->travel(20)->seconds();
        app(LiveGameService::class)->open($this->session, $manual);
        $this->travel(20)->seconds();

        $this->state(User::factory()->create());
        $this->assertNotSame('revealed', $prediction->fresh()->status);
        $this->assertNotSame('revealed', $manual->fresh()->status);
        $this->assertSame('closed', $this->state(User::factory()->create())['question']['status']);
    }

    public function test_auto_reveal_is_atomic_under_concurrent_calls(): void
    {
        $question = $this->question(['correct_key' => 'b', 'auto_reveal' => true]);
        app(LiveGameService::class)->open($this->session, $question);
        $this->answer(User::factory()->create(), $question, 'b');
        $this->travel(20)->seconds();

        // Muchas llamadas seguidas (en produccion, peticiones concurrentes): solo una revela.
        $total = 0;
        foreach (range(1, 20) as $i) {
            $total += app(LiveGameService::class)->autoRevealDue($this->session);
        }
        $this->assertSame(1, $total);

        // Y si dos workers leyeron la pregunta como candidata a la vez, el segundo la ve revelada
        // tras el FOR UPDATE: simulado dejando el status ya revealed.
        $this->assertFalse($question->fresh()->isDueForAutoReveal());
    }

    public function test_auto_reveal_query_cost_stays_low(): void
    {
        $question = $this->question(['correct_key' => 'b', 'auto_reveal' => true]);
        app(LiveGameService::class)->open($this->session, $question);
        $me = User::factory()->create();
        $this->answer($me, $question, 'b');
        $this->state($me); // calienta

        $this->actingAs($me);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(route('live.state', $this->session->code))->assertOk(); // cache caliente
        $warm = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(4, $warm);
    }

    // ---- Siguiente ---------------------------------------------------------------------

    public function test_next_opens_pending_questions_in_order(): void
    {
        $third = $this->question(['position' => 3, 'text' => 'Tercera']);
        $first = $this->question(['position' => 1, 'text' => 'Primera']);
        $second = $this->question(['position' => 2, 'text' => 'Segunda']);
        $this->actingAs($this->admin);

        $this->postJson(route('admin.live.next', $this->session))->assertOk()
            ->assertJsonPath('question.id', $first->id)->assertJsonPath('question.status', 'open');

        $this->postJson(route('admin.live.next', $this->session))->assertOk()->assertJsonPath('question.id', $second->id);
        $this->assertSame('closed', $first->fresh()->status);

        $this->postJson(route('admin.live.next', $this->session))->assertOk()->assertJsonPath('question.id', $third->id);
        $this->postJson(route('admin.live.next', $this->session))->assertStatus(422)->assertJsonPath('error', 'no_pending');
    }

    public function test_next_requires_live_session_and_admin(): void
    {
        $this->question();
        $this->session->update(['status' => 'draft']);

        $this->actingAs($this->admin)->postJson(route('admin.live.next', $this->session))
            ->assertStatus(422)->assertJsonPath('error', 'session_not_live');
        $this->actingAs(User::factory()->create())->postJson(route('admin.live.next', $this->session))->assertForbidden();
    }

    // ---- Throttle y textos ------------------------------------------------------------

    public function test_join_throttle_is_30_per_minute(): void
    {
        foreach (range(1, 30) as $i) {
            $this->post(route('live.join', $this->session->code), ['name' => ''])->assertStatus(302);
        }
        $this->post(route('live.join', $this->session->code), ['name' => ''])->assertStatus(429);
    }

    public function test_no_prize_wording_in_player_texts(): void
    {
        foreach (['es', 'en'] as $lang) {
            $texts = json_encode(trans('controllers.live', [], $lang), JSON_UNESCAPED_UNICODE);
            $this->assertDoesNotMatchRegularExpression('/premio|ganar|ganad|ganador|prize|win/i', $texts);
        }
        foreach (['live/show', 'live/none', 'live/overlay'] as $view) {
            // Los comentarios Blade ({{-- --}}) no llegan al jugador: se ignoran.
            $visible = preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents(resource_path("views/{$view}.blade.php")));
            $this->assertDoesNotMatchRegularExpression('/premio|ganar|ganad|prize/i', $visible);
        }
    }

    // ---- Comandos ------------------------------------------------------------------

    public function test_live_demo_creates_the_twelve_questions(): void
    {
        $this->artisan('live:demo')->assertSuccessful();

        $session = LiveSession::latest('id')->first();
        $questions = $session->questions()->get();
        $this->assertCount(12, $questions);
        $this->assertSame(range(1, 12), $questions->pluck('position')->all());

        $trivia = $questions->take(7);
        $this->assertTrue($trivia->every(fn ($q) => $q->correct_key !== null && $q->auto_reveal && $q->duration_s === 15 && $q->hasOption($q->correct_key)));
        $this->assertSame(['b', 'a', 'c', 'c', 'b', 'b', 'a'], $trivia->pluck('correct_key')->all());
        $this->assertSame('Argentina', $trivia[0]->options[1]['label']);

        $prediction = $questions->slice(7);
        $this->assertTrue($prediction->every(fn ($q) => $q->correct_key === null && ! $q->auto_reveal && $q->duration_s === 25));
    }

    public function test_seed_questions_command_is_idempotent(): void
    {
        $this->session->questions()->create(['text' => 'Mia propia', 'position' => 1, 'options' => LiveQuestion::optionsFromLabels(['x', 'y'])]);

        $this->artisan('live:seed-questions', ['code' => strtolower($this->session->code)])->assertSuccessful();
        $this->assertSame(13, $this->session->questions()->count());
        $this->assertSame(2, $this->session->questions()->where('text', LiveQuestionBank::live13Dec()[0]['text'])->value('position'));

        $this->artisan('live:seed-questions', ['code' => $this->session->code])->assertSuccessful();
        $this->assertSame(13, $this->session->questions()->count());

        $this->artisan('live:seed-questions', ['code' => 'ZZZZZZ'])->assertFailed();
        $this->session->update(['status' => 'ended']);
        $this->artisan('live:seed-questions', ['code' => $this->session->code])->assertFailed();
    }
}
