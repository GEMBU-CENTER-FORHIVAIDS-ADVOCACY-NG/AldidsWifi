<?php

namespace App\Router;

use App\Models\Router;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * RouterOS v7 REST driver (/rest). Timeouts + retries on every call;
 * errors mapped to RouterException with actionable messages.
 */
class RestDriver implements RouterClient
{
    public function __construct(
        protected Router $router,
        protected int $timeoutSeconds = 10,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function systemInfo(): array
    {
        $result = $this->get('/system/resource');
        $info = is_array($result) ? $result : [];

        if (empty($info['identity'])) {
            try {
                $identity = $this->get('/system/identity');
                $row = is_array($identity) ? ($identity[0] ?? $identity) : [];
                if (is_array($row) && ! empty($row['name'])) {
                    $info['identity'] = $row['name'];
                }
            } catch (RouterException) {
                // Identity is optional detail.
            }
        }

        return $info;
    }

    public function export(): string
    {
        $response = $this->request('GET', '/system/export');

        // RouterOS returns the export as text when asked for it; fall back to JSON dump.
        $body = $response->body();

        return str_contains(ltrim($body), '{') ? json_encode($response->json(), JSON_PRETTY_PRINT) ?: '' : $body;
    }

    public function get(string $path, array $query = []): mixed
    {
        return $this->request('GET', $path, query: $query)->json() ?? [];
    }

    public function post(string $path, array $data = []): mixed
    {
        return $this->request('POST', $path, $data)->json() ?? [];
    }

    public function put(string $path, array $data = []): mixed
    {
        return $this->request('PUT', $path, $data)->json() ?? [];
    }

    public function patch(string $path, array $data = []): mixed
    {
        return $this->request('PATCH', $path, $data)->json() ?? [];
    }

    public function delete(string $path): mixed
    {
        return $this->request('DELETE', $path)->json() ?? [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $query
     */
    protected function request(string $method, string $path, array $data = [], array $query = []): Response
    {
        $path = '/'.ltrim($path, '/');

        try {
            $response = Http::baseUrl($this->router->baseUrl())
                ->withBasicAuth($this->router->username, $this->router->password)
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->connectTimeout(5)
                ->retry(2, 200, throw: false)
                ->send($method, $path, [
                    'json' => $data ?: null,
                    'query' => $query,
                ]);
        } catch (ConnectionException $e) {
            throw new RouterException(
                "Could not reach router at {$this->router->host}:{$this->router->port} ({$e->getMessage()}). "
                .'Check that REST is enabled (/ip service rest), the host/port are correct, and the app server IP is allowed.',
                previous: $e,
            );
        }

        if ($response->failed()) {
            $detail = $response->json('detail') ?? $response->json('error') ?? $response->body();

            $hint = match ($response->status()) {
                401, 403 => 'Authentication failed — check the router username/password and API user group permissions.',
                404 => 'REST endpoint not found — is the REST service enabled on this RouterOS version?',
                default => '',
            };

            throw new RouterException("Router request {$method} {$path} failed ({$response->status()}): {$detail} {$hint}");
        }

        return $response;
    }
}
