<?php

namespace Tests\Feature;

use App\Models\Answer;
use App\Models\Competition;
use App\Models\Group;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Team;
use App\Models\User;
use App\Services\OnboardingStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OnboardingFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    private function groupOfUser(): Group
    {
        $group = Group::factory()->create(['category' => 'amateur']);
        $group->users()->attach($this->user->id);

        return $group;
    }

    private function onboardingData(): array
    {
        $response = $this->actingAs($this->user)->get(route('home'));
        $response->assertOk();

        return $response->viewData('onboarding');
    }

    // ---- $onboarding en la home -------------------------------------------

    private const CONTRACT_KEYS = [
        'show', 'step', 'has_favorite_team', 'is_member_featured', 'has_own_group',
        'first_prediction', 'competitions', 'has_national_teams', 'favorite_team_available',
    ];

    public function test_home_receives_all_contract_keys(): void
    {
        $laLiga = Competition::create(['name' => 'La Liga', 'type' => 'laliga', 'logo' => 'x.png']);
        $club = Team::create(['name' => 'Club A', 'type' => 'club', 'external_id' => 'club-a']);
        $club->competitions()->attach($laLiga->id);

        $onboarding = $this->onboardingData();

        $this->assertSame(self::CONTRACT_KEYS, array_keys($onboarding));
        $this->assertTrue($onboarding['show']);
        $this->assertSame(1, $onboarding['step']);
        $this->assertFalse($onboarding['has_favorite_team']);
        $this->assertFalse($onboarding['has_own_group']);
        $this->assertSame([['id' => $laLiga->id, 'name' => 'La Liga']], $onboarding['competitions']);
        $this->assertFalse($onboarding['has_national_teams']);
        $this->assertTrue($onboarding['favorite_team_available']);
    }

    public function test_competitions_without_clubs_are_excluded(): void
    {
        $withClub = Competition::create(['name' => 'Premier', 'type' => 'premier', 'logo' => 'x.png']);
        Competition::create(['name' => 'Sin clubes', 'type' => 'laliga', 'logo' => 'x.png']);
        $onlyNational = Competition::create(['name' => 'Mundial', 'type' => 'world', 'logo' => 'x.png']);

        Team::create(['name' => 'Club A', 'type' => 'club', 'external_id' => 'club-a'])
            ->competitions()->attach($withClub->id);
        Team::create(['name' => 'Chile', 'type' => 'national', 'external_id' => 'chile'])
            ->competitions()->attach($onlyNational->id);

        $onboarding = $this->onboardingData();

        $this->assertSame([['id' => $withClub->id, 'name' => 'Premier']], $onboarding['competitions']);
        $this->assertTrue($onboarding['has_national_teams']);
        $this->assertTrue($onboarding['favorite_team_available']);
    }

    public function test_favorite_team_unavailable_without_associated_clubs_or_national_teams(): void
    {
        Competition::create(['name' => 'La Liga', 'type' => 'laliga', 'logo' => 'x.png']);
        // A club that is not associated with any competition does not count.
        Team::create(['name' => 'Club suelto', 'type' => 'club', 'external_id' => 'club-loose']);

        $onboarding = $this->onboardingData();

        $this->assertSame([], $onboarding['competitions']);
        $this->assertFalse($onboarding['has_national_teams']);
        $this->assertFalse($onboarding['favorite_team_available']);
    }

    public function test_hidden_onboarding_runs_no_extra_queries(): void
    {
        $group = $this->groupOfUser();
        Question::factory()->create(['group_id' => $group->id, 'available_until' => now()->addHour()]);
        $laLiga = Competition::create(['name' => 'La Liga', 'type' => 'laliga', 'logo' => 'x.png']);
        Team::create(['name' => 'Club A', 'type' => 'club', 'external_id' => 'club-a'])
            ->competitions()->attach($laLiga->id);
        $this->user->forceFill(['onboarding_completed_at' => now()])->save();

        $user = $this->user->fresh();
        $groups = $user->groups()->get();
        $service = app(OnboardingStateService::class);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $onboarding = $service->forUser($user, $groups, null);

        $this->assertSame([], $queries);
        $this->assertSame(self::CONTRACT_KEYS, array_keys($onboarding));
        $this->assertFalse($onboarding['show']);
        $this->assertNull($onboarding['first_prediction']);
        $this->assertFalse($onboarding['has_own_group']);
        $this->assertSame([], $onboarding['competitions']);
        $this->assertFalse($onboarding['favorite_team_available']);
    }

    public function test_first_prediction_is_null_without_open_questions(): void
    {
        $group = $this->groupOfUser();
        Question::factory()->create(['group_id' => $group->id, 'available_until' => now()->subHour()]);

        $this->assertNull($this->onboardingData()['first_prediction']);
    }

    public function test_first_prediction_is_the_unanswered_one_closest_to_closing(): void
    {
        $group = $this->groupOfUser();
        Question::factory()->create(['group_id' => $group->id, 'available_until' => now()->addDays(2)]);
        $closest = Question::factory()->create(['group_id' => $group->id, 'available_until' => now()->addHour()]);
        Question::factory()->create(['group_id' => $group->id, 'available_until' => now()->addDay()]);

        $prediction = $this->onboardingData()['first_prediction'];

        $this->assertSame($closest->id, $prediction['question_id']);
        $this->assertSame($closest->title, $prediction['title']);
        $this->assertSame($group->id, $prediction['group_id']);
        $this->assertSame($group->name, $prediction['group_name']);
        $this->assertSame($closest->available_until->toIso8601String(), $prediction['available_until']);
        $this->assertSame(route('groups.show', $group).'#question-'.$closest->id, $prediction['url']);
    }

    public function test_first_prediction_excludes_answered_and_foreign_group_questions(): void
    {
        $group = $this->groupOfUser();
        $foreignGroup = Group::factory()->create(['category' => 'amateur']);

        $answered = Question::factory()->create(['group_id' => $group->id, 'available_until' => now()->addMinutes(30)]);
        $option = QuestionOption::create(['question_id' => $answered->id, 'text' => 'A', 'is_correct' => false]);
        Answer::create([
            'question_id' => $answered->id,
            'question_option_id' => $option->id,
            'user_id' => $this->user->id,
            'points_earned' => 0,
        ]);

        Question::factory()->create(['group_id' => $foreignGroup->id, 'available_until' => now()->addMinutes(10)]);
        $expected = Question::factory()->create(['group_id' => $group->id, 'available_until' => now()->addHours(3)]);

        $this->assertSame($expected->id, $this->onboardingData()['first_prediction']['question_id']);
    }

    // ---- PATCH /onboarding/favorite-team ----------------------------------

    public function test_favorite_team_is_saved_and_moves_step_to_three(): void
    {
        $competition = Competition::create(['name' => 'La Liga', 'type' => 'laliga', 'logo' => 'x.png']);
        $club = Team::create(['name' => 'Club A', 'type' => 'club', 'external_id' => 'club-a']);

        $this->actingAs($this->user)
            ->patchJson(route('onboarding.favorite-team'), [
                'favorite_competition_id' => $competition->id,
                'favorite_club_id' => $club->id,
            ])
            ->assertOk()
            ->assertExactJson(['has_favorite_team' => true, 'step' => 3]);

        $this->user->refresh();
        $this->assertSame($competition->id, $this->user->favorite_competition_id);
        $this->assertSame($club->id, $this->user->favorite_club_id);
        $this->assertSame(3, $this->user->onboarding_step);
    }

    public function test_favorite_team_does_not_move_step_back(): void
    {
        $nationalTeam = Team::create(['name' => 'Chile', 'type' => 'national', 'external_id' => 'chile']);
        $this->user->forceFill(['onboarding_step' => 4])->save();

        $this->actingAs($this->user)
            ->patchJson(route('onboarding.favorite-team'), ['favorite_national_team_id' => $nationalTeam->id])
            ->assertOk()
            ->assertExactJson(['has_favorite_team' => true, 'step' => 4]);
    }

    public function test_favorite_team_validation_errors(): void
    {
        $nationalTeam = Team::create(['name' => 'Chile', 'type' => 'national', 'external_id' => 'chile']);

        $this->actingAs($this->user)
            ->patchJson(route('onboarding.favorite-team'), [])
            ->assertStatus(422);

        $this->actingAs($this->user)
            ->patchJson(route('onboarding.favorite-team'), ['favorite_club_id' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors('favorite_club_id');

        // A national team is not a valid club.
        $this->actingAs($this->user)
            ->patchJson(route('onboarding.favorite-team'), ['favorite_club_id' => $nationalTeam->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('favorite_club_id');

        $this->assertNull($this->user->fresh()->favorite_club_id);
        $this->assertNull($this->user->fresh()->onboarding_step);
    }

    // ---- Redirecciones de join / crear ------------------------------------

    public function test_join_with_onboarding_continue_sets_step_four_and_goes_home(): void
    {
        $group = Group::factory()->create(['category' => 'public']);

        $this->actingAs($this->user)
            ->post(route('groups.join'), ['code' => $group->code, 'onboarding_continue' => 1])
            ->assertRedirect(route('home'))
            ->assertSessionMissing('continue_onboarding');

        $this->assertSame(4, $this->user->fresh()->onboarding_step);
        $this->assertTrue($group->users()->where('user_id', $this->user->id)->exists());
    }

    public function test_join_without_onboarding_flag_keeps_step(): void
    {
        $group = Group::factory()->create(['category' => 'public']);

        $this->actingAs($this->user)
            ->post(route('groups.join'), ['code' => $group->code])
            ->assertRedirect(route('groups.show', $group));

        $this->assertNull($this->user->fresh()->onboarding_step);
    }

    public function test_create_with_onboarding_invite_sets_step_five(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('groups.store'), [
                'name' => 'Mi grupo',
                'category' => 'amateur',
                'onboarding_flow' => 'invite',
            ]);

        $group = Group::where('name', 'Mi grupo')->firstOrFail();

        $response->assertRedirect(route('groups.show', $group))
            ->assertSessionHas('open_invite_modal', true)
            ->assertSessionMissing('onboarding_completed');

        $this->user->refresh();
        $this->assertSame(5, $this->user->onboarding_step);
        $this->assertNull($this->user->onboarding_completed_at);
    }
}
