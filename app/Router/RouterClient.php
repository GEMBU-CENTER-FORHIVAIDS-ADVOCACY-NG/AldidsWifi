<?php

namespace App\Router;

/**
 * Minimal RouterOS client surface used by scanner/applier/sync.
 * Implementations: RestDriver (RouterOS v7 REST), FakeRouterClient (tests).
 */
interface RouterClient
{
    /**
     * @return array<string, mixed> version, identity, uptime, board-name, ...
     */
    public function systemInfo(): array;

    /**
     * Full `/export` text.
     */
    public function export(): string;

    /**
     * @param  array<string, mixed>  $query
     * @return mixed decoded JSON (array for lists/objects)
     */
    public function get(string $path, array $query = []): mixed;

    /**
     * @param  array<string, mixed>  $data
     */
    public function post(string $path, array $data = []): mixed;

    /**
     * @param  array<string, mixed>  $data
     */
    public function put(string $path, array $data = []): mixed;

    /**
     * @param  array<string, mixed>  $data
     */
    public function patch(string $path, array $data = []): mixed;

    public function delete(string $path): mixed;
}
