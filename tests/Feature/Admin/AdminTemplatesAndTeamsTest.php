<?php

namespace Tests\Feature\Admin;

use App\Models\Competition;
use App\Models\Role;
use App\Models\Team;
use App\Models\TemplateQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T103 / C18: alta de equipos sin external_id y CRUD de plantillas con los campos reales del modelo. */
class AdminTemplatesAndTeamsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'description' => 'Admin']);
        $user = User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]);
        $user->assignRole('admin');

        return $user;
    }

    private function predictiveOptions(): array
    {
        return [['text' => '{{home_team}}', 'is_correct' => '1'], ['text' => 'Empate'], ['text' => '{{away_team}}']];
    }

    public function test_team_without_external_id_gets_a_unique_manual_one(): void
    {
        $admin = $this->admin();

        foreach (['Equipo A', 'Equipo B'] as $name) {
            $this->actingAs($admin)->post(route('admin.teams.store'), ['name' => $name, 'type' => 'club', 'external_id' => ''])
                ->assertSessionHasNoErrors();
        }

        $ids = Team::whereIn('name', ['Equipo A', 'Equipo B'])->pluck('external_id');
        $this->assertCount(2, $ids->unique());
        $ids->each(fn ($id) => $this->assertStringStartsWith('manual-', $id));
    }

    public function test_team_keeps_given_external_id_and_update_does_not_null_it(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.teams.store'), ['name' => 'C', 'type' => 'club', 'external_id' => 'ext-1']);
        $team = Team::where('name', 'C')->firstOrFail();
        $this->assertSame('ext-1', $team->external_id);

        $this->actingAs($admin)->put(route('admin.teams.update', $team), ['name' => 'C2', 'type' => 'club', 'external_id' => ''])
            ->assertSessionHasNoErrors();

        $this->assertSame('ext-1', $team->fresh()->external_id);
        $this->assertSame('C2', $team->fresh()->name);
    }

    public function test_predictive_template_store_and_update(): void
    {
        $admin = $this->admin();
        $competition = Competition::create(['name' => 'Liga Test', 'type' => 'laliga']);

        $this->actingAs($admin)->post(route('admin.template-questions.store'), [
            'text' => '¿Quién gana?', 'type' => 'predictive', 'options' => $this->predictiveOptions(),
            'competition_id' => $competition->id, 'is_featured' => '1',
        ])->assertRedirect(route('admin.template-questions.index'))->assertSessionHasNoErrors();

        $template = TemplateQuestion::where('text', '¿Quién gana?')->firstOrFail();
        $this->assertSame('predictive', $template->type);
        $this->assertCount(3, $template->options);
        $this->assertTrue($template->is_featured);
        $this->assertTrue($template->is_active);
        $this->assertSame($competition->id, $template->competition_id);

        $this->actingAs($admin)->put(route('admin.template-questions.update', $template), [
            'text' => '¿Quién pierde?', 'type' => 'predictive',
            'options' => [['text' => 'Si'], ['text' => 'No']],
        ])->assertRedirect(route('admin.template-questions.index'))->assertSessionHasNoErrors();

        $template->refresh();
        $this->assertSame('¿Quién pierde?', $template->text);
        $this->assertCount(2, $template->options, 'las opciones se reemplazan, no se acumulan');
        $this->assertNull($template->competition_id);
        $this->assertFalse($template->is_featured);
    }

    public function test_social_template_needs_no_options_or_competition(): void
    {
        $this->actingAs($this->admin())->post(route('admin.template-questions.store'), [
            'text' => '¿Quién es el más fiel?', 'type' => 'social',
        ])->assertSessionHasNoErrors();

        $template = TemplateQuestion::where('type', 'social')->firstOrFail();
        $this->assertSame([], $template->options);
    }

    public function test_invalid_templates_are_rejected_without_changes(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.template-questions.store'), ['type' => 'predictive'])
            ->assertSessionHasErrors(['text', 'options']);
        $this->actingAs($admin)->post(route('admin.template-questions.store'), ['text' => 'x', 'type' => 'quiz'])
            ->assertSessionHasErrors('type');
        $this->actingAs($admin)->post(route('admin.template-questions.store'), ['text' => 'x', 'type' => 'predictive', 'options' => [['text' => 'solo una']]])
            ->assertSessionHasErrors('options');
        $this->actingAs($admin)->post(route('admin.template-questions.store'), ['text' => 'x', 'type' => 'social', 'competition_id' => 999999])
            ->assertSessionHasErrors('competition_id');

        $this->assertSame(0, TemplateQuestion::count());

        $template = TemplateQuestion::create(['text' => 'orig', 'type' => 'social', 'options' => []]);
        $this->actingAs($admin)->put(route('admin.template-questions.update', $template), ['text' => '', 'type' => 'social'])
            ->assertSessionHasErrors('text');
        $this->assertSame('orig', $template->fresh()->text);
    }

    public function test_validation_attributes_are_translated(): void
    {
        foreach (['es', 'en'] as $lang) {
            app()->setLocale($lang);
            foreach (['founded_year', 'short_name', 'country', 'external_id', 'competition_id', 'crest_url'] as $field) {
                $this->assertNotSame("validation.attributes.$field", __("validation.attributes.$field"), "$lang $field");
            }
        }
    }

    public function test_non_admin_cannot_manage_templates(): void
    {
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
            ->post(route('admin.template-questions.store'), ['text' => 'x', 'type' => 'social'])
            ->assertForbidden();
        $this->assertSame(0, TemplateQuestion::count());
    }
}
