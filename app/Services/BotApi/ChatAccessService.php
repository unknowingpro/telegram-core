<?php
declare(strict_types=1);

namespace App\Services\BotApi;

use App\Core\Database;
use App\Core\TelegramApiException;

/**
 * Chat lookup and authorization policy shared by all Bot API controllers.
 */
class ChatAccessService
{
    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function findChat(int $chatId): ?array
    {
        return $this->db->table('chats')->where('id', $chatId)->first();
    }

    /**
     * Resolve a Telegram chat identifier (integer id or @username) to a numeric chat id.
     * Does not verify that the chat exists.
     */
    public function resolveChatId(int|string $identifier): int
    {
        if (is_int($identifier) || preg_match('/^-?\d+$/', trim((string) $identifier)) === 1) {
            return (int) $identifier;
        }
        $username = ltrim(trim((string) $identifier), '@');
        if ($username !== '') {
            $chat = $this->db->table('chats')->where('username', $username)->first();
            if ($chat) {
                return (int) $chat['id'];
            }
            $user = $this->db->table('users')->where('username', $username)->first();
            if ($user) {
                $private = $this->findPrivateChatWithUser((int) $user['id']);
                if ($private) {
                    return (int) $private['id'];
                }
                return (int) $user['id'];
            }
        }
        throw TelegramApiException::badRequest('chat not found');
    }

    /**
     * Find a private chat containing $userId. When $peerUserId is given, the chat must
     * also contain that peer as an active member (e.g. the calling bot), so callers can
     * never reach a private chat the peer is not part of.
     */
    public function findPrivateChatWithUser(int $userId, ?int $peerUserId = null): ?array
    {
        if ($peerUserId === null) {
            return $this->db->rawFetch(
                "SELECT c.* FROM chats c
                 JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = ?
                 WHERE c.type = 'private' ORDER BY c.id ASC LIMIT 1",
                [$userId]
            );
        }
        return $this->db->rawFetch(
            "SELECT c.* FROM chats c
             JOIN chat_members a ON a.chat_id = c.id AND a.user_id = ?
             JOIN chat_members b ON b.chat_id = c.id AND b.user_id = ?
             WHERE c.type = 'private'
               AND a.is_sender_chat = 0 AND a.is_member = 1
               AND a.status IN ('creator','administrator','member','restricted')
               AND b.is_sender_chat = 0 AND b.is_member = 1
               AND b.status IN ('creator','administrator','member','restricted')
             ORDER BY c.id ASC LIMIT 1",
            [$userId, $peerUserId]
        );
    }

    /** Find or create the private chat row for a human user (id = user id, or existing private chat). */
    public function ensurePrivateChatForUser(int $userId): array
    {
        $chat = $this->findPrivateChatWithUser($userId);
        if ($chat) {
            return $chat;
        }
        $user = $this->db->table('users')->where('id', $userId)->first();
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }
        $chatId = $userId;
        if ($this->findChat($chatId)) {
            // Collision (e.g. a group already uses this id): allocate a synthetic negative private id.
            $chatId = -(900000000000 + ($userId % 1000000000));
        }
        $this->db->table('chats')->insert([
            'id' => $chatId,
            'type' => 'private',
            'username' => $user['username'],
            'first_name' => $user['first_name'],
            'last_name' => $user['last_name'],
            'member_count' => 1,
            'owner_id' => $userId,
            'accepted_gift_types' => json_encode(self::defaultAcceptedGiftTypes()),
            'next_message_id' => 1,
        ]);
        $this->addMember($chatId, $userId, 'member');
        return $this->findChat($chatId);
    }

    public function requireChat(int|string $identifier): array
    {
        $chatId = is_int($identifier) ? $identifier : $this->resolveChatId($identifier);
        $chat = $this->findChat($chatId);
        if (!$chat) {
            throw TelegramApiException::badRequest('chat not found');
        }
        return $chat;
    }

    public function getMember(int $chatId, int $userId): ?array
    {
        return $this->db->table('chat_members')
            ->where('chat_id', $chatId)
            ->where('user_id', $userId)
            ->first();
    }

    public function addMember(int $chatId, int $userId, string $status = 'member', array $extra = []): void
    {
        $existing = $this->getMember($chatId, $userId);
        $role = in_array($status, ['creator', 'owner'], true) ? 'owner' : ($status === 'administrator' || $status === 'admin' ? 'admin' : 'member');
        $statusValue = $status === 'owner' ? 'creator' : ($status === 'admin' ? 'administrator' : $status);

        if ($existing) {
            $this->db->table('chat_members')->where('id', $existing['id'])->update(array_merge([
                'status' => $statusValue,
                'role' => $role,
                'is_member' => in_array($statusValue, ['creator', 'administrator', 'member', 'restricted'], true) ? 1 : 0,
                'updated_at' => now(),
            ], $extra));
            return;
        }

        $this->db->table('chat_members')->insert(array_merge([
            'chat_id' => $chatId,
            'user_id' => $userId,
            'status' => $statusValue,
            'role' => $role,
            'is_member' => in_array($statusValue, ['creator', 'administrator', 'member', 'restricted'], true) ? 1 : 0,
            'joined_at' => now(),
        ], $extra));

        $this->refreshMemberCount($chatId);
    }

    public function refreshMemberCount(int $chatId): void
    {
        $count = $this->db->table('chat_members')
            ->where('chat_id', $chatId)
            ->whereIn('status', ['creator', 'administrator', 'member', 'restricted'])
            ->count();
        $this->db->table('chats')->where('id', $chatId)->update(['member_count' => $count]);
    }

    public function isMember(?array $member): bool
    {
        return $member !== null
            && !(int) ($member['is_sender_chat'] ?? 0)
            && in_array($member['status'], ['creator', 'administrator', 'member'], true);
    }

    public function isActiveMember(?array $member): bool
    {
        return $member !== null && $this->isMember($member)
            || ($member !== null && $member['status'] === 'restricted' && (int) ($member['is_member'] ?? 1) === 1);
    }

    public function isAdmin(?array $member): bool
    {
        return $member !== null && in_array($member['status'], ['creator', 'administrator'], true);
    }

    /** @return array<string, bool> */
    public function memberRights(?array $member): array
    {
        if (!$member) {
            return [];
        }
        if ($member['status'] === 'creator') {
            return array_map(static fn () => true, self::defaultAdminRights());
        }
        $rights = json_decode_array($member['permissions'] ?? null, []);
        return is_array($rights) ? $rights : [];
    }

    public function hasPermission(array $member, string $permission): bool
    {
        if ($member['status'] === 'creator') {
            return true;
        }
        if ($member['status'] !== 'administrator') {
            return false;
        }
        $rights = $this->memberRights($member);
        return !empty($rights[$permission]);
    }

    /** Bot must be an active member of the chat. Returns the chat row and the bot member row. */
    public function requireBotMember(array $chat, int $botId): array
    {
        $member = $this->getMember((int) $chat['id'], $botId);
        if (!$this->isActiveMember($member)) {
            throw TelegramApiException::forbidden('bot is not a member of the chat');
        }
        return $member;
    }

    /** Bot must be an administrator (or creator) of the chat, optionally holding $permission. */
    public function requireBotAdmin(array $chat, int $botId, ?string $permission = null, string $action = 'perform this action'): array
    {
        $member = $this->requireBotMember($chat, $botId);
        if ($this->isAdmin($member)) {
            return $member;
        }
        if ($permission === null) {
            throw TelegramApiException::forbidden('not enough rights to ' . $action);
        }
        // Non-admin members may still hold explicit per-member permissions (e.g. pin).
        if (!empty($chat['permissions'])) {
            $perms = json_decode_array($chat['permissions'], []);
            if (!empty($perms[$permission])) {
                return $member;
            }
        }
        throw TelegramApiException::forbidden('not enough rights to ' . $action);
    }

    public function messageByApiId(int $chatId, int $messageId): ?array
    {
        return $this->db->table('messages')
            ->where('chat_id', $chatId)
            ->where('message_id', $messageId)
            ->whereNull('deleted_at')
            ->first();
    }

    public function requireMessage(int $chatId, int $messageId, string $error = 'message not found'): array
    {
        $row = $this->messageByApiId($chatId, $messageId);
        if (!$row) {
            throw TelegramApiException::badRequest($error);
        }
        return $row;
    }

    /** Bot may edit/delete its own messages, or any message when it is admin with the right permission. */
    public function canManageMessage(array $message, int $botId, ?array $botMember = null, ?string $permission = null): bool
    {
        if ((int) ($message['sender_id'] ?? 0) === $botId && empty($message['sender_chat_id'])) {
            return true;
        }
        if ($botMember === null) {
            return false;
        }
        if ($this->isAdmin($botMember)) {
            if ($permission === null) {
                return true;
            }
            return $this->hasPermission($botMember, $permission);
        }
        return false;
    }

    public static function defaultAdminRights(): array
    {
        return [
            'is_anonymous' => false,
            'can_manage_chat' => true,
            'can_delete_messages' => true,
            'can_manage_video_chats' => true,
            'can_restrict_members' => true,
            'can_promote_members' => true,
            'can_change_info' => true,
            'can_invite_users' => true,
            'can_post_stories' => true,
            'can_edit_stories' => true,
            'can_delete_stories' => true,
            'can_post_messages' => true,
            'can_edit_messages' => true,
            'can_pin_messages' => true,
            'can_manage_topics' => true,
            'can_manage_direct_messages' => true,
            'can_manage_tags' => true,
            'can_send_welcome_messages' => true,
        ];
    }

    public static function defaultAcceptedGiftTypes(): array
    {
        return [
            'unlimited_gifts' => true,
            'limited_gifts' => true,
            'unique_gifts' => true,
            'premium_subscription' => true,
            'gifts_from_channels' => true,
        ];
    }

    public static function defaultPermissions(): array
    {
        return [
            'can_send_messages' => true,
            'can_send_audios' => true,
            'can_send_documents' => true,
            'can_send_photos' => true,
            'can_send_videos' => true,
            'can_send_video_notes' => true,
            'can_send_voice_notes' => true,
            'can_send_polls' => true,
            'can_send_other_messages' => true,
            'can_add_web_page_previews' => true,
            'can_react_to_messages' => true,
            'can_edit_tag' => true,
            'can_change_info' => true,
            'can_invite_users' => true,
            'can_pin_messages' => true,
            'can_manage_topics' => true,
        ];
    }
}
