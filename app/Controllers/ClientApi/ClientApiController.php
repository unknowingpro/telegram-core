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
use App\Services\ChatPermissionService;
use App\Services\ClientApi\ClientService;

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
    protected ChatPermissionService $perm;
    protected ClientService $client;

    public function __construct()
    {
        parent::__construct();
        $this->ser = new TelegramSerializer($this->db);
        $this->access = new ChatAccessService($this->db);
        $this->queue = new UpdateQueue($this->db, $this->ser);
        $this->messages = new MessageStore($this->db, $this->queue);
        $this->perm = new ChatPermissionService($this->db);
        $this->client = new ClientService($this->db);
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

    /** Load a chat row by numeric id or throw 400 chat not found. */
    protected function chatRow(int $chatId): array
    {
        $chat = $this->db->table('chats')->where('id', $chatId)->first();
        if (!$chat) {
            throw TelegramApiException::badRequest('chat not found');
        }
        return $chat;
    }

    /** Active member row for another user in a chat or throw 400 user is not a member of the chat. */
    protected function memberRow(int $chatId, int $userId): array
    {
        $member = $this->access->getMember($chatId, $userId);
        if (!$member || !$this->access->isActiveMember($member)) {
            throw TelegramApiException::badRequest('user is not a member of the chat');
        }
        return $member;
    }

    /** Creator always passes; an administrator passes when $right is null or held; members never pass. */
    protected function requireRight(array $member, ?string $right, string $action): void
    {
        if (($member['status'] ?? '') === 'creator') {
            return;
        }
        if (($member['status'] ?? '') === 'administrator' && ($right === null || $this->access->hasPermission($member, $right))) {
            return;
        }
        throw TelegramApiException::forbidden('not enough rights to ' . $action);
    }

    /** Creator-only action. */
    protected function requireOwner(array $member, string $action): void
    {
        if (($member['status'] ?? '') !== 'creator') {
            throw TelegramApiException::forbidden('not enough rights to ' . $action);
        }
    }

    /** Creator or administrator (no specific right required). */
    protected function requireAdminOnly(array $member, string $action): void
    {
        if (!$this->isAdmin($member)) {
            throw TelegramApiException::forbidden('not enough rights to ' . $action);
        }
    }

    /**
     * Per-member chat settings with defaults.
     * mute_until: -1 = muted forever, 0 = not muted, otherwise a unix timestamp.
     *
     * @return array{is_pinned: bool, is_archived: bool, is_muted: bool, mute_until: int, folder_id: ?int, draft_text: ?string, draft_date: ?int, cleared_before_message_id: int}
     */
    protected function chatSettings(array $member): array
    {
        $rawMute = $member['mute_until'] !== null ? (int) $member['mute_until'] : 0;
        $now = time();
        $forever = $rawMute === 2147483647;
        $active = $forever || $rawMute > $now;
        return [
            'is_pinned' => (bool) ($member['is_pinned'] ?? 0),
            'is_archived' => (bool) ($member['is_archived'] ?? 0),
            'is_muted' => $active,
            'mute_until' => $forever ? -1 : ($active ? $rawMute : 0),
            'folder_id' => ($member['folder_id'] ?? null) !== null ? (int) $member['folder_id'] : null,
            'draft_text' => $member['draft_text'] ?? null,
            'draft_date' => ($member['draft_date'] ?? null) !== null ? (int) $member['draft_date'] : null,
            'cleared_before_message_id' => (int) ($member['cleared_before_message_id'] ?? 0),
        ];
    }

    /**
     * In a private chat, enforce the block state between the two members.
     * The peer having blocked the sender blocks the send; the sender blocking the peer does too.
     */
    protected function assertNotBlocked(int $chatId, int $senderId): void
    {
        $chat = $this->db->table('chats')->where('id', $chatId)->first();
        if (!$chat || ($chat['type'] ?? '') !== 'private') {
            return;
        }
        $peer = $this->db->rawFetch(
            "SELECT user_id FROM chat_members
             WHERE chat_id = ? AND user_id <> ? AND is_sender_chat = 0
               AND status IN ('creator','administrator','member','restricted') LIMIT 1",
            [$chatId, $senderId]
        );
        if (!$peer) {
            return;
        }
        $peerId = (int) $peer['user_id'];
        if ($this->db->table('user_blocks')->where('user_id', $peerId)->where('blocked_user_id', $senderId)->exists()) {
            throw TelegramApiException::forbidden('you are blocked in this chat');
        }
        if ($this->db->table('user_blocks')->where('user_id', $senderId)->where('blocked_user_id', $peerId)->exists()) {
            throw TelegramApiException::forbidden('user is blocked');
        }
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
