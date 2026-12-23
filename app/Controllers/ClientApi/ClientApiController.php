<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\BaseController;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;
use App\Services\BotApi\MessageStore;
use App\Services\BotApi\TelegramSerializer;
use App\Services\BotApi\UpdateQueue;

/**
 * Base controller for client (user) API controllers.
 * Provides the authenticated user, common validation and shared services.
 */
abstract class ClientApiController extends BaseController
{
    protected TelegramSerializer $ser;
    protected ChatAccessService $access;
    protected MessageStore $messages;
    protected UpdateQueue $queue;

    public function __construct()
    {
        parent::__construct();
        $this->ser = new TelegramSerializer($this->db);
        $this->access = new ChatAccessService($this->db);
        $this->queue = new UpdateQueue($this->db, $this->ser);
        $this->messages = new MessageStore($this->db, $this->queue);
    }

    protected function ok(mixed $data = null, array $meta = []): Response
    {
        return Response::telegramOk($data);
    }

    /** Authenticated user row attached by AuthMiddleware. */
    protected function user(Request $request): array
    {
        $user = $request->attribute('user');
        if (!is_array($user)) {
            throw TelegramApiException::unauthorized();
        }
        return $user;
    }

    protected function userId(Request $request): int
    {
        return (int) $this->user($request)['id'];
    }

    /** Resolve a numeric chat id from a route segment (supports negative ids and @username). */
    protected function routeChatId(string $raw): int
    {
        $raw = trim($raw);
        if (preg_match('/^-?\d+$/', $raw) === 1) {
            return (int) $raw;
        }
        try {
            return $this->access->resolveChatId($raw);
        } catch (TelegramApiException) {
            throw TelegramApiException::badRequest('chat not found');
        }
    }

    /**
     * Chat must exist and the caller must be an active member.
     *
     * @return array{0: array, 1: array} [chat row, member row]
     */
    protected function requireMember(Request $request, string $chatIdRaw): array
    {
        $chatId = $this->routeChatId($chatIdRaw);
        $chat = $this->db->table('chats')->where('id', $chatId)->first();
        if (!$chat) {
            throw TelegramApiException::badRequest('chat not found');
        }
        $member = $this->access->getMember($chatId, $this->userId($request));
        if (!$this->access->isActiveMember($member)) {
            throw TelegramApiException::forbidden('user is not a member of the chat');
        }
        return [$chat, $member];
    }

    protected function isAdmin(array $member): bool
    {
        return in_array($member['status'], ['creator', 'administrator'], true);
    }

    protected function hasRight(array $member, string $permission): bool
    {
        if ($member['status'] === 'creator') {
            return true;
        }
        if ($member['status'] !== 'administrator') {
            return false;
        }
        $rights = json_decode_array($member['permissions'] ?? null, []);
        return !empty($rights[$permission]);
    }

    /** Parse a positive integer route segment (messageId / userId). */
    protected function routeInt(string $raw, string $name): int
    {
        if (preg_match('/^-?\d+$/', trim($raw)) !== 1) {
            throw TelegramApiException::badRequest("invalid {$name}");
        }
        return (int) $raw;
    }

    protected function jsonArrayInput(Request $request, string $key): ?array
    {
        if (!$request->has($key)) {
            return null;
        }
        $value = $request->input($key);
        if ($value === null || $value === '') {
            return null; // absent value, empty form field or explicit JSON null behaves like an omitted field
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw TelegramApiException::badRequest("can't parse {$key}: JSON expected");
            }
            $value = $decoded;
        }
        if (!is_array($value)) {
            throw TelegramApiException::badRequest("can't parse {$key}: Array expected");
        }
        return $value;
    }
}
