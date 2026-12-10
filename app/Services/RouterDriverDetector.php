<?php

namespace App\Services;

use App\Enums\RouterDriver;
use App\Models\Router;
use App\Router\BinaryApiDriver;
use App\Router\FakeRouterClient;
use App\Router\RestDriver;
use App\Router\RouterClient;
use Throwable;

/**
 * First-connect driver auto-detection: tries the router's stored
 * driver, then the other real driver (REST <-> binary API; the
 * binary driver already translates WebFig ports 80/443 to 8728/8729).
 * The fake driver is returned as-is for tests/fixtures.
 */
class RouterDriverDetector
{
    /**
     * @param  null|callable(RouterDriver): RouterClient  $makeClient  test seam
     * @return array{driver: ?RouterDriver, info: array<string, mixed>, error: ?string}
     */
    public function detect(Router $router, ?callable $makeClient = null): array
    {
        $makeClient ??= fn (RouterDriver $driver) => $this->clientFor($router, $driver);

        if ($router->driver === RouterDriver::Fake) {
            try {
                return ['driver' => RouterDriver::Fake, 'info' => $makeClient(RouterDriver::Fake)->systemInfo(), 'error' => null];
            } catch (Throwable $e) {
                return ['driver' => null, 'info' => [], 'error' => $e->getMessage()];
            }
        }

        $candidates = [
            $router->driver,
            $router->driver === RouterDriver::Rest ? RouterDriver::BinaryApi : RouterDriver::Rest,
        ];

        $lastError = null;

        foreach ($candidates as $driver) {
            try {
                $info = $makeClient($driver)->systemInfo();

                if (! empty($info['version']) || ! empty($info['board-name'])) {
                    return ['driver' => $driver, 'info' => $info, 'error' => null];
                }

                $lastError = 'No system info returned by '.$driver->value.' driver.';
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        return ['driver' => null, 'info' => [], 'error' => $lastError];
    }

    protected function clientFor(Router $router, RouterDriver $driver): RouterClient
    {
        return match ($driver) {
            RouterDriver::Rest => new RestDriver($router),
            RouterDriver::BinaryApi => new BinaryApiDriver($router),
            RouterDriver::Fake => new FakeRouterClient,
        };
    }
}
