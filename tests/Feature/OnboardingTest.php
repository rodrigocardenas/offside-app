<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_step_is_saved(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('onboarding.update'), ['step' => 3])
            ->assertOk()
            ->assertExactJson(['step' => 3, 'completed' => false, 'dismissed' => false]);

        $this->assertSame(3, $user->fresh()->onboarding_step);
    }

    /**
     * @dataProvider invalidPayloads
     */
    public function test_invalid_payload_returns_422(array $payload): void
    {
        $user = User::factory()->create(['onboarding_step' => null]);

        $this->actingAs($user)
            ->patchJson(route('onboarding.update'), $payload)
            ->assertStatus(422);

        $user->refresh();
        $this->assertNull($user->onboarding_step);
        $this->assertNull($user->onboarding_completed_at);
        $this->assertNull($user->onboarding_dismissed_at);
    }

    public static function invalidPayloads(): array
    {
        return [
            'step zero' => [['step' => 0]],
            'step six' => [['step' => 6]],
            'step not integer' => [['step' => 'abc']],
            'unknown action' => [['action' => 'restart']],
            'empty body' => [[]],
        ];
    }

    public function test_complete_action_marks_onboarding_completed(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['onboarding_step' => 5])->save();

        $this->actingAs($user)
            ->patchJson(route('onboarding.update'), ['action' => 'complete'])
            ->assertOk()
            ->assertExactJson(['step' => 5, 'completed' => true, 'dismissed' => false]);

        $this->assertNotNull($user->fresh()->onboarding_completed_at);
    }

    public function test_dismiss_action_marks_onboarding_dismissed(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('onboarding.update'), ['action' => 'dismiss'])
            ->assertOk()
            ->assertExactJson(['step' => 1, 'completed' => false, 'dismissed' => true]);

        $user->refresh();
        $this->assertNotNull($user->onboarding_dismissed_at);
        $this->assertNull($user->onboarding_completed_at);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->patch(route('onboarding.update'), ['step' => 2])
            ->assertRedirect(route('login'));
    }
}
