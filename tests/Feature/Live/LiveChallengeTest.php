<?php

namespace Tests\Feature\Live;

use App\Models\LiveAnswer;
use App\Models\LiveQuestion;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Live\LiveGameService;
use App\Services\UserDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * C15 (T85): Desafio en vivo, jugador + overlay + puntuacion.
 */
class LiveChallengeTest extends TestCase
{
    use RefreshDatabase;

    private LiveSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las vistas no dependen de que los assets esten compilados
        $this->session = LiveSession::create(['title' => 'Directo domingo', 'status' => 'live', 'started_at' => now()->subMinutes(10)]);
    }

    private function question(array $attributes = []): LiveQuestion
    {
        return $this->session->questions()->create(array_merge([
            'text' => '¿Quién gana?',
            'options' => LiveQuestion::optionsFromLabels(['Uno', 'Dos', 'Tres']),
            'duration_s' => 20,
            'position' => 1,
        ], $attributes));
    }

    private function open(LiveQuestion $question): LiveQuestion
    {
        app(LiveGameService::class)->open($this->session, $question);

        return $question->fresh();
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

    // ---- Entrada --------------------------------------------------------------------------

    public function test_code_format_and_overlay_key(): void
    {
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', $this->session->code);
        $this->assertSame(40, strlen($this->session->overlay_key));
        $this->assertArrayNotHasKey('overlay_key', $this->session->toArray());
    }

    public function test_live_index_redirects_or_shows_none(): void
    {
        $this->get('/live')->assertRedirect(route('live.show', $this->session->code));

        $this->session->update(['status' => 'ended']);
        $next = LiveSession::create(['title' => 'Proximo', 'starts_at' => now()->addDay()]);
        LiveSession::create(['title' => 'Pasado', 'starts_at' => now()->subDay()]);
        $this->get('/live')->assertRedirect(route('live.show', $next->code));

        $next->update(['starts_at' => now()->subHour()]);
        $this->get('/live')->assertOk()->assertViewIs('live.none')->assertViewHas('communityUrl');
    }

    public function test_live_index_without_sessions_passes_next_community_live(): void
    {
        LiveSession::query()->delete();

        // Sin directos anunciados: nextLive null.
        $this->get('/live')->assertOk()->assertViewIs('live.none')->assertViewHas('nextLive', null);

        $base = ['type' => 'live', 'title' => 'Directo', 'status' => 'published', 'published_at' => now()->subDay()];
        \App\Models\CommunityPost::create($base + ['title' => 'Pasado', 'live_starts_at' => now()->subHour()]);
        \App\Models\CommunityPost::create(['status' => 'draft'] + $base + ['title' => 'Borrador', 'live_starts_at' => now()->addHour()]);
        \App\Models\CommunityPost::create(['type' => 'clip'] + $base + ['title' => 'Clip', 'live_starts_at' => now()->addHour(), 'embed_url' => 'https://youtu.be/dQw4w9WgXcQ']);
        \App\Models\CommunityPost::create($base + ['title' => 'Mas tarde', 'live_starts_at' => now()->addDays(3)]);
        $soonest = \App\Models\CommunityPost::create($base + ['title' => 'Domingo', 'live_starts_at' => now()->addDay()]);

        $this->get('/live')->assertOk()->assertViewIs('live.none')
            ->assertViewHas('nextLive', fn ($post) => $post?->id === $soonest->id)
            ->assertViewHas('communityUrl', url('/community'));

        // Con una sesion draft futura sigue redirigiendo a ella.
        $draft = LiveSession::create(['title' => 'Ensayo', 'starts_at' => now()->addHours(2)]);
        $this->get('/live')->assertRedirect(route('live.show', $draft->code));
    }

    public function test_show_works_without_login_and_404_for_unknown_codes(): void
    {
        $this->get(route('live.show', $this->session->code))->assertOk()->assertViewIs('live.show')->assertViewHas('user', null);
        $this->get(route('live.show', strtolower($this->session->code)))->assertOk();
        $this->get('/live/ZZZZZZ')->assertNotFound();
        $this->get('/live/bad')->assertNotFound();
    }

    public function test_join_creates_account_and_logs_in(): void
    {
        $this->post(route('live.join', $this->session->code), ['name' => 'Espectador1'])
            ->assertRedirect(route('live.show', $this->session->code));

        $this->assertAuthenticated();
        $this->assertSame('Espectador1', auth()->user()->name);
        $this->assertDatabaseHas('user_devices', ['user_id' => auth()->id()]);
    }

    public function test_join_applies_name_login_rules(): void
    {
        User::factory()->create(['name' => 'Jefe', 'is_admin' => true]);
        User::factory()->create(['name' => 'ConGoogle', 'google_id' => 'g-1']);
        $nameOnly = User::factory()->create(['name' => 'Pepito', 'google_id' => null]);

        $this->post(route('live.join', $this->session->code), ['name' => 'Jefe'])->assertSessionHasErrors(['name' => __('auth.name_login_protected')]);
        $this->post(route('live.join', $this->session->code), ['name' => 'ConGoogle'])->assertSessionHasErrors(['name' => __('auth.name_login_protected')]);
        $this->post(route('live.join', $this->session->code), ['name' => 'Pepito'])->assertSessionHasErrors(['name' => __('auth.name_login_other_device')]);
        $this->assertGuest();

        // Desde su dispositivo ligado si entra.
        $token = app(UserDeviceService::class)->issue($nameOnly);
        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post(route('live.join', $this->session->code), ['name' => 'Pepito'])->assertRedirect();
        $this->assertAuthenticatedAs($nameOnly);
    }

    public function test_join_validation_and_throttle(): void
    {
        $this->post(route('live.join', $this->session->code), ['name' => ''])->assertSessionHasErrors('name');
        $this->post(route('live.join', $this->session->code), ['name' => str_repeat('a', 31)])->assertSessionHasErrors('name');

        foreach (range(3, 30) as $i) { // C15 Enmienda 1: 30 por minuto
            $this->post(route('live.join', $this->session->code), ['name' => '']);
        }
        $this->post(route('live.join', $this->session->code), ['name' => 'Otro'])->assertStatus(429);
    }

    // ---- Responder -----------------------------------------------------------------------

    public function test_answer_once_and_errors(): void
    {
        $user = User::factory()->create();
        $pending = $this->question(['position' => 2]);
        $question = $this->open($this->question());

        $this->answer($user, $question, 'b')->assertCreated()->assertExactJson(['my_answer' => 'b']);
        $this->answer($user, $question, 'a')->assertStatus(422)->assertJsonPath('error', 'already_answered');
        $this->answer(User::factory()->create(), $question, 'z')->assertStatus(422)->assertJsonPath('error', 'invalid_option');
        $this->answer(User::factory()->create(), $question, 'd')->assertStatus(422)->assertJsonPath('error', 'invalid_option'); // solo 3 opciones
        $this->answer($user, $pending, 'a')->assertStatus(422)->assertJsonPath('error', 'closed');

        $this->assertSame(1, LiveAnswer::count());
        $this->assertSame('b', LiveAnswer::first()->option_key);
    }

    public function test_answer_closed_by_time_with_one_second_grace(): void
    {
        $user = User::factory()->create();
        $question = $this->open($this->question(['duration_s' => 10]));

        $this->travel(10500)->milliseconds();
        $this->answer($user, $question, 'a')->assertCreated(); // dentro de la gracia

        $this->travel(1)->seconds();
        $this->answer(User::factory()->create(), $question, 'a')->assertStatus(422)->assertJsonPath('error', 'closed');
    }

    public function test_answer_rejected_when_closed_or_session_not_live_or_other_session(): void
    {
        $question = $this->open($this->question());
        app(LiveGameService::class)->close($this->session, $question);
        $this->answer(User::factory()->create(), $question, 'a')->assertStatus(422)->assertJsonPath('error', 'closed');

        $other = LiveSession::create(['title' => 'Otra', 'status' => 'live']);
        $this->actingAs(User::factory()->create())
            ->postJson(route('live.answer', [$other->code, $question]), ['option_key' => 'a'])->assertNotFound();

        $open = $this->open($this->question(['position' => 2]));
        $this->session->update(['status' => 'ended']);
        $this->answer(User::factory()->create(), $open, 'a')->assertStatus(422)->assertJsonPath('error', 'closed');
    }

    public function test_concurrent_duplicate_insert_is_already_answered(): void
    {
        $user = User::factory()->create();
        $question = $this->open($this->question());
        // Simula la carrera: otra peticion inserto entre la comprobacion y el insert.
        DB::table('live_answers')->insert(['live_question_id' => $question->id, 'user_id' => $user->id, 'option_key' => 'a', 'response_ms' => 100, 'created_at' => now()]);

        $this->answer($user, $question, 'b')->assertStatus(422)->assertJsonPath('error', 'already_answered');
    }

    public function test_answer_requires_login(): void
    {
        $question = $this->open($this->question());
        $this->postJson(route('live.answer', [$this->session->code, $question]), ['option_key' => 'a'])->assertUnauthorized();
        $this->getJson(route('live.state', $this->session->code))->assertUnauthorized();
    }

    // ---- Revelar y ranking -------------------------------------------------------------

    public function test_reveal_scores_with_speed_bonus_and_rereveal_recalculates(): void
    {
        [$fast, $slow, $wrong] = User::factory()->count(3)->create();
        $question = $this->open($this->question(['duration_s' => 20]));

        $this->travel(2)->seconds();
        $this->answer($fast, $question, 'a')->assertCreated();   // 2000 ms
        $this->travel(8)->seconds();
        $this->answer($slow, $question, 'a')->assertCreated();   // 10000 ms
        $this->answer($wrong, $question, 'b')->assertCreated();

        $this->assertNull(app(LiveGameService::class)->reveal($this->session, $question, 'a'));

        $points = LiveAnswer::pluck('points', 'user_id');
        $this->assertSame(100 + 45, $points[$fast->id]);   // round(50 * (1 - 2000/20000)) = 45
        $this->assertSame(100 + 25, $points[$slow->id]);   // round(50 * 0.5) = 25
        $this->assertSame(0, $points[$wrong->id]);
        $this->assertTrue(LiveAnswer::where('user_id', $fast->id)->value('is_correct'));
        $this->assertSame('revealed', $question->fresh()->status);

        // Re-revelar con otra clave recalcula.
        app(LiveGameService::class)->reveal($this->session, $question, 'b');
        $points = LiveAnswer::pluck('points', 'user_id');
        $this->assertSame(0, $points[$fast->id]);
        $this->assertSame(150 - 25, $points[$wrong->id]); // respondio a los 10 s
        $this->assertSame('b', $question->fresh()->correct_key);
    }

    public function test_bonus_is_never_negative_and_invalid_reveal(): void
    {
        $user = User::factory()->create();
        $question = $this->open($this->question(['duration_s' => 10]));
        $this->travel(10800)->milliseconds();
        $this->answer($user, $question, 'a')->assertCreated(); // 10.8 s > duracion (gracia)

        $this->assertSame('invalid_option', app(LiveGameService::class)->reveal($this->session, $question, 'z'));
        $this->assertSame('not_opened', app(LiveGameService::class)->reveal($this->session, $this->question(['position' => 2]), 'a'));

        app(LiveGameService::class)->reveal($this->session, $question, 'a');
        $this->assertSame(100, LiveAnswer::first()->points);
    }

    public function test_ranking_tie_breaks_by_correct_response_time_then_user_id(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create();
        $q1 = $this->open($this->question());
        foreach ([[$a, 'a'], [$b, 'a'], [$c, 'b']] as [$user, $key]) {
            $this->answer($user, $q1, $key)->assertCreated();
        }
        app(LiveGameService::class)->reveal($this->session, $q1, 'a');
        // a y b responden en el mismo ms -> empatan a puntos y tiempo -> desempata user_id.
        LiveAnswer::where('user_id', $b->id)->update(['points' => LiveAnswer::where('user_id', $a->id)->value('points'), 'response_ms' => 500]);
        LiveAnswer::where('user_id', $a->id)->update(['response_ms' => 500]);

        $board = $this->state($c)['leaderboard'];
        $this->assertSame([$a->name, $b->name, $c->name], array_column($board, 'name'));

        // Mismo total de puntos pero b mas rapido en sus aciertos -> b primero.
        LiveAnswer::where('user_id', $b->id)->update(['response_ms' => 400]);
        $board = $this->state($c)['leaderboard'];
        $this->assertSame([$b->name, $a->name, $c->name], array_column($board, 'name'));
        $this->assertSame([1, 2, 3], array_column($board, 'rank'));
    }

    // ---- Estado ------------------------------------------------------------------------

    public function test_state_by_question_status(): void
    {
        $me = User::factory()->create(['name' => 'Yo']);
        $other = User::factory()->create(['name' => 'Otro']);

        $state = $this->state($me);
        $this->assertSame(['code' => $this->session->code, 'title' => 'Directo domingo', 'status' => 'live'], $state['session']);
        $this->assertNull($state['question']);
        $this->assertSame(['user_id' => $me->id, 'name' => 'Yo', 'unique_id' => $me->unique_id, 'points' => 0, 'rank' => null, 'answered' => 0], $state['me']);
        $this->assertSame([], $state['leaderboard']);

        $question = $this->open($this->question());
        $this->answer($other, $question, 'b')->assertCreated();

        // Abierta: sin pct ni correcta.
        $state = $this->state($me);
        $this->assertSame('open', $state['question']['status']);
        $this->assertSame([null, null, null], array_column($state['question']['options'], 'pct'));
        $this->assertNull($state['question']['correct_key']);
        $this->assertNull($state['question']['my_answer']);
        $this->assertSame(1, $state['participants']);

        $this->answer($me, $question, 'a')->assertCreated();
        $this->assertSame('a', $this->state($me)['question']['my_answer']);
        $this->assertNull($this->state($me)['question']['my_points']);

        // Cerrada por tiempo: pct sin correcta.
        $this->travel(21)->seconds();
        $state = $this->state($me);
        $this->assertSame('closed', $state['question']['status']);
        $this->assertSame([50, 50, 0], array_column($state['question']['options'], 'pct'));
        $this->assertNull($state['question']['correct_key']);

        // Revelada: pct + correcta + mis puntos, ranking.
        app(LiveGameService::class)->reveal($this->session, $question, 'a');
        $state = $this->state($me);
        $this->assertSame('revealed', $state['question']['status']);
        $this->assertSame('a', $state['question']['correct_key']);
        $this->assertGreaterThanOrEqual(100, $state['question']['my_points']);
        $this->assertSame(1, $state['me']['rank']);
        $this->assertSame(1, $state['me']['answered']);
        $this->assertSame(['rank' => 1, 'name' => 'Yo', 'points' => $state['me']['points'], 'is_me' => true], $state['leaderboard'][0]);
        $this->assertSame(['rank' => 2, 'name' => 'Otro', 'points' => 0, 'is_me' => false], $state['leaderboard'][1]);
    }

    public function test_state_has_no_personal_data(): void
    {
        $me = User::factory()->create(['email' => 'me@example.com', 'google_email' => 'me@gmail.com']);
        $other = User::factory()->create(['email' => 'other@example.com']);
        $question = $this->open($this->question());
        $this->answer($other, $question, 'a');
        $this->answer($me, $question, 'a');
        app(LiveGameService::class)->reveal($this->session, $question, 'a');

        Cache::flush();
        $body = $this->actingAs($me)->getJson(route('live.state', $this->session->code))->getContent();
        foreach (['@example.com', '@gmail.com', $other->unique_id, 'user_id":'.$other->id, 'overlay_key', $this->session->overlay_key] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }

        $overlay = $this->getJson(route('live.overlay.state', [$this->session->code, 'key' => $this->session->overlay_key]))->getContent();
        foreach (['@example.com', '@gmail.com', $other->unique_id, $me->unique_id, '"me"', 'user_id'] as $secret) {
            $this->assertStringNotContainsString($secret, $overlay);
        }
    }

    public function test_state_query_count_does_not_grow_with_players(): void
    {
        $me = User::factory()->create();
        $question = $this->open($this->question());
        $this->answer($me, $question, 'a');

        $count = function () use ($me) {
            Cache::flush();
            $this->actingAs($me);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(route('live.state', $this->session->code))->assertOk();
            $cold = count(DB::getQueryLog());
            DB::flushQueryLog();
            $this->getJson(route('live.state', $this->session->code))->assertOk();
            $warm = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$cold, $warm];
        };

        [$coldFew, $warmFew] = $count();

        foreach (User::factory()->count(30)->create() as $player) {
            DB::table('live_answers')->insert(['live_question_id' => $question->id, 'user_id' => $player->id, 'option_key' => 'b', 'response_ms' => 1000, 'created_at' => now()]);
        }
        app(LiveGameService::class)->reveal($this->session, $question, 'a');

        [$coldMany, $warmMany] = $count();
        $this->assertSame($coldFew, $coldMany);
        $this->assertSame($warmFew, $warmMany);
        $this->assertLessThan($coldMany, $warmMany, 'la parte comun sale de cache');
        $this->assertLessThanOrEqual(4, $warmMany); // usuario de sesion + sesion por codigo + mi respuesta (+ device)
    }

    // ---- Overlay -------------------------------------------------------------------------

    public function test_overlay_requires_the_key(): void
    {
        $code = $this->session->code;
        $this->get(route('live.overlay', [$code]))->assertNotFound();
        $this->get(route('live.overlay', [$code, 'key' => 'wrong']))->assertNotFound();
        $this->getJson(route('live.overlay.state', [$code, 'key' => str_repeat('x', 40)]))->assertNotFound();

        $this->get(route('live.overlay', [$code, 'key' => $this->session->overlay_key]))->assertOk()->assertViewIs('live.overlay');
    }

    public function test_overlay_state_always_has_pct_and_join_url(): void
    {
        $question = $this->open($this->question());
        $this->answer(User::factory()->create(), $question, 'c');
        Cache::flush();

        $this->getJson(route('live.overlay.state', [$this->session->code, 'key' => $this->session->overlay_key]))->assertOk()
            ->assertJsonPath('question.status', 'open')
            ->assertJsonPath('question.options.2.pct', 100)
            ->assertJsonPath('question.options.0.pct', 0)
            ->assertJsonPath('question.correct_key', null)
            ->assertJsonPath('join_url', url('/live'))
            ->assertJsonPath('participants', 1)
            ->assertJsonMissingPath('me');
    }
}
