<?php

namespace Tests\Feature\Auth;

use App\Models\FootballMatch;
use App\Models\User;
use App\Services\UserDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La landing del Mundial (/wc/{match}/auth) aplica las mismas reglas que /login:
 * antes entraba en cualquier cuenta (incluidos admins y Google) solo con el nombre.
 */
class WorldCupQuickAuthProtectionTest extends TestCase
{
    use RefreshDatabase;

    private FootballMatch $match;

    protected function setUp(): void
    {
        parent::setUp();

        $this->match = FootballMatch::create([
            'home_team' => 'Spain', 'away_team' => 'Brazil', 'date' => now()->addDay(),
            'league' => 'WC', 'status' => 'Not Started',
        ]);
    }

    public function test_cannot_enter_an_admin_or_google_account_by_name(): void
    {
        User::factory()->create(['name' => 'Jefe', 'is_admin' => true]);
        User::factory()->create(['name' => 'Gmailero', 'google_id' => 'g-1']);

        $this->post("/wc/{$this->match->id}/auth", ['name' => 'Jefe'])->assertSessionHasErrors('name');
        $this->post("/wc/{$this->match->id}/auth", ['name' => 'Gmailero'])->assertSessionHasErrors('name');

        $this->assertGuest();
    }

    public function test_cannot_enter_a_name_only_account_from_another_device(): void
    {
        $user = User::factory()->create(['name' => 'Invitado', 'is_admin' => false, 'google_id' => null]);
        app(UserDeviceService::class)->issue($user);

        $this->post("/wc/{$this->match->id}/auth", ['name' => 'Invitado'])->assertSessionHasErrors('name');

        $this->assertGuest();
    }

    public function test_bound_device_and_new_names_still_work(): void
    {
        $user = User::factory()->create(['name' => 'Invitado', 'is_admin' => false, 'google_id' => null]);
        $token = app(UserDeviceService::class)->issue($user);

        $this->withUnencryptedCookie(UserDeviceService::COOKIE, $token)
            ->post("/wc/{$this->match->id}/auth", ['name' => 'Invitado'])
            ->assertRedirect(route('wc.match', $this->match->id));
        $this->assertAuthenticatedAs($user);

        auth()->logout();

        $this->post("/wc/{$this->match->id}/auth", ['name' => 'Hincha Nuevo'])->assertRedirect();
        $this->assertAuthenticated();
        $this->assertSame(1, User::where('name', 'Hincha Nuevo')->count());
    }
}
