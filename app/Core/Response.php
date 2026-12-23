<?php
declare(strict_types=1);

namespace App\Core;

/**
 * JSON response helper.
 * Success: { ok: true, result: ... }  — mirrors the Telegram Bot API envelope.
 * Error:   { ok: false, error_code: N, description: "...", parameters?: {...} }
 */
class Response
{
    private int $statusCode;
    private array $headers;
    private mixed $body;

    public function __construct(int $statusCode = 200, mixed $body = null, array $headers = [])
    {
        $this->statusCode = $statusCode;
        $this->body = $body;
        $this->headers = array_merge([
            'Content-Type' => 'application/json; charset=utf-8',
        ], $headers);
    }

    public static function ok(mixed $data = null, array $meta = []): self
    {
        $response = [
            'ok' => true,
            'result' => $data,
        ];
        if ($meta) {
            $response['meta'] = $meta;
        }
        return new self(200, $response);
    }

    public static function telegramOk(mixed $result): self
    {
        return self::ok($result);
    }

    public static function error(string $description, int $errorCode = 400, ?array $parameters = null): self
    {
        $error = [
            'ok' => false,
            'error_code' => $errorCode,
            'description' => $description,
        ];
        if ($parameters !== null) {
            $error['parameters'] = $parameters;
        }
        $response = new self($errorCode, $error);
        // Telegram clients honor both parameters.retry_after and the HTTP Retry-After header.
        if ($errorCode === 429 && isset($parameters['retry_after'])) {
            $response->headers['Retry-After'] = (string) max(1, (int) $parameters['retry_after']);
        }
        return $response;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->statusCode);
            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}");
            }
        }

        if (is_array($this->body) || is_object($this->body)) {
            echo json_encode(
                $this->body,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
        } elseif (is_bool($this->body)) {
            echo $this->body ? 'true' : 'false';
        } elseif ($this->body !== null) {
            echo $this->body;
        }
    }

    public function statusCode(): int { return $this->statusCode; }
    public function body(): mixed { return $this->body; }
    public function headers(): array { return $this->headers; }
}
