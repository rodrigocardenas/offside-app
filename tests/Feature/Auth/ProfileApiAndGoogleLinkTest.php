<?php

namespace Tests\Feature\Auth;

use App\Models\Answer;
use App\Models\Competition;
use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Team;
use App\Models\User;
use App\Services\GoogleAccountService;
use App\Services\UserDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * Contrato C13 (T79): perfil en JSON y vincular Google a cuentas "solo nombre".
 */
class ProfileApiAndGoogleLinkTest extends TestCase
{
    use RefreshDatabase;

    private function nameOnly(string $name = 'Pepito'): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => $name.User::PLACEHOLDER_EMAIL_DOMAIN,
            'google_id' => null,
            'google_email' => null,
        ]);
    }

    private function fakeGoogle(string $id = 'g-999', string $email = 'pepito@gmail.com'): void
    {
        $googleUser = (new SocialiteUser)->map(['id' => $id, 'name' => 'Pepito G', 'email' => $email, 'avatar' => 'https://lh3.example/a.png']);
        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function linkState(User $user): string
    {
        return app(GoogleAccountService::class)->issueLinkState($user);
    }

    private function googleCallback(string $state)
    {
        return $this->get('/auth/google/callback?code=abc&state='.urlencode($state));
    }

    // ---- GET profile.data -----------------------------------------------------------

    public function test_data_for_a_name_only_account_hides_the_placeholder_email(): void
    {
        $user = $this->nameOnly();
        app(UserDeviceService::class)->issue($user);
        Competition::create(['name' => 'Champions', 'type' => 'champions']);
        Team::create(['name' => 'Spain', 'type' => 'national', 'crest_url' => 'https://x/es.png', 'external_id' => 'es-test']);

        $response = $this->actingAs($user)->getJson(route('profile.data'))->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.email', null)
            ->assertJsonPath('user.unique_id', $user->unique_id)
            ->assertJsonPath('account.type', 'name')
            ->assertJsonPath('account.google_email', null)
            ->assertJsonPath('account.can_link_google', true)
            ->assertJsonPath('links.clubs_url_template', '/profile/clubs/{id}')
            ->assertJsonPath('links.google_link_url', '/profile/google/link')
            ->assertJsonPath('options.competitions.0.name', 'Champions')
            ->assertJsonPath('options.national_teams.0', ['id' => Team::first()->id, 'name' => 'Spain', 'crest_url' => 'https://x/es.png']);

        // devices_count incluye el que liga esta propia peticion (BindUserDevice va despues).
        $this->assertGreaterThanOrEqual(1, $response->json('account.devices_count'));
        $this->assertSame(
            ['id', 'name', 'unique_id', 'avatar_url', 'email', 'timezone', 'theme_mode', 'favorite_competition_id', 'favorite_club_id', 'favorite_national_team_id'],
            array_keys($response->json('user'))
        );
        $this->assertStringNotContainsString(User::PLACEHOLDER_EMAIL_DOMAIN, $response->getContent());
    }

    public function test_data_for_a_google_account(): void
    {
        $user = User::factory()->create(['email' => 'real@gmail.com', 'google_id' => 'g-1', 'google_email' => 'real@gmail.com']);

        $this->actingAs($user)->getJson(route('profile.data'))->assertOk()
            ->assertJsonPath('user.email', 'real@gmail.com')
            ->assertJsonPath('account.type', 'google')
            ->assertJsonPath('account.google_email', 'real@gmail.com')
            ->assertJsonPath('account.can_link_google', false)
            ->assertJsonPath('links.google_link_url', null);
    }

    public function test_stats_are_aggregated(): void
    {
        $user = $this->nameOnly();
        $groupA = Group::factory()->create();
        $groupB = Group::factory()->create();
        $groupA->users()->attach($user->id, ['points' => 1200]);
        $groupB->users()->attach($user->id, ['points' => 300]);

        $match = FootballMatch::create(['home_team' => 'A', 'away_team' => 'B', 'date' => now()->subDay(), 'league' => 'CL', 'status' => 'Match Finished']);
        $makeAnswer = function (Group $group, string $type, bool $verified, bool $correct, ?FootballMatch $m = null) use ($user) {
            $question = Question::create([
                'title' => 'Q', 'type' => $type, 'group_id' => $group->id, 'points' => 300,
                'match_id' => $m?->id, 'available_until' => now()->subDay(),
                'result_verified_at' => $verified ? now() : null,
            ]);
            $option = QuestionOption::create(['question_id' => $question->id, 'text' => 'X', 'is_correct' => $correct]);
            Answer::create(['user_id' => $user->id, 'question_id' => $question->id, 'question_option_id' => $option->id, 'is_correct' => $correct, 'points_earned' => $correct ? 300 : 0]);
        };
        $makeAnswer($groupA, 'predictive', true, true, $match);
        $makeAnswer($groupB, 'predictive', true, false, $match);
        $makeAnswer($groupB, 'predictive', false, false, FootballMatch::create(['home_team' => 'C', 'away_team' => 'D', 'date' => now()->addDay(), 'league' => 'CL', 'status' => 'Not Started']));
        $makeAnswer($groupA, 'social', true, true);

        $this->actingAs($user)->getJson(route('profile.data'))->assertOk()
            ->assertJsonPath('stats', [
                'groups_count' => 2,
                'predictions_answered' => 3,
                'predictions_correct' => 1,
                'accuracy_pct' => 50,
                'total_points' => 1500,
            ]);
    }

    public function test_data_requires_login(): void
    {
        $this->getJson(route('profile.data'))->assertUnauthorized();
    }

    // ---- PUT /profile JSON --------------------------------------------------------------

    public function test_update_json_ignores_email_for_name_only_accounts(): void
    {
        $user = $this->nameOnly();

        $this->actingAs($user)->putJson(route('profile.update'), ['name' => 'Pepe', 'email' => 'victim@gmail.com'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Pepe')
            ->assertJsonPath('user.email', null);

        $this->assertSame('Pepito'.User::PLACEHOLDER_EMAIL_DOMAIN, $user->fresh()->email);

        // El formulario antiguo tampoco puede cambiarlo.
        $this->actingAs($user)->put(route('profile.update'), ['name' => 'Pepe', 'email' => 'victim@gmail.com'])->assertRedirect(route('profile.edit'));
        $this->assertSame('Pepito'.User::PLACEHOLDER_EMAIL_DOMAIN, $user->fresh()->email);
    }

    public function test_update_json_with_real_email_and_validation(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com', 'google_id' => 'g-2']);
        User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAs($user)->putJson(route('profile.update'), ['name' => '', 'email' => 'taken@example.com'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'email']);

        $this->actingAs($user)->putJson(route('profile.update'), ['name' => 'Nuevo', 'email' => 'new@example.com', 'favorite_competition_id' => 999999])
            ->assertStatus(422)->assertJsonValidationErrors('favorite_competition_id');

        $this->actingAs($user)->putJson(route('profile.update'), ['name' => 'Nuevo', 'email' => 'new@example.com'])
            ->assertOk()->assertJsonPath('user.email', 'new@example.com');
    }

    public function test_update_json_with_avatar(): void
    {
        Storage::fake('public');
        config(['cloudflare.enabled' => false]);
        $user = $this->nameOnly();

        $response = $this->actingAs($user)->put(route('profile.update'), [
            'name' => 'Pepito',
            'avatar' => UploadedFile::fake()->image('me.png', 50, 50),
        ], ['Accept' => 'application/json'])->assertOk();

        $avatar = $user->fresh()->avatar;
        $this->assertNotNull($avatar);
        Storage::disk('public')->assertExists('avatars/'.$avatar);
        $this->assertStringContainsString('storage/avatars/'.$avatar, $response->json('user.avatar_url'));
    }

    // ---- DELETE /profile JSON ---------------------------------------------------------

    public function test_delete_json(): void
    {
        $user = $this->nameOnly();

        $this->actingAs($user)->deleteJson(route('profile.destroy'), ['confirm_delete' => 'DELETE'])
            ->assertOk()->assertExactJson(['redirect' => '/']);

        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertGuest();
    }

    public function test_delete_json_requires_confirmation(): void
    {
        $user = $this->nameOnly();

        $this->actingAs($user)->deleteJson(route('profile.destroy'), ['confirm_delete' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors('confirm_delete');
        $this->assertNotSoftDeleted('users', ['id' => $user->id]);
    }

    // ---- Vincular Google -----------------------------------------------------------------

    public function test_link_redirects_to_google_with_a_link_state(): void
    {
        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret', 'services.google.redirect' => 'https://app.offsideclub.es/auth/google/callback']);
        $user = $this->nameOnly();

        $location = $this->actingAs($user)->get(route('profile.google.link'))->assertRedirect()->headers->get('Location');

        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith(GoogleAccountService::LINK_STATE_PREFIX, $query['state']);
    }

    public function test_link_callback_links_google_without_changing_the_session(): void
    {
        $user = $this->nameOnly();
        $this->fakeGoogle();
        $state = $this->linkState($user);
        $usersBefore = User::count();

        $this->actingAs($user)->googleCallback($state)->assertRedirect('/profile?google=linked');

        $user->refresh();
        $this->assertSame('g-999', $user->google_id);
        $this->assertSame('pepito@gmail.com', $user->google_email);
        $this->assertSame('pepito@gmail.com', $user->email, 'placeholder email replaced');
        $this->assertSame($usersBefore, User::count(), 'never creates an account');
        $this->assertAuthenticatedAs($user);

        // A partir de aqui el login por nombre queda bloqueado (cuenta Google).
        auth()->logout();
        $token = app(UserDeviceService::class)->issue($user);
        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post('/login', ['name' => 'Pepito'])->assertSessionHasErrors(['name' => __('auth.name_login_protected')]);
    }

    public function test_link_keeps_a_real_email(): void
    {
        $user = User::factory()->create(['email' => 'mine@example.com', 'google_id' => null]);
        $this->fakeGoogle('g-5', 'other@gmail.com');

        $this->actingAs($user)->googleCallback($this->linkState($user))->assertRedirect('/profile?google=linked');

        $this->assertSame('mine@example.com', $user->fresh()->email);
        $this->assertSame('other@gmail.com', $user->fresh()->google_email);
    }

    public function test_google_already_used_by_another_account_is_not_linked(): void
    {
        $owner = User::factory()->create(['email' => 'pepito@gmail.com', 'google_id' => 'g-999']);
        $user = $this->nameOnly();
        $this->fakeGoogle();

        $this->actingAs($user)->googleCallback($this->linkState($user))->assertRedirect('/profile?google=already_used');

        $this->assertNull($user->fresh()->google_id);
        $this->assertSame('g-999', $owner->fresh()->google_id);
        $this->assertAuthenticatedAs($user);
    }

    public function test_email_of_another_account_counts_as_already_used(): void
    {
        User::factory()->create(['email' => 'pepito@gmail.com', 'google_id' => null]);
        $user = $this->nameOnly();
        $this->fakeGoogle('g-new', 'pepito@gmail.com');

        $this->actingAs($user)->googleCallback($this->linkState($user))->assertRedirect('/profile?google=already_used');
        $this->assertNull($user->fresh()->google_id);
    }

    public function test_link_state_is_single_use_and_expires(): void
    {
        $user = $this->nameOnly();
        $this->fakeGoogle();
        $state = $this->linkState($user);

        $this->actingAs($user)->googleCallback($state)->assertRedirect('/profile?google=linked');
        $this->actingAs($user)->googleCallback($state)->assertRedirect('/profile?google=expired');

        $other = $this->nameOnly('Otro');
        $expired = $this->linkState($other);
        $this->travel(11)->minutes();
        $this->actingAs($other)->googleCallback($expired)->assertRedirect('/profile?google=expired');
        $this->assertNull($other->fresh()->google_id);

        $this->actingAs($other)->googleCallback('link.forged-nonce')->assertRedirect('/profile?google=expired');
    }

    public function test_state_of_another_user_is_rejected(): void
    {
        $victim = $this->nameOnly('Victima');
        $attacker = $this->nameOnly('Atacante');
        $this->fakeGoogle();
        $state = $this->linkState($attacker);

        $this->actingAs($victim)->googleCallback($state)->assertRedirect('/profile?google=failed');

        $this->assertNull($victim->fresh()->google_id);
        $this->assertNull($attacker->fresh()->google_id);
        $this->assertAuthenticatedAs($victim);
    }

    public function test_guest_with_a_link_state_does_not_log_in_or_create(): void
    {
        $user = $this->nameOnly();
        $this->fakeGoogle();
        $usersBefore = User::count();

        $this->googleCallback($this->linkState($user))->assertRedirect('/login');

        $this->assertGuest();
        $this->assertNull($user->fresh()->google_id);
        $this->assertSame($usersBefore, User::count());
    }

    public function test_account_already_linked_cannot_start_or_relink(): void
    {
        $user = User::factory()->create(['email' => 'a@gmail.com', 'google_id' => 'g-old', 'google_email' => 'a@gmail.com']);

        $this->actingAs($user)->get(route('profile.google.link'))->assertRedirect('/profile?google=already_linked');

        $this->fakeGoogle('g-new', 'b@gmail.com');
        $this->actingAs($user)->googleCallback($this->linkState($user))->assertRedirect('/profile?google=already_linked');
        $this->assertSame('g-old', $user->fresh()->google_id);
    }
}
