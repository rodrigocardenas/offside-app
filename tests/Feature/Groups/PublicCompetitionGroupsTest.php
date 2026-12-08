<?php

namespace Tests\Feature\Groups;

use App\Models\Competition;
use App\Models\Group;
use App\Models\User;
use Database\Seeders\ChampionsLeaguePublicGroupSeeder;
use Database\Seeders\PublicCompetitionGroupsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Contrato C6 (T41): grupos publicos de Champions, La Liga y Premier League.
 */
class PublicCompetitionGroupsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function competition(string $type): Competition
    {
        return Competition::create(['name' => ucfirst($type), 'type' => $type, 'logo' => 'x.png']);
    }

    private function publicGroups()
    {
        return Group::where('category', 'public')->with('competition')->get();
    }

    // ---- Seeder -------------------------------------------------------------

    public function test_seeder_creates_the_three_groups_only_once(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8));
        $admin = $this->admin();

        $this->seed(PublicCompetitionGroupsSeeder::class);
        $this->seed(PublicCompetitionGroupsSeeder::class);

        $groups = $this->publicGroups();
        $this->assertCount(3, $groups);
        $this->assertEqualsCanonicalizing(
            ['Champions League 26/27 | Offside Club', 'La Liga 26/27 | Offside Club', 'Premier League 26/27 | Offside Club'],
            $groups->pluck('name')->all()
        );
        $this->assertEqualsCanonicalizing(['champions', 'laliga', 'premier'], $groups->pluck('competition.type')->all());

        foreach ($groups as $group) {
            $this->assertSame($admin->id, $group->created_by);
            $this->assertSame('2027-06-30', $group->expires_at->format('Y-m-d'));
            $this->assertTrue((bool) DB::table('group_user')->where('group_id', $group->id)->where('user_id', $admin->id)->value('is_admin'));
        }
    }

    public function test_seeder_respects_an_existing_active_group(): void
    {
        $this->admin();
        $champions = $this->competition('champions');
        $existing = Group::factory()->create(['category' => 'public', 'competition_id' => $champions->id, 'expires_at' => now()->addMonth()]);

        $this->seed(PublicCompetitionGroupsSeeder::class);

        $this->assertCount(3, $this->publicGroups());
        $this->assertSame([$existing->id], Group::where('competition_id', $champions->id)->pluck('id')->all());
    }

    public function test_seeder_fails_clearly_without_an_admin(): void
    {
        User::factory()->create();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Create or promote an admin user before seeding the public competition groups.');

        $this->seed(PublicCompetitionGroupsSeeder::class);
    }

    public function test_champions_seeder_delegates_only_for_champions(): void
    {
        $this->admin();

        $this->seed(ChampionsLeaguePublicGroupSeeder::class);

        $groups = $this->publicGroups();
        $this->assertCount(1, $groups);
        $this->assertSame('champions', $groups->first()->competition->type);
    }

    // ---- Home: $featuredGroups ---------------------------------------------

    public function test_index_returns_one_group_per_competition_in_order(): void
    {
        $champions = $this->competition('champions');
        $laliga = $this->competition('laliga');
        $premier = $this->competition('premier');
        $other = $this->competition('serie_a');

        $make = fn (Competition $competition, array $attributes = []) => Group::factory()->create(array_merge([
            'category' => 'public',
            'competition_id' => $competition->id,
            'expires_at' => now()->addMonth(),
        ], $attributes));

        // Created in reverse order on purpose: the result must follow champions -> laliga -> premier.
        $premierGroup = $make($premier, ['created_at' => now()->subDays(5)]);
        $make($premier, ['category' => 'official', 'created_at' => now()->subDay()]);      // not public
        $laligaGroup = $make($laliga, ['created_at' => now()->subDays(4)]);
        $make($laliga, ['expires_at' => now()->subDay(), 'created_at' => now()->subDay()]); // expired
        $make($champions, ['created_at' => now()->subDays(10)]);                             // older champions
        $championsGroup = $make($champions, ['created_at' => now()->subDays(3)]);
        $make($other, ['created_at' => now()->subHour()]);                                   // other competition

        $user = User::factory()->create();
        $laligaGroup->users()->attach([$user->id, User::factory()->create()->id]);

        $this->actingAs($user)
            ->get(route('groups.index'))
            ->assertOk()
            ->assertViewHas('featuredGroups', function ($groups) use ($championsGroup, $laligaGroup, $premierGroup) {
                return $groups->pluck('id')->all() === [$championsGroup->id, $laligaGroup->id, $premierGroup->id]
                    && $groups->every(fn ($group) => $group->relationLoaded('competition'))
                    && $groups->pluck('users_count')->all() === [0, 2, 0];
            })
            ->assertViewHas('featuredGroupMemberIds', [$laligaGroup->id])
            ->assertViewHas('featuredGroup', fn ($group) => $group?->is($championsGroup));
    }

    public function test_index_with_no_featured_groups_returns_empty_values(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('groups.index'))
            ->assertOk()
            ->assertViewHas('featuredGroups', fn ($groups) => $groups->isEmpty())
            ->assertViewHas('featuredGroupMemberIds', []);
    }

    public function test_featured_groups_have_no_n_plus_one(): void
    {
        $user = User::factory()->create();
        $champions = Group::factory()->create(['category' => 'public', 'competition_id' => $this->competition('champions')->id]);
        $champions->users()->attach($user->id);

        $few = $this->countIndexQueries($user);

        foreach (['laliga', 'premier'] as $type) {
            $group = Group::factory()->create(['category' => 'public', 'competition_id' => $this->competition($type)->id]);
            $group->users()->attach(User::factory()->count(3)->create()->pluck('id'));
        }

        $many = $this->countIndexQueries($user);

        $this->assertSame($few, $many, 'Query count must not grow with the number of featured groups or members');
    }

    private function countIndexQueries(User $user): int
    {
        // Warm-up: the first request fills caches (e.g. the user's groups) that later requests reuse.
        $this->actingAs($user)->get(route('groups.index'))->assertOk();

        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        $this->actingAs($user)->get(route('groups.index'))->assertOk();

        return $count;
    }
}
