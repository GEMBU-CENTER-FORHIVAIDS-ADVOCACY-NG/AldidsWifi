<?php

namespace App\Router;

use App\Enums\RouterDriver;
use App\Models\Router;

class RouterClientFactory
{
    public function make(Router $router): RouterClient
    {
        return match ($router->driver) {
            RouterDriver::Rest => new RestDriver($router),
            RouterDriver::Fake => new FakeRouterClient,
            RouterDriver::BinaryApi => new BinaryApiDriver($router),
        };
    }
}
