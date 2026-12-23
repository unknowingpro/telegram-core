<?php
declare(strict_types=1);

namespace App\Services\BotApi;

/**
 * Loads the pinned Telegram Bot API 10.5 specification (resources/telegram/bot-api-10.5.json)
 * and exposes method/type lookups. Case-insensitive method lookup matches Telegram's routing.
 */
class SpecRegistry
{
    private static ?self $instance = null;
    private array $spec = [];
    private array $methods = [];
    private array $methodsLower = [];
    private array $types = [];

    private function __construct()
    {
        $path = BASE_PATH . '/resources/telegram/bot-api-10.5.json';
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Telegram spec not found at {$path}");
        }
        $spec = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->spec = $spec;
        foreach ($spec['methods'] as $method) {
            $this->methods[$method['method']] = $method;
            $this->methodsLower[strtolower($method['method'])] = $method;
        }
        foreach ($spec['types'] as $type) {
            $this->types[$type['type']] = $type;
        }
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function version(): string
    {
        return (string) ($this->spec['api_version'] ?? 'unknown');
    }

    /** @return array<string, mixed>|null */
    public function method(string $name): ?array
    {
        return $this->methods[$name] ?? $this->methodsLower[strtolower($name)] ?? null;
    }

    /** @return array<int, array<string, mixed>> */
    public function methods(): array
    {
        return array_values($this->methods);
    }

    /** @return array<string, mixed>|null */
    public function type(string $name): ?array
    {
        return $this->types[$name] ?? null;
    }

    /** @return array<int, array<string, mixed>> */
    public function types(): array
    {
        return array_values($this->types);
    }

    /** @return array<int, string> */
    public function methodNames(): array
    {
        return array_keys($this->methods);
    }
}
