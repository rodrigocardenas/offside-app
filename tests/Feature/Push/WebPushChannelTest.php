<?php

namespace Tests\Feature\Push;

use GuzzleHttp\Psr7\Request;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Mockery;
use NotificationChannels\WebPush\PushSubscription;
use NotificationChannels\WebPush\ReportHandlerInterface;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * T55: canal Web Push (laravel-notification-channels/webpush 10 + minishlink/web-push 10).
 * Hoy ninguna notificacion de la app usa este canal (los push web salen por FCM), pero el paquete
 * esta registrado: se comprueba que arranca con la VAPID de config y que el envio forma bien el payload.
 * Nada sale a la red: WebPush siempre mockeado.
 */
class WebPushChannelTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    #[Test]
    public function the_channel_is_built_with_the_vapid_keys_from_config(): void
    {
        // Claves con el formato VAPID (65 bytes P-256 sin comprimir / 32 bytes). No se firma nada.
        $public = self::base64Url("\x04".random_bytes(64));
        $private = self::base64Url(random_bytes(32));
        config(['webpush.vapid' => [
            'subject' => 'mailto:push@offsideclub.test', 'public_key' => $public, 'private_key' => $private, 'pem_file' => null,
        ]]);

        $channel = app(WebPushChannel::class);
        $webPush = (new \ReflectionProperty(WebPushChannel::class, 'webPush'))->getValue($channel);
        $auth = (new \ReflectionProperty(WebPush::class, 'auth'))->getValue($webPush);

        $this->assertSame('mailto:push@offsideclub.test', $auth['VAPID']['subject']);
        $this->assertNotEmpty($auth['VAPID']['publicKey']);
        $this->assertNotEmpty($auth['VAPID']['privateKey']);
    }

    #[Test]
    public function send_queues_one_notification_per_subscription_with_the_json_payload(): void
    {
        $subscriptions = new Collection([
            new PushSubscription(['endpoint' => 'https://push.test/a', 'public_key' => 'pk-a', 'auth_token' => 'at-a', 'content_encoding' => 'aes128gcm']),
            new PushSubscription(['endpoint' => 'https://push.test/b', 'public_key' => 'pk-b', 'auth_token' => 'at-b', 'content_encoding' => 'aes128gcm']),
        ]);

        $queued = [];
        $webPush = Mockery::mock(WebPush::class);
        $webPush->shouldReceive('queueNotification')->twice()
            ->andReturnUsing(function (Subscription $subscription, ?string $payload, array $options) use (&$queued) {
                $queued[] = [$subscription->getEndpoint(), json_decode($payload, true), $options];
            });
        $webPush->shouldReceive('flush')->once()->andReturnUsing(function () {
            yield new MessageSentReport(new Request('POST', 'https://push.test/a'));
            yield new MessageSentReport(new Request('POST', 'https://push.test/b'));
        });

        $reports = Mockery::mock(ReportHandlerInterface::class);
        $reports->shouldReceive('handleReport')->twice();

        $notifiable = new class($subscriptions)
        {
            public function __construct(private Collection $subscriptions) {}

            public function routeNotificationFor($driver, $notification = null)
            {
                return $driver === 'WebPush' ? $this->subscriptions : null;
            }
        };

        $notification = new class extends Notification
        {
            public function toWebPush($notifiable, $notification): WebPushMessage
            {
                return (new WebPushMessage)->title('Gol')->body('Arsenal 1-0')->data(['link' => '/groups/1'])->options(['TTL' => 600]);
            }
        };

        (new WebPushChannel($webPush, $reports))->send($notifiable, $notification);

        $this->assertSame(['https://push.test/a', 'https://push.test/b'], array_column($queued, 0));
        $this->assertSame('Gol', $queued[0][1]['title']);
        $this->assertSame('Arsenal 1-0', $queued[0][1]['body']);
        $this->assertSame(['link' => '/groups/1'], $queued[0][1]['data']);
        $this->assertSame(['TTL' => 600], $queued[0][2]);
    }
}
