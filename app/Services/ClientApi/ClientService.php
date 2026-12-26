<?php
declare(strict_types=1);

namespace App\Services\ClientApi;

use App\Core\Database;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;

/**
 * Helper service for the client API: private chat creation, id allocation and
 * chat summaries.
 */
class ClientService
{
    private Database $db;
    private ChatAccessService $access;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->access = new ChatAccessService($this->db);
    }

    /** Find a user by username (with or without a leading @), case-insensitively. */
    public function findUserByUsername(string $username): ?array
    {
        $username = ltrim(trim($username), '@');
        if ($username === '') {
            return null;
        }
        return $this->db->rawFetch(
            'SELECT * FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1',
            [$username]
        );
    }

    /** Find an existing private chat that contains both users as active members. */
    public function findPrivateChatBetween(int $userA, int $userB): ?array
    {
        return $this->db->rawFetch(
            "SELECT c.* FROM chats c
             JOIN chat_members a ON a.chat_id = c.id AND a.user_id = ?
             JOIN chat_members b ON b.chat_id = c.id AND b.user_id = ?
             WHERE c.type = 'private'
               AND a.status IN ('creator','administrator','member','restricted')
               AND b.status IN ('creator','administrator','member','restricted')
             ORDER BY c.id ASC LIMIT 1",
            [$userA, $userB]
        );
    }

    /**
     * Find or create the private chat between two users and return the chat row.
     */
    public function ensurePrivateChat(int $userId, int $peerId): array
    {
        $existing = $this->findPrivateChatBetween($userId, $peerId);
        if ($existing) {
            return $existing;
        }

        $peer = $this->db->table('users')->where('id', $peerId)->first();
        if (!$peer) {
            throw TelegramApiException::badRequest('user not found');
        }

        $chatId = $this->allocatePrivateChatId($userId, $peerId);

        $this->db->table('chats')->insert([
            'id' => $chatId,
            'type' => 'private',
            'title' => null,
            'username' => null,
            'first_name' => (string) ($peer['first_name'] ?? ''),
            'last_name' => $peer['last_name'] ?? null,
            'member_count' => 0,
            'next_message_id' => 1,
            'owner_id' => $userId,
            'accepted_gift_types' => json_encode(ChatAccessService::defaultAcceptedGiftTypes()),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->ensureChatPermissions($chatId);
        $this->access->addMember($chatId, $userId, 'member');
        $this->access->addMember($chatId, $peerId, 'member');
        $this->access->refreshMemberCount($chatId);

        return $this->db->table('chats')->where('id', $chatId)->first();
    }

    private function allocatePrivateChatId(int $userId, int $peerId): int
    {
        // Prefer the peer's user id (Telegram convention: private chat id = peer user id).
        foreach ([$peerId, $userId] as $candidate) {
            if ($candidate > 0 && !$this->db->table('chats')->where('id', $candidate)->exists()) {
                return $candidate;
            }
        }
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $candidate = -random_int(100_000_000, 999_999_999);
            if (!$this->db->table('chats')->where('id', $candidate)->exists()) {
                return $candidate;
            }
        }
        throw new \RuntimeException('Unable to allocate a private chat id');
    }

    /** Allocate a new group / supergroup / channel id. */
    public function allocateGroupChatId(string $type): int
    {
        for ($attempt = 0; $attempt < 25; $attempt++) {
            if ($type === 'supergroup' || $type === 'channel') {
                $candidate = -(1_000_000_000_000 + random_int(1000, 9_999_999_999));
            } else {
                $candidate = -random_int(100_000_000, 999_999_999);
            }
            if (!$this->db->table('chats')->where('id', $candidate)->exists()) {
                return $candidate;
            }
        }
        throw new \RuntimeException('Unable to allocate a chat id');
    }

    /** Ensure a chat_permissions row with default flags exists. */
    public function ensureChatPermissions(int $chatId): void
    {
        $exists = $this->db->table('chat_permissions')->where('chat_id', $chatId)->exists();
        if ($exists) {
            return;
        }
        $row = ['chat_id' => $chatId];
        foreach (array_keys(ChatAccessService::defaultPermissions()) as $flag) {
            $row[$flag] = 1;
        }
        $row['can_send_media'] = 1;
        $row['can_send_other'] = 1;
        $row['can_add_members'] = 1;
        $this->db->table('chat_permissions')->insert($row);
    }

    public function lastMessage(int $chatId, ?int $clearedBefore = null): ?array
    {
        $sql = 'SELECT * FROM messages WHERE chat_id = ? AND deleted_at IS NULL AND is_ephemeral = 0';
        $bindings = [$chatId];
        if ($clearedBefore !== null && $clearedBefore > 0) {
            $sql .= ' AND message_id > ?';
            $bindings[] = $clearedBefore;
        }
        $sql .= ' ORDER BY message_id DESC LIMIT 1';
        return $this->db->rawFetch($sql, $bindings);
    }

    public function unreadCount(int $chatId, int $userId, ?int $lastReadMessageId, ?int $clearedBefore = null): int
    {
        // Messages up to the later of last-read and cleared-history are not unread.
        $threshold = max((int) ($lastReadMessageId ?? 0), $clearedBefore !== null ? (int) $clearedBefore : 0);
        return $this->db->table('messages')
            ->where('chat_id', $chatId)
            ->where('deleted_at', null)
            ->where('is_ephemeral', 0)
            ->where('sender_id', '<>', $userId)
            ->where('message_id', '>', $threshold)
            ->count();
    }

    /** Members visible to a participant (excludes sender-chat pseudo members). */
    public function chatMembers(int $chatId): array
    {
        return $this->db->table('chat_members')
            ->where('chat_id', $chatId)
            ->where('is_sender_chat', 0)
            ->orderBy('id', 'ASC')
            ->get();
    }
}
