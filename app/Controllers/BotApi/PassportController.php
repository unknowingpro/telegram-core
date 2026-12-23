<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Telegram Passport controller — setPassportDataErrors.
 */
class PassportController extends BotApiController
{
    private const SOURCES = [
        'data_field', 'front_side', 'reverse_side', 'selfie', 'file', 'files',
        'translation_file', 'translation_files', 'unspecified',
    ];

    /** setPassportDataErrors — validate and store passport element errors for a user. */
    public function setPassportDataErrors(Request $request, string $token = ''): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }

        $errors = $this->arrayParam($request, 'errors');
        if ($errors === []) {
            throw TelegramApiException::badRequest('errors must be a non-empty array');
        }

        $botId = $this->botUserId($request);
        $validated = [];
        foreach ($errors as $error) {
            if (!is_array($error)) {
                throw TelegramApiException::badRequest('errors are invalid');
            }
            $source = (string) ($error['source'] ?? '');
            $type = (string) ($error['type'] ?? '');
            $message = (string) ($error['message'] ?? '');
            if ($source === '' || !in_array($source, self::SOURCES, true)) {
                throw TelegramApiException::badRequest('errors.source is invalid');
            }
            if ($type === '' || mb_strlen($type) > 64) {
                throw TelegramApiException::badRequest('errors.type is invalid');
            }
            if ($message === '' || mb_strlen($message) > 512) {
                throw TelegramApiException::badRequest('errors.message is invalid');
            }
            if ($source === 'data_field') {
                if (empty($error['field_name']) || empty($error['data_hash'])) {
                    throw TelegramApiException::badRequest('errors.field_name and errors.data_hash are required for data_field errors');
                }
            } elseif (in_array($source, ['file'], true) && empty($error['file_hash'])) {
                throw TelegramApiException::badRequest('errors.file_hash is required for file errors');
            } elseif (in_array($source, ['files', 'translation_files'], true) && (!isset($error['file_hashes']) || !is_array($error['file_hashes']) || $error['file_hashes'] === [])) {
                throw TelegramApiException::badRequest('errors.file_hashes are required for files errors');
            }
            $validated[] = [
                'source' => $source,
                'type' => $type,
                'field_name' => isset($error['field_name']) ? (string) $error['field_name'] : null,
                'data_hash' => isset($error['data_hash']) ? (string) $error['data_hash'] : null,
                'message' => $error,
            ];
        }

        foreach ($validated as $error) {
            $this->db->table('passport_errors')->insert([
                'user_id' => $userId,
                'bot_id' => $botId,
                'type' => $error['type'],
                'source' => $error['source'],
                'field_name' => $error['field_name'],
                'data_hash' => $error['data_hash'],
                'message' => json_encode($error['message'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
        }

        return $this->ok(true);
    }
}
