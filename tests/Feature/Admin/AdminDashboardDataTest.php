<?php

namespace Tests\Feature\Admin;

use App\Models\LiveSession;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** T96 / C17: datos del dashboard admin. */
class AdminDashboardDataTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = [
        'users_total', 'users_new_7d', 'users_active_30d', 'groups_total',
        'questions_pending_verification', 'matches_upcoming_7d', 'teams_total',
        'template_questions_total', 'community_published',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function admin(): User
    {
        Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'description' => 'Admin']);
        $user = User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]);
        $user->assignRole('admin');

        return $user;
    }

    public function test_admin_gets_stats_with_every_c17_key_as_int(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.dashboard'));

        $response->assertOk()->assertViewHas('stats')->assertViewHas('nextLive', null);

        $stats = $response->viewData('stats');
        $this->assertSame(self::KEYS, array_keys($stats));
        foreach ($stats as $key => $value) {
            $this->assertIsInt($value, $key);
        }
        $this->assertSame(1, $stats['users_total']);
        $this->assertSame(1, $stats['users_new_7d']);
    }

    public function test_next_live_is_the_nearest_upcoming_one_and_ignores_ended(): void
    {
        $admin = $this->admin();
        $mk = fn (string $title, string $status, $startsAt) => LiveSession::create([
            'title' => $title, 'code' => strtoupper(substr(md5($title), 0, 6)), 'status' => $status,
            'overlay_key' => md5($title), 'starts_at' => $startsAt, 'created_by' => $admin->id,
        ]);
        $mk('Pasado terminado', 'ended', now()->addHour());
        $mk('Lejano', 'draft', now()->addDays(5));
        $mk('Proximo', 'draft', now()->addDay());

        $nextLive = $this->actingAs($admin)->get(route('admin.dashboard'))->viewData('nextLive');

        $this->assertSame('Proximo', $nextLive['title']);
        $this->assertSame(['id', 'title', 'starts_at'], array_keys($nextLive));
        $this->assertSame(now()->addDay()->toIso8601String(), \Carbon\Carbon::parse($nextLive['starts_at'])->toIso8601String());
    }

    public function test_stats_are_cached_for_a_minute(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.dashboard'));

        User::factory()->create();

        $stats = $this->actingAs($admin)->get(route('admin.dashboard'))->viewData('stats');
        $this->assertSame(1, $stats['users_total']);
    }

    public function test_non_admin_gets_403_and_guest_is_redirected(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'email_verified_at' => now()]))
            ->get(route('admin.dashboard'))->assertForbidden();

        auth()->logout();
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    }
}
