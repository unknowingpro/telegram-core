<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Typed request wrapper.
 * Supports query string, JSON body, form-urlencoded and multipart/form-data.
 * Route parameters and resolved attributes (bot, user) are available via param()/attribute().
 */
class Request
{
    private string $method;
    private string $uri;
    private array $headers;
    private array $query;
    private array $body;
    private array $files;
    private array $server;
    private array $routeParams = [];
    private array $attributes = [];
    private ?string $parseError = null;
    private int $rawBodyLength = 0;

    public function __construct(
        string $method,
        string $uri,
        array $headers = [],
        array $query = [],
        array $body = [],
        array $server = [],
        array $files = [],
        ?string $parseError = null
    ) {
        $this->method = strtoupper($method);
        $this->uri = $uri;
        $this->headers = $this->normalizeHeaders($headers);
        $this->query = $query;
        $this->body = $body;
        $this->files = $files;
        $this->server = $server;
        $this->parseError = $parseError;
    }

    public static function capture(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $uri = rawurldecode(is_string($path) ? $path : '/');

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $header = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$header] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = $_SERVER['CONTENT_LENGTH'];
        }
        if (isset($_SERVER['PHP_AUTH_USER']) && !isset($headers['authorization'])) {
            $headers['authorization'] = 'Basic ' . base64_encode($_SERVER['PHP_AUTH_USER'] . ':' . ($_SERVER['PHP_AUTH_PW'] ?? ''));
        }

        $query = $_GET;
        $body = [];
        $files = [];
        $parseError = null;
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        $maxBytes = max(1024, (int) env('REQUEST_MAX_BODY_BYTES', 2_097_152));
        $rawBodyLength = 0;
        // Read php://input with a hard cap; never buffer an unbounded JSON/form body.
        $readRaw = static function () use ($maxBytes, &$rawBodyLength): string {
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBytes) {
                throw new TelegramApiException('Request Entity Too Large', 413);
            }
            $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
            if ($raw === false) {
                return '';
            }
            $rawBodyLength = strlen($raw);
            if ($rawBodyLength > $maxBytes) {
                throw new TelegramApiException('Request Entity Too Large', 413);
            }
            return $raw;
        };

        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            if (str_contains($contentType, 'application/json')) {
                $raw = $readRaw();
                if ($raw !== false && trim($raw) !== '') {
                    $decoded = json_decode($raw, true);
                    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                        $parseError = "can't parse JSON body";
                    } else {
                        $body = $decoded;
                    }
                }
            } elseif (str_contains($contentType, 'multipart/form-data')) {
                $body = $_POST;
                $files = $_FILES;
            } elseif (str_contains($contentType, 'application/x-www-form-urlencoded')) {
                if ($_POST !== []) {
                    $body = $_POST;
                } else {
                    $raw = $readRaw();
                    if (is_string($raw) && $raw !== '') {
                        parse_str($raw, $body);
                    }
                }
            } else {
                // No content type: accept form fields if PHP parsed them, otherwise try JSON.
                if ($_POST !== []) {
                    $body = $_POST;
                    $files = $_FILES;
                } else {
                    $raw = $readRaw();
                    if (is_string($raw) && trim($raw) !== '') {
                        $decoded = json_decode($raw, true);
                        if (is_array($decoded)) {
                            $body = $decoded;
                        } elseif (str_contains($raw, '=')) {
                            parse_str($raw, $body);
                        } else {
                            $parseError = "can't parse request body";
                        }
                    }
                }
            }
        }

        $request = new self($method, $uri, $headers, $query, $body, $_SERVER, $files, $parseError);
        $request->rawBodyLength = $rawBodyLength;
        return $request;
    }

    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $key => $value) {
            $normalized[strtolower((string) $key)] = $value;
        }
        return $normalized;
    }

    public function method(): string { return $this->method; }
    public function uri(): string { return $this->uri; }
    public function path(): string { return $this->uri; }
    public function query(): array { return $this->query; }
    public function server(): array { return $this->server; }
    public function files(): array { return $this->files; }

    public function header(string $name): ?string
    {
        $value = $this->headers[strtolower($name)] ?? null;
        return $value === null ? null : (string) $value;
    }

    public function headers(): array { return $this->headers; }

    /** Number of raw body bytes read from php://input (0 when the body was not read). */
    public function rawBodyLength(): int { return $this->rawBodyLength; }

    public function setRouteParams(array $params): void
    {
        $this->routeParams = $params;
    }

    /** Route parameter (e.g. token, file_path) or request attribute. */
    public function param(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->routeParams)) {
            return $this->routeParams[$key];
        }
        if (array_key_exists($key, $this->attributes)) {
            return $this->attributes[$key];
        }
        return $this->input($key, $default);
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function hasAttribute(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    /** True when a parameter was sent in body, files or query (even with a null value). */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->body)
            || array_key_exists($key, $this->files)
            || array_key_exists($key, $this->query);
    }

    /** Uploaded file array for a multipart field, or null. */
    public function file(string $key): ?array
    {
        $file = $this->files[$key] ?? null;
        return is_array($file) ? $file : null;
    }

    /**
     * Override a normalized parameter value (used by MethodValidator after JSON decoding).
     */
    public function setInput(string $key, mixed $value): void
    {
        unset($this->files[$key]);
        $this->body[$key] = $value;
    }

    /**
     * Get a parameter from body, files or query string.
     */
    public function input(string $key, mixed $default = null): mixed
    {
        if ($this->parseError !== null && $this->body === [] && $this->query !== [] && !array_key_exists($key, $this->query)) {
            throw TelegramApiException::badRequest($this->parseError);
        }
        if (array_key_exists($key, $this->body)) {
            return $this->body[$key];
        }
        if (array_key_exists($key, $this->files)) {
            return $this->files[$key];
        }
        if (array_key_exists($key, $this->query)) {
            return $this->query[$key];
        }
        if ($this->parseError !== null) {
            throw TelegramApiException::badRequest($this->parseError);
        }
        return $default;
    }

    public function all(): array
    {
        if ($this->parseError !== null) {
            throw TelegramApiException::badRequest($this->parseError);
        }
        return array_merge($this->query, $this->body);
    }

    public function json(): array
    {
        return $this->body;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->input($key, $default);
        return is_numeric($value) ? (int) $value : $default;
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        return is_scalar($value) ? (string) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->input($key, $default);
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $filtered = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $filtered ?? $default;
        }
        return (bool) $value;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth && preg_match('/Bearer\s+(.+)$/i', $auth, $matches)) {
            return trim($matches[1]);
        }
        return null;
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return $this->header('user-agent') ?? '';
    }
}
