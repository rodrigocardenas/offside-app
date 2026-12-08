<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Public debug/test routes were removed (T28): they must not exist, for guests or users.
 */
class DebugRoutesRemovedTest extends TestCase
{
    use RefreshDatabase;

    public static function removedRoutes(): array
    {
        return [
            'debug test-prematch' => ['GET', '/debug/test-prematch'],
            'debug modal' => ['GET', '/debug/modal'],
            'debug modal-test' => ['GET', '/debug/modal-test'],
            'debug matches-check' => ['GET', '/debug/matches-check'],
            'test match verification' => ['GET', '/test-match-verification'],
            'test goles partido' => ['GET', '/test-goles-partido'],
            'test actualizar partido' => ['GET', '/test-actualizar-partido/1'],
            'test avatar view' => ['GET', '/test-avatar'],
            'test avatar upload' => ['POST', '/test-avatar-upload'],
            'api debug public-check' => ['GET', '/api/debug/public-check'],
        ];
    }

    /**
     * @dataProvider removedRoutes
     */
    public function test_removed_route_returns_404_for_guests(string $method, string $uri): void
    {
        $this->call($method, $uri)->assertNotFound();
    }

    /**
     * @dataProvider removedRoutes
     */
    public function test_removed_route_returns_404_for_authenticated_users(string $method, string $uri): void
    {
        $this->actingAs(User::factory()->create())->call($method, $uri)->assertNotFound();
    }
}
