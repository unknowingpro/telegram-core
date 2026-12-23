<?php
declare(strict_types=1);

namespace App\Services\BotApi;

use App\Core\Request;
use App\Core\TelegramApiException;

/**
 * Spec-driven request validation for every Bot API method.
 *
 * - Required parameters must be present and non-empty (per spec.json).
 * - JSON-serialized objects/arrays (sent as JSON strings in form data) are decoded
 *   in place so controllers always receive PHP arrays.
 * - Basic type checks follow the spec type strings, including unions
 *   ("Integer or String"), arrays ("Array of X") and InputFile uploads.
 */
class MethodValidator
{
    public function __construct(private ?SpecRegistry $spec = null)
    {
        $this->spec ??= SpecRegistry::instance();
    }

    /**
     * Validate the request against the method spec. Mutates the request body
     * (decoded JSON parameters) and returns the method spec.
     *
     * @return array<string, mixed>
     */
    public function validate(string $methodName, Request $request): array
    {
        $method = $this->spec->method($methodName);
        if ($method === null) {
            throw TelegramApiException::notFound();
        }

        foreach ($method['parameters'] ?? [] as $param) {
            $name = $param['name'];
            $present = $request->has($name);

            if (!$present) {
                if (!empty($param['required'])) {
                    throw TelegramApiException::badRequest("required parameter \"{$name}\" is missing");
                }
                continue;
            }

            $value = $request->input($name);

            if ($value === null || $value === '') {
                if (!empty($param['required'])) {
                    throw TelegramApiException::badRequest("required parameter \"{$name}\" is missing");
                }
                continue;
            }

            $normalized = $this->normalizeValue($name, (string) $param['type'], $value);
            $request->setInput($name, $normalized);
        }

        return $method;
    }

    private function normalizeValue(string $name, string $typeSpec, mixed $value): mixed
    {
        $alternatives = $this->alternatives($typeSpec);

        // Decode JSON strings for object/array parameters.
        if (is_string($value)) {
            $trimmed = ltrim($value);
            $looksJson = $trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[');
            if ($looksJson && !$this->allowsPlainString($alternatives)) {
                $decoded = json_decode($value, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw TelegramApiException::badRequest("can't parse {$name}: JSON expected");
                }
                $value = $decoded;
            }
        }

        foreach ($alternatives as $alt) {
            if ($this->matchesType($alt, $value, $name)) {
                return $this->coerce($alt, $value);
            }
        }

        throw TelegramApiException::badRequest("can't parse {$name}: {$typeSpec} expected");
    }

    /** @return array<int, string> */
    private function alternatives(string $typeSpec): array
    {
        $parts = preg_split('/\s+or\s+/', trim($typeSpec)) ?: [$typeSpec];
        return array_values(array_filter(array_map('trim', $parts), static fn ($p) => $p !== ''));
    }

    /** True when a plain (non-JSON) string is a valid representation of the type. */
    private function allowsPlainString(array $alternatives): bool
    {
        foreach ($alternatives as $alt) {
            if (in_array(strtolower($alt), ['string', 'inputfile', 'integer or string'], true)) {
                return true;
            }
        }
        return false;
    }

    private function matchesType(string $alt, mixed $value, string $name): bool
    {
        $lower = strtolower($alt);

        if ($lower === 'string') {
            return is_string($value) || is_int($value) || is_float($value);
        }
        if ($lower === 'integer') {
            return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1);
        }
        if ($lower === 'float') {
            return is_float($value) || is_int($value) || (is_string($value) && is_numeric($value));
        }
        if ($lower === 'boolean' || $lower === 'true') {
            return is_bool($value)
                || in_array($value, [0, 1, '0', '1'], true)
                || in_array(strtolower((string) $value), ['true', 'false'], true);
        }
        if (str_starts_with($lower, 'array of ')) {
            if (!is_array($value)) {
                return false;
            }
            // Accept both JSON arrays and JSON objects decoded into associative arrays for "Array of X" params.
            if (is_string($value) && (str_starts_with($value, '{') || str_starts_with($value, '['))) {
                $decoded = json_decode($value, true);
                return is_array($decoded);
            }
            return true;
        }
        if ($lower === 'inputfile') {
            return is_array($value) && isset($value['tmp_name']);
        }

        // Named Telegram object / union (e.g. ReplyParameters, InputMedia, InlineKeyboardMarkup)
        return is_array($value);
    }

    private function coerce(string $alt, mixed $value): mixed
    {
        $lower = strtolower($alt);
        if ($lower === 'integer') {
            return (int) $value;
        }
        if ($lower === 'float') {
            return (float) $value;
        }
        if ($lower === 'boolean' || $lower === 'true') {
            if (is_bool($value)) {
                return $value;
            }
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }
        if ($lower === 'string') {
            return is_string($value) ? $value : (string) $value;
        }
        return $value;
    }
}
