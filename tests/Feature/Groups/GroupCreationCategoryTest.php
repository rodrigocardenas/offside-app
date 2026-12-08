<?php

namespace Tests\Feature\Groups;

use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T32: un usuario no admin solo crea grupos 'official'; un admin puede official/public/quiz
 * (y amateur por compatibilidad).
 */
class GroupCreationCategoryTest extends TestCase
{
    use RefreshDatabase;

    private function appAdmin(): User
    {
        Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'description' => 'Admin']);
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user->fresh();
    }

    private function storeGroup(User $user, array $data)
    {
        return $this->actingAs($user)->post(route('groups.store'), $data);
    }

    public function test_non_admin_sending_amateur_creates_an_official_group(): void
    {
        $user = User::factory()->create();

        $this->storeGroup($user, ['name' => 'Amigos', 'category' => 'amateur'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('official', Group::where('name', 'Amigos')->value('category'));
    }

    public function test_non_admin_without_category_creates_an_official_group(): void
    {
        $user = User::factory()->create();

        $this->storeGroup($user, ['name' => 'Sin categoria'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('official', Group::where('name', 'Sin categoria')->value('category'));
    }

    public function test_non_admin_with_an_unknown_category_creates_an_official_group(): void
    {
        $user = User::factory()->create();

        $this->storeGroup($user, ['name' => 'Raro', 'category' => 'cualquiera'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('official', Group::where('name', 'Raro')->value('category'));
    }

    public function test_non_admin_sending_public_or_quiz_still_gets_403(): void
    {
        $user = User::factory()->create();

        foreach (['public', 'quiz'] as $category) {
            $this->storeGroup($user, [
                'name' => "Intento {$category}",
                'category' => $category,
                'expires_at' => now()->addWeek()->format('Y-m-d\TH:i'),
            ])->assertForbidden();

            $this->assertDatabaseMissing('groups', ['name' => "Intento {$category}"]);
        }
    }

    public function test_admin_can_create_public_quiz_official_and_amateur(): void
    {
        $admin = $this->appAdmin();

        foreach (['public', 'quiz', 'official', 'amateur'] as $category) {
            $this->storeGroup($admin, [
                'name' => "Admin {$category}",
                'category' => $category,
                'expires_at' => now()->addWeek()->format('Y-m-d\TH:i'),
            ])->assertRedirect()->assertSessionHasNoErrors();

            $this->assertSame($category, Group::where('name', "Admin {$category}")->value('category'));
        }
    }

    public function test_existing_amateur_groups_are_not_changed(): void
    {
        $existing = Group::factory()->create(['category' => 'amateur']);

        $this->storeGroup(User::factory()->create(), ['name' => 'Nuevo', 'category' => 'amateur']);

        $this->assertSame('amateur', $existing->fresh()->category);
    }
}
