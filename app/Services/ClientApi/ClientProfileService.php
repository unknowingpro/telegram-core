<?php
declare(strict_types=1);

namespace App\Services\ClientApi;

use App\Core\Database;
use App\Services\BotApi\TelegramSerializer;

/**
 * Shared helpers for the client profile domain: contacts, blocks, profile photos
 * and common chats.
 */
class ClientProfileService
{
    private Database $db;
    private TelegramSerializer $ser;

    public function __construct(?Database $db = null, ?TelegramSerializer $ser = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = $ser ?? new TelegramSerializer($this->db);
    }

    public function findUser(int $userId): ?array
    {
        return $this->db->table('users')->where('id', $userId)->first();
    }

    public function contactRow(int $ownerId, int $contactUserId): ?array
    {
        return $this->db->table('contacts')
            ->where('user_id', $ownerId)
            ->where('contact_user_id', $contactUserId)
            ->first();
    }

    public function isBlocked(int $ownerId, int $targetUserId): bool
    {
        return $this->db->table('user_blocks')
            ->where('user_id', $ownerId)
            ->where('blocked_user_id', $targetUserId)
            ->exists();
    }

    /**
     * Contact object with the embedded Telegram User.
     *
     * @return array{user: ?array, first_name: string, last_name: ?string, note: ?string, is_close_friend: bool, is_blocked: bool, share_phone: bool}
     */
    public function contactPayload(array $contact, ?array $user = null): array
    {
        $ownerId = (int) $contact['user_id'];
        $targetId = (int) $contact['contact_user_id'];
        $user ??= $this->findUser($targetId);

        $first = trim((string) ($contact['first_name'] ?? ''));
        if ($first === '') {
            $first = (string) ($user['first_name'] ?? '');
        }
        $last = $contact['last_name'] ?? null;
        if ($last === null || trim((string) $last) === '') {
            $userLast = $user['last_name'] ?? null;
            $last = $userLast !== null && $userLast !== '' ? (string) $userLast : null;
        } else {
            $last = trim((string) $last);
        }
        $note = $contact['note'] ?? null;
        if ($note !== null && trim((string) $note) === '') {
            $note = null;
        }

        return [
            'user' => $user !== null ? ($this->ser->user($user) ?? []) : null,
            'first_name' => $first,
            'last_name' => $last,
            'note' => $note,
            'is_close_friend' => (bool) (int) ($contact['is_close_friend'] ?? 0),
            'is_blocked' => $this->isBlocked($ownerId, $targetId),
            'share_phone' => (bool) (int) ($contact['share_phone'] ?? 0),
        ];
    }

    /**
     * @return array{total_count: int, photos: array<int, array<int, array<string, mixed>>>}
     */
    public function profilePhotos(int $userId): array
    {
        $rows = $this->db->table('profile_photos')
            ->where('user_id', $userId)
            ->orderBy('position', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();
        $photos = [];
        foreach ($rows as $row) {
            $photos[] = [$this->ser->photoSize($row)];
        }
        return ['total_count' => count($photos), 'photos' => $photos];
    }

    /**
     * Common group/supergroup/channel chats of two users.
     *
     * @return array{count: int, chats: array<int, array<string, mixed>>}
     */
    public function commonChats(int $userId, int $peerId, int $limit = 100): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->db->rawFetchAll(
            "SELECT c.* FROM chats c
             JOIN chat_members a ON a.chat_id = c.id AND a.user_id = ? AND a.is_sender_chat = 0
               AND a.status IN ('creator','administrator','member','restricted')
             JOIN chat_members b ON b.chat_id = c.id AND b.user_id = ? AND b.is_sender_chat = 0
               AND b.status IN ('creator','administrator','member','restricted')
             WHERE c.type IN ('group','supergroup','channel')
             ORDER BY c.id ASC LIMIT {$limit}",
            [$userId, $peerId]
        );
        $chats = [];
        foreach ($rows as $row) {
            $chat = $this->ser->chat($row);
            if ($chat !== null) {
                $chats[] = $chat;
            }
        }
        return ['count' => count($chats), 'chats' => $chats];
    }

    /**
     * Stored privacy settings of a user with defaults (same defaults as MeController).
     *
     * @return array<string, string>
     */
    public function privacy(int $userId): array
    {
        $settings = [
            'last_seen' => 'everybody',
            'profile_photo' => 'everybody',
            'stories' => 'everybody',
            'calls' => 'everybody',
            'voice_messages' => 'everybody',
            'bio' => 'everybody',
            'gifts' => 'everybody',
            'phone_number' => 'nobody',
        ];
        $row = $this->db->table('user_settings')->where('user_id', $userId)->first();
        if ($row) {
            $stored = json_decode_array($row['privacy'] ?? null, []);
            foreach ($settings as $key => $default) {
                if (isset($stored[$key]) && is_string($stored[$key]) && in_array($stored[$key], ['everybody', 'contacts', 'nobody'], true)) {
                    $settings[$key] = $stored[$key];
                }
            }
        }
        return $settings;
    }

    /** Whether $viewerId may see the $key privacy scope of $ownerId (self always allowed). */
    public function privacyAllows(int $ownerId, ?int $viewerId, string $key): bool
    {
        if ($viewerId !== null && $viewerId === $ownerId) {
            return true;
        }
        $value = $this->privacy($ownerId)[$key] ?? 'everybody';
        if ($value === 'everybody') {
            return true;
        }
        if ($value === 'contacts' && $viewerId !== null) {
            return $this->contactRow($ownerId, $viewerId) !== null;
        }
        return false;
    }

    public function commonChatsCount(int $userId, int $peerId): int
    {
        $row = $this->db->rawFetch(
            "SELECT COUNT(*) AS n FROM chats c
             JOIN chat_members a ON a.chat_id = c.id AND a.user_id = ? AND a.is_sender_chat = 0
               AND a.status IN ('creator','administrator','member','restricted')
             JOIN chat_members b ON b.chat_id = c.id AND b.user_id = ? AND b.is_sender_chat = 0
               AND b.status IN ('creator','administrator','member','restricted')
             WHERE c.type IN ('group','supergroup','channel')",
            [$userId, $peerId]
        );
        return (int) ($row['n'] ?? 0);
    }
}
