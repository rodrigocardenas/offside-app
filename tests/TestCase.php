<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication {
        createApplication as baseCreateApplication;
    }

    /**
     * The only database the test suite is allowed to touch.
     */
    private const TEST_DATABASE = 'offside2_test';

    /**
     * Creates the application and refuses to continue unless it points at the
     * test database. Runs before any database trait (RefreshDatabase, etc.).
     */
    public function createApplication(): Application
    {
        $app = $this->baseCreateApplication();

        $this->guardAgainstNonTestDatabase($app);

        return $app;
    }

    private function guardAgainstNonTestDatabase(Application $app): void
    {
        if ($app->configurationIsCached()) {
            throw new RuntimeException(
                'Tests abortados: la configuracion esta cacheada (bootstrap/cache/config.php), '
                .'phpunit.xml/.env.testing serian ignorados. Ejecuta `php artisan config:clear` antes de correr los tests.'
            );
        }

        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");

        if ($database !== self::TEST_DATABASE) {
            throw new RuntimeException(sprintf(
                'Tests abortados: la conexion [%s] apunta a la base de datos [%s]; solo se permite [%s].',
                $connection,
                is_scalar($database) ? $database : gettype($database),
                self::TEST_DATABASE
            ));
        }
    }
}
