<?php

namespace Tests\Feature\Live;

use App\Models\LiveAnswer;
use App\Models\LiveQuestion;
use App\Models\LiveSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C15 (T85): panel admin del Desafio en vivo.
 */
class AdminLiveTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las vistas no dependen de que los assets esten compilados
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    private function sessionWithQuestions(int $count = 2): LiveSession
    {
        $session = LiveSession::create(['title' => 'Directo']);
        foreach (range(1, $count) as $i) {
            $session->questions()->create([
                'position' => $i, 'text' => "Pregunta {$i}", 'duration_s' => 20,
                'options' => LiveQuestion::optionsFromLabels(['Si', 'No']),
            ]);
        }

        return $session;
    }

    public function test_only_admins(): void
    {
        $session = $this->sessionWithQuestions();
        $question = $session->questions()->first();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.live.index'))->assertForbidden();
        $this->actingAs($user)->postJson(route('admin.live.start', $session))->assertForbidden();
        $this->actingAs($user)->postJson(route('admin.live.questions.open', [$session, $question]))->assertForbidden();
        $this->actingAs($user)->getJson(route('admin.live.winners', $session))->assertForbidden();
        $this->actingAs($user)->getJson(route('admin.live.control-state', $session))->assertForbidden();
        $this->assertSame('draft', $session->fresh()->status);
    }

    public function test_crud_sessions_and_questions(): void
    {
        $this->actingAs($this->admin);
        $this->get(route('admin.live.index'))->assertOk()->assertViewHas('sessions');
        $this->get(route('admin.live.create'))->assertOk()->assertViewHas(['session', 'communityPosts']);

        $this->post(route('admin.live.store'), ['title' => 'Domingo', 'starts_at' => now()->addDays(3)->toDateTimeString()])->assertRedirect();
        $session = LiveSession::firstOrFail();
        $this->assertSame($this->admin->id, $session->created_by);
        $this->get(route('admin.live.edit', $session))->assertOk()
            ->assertViewHas(['session', 'questions', 'communityPosts', 'overlayUrl', 'playerUrl', 'controlStateUrl', 'winnersUrl']);

        $this->postJson(route('admin.live.questions.store', $session), ['text' => 'Q', 'options' => ['A', 'B', ' ', 'C'], 'duration_s' => 15])
            ->assertCreated()
            ->assertJsonPath('question.options', [['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => 'B'], ['key' => 'c', 'label' => 'C']])
            ->assertJsonPath('question.position', 1);

        $this->postJson(route('admin.live.questions.store', $session), ['text' => 'Q', 'options' => ['solo uno']])->assertStatus(422)->assertJsonValidationErrors('options');
        $this->postJson(route('admin.live.questions.store', $session), ['text' => str_repeat('a', 141), 'options' => ['a', 'b', 'c', 'd', 'e'], 'duration_s' => 200])
            ->assertStatus(422)->assertJsonValidationErrors(['text', 'options', 'duration_s']);

        $question = $session->questions()->first();
        $this->putJson(route('admin.live.questions.update', [$session, $question]), ['text' => 'Editada', 'options' => ['X', 'Y']])->assertOk();
        $this->assertSame('Editada', $question->fresh()->text);

        $this->deleteJson(route('admin.live.questions.destroy', [$session, $question]))->assertOk();
        $this->deleteJson(route('admin.live.destroy', $session))->assertOk();
        $this->assertDatabaseCount('live_sessions', 0);
    }

    public function test_question_of_another_session_is_404(): void
    {
        $a = $this->sessionWithQuestions();
        $b = $this->sessionWithQuestions();

        $this->actingAs($this->admin)->postJson(route('admin.live.questions.open', [$a, $b->questions()->first()]))->assertNotFound();
    }

    public function test_full_live_flow(): void
    {
        $session = $this->sessionWithQuestions();
        [$q1, $q2] = $session->questions()->get()->all();
        $this->actingAs($this->admin);

        $this->postJson(route('admin.live.questions.open', [$session, $q1]))->assertStatus(422)->assertJsonPath('error', 'session_not_live');

        $this->postJson(route('admin.live.start', $session))->assertOk()->assertJsonPath('session.status', 'live');
        $this->assertNotNull($session->fresh()->started_at);

        $this->postJson(route('admin.live.questions.open', [$session, $q1]))->assertOk()
            ->assertJsonPath('question.id', $q1->id)->assertJsonPath('question.status', 'open');

        $player = User::factory()->create();
        $this->actingAs($player)->postJson(route('live.answer', [$session->code, $q1]), ['option_key' => 'a'])->assertCreated();

        $this->actingAs($this->admin);
        $control = $this->getJson(route('admin.live.control-state', $session))->assertOk()
            ->assertJsonPath('counts', ['a' => 1, 'b' => 0])
            ->assertJsonPath('questions.0.answers_count', 1)
            ->assertJsonPath('questions.1.status', 'pending');
        $this->assertStringContainsString($session->overlay_key, $control->json('session.overlay_url'));

        // Abrir otra cierra la abierta.
        $this->postJson(route('admin.live.questions.open', [$session, $q2]))->assertOk();
        $this->assertSame('closed', $q1->fresh()->status);
        $this->postJson(route('admin.live.questions.open', [$session, $q1]))->assertStatus(422)->assertJsonPath('error', 'not_pending');

        $this->postJson(route('admin.live.questions.close', [$session, $q2]))->assertOk();
        $this->postJson(route('admin.live.questions.close', [$session, $q2]))->assertStatus(422)->assertJsonPath('error', 'not_open');

        $this->postJson(route('admin.live.questions.reveal', [$session, $q1]), ['correct_key' => 'x'])->assertStatus(422)->assertJsonPath('error', 'invalid_option');
        $this->postJson(route('admin.live.questions.reveal', [$session, $q1]), ['correct_key' => 'a'])->assertOk();
        $this->assertGreaterThanOrEqual(100, LiveAnswer::first()->points);

        // Ya no se editan preguntas jugadas ni se borra una sesion en directo.
        $this->putJson(route('admin.live.questions.update', [$session, $q1]), ['text' => 'X', 'options' => ['a', 'b']])->assertStatus(422);
        $this->deleteJson(route('admin.live.destroy', $session))->assertStatus(422)->assertJsonPath('error', 'not_draft');

        $this->postJson(route('admin.live.end', $session))->assertOk()->assertJsonPath('session.status', 'ended');
        $this->postJson(route('admin.live.start', $session))->assertStatus(422)->assertJsonPath('error', 'session_ended');
    }

    public function test_winners(): void
    {
        $session = $this->sessionWithQuestions(1);
        $session->update(['status' => 'live', 'started_at' => now()->subHour()]);
        $question = $session->questions()->first();
        $question->update(['status' => 'open', 'opened_at' => now(), 'closes_at' => now()->addSeconds(20)]);

        $veteran = User::factory()->create(['name' => 'Veterano', 'google_email' => 'vet@gmail.com', 'created_at' => now()->subYear()]);
        $newbie = User::factory()->create(['name' => 'Nuevo', 'created_at' => now()->subMinutes(5)]);
        $this->actingAs($veteran)->postJson(route('live.answer', [$session->code, $question]), ['option_key' => 'a'])->assertCreated();
        $this->actingAs($newbie)->postJson(route('live.answer', [$session->code, $question]), ['option_key' => 'b'])->assertCreated();

        $this->actingAs($this->admin)->postJson(route('admin.live.questions.reveal', [$session, $question]), ['correct_key' => 'a'])->assertOk();

        $winners = $this->getJson(route('admin.live.winners', $session))->assertOk()->json('winners');
        $this->assertCount(2, $winners);
        $this->assertSame(['rank', 'user_id', 'name', 'unique_id', 'points', 'correct', 'google_email', 'account_created_at', 'created_during_session'], array_keys($winners[0]));
        $this->assertSame('Veterano', $winners[0]['name']);
        $this->assertSame($veteran->unique_id, $winners[0]['unique_id']);
        $this->assertSame(1, $winners[0]['correct']);
        $this->assertSame('vet@gmail.com', $winners[0]['google_email']);
        $this->assertFalse($winners[0]['created_during_session']);
        $this->assertTrue($winners[1]['created_during_session']);
        $this->assertSame(0, $winners[1]['points']);
    }

    public function test_live_demo_command(): void
    {
        $this->artisan('live:demo')->assertSuccessful();

        $session = LiveSession::firstOrFail();
        $this->assertSame('draft', $session->status);
        $this->assertSame(12, $session->questions()->count()); // C15 Enmienda 1: preguntas del 13 dic
        $this->assertTrue($session->questions()->get()->every(fn ($q) => count($q->options) >= 2 && count($q->options) <= 4));
    }
}
