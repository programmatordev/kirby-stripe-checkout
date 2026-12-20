<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Support;

use Kirby\Cms\App;
use Kirby\Session\Sessions;
use Kirby\Uuid\Identifiable;
use PHPUnit\Framework\TestCase;

abstract class KirbyTestCase extends TestCase
{
    protected App $kirby;

    protected KirbyTestEnvironment $environment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->environment = KirbyTestEnvironment::start();
        $this->kirby = $this->environment->app();
    }

    protected function tearDown(): void
    {
        if (isset($this->environment) === true) {
            $this->environment->close();
        }

        parent::tearDown();
    }

    protected static function uuidString(Identifiable $model): string
    {
        return $model->uuid()?->toString() ?? self::fail('Expected the test model to have a Kirby UUID.');
    }

    protected function manualSessions(): Sessions
    {
        // Kirby caches sessions by token. Give each simulated request its own handler over the same files.
        return Sessions::factory($this->environment->workspace()->roots()['sessions'], [
            'mode' => 'manual',
            'gcInterval' => false,
        ]);
    }
}
