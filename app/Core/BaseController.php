<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\FileService;

/**
 * Base controller with common helpers. All controllers extend this.
 * Bot API controllers extend App\Controllers\BotApi\BotApiController instead.
 */
abstract class BaseController
{
    protected Database $db;
    private ?FileService $fileService = null;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    /**
     * Resolve the bot's user id from a bot token (real lookup, never a hash).
     */
    protected function getBotId(string $token): int
    {
        $bot = $this->db->table('bot_accounts')->where('token', $token)->first();
        return $bot ? (int) $bot['user_id'] : 0;
    }

    protected function ok(mixed $data = null, array $meta = []): Response
    {
        return Response::ok($data, $meta);
    }

    protected function error(string $message, int $code = 400, ?array $details = null): Response
    {
        return Response::error($message, $code, $details);
    }

    protected function required(Request $request, string $key): mixed
    {
        $value = $request->input($key);
        if ($value === null || $value === '') {
            throw new \InvalidArgumentException("Required parameter: {$key}");
        }
        return $value;
    }

    protected function input(Request $request, string $key, mixed $default = null): mixed
    {
        return $request->input($key, $default);
    }

    protected function intInput(Request $request, string $key, int $default = 0): int
    {
        return $request->int($key, $default);
    }

    protected function stringInput(Request $request, string $key, string $default = ''): string
    {
        return $request->string($key, $default);
    }

    protected function boolInput(Request $request, string $key, bool $default = false): bool
    {
        return $request->bool($key, $default);
    }

    /**
     * Resolve an input file from the request.
     *
     * If the request field contains a PHP file upload array (multipart/form-data),
     * saves the file to disk via FileService and returns the generated file_id.
     * If it's already a string (file_id reference) or attach:// reference, returns it.
     */
    protected function resolveFileUpload(Request $request, string $field, int|string $userId, ?string $customFileIdPrefix = null): ?string
    {
        $value = $request->input($field);

        if ($value === null) {
            return null;
        }

        if (is_array($value) && isset($value['tmp_name']) && $value['tmp_name'] !== '') {
            $this->fileService ??= new FileService();
            $result = $this->fileService->storeUpload($value, $userId, $customFileIdPrefix);
            return $result['file_id'];
        }

        if (is_string($value) && $value !== '') {
            if (str_starts_with($value, 'attach://')) {
                $attachField = substr($value, 9);
                $attachValue = $request->input($attachField);
                if (is_array($attachValue) && isset($attachValue['tmp_name']) && $attachValue['tmp_name'] !== '') {
                    $this->fileService ??= new FileService();
                    $result = $this->fileService->storeUpload($attachValue, $userId, $customFileIdPrefix);
                    return $result['file_id'];
                }
            }
            return $value;
        }

        return null;
    }
}
