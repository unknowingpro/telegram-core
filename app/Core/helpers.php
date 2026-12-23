<?php
declare(strict_types=1);

use App\Core\Response;

if (!function_exists('env')) {
    /**
     * Get an environment variable with default.
     * Reads $_ENV / $_SERVER (populated by vlucas/phpdotenv) and falls back to getenv().
     */
    function env(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null) {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        $lower = strtolower((string) $value);
        if (in_array($lower, ['true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($lower, ['false', 'no', 'off'], true)) {
            return false;
        }

        return $value;
    }
}

if (!function_exists('dd')) {
    function dd(mixed ...$vars): never
    {
        foreach ($vars as $var) {
            echo '<pre>' . print_r($var, true) . '</pre>';
        }
        exit(1);
    }
}

if (!function_exists('abort')) {
    function abort(string $message, int $code = 400): never
    {
        Response::error($message, $code)->send();
        exit;
    }
}

if (!function_exists('json_response')) {
    function json_response(mixed $data, int $code = 200): Response
    {
        return new Response($code, $data);
    }
}

if (!function_exists('now')) {
    /** Current timestamp in UTC (MySQL DATETIME format). */
    function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}

if (!function_exists('generate_token')) {
    function generate_token(int $length = 32): string
    {
        return bin2hex(random_bytes($length));
    }
}

if (!function_exists('slugify')) {
    function slugify(string $text): string
    {
        $text = preg_replace('~[^\pL\d]+~u', '-', $text);
        $text = preg_replace('~[^-_\w]+~', '', $text);
        $text = trim($text, '-');
        $text = preg_replace('~-+~', '-', $text);
        return strtolower($text);
    }
}

if (!function_exists('json_decode_array')) {
    /**
     * Decode a JSON string / array / object into an array. Returns $default for invalid input.
     */
    function json_decode_array(mixed $value, array $default = []): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            return (array) $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : $default;
        }
        return $default;
    }
}
