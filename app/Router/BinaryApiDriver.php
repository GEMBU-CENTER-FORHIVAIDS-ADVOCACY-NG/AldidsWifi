<?php

namespace App\Router;

use App\Models\Router as RouterModel;

/**
 * RouterOS binary API driver (ports 8728 plain / 8729 SSL) for
 * RouterOS v6 and v7 devices without REST. Pure-PHP socket client
 * implementing the word/sentence protocol and legacy MD5-challenge
 * login. Port translation: 80 -> 8728 (plain), 443 -> 8729 (SSL) so a
 * router saved with its WebFig port still connects over the API.
 */
class BinaryApiDriver implements RouterClient
{
    /** @var resource|null */
    protected $socket = null;

    protected bool $loggedIn = false;

    public function __construct(
        protected RouterModel $router,
        protected int $timeoutSeconds = 10,
    ) {}

    public function __destruct()
    {
        $this->disconnect();
    }

    /**
     * REST-style path => binary-API path segment differences.
     */
    protected const PATH_MAP = [
        'ip/hotspot/user-profile' => 'ip/hotspot/user/profile',
        // RouterOS v6 prints hotspot servers at /ip/hotspot/print.
        'ip/hotspot/server' => 'ip/hotspot',
    ];

    protected function translatePath(string $path): string
    {
        $path = '/'.ltrim($path, '/');

        foreach (self::PATH_MAP as $rest => $binary) {
            if ($path === '/'.$rest || str_starts_with($path, '/'.$rest.'/')) {
                return '/'.$binary.substr($path, strlen($rest) + 1);
            }
        }

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    public function systemInfo(): array
    {
        $rows = $this->get('/system/resource');
        $info = is_array($rows) && isset($rows[0]) && is_array($rows[0]) ? $rows[0] : [];

        if (empty($info['identity'])) {
            try {
                $identity = $this->get('/system/identity');
                $name = is_array($identity) && isset($identity[0]) && is_array($identity[0]) ? ($identity[0]['name'] ?? null) : null;
                if ($name) {
                    $info['identity'] = $name;
                }
            } catch (RouterException) {
                // Identity is optional detail.
            }
        }

        return $info;
    }

    public function export(): string
    {
        $rows = $this->command(['/system/export']);
        $lines = [];

        foreach ($rows as $row) {
            foreach ($row as $key => $value) {
                if ($key !== '.id' && $value !== '') {
                    $lines[] = $value;
                }
            }
        }

        return $lines === []
            ? '# export unavailable via binary API at '.now()->toDateTimeString()
            : implode("\n", $lines);
    }

    public function get(string $path, array $query = []): mixed
    {
        $command = rtrim($this->translatePath($path), '/').'/print';

        return $this->command($this->words($command, $query));
    }

    public function post(string $path, array $data = []): mixed
    {
        $rows = $this->command($this->words(rtrim($this->translatePath($path), '/').'/add', $data));

        return $rows[0] ?? [];
    }

    public function put(string $path, array $data = []): mixed
    {
        return $this->set($path, $data);
    }

    public function patch(string $path, array $data = []): mixed
    {
        return $this->set($path, $data);
    }

    public function delete(string $path): mixed
    {
        [$base, $query] = $this->splitPath($path);
        $id = $query['id'] ?? $this->extractId($base);

        if ($id === null && isset($query['name'])) {
            $rows = $this->get('/'.$base);
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (($row['name'] ?? null) === $query['name']) {
                    $id = $row['.id'] ?? null;
                    break;
                }
            }
        }

        $commandBase = preg_replace('#/\*[^/]+$#', '', $base);

        $words = ['/'.$commandBase.'/remove'];
        if ($id !== null) {
            $words[] = '=.id='.$id;
        } else {
            $words = $this->words('/'.$commandBase.'/remove', $query);
        }

        $this->command($words);

        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function set(string $path, array $data): array
    {
        [$base, $query] = $this->splitPath($path);
        $id = $this->extractId($base);

        if ($id === null && isset($data['name'])) {
            $rows = $this->get('/'.$base);
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (($row['name'] ?? null) === $data['name']) {
                    $id = $row['.id'] ?? null;
                    break;
                }
            }
        }

        if ($id === null) {
            // Nothing to update yet — create it.
            $rows = $this->command($this->words('/'.$base.'/add', $data));

            return $rows[0] ?? $data;
        }

        $commandBase = preg_replace('#/\*[^/]+$#', '', $base);
        $words = ['/'.$commandBase.'/set', '=.id='.$id];
        foreach ($this->attributes($data) as $word) {
            $words[] = $word;
        }

        $rows = $this->command($words);

        return $rows[0] ?? $data;
    }

    /**
     * Send one command sentence, collect !re rows until !done.
     *
     * @param  array<int, string>  $words
     * @return array<int, array<string, string>>
     */
    protected function command(array $words): array
    {
        $this->connect();
        $this->writeSentence($words);

        $rows = [];
        $trap = null;

        while (true) {
            $sentence = $this->readSentence();

            if ($sentence === []) {
                throw new RouterException('Router closed the connection unexpectedly.');
            }

            $type = array_shift($sentence);
            $attributes = $this->parseAttributes($sentence);

            match ($type) {
                '!re' => $rows[] = $attributes,
                '!done' => $this->finish($trap, $rows, $attributes),
                '!trap' => $trap = $attributes['message'] ?? 'RouterOS error',
                '!fatal' => throw new RouterException('Router fatal error: '.($attributes['message'] ?? 'unknown')),
                default => throw new RouterException("Unexpected reply {$type} from router."),
            };

            if ($type === '!done') {
                break;
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @param  array<string, string>  $attributes
     */
    protected function finish(?string $trap, array &$rows, array $attributes): void
    {
        if ($trap !== null) {
            throw new RouterException($trap);
        }

        // Single-object replies (e.g. /login done) carry attributes in !done.
        if ($attributes !== []) {
            $rows[] = $attributes;
        }
    }

    /**
     * @param  array<int, string>  $words
     * @return array<string, string>
     */
    protected function parseAttributes(array $words): array
    {
        $attributes = [];

        foreach ($words as $word) {
            if (str_starts_with($word, '=') && str_contains($word, '=')) {
                $parts = explode('=', substr($word, 1), 2);
                $attributes[$parts[0]] = $parts[1] ?? '';
            }
        }

        return $attributes;
    }

    protected function connect(): void
    {
        if ($this->socket !== null && $this->loggedIn) {
            return;
        }

        $errors = [];

        foreach (['plain', 'legacy', 'legacy-no-command'] as $attempt) {
            try {
                $this->openSocket();

                match ($attempt) {
                    'plain' => $this->loginPlain(),
                    'legacy' => $this->loginLegacy(true),
                    default => $this->loginLegacy(false),
                };

                $this->loggedIn = true;

                return;
            } catch (RouterException $e) {
                $errors[] = $e->getMessage();
                $this->disconnect();
            }
        }

        throw new RouterException(
            'Router login failed: '.implode(' | ', array_unique($errors))
            .' — check the username/password saved for this router (they must match WebFig), '
            .'and that the API service is enabled (/ip service api) for this user group.'
        );
    }

    protected function openSocket(): void
    {
        $useSsl = $this->router->use_ssl;
        $port = (int) $this->router->port;

        if ($useSsl && in_array($port, [80, 8728, 443], true)) {
            $port = 8729;
        } elseif (! $useSsl && in_array($port, [80, 443, 8729], true)) {
            $port = 8728;
        }

        $scheme = $useSsl ? 'ssl' : 'tcp';
        $address = "{$scheme}://{$this->router->host}:{$port}";

        $socket = @stream_socket_client($address, $errno, $errstr, 5, STREAM_CLIENT_CONNECT);

        if ($socket === false) {
            throw new RouterException(
                "Could not reach RouterOS API at {$this->router->host}:{$port} ({$errstr}). "
                .'Check that the API service is enabled (/ip service api / api-ssl) and allowed from the app server IP.'
            );
        }

        stream_set_timeout($socket, $this->timeoutSeconds);
        $this->socket = $socket;
    }

    /**
     * Plain password login (RouterOS >= 6.43).
     */
    protected function loginPlain(): void
    {
        $this->writeSentence([
            '/login',
            '=name='.$this->router->username,
            '=password='.$this->router->password,
        ]);
        $this->readLoginReply();
    }

    /**
     * Legacy MD5 challenge-response login (older RouterOS).
     */
    protected function loginLegacy(bool $withCommandWord): void
    {
        $prefix = $withCommandWord ? ['/login'] : [];

        $this->writeSentence(array_merge($prefix, ['=name='.$this->router->username]));
        $challenge = $this->readLoginReply()['ret'] ?? null;

        if ($challenge === null || $challenge === '') {
            throw new RouterException('Router did not return a login challenge.');
        }

        $binaryChallenge = hex2bin($challenge);
        $hash = '00'.md5(($binaryChallenge === false ? '' : $binaryChallenge).$this->router->password);

        $this->writeSentence(array_merge($prefix, [
            '=name='.$this->router->username,
            '=response='.$hash,
        ]));
        $this->readLoginReply();
    }

    /**
     * @return array<string, string> attributes of the !done reply
     */
    protected function readLoginReply(): array
    {
        while (true) {
            $sentence = $this->readSentence();
            $type = array_shift($sentence);
            $attributes = $this->parseAttributes($sentence);

            if ($type === '!trap') {
                throw new RouterException($attributes['message'] ?? 'check username/password');
            }

            if ($type === '!fatal') {
                throw new RouterException('Router login failed (fatal).');
            }

            if ($type === '!done') {
                return $attributes;
            }
        }
    }

    protected function disconnect(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
        $this->loggedIn = false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    protected function words(string $command, array $data): array
    {
        return array_merge(['/'.ltrim($command, '/')], $this->attributes($data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    protected function attributes(array $data): array
    {
        $words = [];

        foreach ($data as $key => $value) {
            if ($value === null || is_array($value)) {
                continue;
            }

            $value = is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value;
            $words[] = "={$key}={$value}";
        }

        return $words;
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    protected function splitPath(string $path): array
    {
        $parts = parse_url('/'.ltrim($path, '/')) ?: ['path' => $path];
        $base = ltrim($this->translatePath($parts['path'] ?? $path), '/');

        $parsed = [];
        parse_str($parts['query'] ?? '', $parsed);

        $query = [];
        foreach ($parsed as $key => $value) {
            if (is_string($value)) {
                $query[(string) $key] = $value;
            }
        }

        return [$base, $query];
    }

    protected function extractId(string $base): ?string
    {
        $segments = explode('/', $base);
        $last = $segments[count($segments) - 1] ?? '';

        return str_starts_with($last, '*') ? $last : null;
    }

    /**
     * @param  array<int, string>  $words
     */
    protected function writeSentence(array $words): void
    {
        foreach ($words as $word) {
            $this->writeWord($word);
        }
        $this->writeWord('');
        fflush($this->socket);
    }

    protected function writeWord(string $word): void
    {
        $length = strlen($word);

        if ($length < 0x80) {
            fwrite($this->socket, chr($length));
        } elseif ($length < 0x4000) {
            fwrite($this->socket, chr(0x80 | ($length >> 8)).chr($length & 0xFF));
        } elseif ($length < 0x200000) {
            fwrite($this->socket, chr(0xC0 | ($length >> 16)).chr(($length >> 8) & 0xFF).chr($length & 0xFF));
        } elseif ($length < 0x10000000) {
            fwrite($this->socket, chr(0xE0 | ($length >> 24)).chr(($length >> 16) & 0xFF).chr(($length >> 8) & 0xFF).chr($length & 0xFF));
        } else {
            fwrite($this->socket, chr(0xF0).chr(($length >> 24) & 0xFF).chr(($length >> 16) & 0xFF).chr(($length >> 8) & 0xFF).chr($length & 0xFF));
        }

        fwrite($this->socket, $word);
    }

    /**
     * @return array<int, string>
     */
    protected function readSentence(): array
    {
        $words = [];

        while (true) {
            $word = $this->readWord();

            if ($word === '') {
                break;
            }

            $words[] = $word;
        }

        return $words;
    }

    protected function readWord(): string
    {
        $first = $this->readExact(1);
        $code = ord($first);

        if ($code < 0x80) {
            $length = $code;
        } elseif ($code < 0xC0) {
            $second = ord($this->readExact(1));
            $length = (($code & 0x3F) << 8) | $second;
        } elseif ($code < 0xE0) {
            $bytes = $this->readExact(2);
            $length = (($code & 0x1F) << 16) | (ord($bytes[0]) << 8) | ord($bytes[1]);
        } elseif ($code < 0xF0) {
            $bytes = $this->readExact(3);
            $length = (($code & 0x0F) << 24) | (ord($bytes[0]) << 16) | (ord($bytes[1]) << 8) | ord($bytes[2]);
        } else {
            $bytes = $this->readExact(4);
            $length = (ord($bytes[0]) << 24) | (ord($bytes[1]) << 16) | (ord($bytes[2]) << 8) | ord($bytes[3]);
        }

        return $length === 0 ? '' : $this->readExact($length);
    }

    protected function readExact(int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        $data = '';

        while (strlen($data) < $length) {
            $remaining = $length - strlen($data);

            if ($remaining < 1) {
                break;
            }

            $chunk = fread($this->socket, $remaining);

            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                throw new RouterException(
                    $meta['timed_out']
                        ? 'Timed out waiting for the router API.'
                        : 'Connection to the router API was closed unexpectedly.'
                );
            }

            $data .= $chunk;
        }

        return $data;
    }
}
