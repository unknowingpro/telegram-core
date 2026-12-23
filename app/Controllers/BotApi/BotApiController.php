<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\BaseController;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;
use App\Services\BotApi\TelegramSerializer;

/**
 * Base class for every Bot API controller.
 * Provides resolved bot context, typed parameter accessors, chat/message
 * authorization helpers and Telegram-shaped responses.
 */
abstract class BotApiController extends BaseController
{
    protected TelegramSerializer $ser;
    protected ChatAccessService $access;

    public function __construct()
    {
        parent::__construct();
        $this->ser = new TelegramSerializer($this->db);
        $this->access = new ChatAccessService($this->db);
    }

    /** Authenticated bot_accounts row for this request. */
    protected function bot(Request $request): array
    {
        $bot = $request->attribute('bot');
        if (is_array($bot)) {
            return $bot;
        }
        // Fallback (direct controller calls in tests): resolve the token from route params.
        $token = $request->param('token');
        if (is_string($token) && $token !== '') {
            $row = $this->db->table('bot_accounts')->where('token', $token)->first();
            if ($row && hash_equals((string) $row['token'], $token)) {
                return $row;
            }
        }
        throw TelegramApiException::unauthorized();
    }

    protected function botUserId(Request $request): int
    {
        return (int) $this->bot($request)['user_id'];
    }

    protected function botUser(Request $request): array
    {
        $user = $request->attribute('bot_user');
        if (is_array($user)) {
            return $user;
        }
        $user = $this->ser->findUser($this->botUserId($request));
        if (!$user) {
            throw TelegramApiException::unauthorized();
        }
        return $user;
    }

    protected function ok(mixed $data = null, array $meta = []): Response
    {
        return Response::telegramOk($data);
    }

    protected function param(Request $request, string $key, mixed $default = null): mixed
    {
        return $request->input($key, $default);
    }

    protected function hasParam(Request $request, string $key): bool
    {
        return $request->has($key);
    }

    protected function strParam(Request $request, string $key, ?string $default = null): ?string
    {
        $value = $request->input($key);
        if ($value === null) {
            return $default;
        }
        return is_scalar($value) ? (string) $value : $default;
    }

    protected function intParam(Request $request, string $key, ?int $default = null): ?int
    {
        $value = $request->input($key);
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_numeric($value)) {
            throw TelegramApiException::badRequest("can't parse {$key}: Integer expected");
        }
        return (int) $value;
    }

    protected function floatParam(Request $request, string $key, ?float $default = null): ?float
    {
        $value = $request->input($key);
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_numeric($value)) {
            throw TelegramApiException::badRequest("can't parse {$key}: Float expected");
        }
        return (float) $value;
    }

    protected function boolParam(Request $request, string $key, bool $default = false): bool
    {
        if (!$request->has($key)) {
            return $default;
        }
        $value = $request->input($key);
        if (is_bool($value)) {
            return $value;
        }
        if (in_array($value, [0, 1, '0', '1'], true)) {
            return (bool) $value;
        }
        if (is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $parsed ?? $default;
        }
        return (bool) $value;
    }

    /** Decode a JSON-object parameter (array from JSON body or JSON string from form data). */
    protected function jsonParam(Request $request, string $key, mixed $default = null): mixed
    {
        $value = $request->input($key);
        if ($value === null) {
            return $default;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw TelegramApiException::badRequest("can't parse {$key}: JSON expected");
            }
            return $decoded;
        }
        return $value;
    }

    protected function arrayParam(Request $request, string $key): array
    {
        $value = $this->jsonParam($request, $key, []);
        if (!is_array($value)) {
            throw TelegramApiException::badRequest("can't parse {$key}: Array expected");
        }
        return $value;
    }

    /** Resolve chat_id / @username to a numeric chat id. */
    protected function chatId(Request $request, string $key = 'chat_id'): int
    {
        $raw = $request->input($key);
        if ($raw === null || $raw === '') {
            throw TelegramApiException::badRequest("required parameter \"{$key}\" is missing");
        }
        return $this->access->resolveChatId(is_int($raw) ? $raw : (string) $raw);
    }

    protected function requireChat(int|string $identifier): array
    {
        return $this->access->requireChat($identifier);
    }

    /** Chat must exist and the calling bot must be an active member. */
    protected function requireBotChat(Request $request, int|string|null $chatIdentifier = null): array
    {
        $chat = $this->requireChat($chatIdentifier ?? $this->chatId($request));
        $this->access->requireBotMember($chat, $this->botUserId($request));
        return $chat;
    }

    /** Chat must exist and the calling bot must be an admin (optionally with a specific permission). */
    protected function requireBotAdminChat(Request $request, ?string $permission = null, string $action = 'perform this action', int|string|null $chatIdentifier = null): array
    {
        $chat = $this->requireChat($chatIdentifier ?? $this->chatId($request));
        $this->access->requireBotAdmin($chat, $this->botUserId($request), $permission, $action);
        return $chat;
    }

    /** Resolve a target sender (chat_id string/int) with membership check of the bot. */
    protected function requireSenderChat(Request $request, string $key = 'chat_id'): array
    {
        $chat = $this->requireChat($this->chatId($request, $key));
        $this->access->requireBotMember($chat, $this->botUserId($request));
        return $chat;
    }

    protected function requireMessage(int $chatId, int $messageId, string $error = 'message not found'): array
    {
        return $this->access->requireMessage($chatId, $messageId, $error);
    }

    /** Next per-chat Telegram message id (call inside the same flow as the insert). */
    protected function nextMessageId(int $chatId): int
    {
        $chat = $this->db->table('chats')->where('id', $chatId)->first();
        $next = max(1, (int) ($chat['next_message_id'] ?? 1));
        $max = (int) ($this->db->rawFetch('SELECT COALESCE(MAX(message_id), 0) AS m FROM messages WHERE chat_id = ?', [$chatId])['m'] ?? 0);
        $next = max($next, $max + 1);
        $this->db->table('chats')->where('id', $chatId)->update(['next_message_id' => $next + 1]);
        return $next;
    }

    /** Generate a Telegram-like bot token for a new bot. */
    protected function generateBotToken(int $botUserId): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';
        $secret = '';
        for ($i = 0; $i < 35; $i++) {
            $secret .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $botUserId . ':' . $secret;
    }

    /** Default rights JSON array (as stored in chat_members.permissions). */
    protected function fullAdminRights(): array
    {
        return ChatAccessService::defaultAdminRights();
    }
}
