<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\BaseController;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\UpdateQueue;

/**
 * Inbound update receiver: POST /webhook/{token}.
 *
 * Accepts an externally submitted Update for a bot. The bot token must be valid,
 * an active webhook must be configured for the bot, and — when the webhook has a
 * secret_token — the X-Telegram-Bot-Api-Secret-Token header must match it.
 * Valid updates are queued for the bot (delivered by the webhook worker).
 */
class WebhookController extends BaseController
{
    private const MAX_BODY_BYTES = 1048576; // 1 MiB

    public function handle(Request $request, string $token): Response
    {
        // Enforce on the bytes actually read, not only on the (optional) Content-Length header.
        if ($request->rawBodyLength() > self::MAX_BODY_BYTES || (int) $request->header('content-length') > self::MAX_BODY_BYTES) {
            throw TelegramApiException::badRequest('request body is too large');
        }

        $bot = $this->db->table('bot_accounts')->where('token', $token)->first();
        if (!$bot || !hash_equals((string) $bot['token'], $token)) {
            throw TelegramApiException::unauthorized();
        }
        if (!(int) $bot['is_active'] || (int) ($bot['is_logged_out'] ?? 0)) {
            throw TelegramApiException::unauthorized();
        }

        $botUserId = (int) $bot['user_id'];
        $webhook = $this->db->table('webhooks')
            ->where('user_id', $botUserId)
            ->where('is_active', 1)
            ->first();
        if (!$webhook || trim((string) $webhook['url']) === '') {
            throw TelegramApiException::forbidden('webhook is not configured for this bot');
        }

        $secret = (string) ($webhook['secret_token'] ?? '');
        if ($secret !== '') {
            $provided = $request->header('x-telegram-bot-api-secret-token');
            if ($provided === null) {
                $provided = $request->header('x-webhook-secret');
            }
            if (!is_string($provided) || !hash_equals($secret, $provided)) {
                throw TelegramApiException::forbidden('invalid secret token');
            }
        }

        $contentType = strtolower((string) $request->header('content-type'));
        if (!str_contains($contentType, 'application/json')) {
            throw TelegramApiException::badRequest('Content-Type must be application/json');
        }

        // Throws TelegramApiException::badRequest on malformed JSON.
        $payload = $request->all();
        if ($payload === [] || !is_array($payload)) {
            throw TelegramApiException::badRequest('Invalid JSON payload');
        }

        $updateType = null;
        foreach (UpdateQueue::TYPES as $type) {
            if (array_key_exists($type, $payload)) {
                $updateType = $type;
                break;
            }
        }
        if ($updateType === null) {
            throw TelegramApiException::badRequest('unknown update type');
        }
        if (!is_array($payload[$updateType])) {
            throw TelegramApiException::badRequest("can't parse {$updateType}: object expected");
        }

        (new UpdateQueue($this->db))->push($botUserId, $updateType, $payload[$updateType]);

        return Response::ok(true);
    }
}
