<?php

namespace Tests\Feature\Localization;

use App\Models\LiveSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * T90: los mensajes de validacion estan traducidos (antes salian claves crudas "validation.*").
 */
class ValidationMessagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // El cliente de tests manda "Accept-Language: en-us" por defecto; SetLocale lo respeta.
        $this->withHeader('Accept-Language', 'es-ES,es;q=0.9');
    }

    public function test_join_without_name_returns_readable_spanish_message(): void
    {
        $session = LiveSession::create(['title' => 'Directo', 'status' => 'live']);

        $response = $this->postJson(route('live.join', $session->code), ['name' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $message = $response->json('errors.name.0');
        $this->assertSame('El campo nombre es obligatorio.', $message);
        $this->assertStringNotContainsString('validation.', $response->getContent());
    }

    public function test_join_form_shows_translated_error(): void
    {
        $session = LiveSession::create(['title' => 'Directo', 'status' => 'live']);

        $this->post(route('live.join', $session->code), ['name' => str_repeat('a', 31)])
            ->assertSessionHasErrors(['name' => 'El campo nombre no debe tener más de 30 caracteres.']);
    }

    public function test_admin_form_errors_use_readable_attribute_names(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $session = LiveSession::create(['title' => 'Directo']);

        $response = $this->actingAs($admin)->postJson(route('admin.live.questions.store', $session), ['options' => ['solo']])
            ->assertStatus(422);

        $this->assertSame('El campo texto es obligatorio.', $response->json('errors.text.0'));
        $this->assertSame('El campo opciones debe tener al menos 2 elementos.', $response->json('errors.options.0'));
        $this->assertStringNotContainsString('validation.', $response->getContent());
    }

    public function test_english_browser_gets_english_messages(): void
    {
        $session = LiveSession::create(['title' => 'Directo', 'status' => 'live']);

        $this->withHeader('Accept-Language', 'en-US,en;q=0.9')
            ->postJson(route('live.join', $session->code), ['name' => ''])
            ->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'The name field is required.');
    }

    public function test_every_rule_has_a_translation_in_both_languages(): void
    {
        foreach (['es', 'en'] as $locale) {
            app()->setLocale($locale);
            $validator = Validator::make(
                ['a' => '', 'b' => 'x', 'c' => str_repeat('x', 5), 'd' => 'no-email', 'e' => 'z'],
                ['a' => 'required', 'b' => 'integer', 'c' => 'max:2', 'd' => 'email', 'e' => 'in:x,y']
            );

            foreach ($validator->errors()->all() as $message) {
                $this->assertStringNotContainsString('validation.', $message, "{$locale}: {$message}");
            }
        }

        $this->assertSame(
            array_keys(require resource_path('lang/en/validation.php')),
            array_keys(require resource_path('lang/es/validation.php'))
        );
    }
}
