<?php

namespace Tests\Feature\Push;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class PruneSubscriptionsScheduleTest extends TestCase
{
    public function test_prune_subscriptions_is_scheduled_weekly_on_sunday_madrid(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains($e->command ?? '', 'push:prune-subscriptions'));

        $this->assertNotNull($event, 'push:prune-subscriptions no esta programado');
        $this->assertSame('30 4 * * 0', $event->expression);
        $this->assertSame('Europe/Madrid', (string) $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }
}
