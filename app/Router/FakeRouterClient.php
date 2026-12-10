<?php

namespace App\Router;

/**
 * In-memory RouterOS fake for tests/fixtures. Data is stored by path;
 * post() appends rows (with a fake .id), put/patch merge by .id, so
 * scanner/applier code can be tested without a real router or CHR.
 */
class FakeRouterClient implements RouterClient
{
    /**
     * @var array<string, mixed> path => rows (list) or object
     */
    protected array $data;

    /**
     * @var array<int, array{method: string, path: string, data: array<string, mixed>}>
     */
    public array $calls = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(array $data = [])
    {
        $this->data = array_merge([
            '/system/resource' => [
                'version' => '7.15.3 (stable)',
                'identity' => 'test-router',
                'uptime' => '1d2h3m',
                'board-name' => 'CHR x86_64',
                'platform' => 'MikroTik',
            ],
            '/ip/dns' => [['allow-remote-requests' => 'no']],
            '/ip/pool' => [],
            '/ip/dhcp-server/lease' => [],
            '/ip/hotspot/user-profile' => [],
            '/ip/hotspot/user' => [],
            '/ip/hotspot/active' => [],
            '/ip/hotspot/walled-garden' => [],
            '/ip/firewall/nat' => [],
            '/ip/firewall/filter' => [],
            '/ip/service' => [
                ['name' => 'rest', 'disabled' => 'true'],
                ['name' => 'api', 'disabled' => 'true'],
                ['name' => 'api-ssl', 'disabled' => 'true'],
            ],
            '/system/clock' => ['time' => '12:00:00', 'date' => 'jan/01/2026'],
            '/system/resource/-uptime' => [],
        ], $data);
    }

    public function systemInfo(): array
    {
        return $this->data['/system/resource'] ?? [];
    }

    public function export(): string
    {
        return "# fake export\n".json_encode($this->data, JSON_PRETTY_PRINT);
    }

    /**
     * @param  array<string, mixed>  $initial
     */
    public static function withFixtures(array $initial = []): self
    {
        return new self($initial);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function get(string $path, array $query = []): mixed
    {
        $this->calls[] = ['method' => 'GET', 'path' => $path, 'data' => $query];

        return $this->data[$this->normalize($path)] ?? [];
    }

    public function post(string $path, array $data = []): mixed
    {
        $this->calls[] = ['method' => 'POST', 'path' => $path, 'data' => $data];
        $key = $this->normalize($path);
        $rows = is_array($this->data[$key] ?? null) && array_is_list($this->data[$key] ?? []) ? $this->data[$key] : [];
        $row = $data + ['.id' => '*'.(count($rows) + 1)];
        $rows[] = $row;
        $this->data[$key] = $rows;

        return $row;
    }

    public function put(string $path, array $data = []): mixed
    {
        return $this->merge($path, $data, 'PUT');
    }

    public function patch(string $path, array $data = []): mixed
    {
        return $this->merge($path, $data, 'PATCH');
    }

    public function delete(string $path): mixed
    {
        $this->calls[] = ['method' => 'DELETE', 'path' => $path, 'data' => []];

        $id = $this->trailingId($path);
        $key = $this->normalize($path);
        $rows = $this->data[$key] ?? [];

        if ($id !== null && is_array($rows) && array_is_list($rows)) {
            $this->data[$key] = array_values(array_filter(
                $rows,
                fn ($row) => ! is_array($row) || ($row['.id'] ?? null) !== $id,
            ));
        }

        return [];
    }

    protected function trailingId(string $path): ?string
    {
        return preg_match('#/\*([^/]+)$#', '/'.ltrim($path, '/'), $m) ? '*'.$m[1] : null;
    }

    /**
     * Raw stored data for assertions.
     *
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->data;
    }

    protected function normalize(string $path): string
    {
        // /rest/ip/pool and /ip/pool are the same collection.
        $path = preg_replace('#^/rest#', '', '/'.ltrim($path, '/'));

        // Strip a trailing /*id segment for collection reads.
        return (string) preg_replace('#/\*[^/]+$#', '', $path);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function merge(string $path, array $data, string $method): array
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'data' => $data];
        $key = $this->normalize($path);
        $rows = $this->data[$key] ?? [];

        if (is_array($rows) && array_is_list($rows)) {
            $id = $this->trailingId($path);

            foreach ($rows as $index => $row) {
                $sameId = $id !== null && ($row['.id'] ?? null) === $id;
                $sameName = $id === null && ($row['name'] ?? null) === ($data['name'] ?? null);

                if ($sameId || $sameName) {
                    $rows[$index] = array_merge($row, $data);
                    $this->data[$key] = $rows;

                    return $rows[$index];
                }
            }
            $rows[] = $data + ['.id' => '*'.(count($rows) + 1)];
            $this->data[$key] = $rows;

            return $data;
        }

        $this->data[$key] = array_merge(is_array($rows) ? $rows : [], $data);

        return $this->data[$key];
    }
}
