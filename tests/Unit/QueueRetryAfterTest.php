<?php

namespace Tests\Unit;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Str;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * T58: un job que tarda mas que retry_after se vuelve a entregar a otro worker mientras
 * sigue corriendo. retry_after de redis debe superar el $timeout de cualquier job en cola.
 */
class QueueRetryAfterTest extends TestCase
{
    public function test_redis_retry_after_defaults_to_960(): void
    {
        $this->assertSame(960, config('queue.connections.redis.retry_after'));
    }

    public function test_retry_after_is_greater_than_every_queued_timeout(): void
    {
        $retryAfter = (int) config('queue.connections.redis.retry_after');
        $timeouts = $this->queuedTimeouts();

        $this->assertNotEmpty($timeouts);
        $this->assertArrayHasKey('App\Jobs\VerifyAllQuestionsJob', $timeouts);

        foreach ($timeouts as $class => $timeout) {
            $this->assertLessThan($retryAfter, $timeout, "{$class}::\$timeout ({$timeout}s) must be lower than redis retry_after ({$retryAfter}s)");
        }
    }

    public function test_horizon_supervisor_timeouts_are_lower_than_retry_after(): void
    {
        $retryAfter = (int) config('queue.connections.redis.retry_after');

        foreach (config('horizon.defaults') as $name => $supervisor) {
            $this->assertLessThan($retryAfter, (int) ($supervisor['timeout'] ?? 60), "horizon {$name} timeout");
        }
        foreach (config('horizon.environments') as $env => $supervisors) {
            foreach ($supervisors as $name => $supervisor) {
                if (isset($supervisor['timeout'])) {
                    $this->assertLessThan($retryAfter, (int) $supervisor['timeout'], "horizon {$env}.{$name} timeout");
                }
            }
        }
    }

    /**
     * @return array<class-string, int> clases ShouldQueue de app/ con $timeout declarado
     */
    private function queuedTimeouts(): array
    {
        $timeouts = [];

        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], Str::after($file->getRealPath(), realpath(app_path()).DIRECTORY_SEPARATOR));
            $class = str_replace('/', '\\', $class);

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || ! $reflection->implementsInterface(ShouldQueue::class)) {
                continue;
            }

            $timeout = $reflection->getDefaultProperties()['timeout'] ?? null;
            if ($timeout !== null) {
                $timeouts[$class] = (int) $timeout;
            }
        }

        return $timeouts;
    }
}
