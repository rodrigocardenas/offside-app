<?php

namespace Tests\Feature\Push;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\FCMService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\CloudMessage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T54: envio push con FCMService tras subir kreait/firebase-php 7.24.1 + firebase/php-jwt 7.
 * Messaging siempre mockeado: nada sale a FCM.
 */
class FCMServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'fcm-token-for-tests-0123456789-0123456789-0123456789-0123456789';

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /** FCMService con el Messaging indicado, sin leer el fichero de credenciales real. */
    private function service(Messaging $messaging): FCMService
    {
        $service = (new \ReflectionClass(FCMService::class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty(FCMService::class, 'messaging');
        $property->setValue($service, $messaging);

        return $service;
    }

    public static function platforms(): array
    {
        return ['android' => ['android', 'android'], 'ios' => ['ios', 'apns'], 'web' => ['web', 'webpush']];
    }

    #[DataProvider('platforms')]
    public function test_sends_a_message_that_kreait_accepts(string $platform, string $platformKey): void
    {
        $sent = null;
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('send')->once()->andReturnUsing(function (array $message) use (&$sent) {
            $sent = $message;

            return ['name' => 'projects/test/messages/1'];
        });

        $ok = $this->service($messaging)->sendPushNotification(self::TOKEN, 'Hola', 'Cuerpo', ['link' => '/groups/1'], $platform);

        $this->assertTrue($ok);
        $this->assertSame(self::TOKEN, $sent['token']);
        $this->assertSame(['title' => 'Hola', 'body' => 'Cuerpo'], $sent['notification']);
        $this->assertArrayHasKey($platformKey, $sent);

        // La version nueva de kreait sigue aceptando el payload (valida y serializa sin red).
        $json = json_decode(json_encode(CloudMessage::fromArray($sent)), true);
        $this->assertSame(self::TOKEN, $json['token']);
        $this->assertArrayHasKey($platformKey, $json);
    }

    public function test_short_token_is_not_sent(): void
    {
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldNotReceive('send');

        $this->assertFalse($this->service($messaging)->sendPushNotification('short', 'Hola', 'Cuerpo'));
    }

    public function test_not_found_token_deletes_the_subscription(): void
    {
        $subscription = PushSubscription::create([
            'user_id' => User::factory()->create()->id,
            'endpoint' => 'https://fcm.test/endpoint-1',
            'device_token' => self::TOKEN,
            'platform' => 'android',
        ]);
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('send')->andThrow(NotFound::becauseTokenNotFound(self::TOKEN));

        $this->assertFalse($this->service($messaging)->sendPushNotification(self::TOKEN, 'Hola', 'Cuerpo', [], 'android'));
        $this->assertModelMissing($subscription);
    }

    public function test_php_jwt_7_encode_and_decode_api(): void
    {
        // HS256 con secreto de 64 bytes (php-jwt 7 exige claves largas); en Windows openssl_pkey_new
        // no funciona sin openssl.cnf, asi que no se genera un par RSA aqui.
        $secret = random_bytes(64);

        $jwt = JWT::encode(['iss' => 'svc@test.iam.gserviceaccount.com', 'exp' => time() + 60], $secret, 'HS256');

        $this->assertSame('svc@test.iam.gserviceaccount.com', JWT::decode($jwt, new Key($secret, 'HS256'))->iss);
    }
}
