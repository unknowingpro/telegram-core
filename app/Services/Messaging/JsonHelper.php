<?php
declare(strict_types=1);

namespace App\Services\Messaging;

/**
 * Shared JSON encoding for messaging value objects.
 */
trait JsonHelper
{
    private function encodeJson(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }
}
