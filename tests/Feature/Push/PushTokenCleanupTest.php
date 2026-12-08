<?php

namespace Tests\Feature\Push;

use App\Models\PushSubscription;
use App\Models\User;
use App\Support\PushTokenCleaner;
use App\Traits\HandlesPushNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\MessagingError;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Mockery;
use Tests\TestCase;

/**
 * T48: limpieza de tokens push caducados. Firebase Messaging siempre mockeado (nada sale a FCM).
 */
class PushTokenCleanupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function subscription(string $platform = 'android'): PushSubscription
    {
        $this->seq++;

        return PushSubscription::create([
            'user_id' => $this->user->id,
            'endpoint' => "https://fcm.test/endpoint-{$this->seq}",
            'device_token' => "token-{$this->seq}-".str_repeat('x', 60),
            'platform' => $platform,
        ]);
    }

    /**
     * Envia a todas las suscripciones del usuario con un messaging que responde por token.
     *
     * @param  array<string, \Throwable|null>  $responses  token => excepcion (null = OK)
     */
    private function sendWith(array $responses): int
    {
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('send')->andReturnUsing(function (array $message) use ($responses) {
            $error = $responses[$message['token']] ?? null;
            if ($error) {
                throw $error;
            }

            return ['name' => 'projects/test/messages/1'];
        });

        $sender = new class
        {
            use HandlesPushNotifications;

            public function sendTo($messaging, $user)
            {
                return $this->sendPushNotificationToUser($messaging, $user, 'Hola', 'Prueba', []);
            }
        };

        return $sender->sendTo($messaging, $this->user->fresh());
    }

    public function test_not_found_token_is_deleted_and_valid_one_kept(): void
    {
        $expired = $this->subscription();
        $ok = $this->subscription();

        $sent = $this->sendWith([$expired->device_token => NotFound::becauseTokenNotFound($expired->device_token)]);

        $this->assertSame(1, $sent);
        $this->assertModelMissing($expired);
        $this->assertModelExists($ok);
    }

    public function test_invalid_token_and_not_registered_errors_delete_the_subscription(): void
    {
        $invalid = $this->subscription();
        $unregistered = $this->subscription();

        $this->sendWith([
            $invalid->device_token => new InvalidMessage('The registration token is not a valid FCM registration token'),
            $unregistered->device_token => new MessagingError('Requested entity was not found. (NotRegistered)'),
        ]);

        $this->assertModelMissing($invalid);
        $this->assertModelMissing($unregistered);
    }

    public function test_generic_network_quota_and_credential_errors_do_not_delete(): void
    {
        $subs = [$this->subscription(), $this->subscription(), $this->subscription(), $this->subscription(), $this->subscription()];

        $this->sendWith([
            $subs[0]->device_token => new \RuntimeException('cURL error 28: timeout'),
            $subs[1]->device_token => new QuotaExceeded('Quota exceeded'),
            $subs[2]->device_token => new AuthenticationError('Invalid credentials for the token endpoint'),
            $subs[3]->device_token => new ApiConnectionFailed('Connection refused'),
            // Mensaje mal formado que no habla del token: no es culpa del token.
            $subs[4]->device_token => new InvalidMessage('Invalid JSON payload received. Unknown name "foo"'),
        ]);

        foreach ($subs as $subscription) {
            $this->assertModelExists($subscription);
        }
    }

    public function test_helper_by_token_string_for_fcm_service(): void
    {
        $expired = $this->subscription('web');

        $this->assertTrue(PushTokenCleaner::handleSendFailure(NotFound::becauseTokenNotFound($expired->device_token), $expired->device_token));
        $this->assertModelMissing($expired);
        $this->assertFalse(PushTokenCleaner::handleSendFailure(new \RuntimeException('boom'), 'whatever'));
    }

    // ---- push:prune-subscriptions -----------------------------------------------

    private function bindValidator(array $result): array
    {
        $subs = ['valid' => $this->subscription(), 'unknown' => $this->subscription(), 'invalid' => $this->subscription('web')];

        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('validateRegistrationTokens')->once()->andReturn($result ?: [
            'valid' => [$subs['valid']->device_token],
            'unknown' => [$subs['unknown']->device_token],
            'invalid' => [$subs['invalid']->device_token],
        ]);
        $messaging->shouldNotReceive('send');
        $this->app->instance(Messaging::class, $messaging);

        return $subs;
    }

    public function test_prune_command_dry_run_deletes_nothing(): void
    {
        $subs = $this->bindValidator([]);

        $this->artisan('push:prune-subscriptions', ['--dry-run' => true])
            ->expectsOutputToContain('Modo --dry-run')
            ->expectsOutputToContain('A borrar sin --dry-run: 2')
            ->assertExitCode(0);

        foreach ($subs as $subscription) {
            $this->assertModelExists($subscription);
        }
    }

    public function test_prune_command_deletes_unknown_and_invalid_tokens(): void
    {
        $subs = $this->bindValidator([]);

        $this->artisan('push:prune-subscriptions')->assertExitCode(0);

        $this->assertModelExists($subs['valid']);
        $this->assertModelMissing($subs['unknown']);
        $this->assertModelMissing($subs['invalid']);
    }

    public function test_prune_command_keeps_everything_when_validation_fails(): void
    {
        $subs = [$this->subscription(), $this->subscription()];
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('validateRegistrationTokens')->andThrow(new QuotaExceeded('Quota exceeded'));
        $this->app->instance(Messaging::class, $messaging);

        $this->artisan('push:prune-subscriptions')->assertExitCode(1);

        foreach ($subs as $subscription) {
            $this->assertModelExists($subscription);
        }
    }
}
