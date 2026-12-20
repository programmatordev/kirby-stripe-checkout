<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Support;

use Closure;
use Kirby\Cms\App;
use Kirby\Data\Yaml;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use Kirby\Uuid\Uuids;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Throwable;

/**
 * Runs the plugin in an isolated Kirby application and restores shared state.
 */
final class KirbyTestEnvironment
{
    private bool $closed = false;

    private function __construct(
        private readonly TestWorkspace $workspace,
        private readonly App $app,
        private readonly ClientInterface $previousStripeClient,
        private readonly ?bool $previousUuidState,
        private readonly string $sessionCookie,
    ) {}

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @param array<string, mixed>             $options
     * @param list<array<string, mixed>>|null $languages
     * @param array<string, callable|list<callable>> $hooks
     * @param list<array<string, mixed>>|null $roles
     * @param list<array<string, mixed>>|null $users
     * @param array<string, mixed>|null        $request
     * @param Closure(TestWorkspace): void|null $beforeApp
     */
    public static function start(
        array $options = [],
        ?array $languages = null,
        array $hooks = [],
        ?array $roles = null,
        ?array $users = null,
        ?string $impersonate = 'kirby',
        ?array $request = null,
        ?Closure $beforeApp = null,
    ): self {
        $workspace = TestWorkspace::create();
        $previousStripeClient = ApiRequestor::httpClient();
        // App::destroy() leaves the cached content.uuid setting in place for tests that run without a new App.
        $previousUuidState = Uuids::$enabled;
        $sessionCookie = 'kirby_test_' . bin2hex(random_bytes(8));

        try {
            App::destroy();
            // Plugin boot hooks run during App construction, before a test can install its own Stripe fake.
            ApiRequestor::setHttpClient(new BlockingStripeClient());
            ApiRequestor::resetTelemetry();

            if ($roles !== null) {
                $rolesRoot = $workspace->roots()['site'] . '/blueprints/users';
                Dir::make($rolesRoot);

                foreach ($roles as $role) {
                    $name = $role['name'] ?? null;

                    if (is_string($name) === false) {
                        throw new \InvalidArgumentException('Test roles require a string name.');
                    }

                    unset($role['name']);
                    F::write($rolesRoot . '/' . $name . '.yml', Yaml::encode($role));
                }
            }

            $beforeApp?->__invoke($workspace);

            $baseOptions = [
                'cache' => false,
                'debug' => false,
                'session' => [
                    'cookieName' => $sessionCookie,
                    'gcInterval' => false,
                ],
                'whoops' => false,
            ];

            $appProperties = [
                'hooks' => $hooks,
                'languages' => $languages,
                'request' => $request,
                'roots' => $workspace->roots(),
                'options' => array_replace_recursive($baseOptions, $options),
                'urls' => [
                    'index' => 'https://kirby-stripe-checkout.test',
                ],
                'users' => $users,
            ];

            require dirname(__DIR__, 2) . '/index.php';

            $app = new App($appProperties);

            $app->impersonate($impersonate);

            return new self(
                workspace: $workspace,
                app: $app,
                previousStripeClient: $previousStripeClient,
                previousUuidState: $previousUuidState,
                sessionCookie: $sessionCookie,
            );
        } catch (Throwable $exception) {
            ApiRequestor::setHttpClient($previousStripeClient);
            ApiRequestor::resetTelemetry();
            App::destroy();
            Uuids::$enabled = $previousUuidState;
            $workspace->remove();

            throw $exception;
        }
    }

    public function app(): App
    {
        return $this->app;
    }

    public function workspace(): TestWorkspace
    {
        return $this->workspace;
    }

    public function close(): void
    {
        if ($this->closed === true) {
            return;
        }

        try {
            // Destroy the session before removing its root because Kirby can still write session state while the session object is closing.
            $this->app->session()->destroy();
        } finally {
            ApiRequestor::setHttpClient($this->previousStripeClient);
            ApiRequestor::resetTelemetry();
            App::destroy();
            Uuids::$enabled = $this->previousUuidState;
            unset($_COOKIE[$this->sessionCookie]);
            $this->workspace->remove();
            $this->closed = true;
        }
    }
}
