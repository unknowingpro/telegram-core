<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Exception that maps directly to a Telegram Bot API error response:
 * { "ok": false, "error_code": N, "description": "...", "parameters": {...} }
 */
class TelegramApiException extends \RuntimeException
{
    private int $errorCode;
    private ?array $parameters;

    public function __construct(string $description, int $errorCode = 400, ?array $parameters = null)
    {
        parent::__construct($description, $errorCode);
        $this->errorCode = $errorCode;
        $this->parameters = $parameters;
    }

    public function getErrorCode(): int
    {
        return $this->errorCode;
    }

    public function getParameters(): ?array
    {
        return $this->parameters;
    }

    public static function badRequest(string $message): self
    {
        $message = self::withPrefix($message, 'Bad Request');
        return new self($message, 400);
    }

    public static function unauthorized(string $message = 'Unauthorized'): self
    {
        return new self($message, 401);
    }

    public static function forbidden(string $message): self
    {
        return new self(self::withPrefix($message, 'Forbidden'), 403);
    }

    public static function notFound(string $message = 'Not Found'): self
    {
        return new self($message, 404);
    }

    public static function conflict(string $message): self
    {
        return new self(self::withPrefix($message, 'Conflict'), 409);
    }

    public static function tooManyRequests(int $retryAfter, ?string $message = null): self
    {
        $message ??= 'Too Many Requests: retry after ' . $retryAfter;
        return new self($message, 429, ['retry_after' => max(1, $retryAfter)]);
    }

    private static function withPrefix(string $message, string $prefix): string
    {
        if (stripos($message, $prefix . ':') === 0) {
            return $message;
        }
        return $prefix . ': ' . $message;
    }
}
