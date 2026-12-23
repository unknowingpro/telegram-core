<?php
declare(strict_types=1);

namespace App\Services\BotApi;

use App\Core\Database;

/**
 * File access policy shared by getFile, /file/bot<token>/<path>, /file/{file_id}
 * and the client API media endpoints.
 * A bot may read a file it uploaded, a file uploaded by a user it shares a chat with,
 * or a file referenced in a message of a chat where the bot is an active member.
 * A user may read a file they uploaded, a file uploaded by a bot they share a chat with,
 * or a file referenced in a message of a chat where the user is an active member.
 */
class MediaAccessService
{
    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function canBotAccessMedia(array $media, int $botUserId): bool
    {
        if ((int) ($media['owner_bot_id'] ?? 0) === $botUserId) {
            return true;
        }
        $uploader = (int) ($media['user_id'] ?? 0);
        if ($uploader === $botUserId) {
            return true;
        }
        if ($uploader > 0) {
            $shared = $this->db->rawFetch(
                "SELECT 1 AS ok
                 FROM chat_members me
                 JOIN chat_members other ON other.chat_id = me.chat_id AND other.user_id = ?
                 WHERE me.user_id = ? AND me.status IN ('creator','administrator','member','restricted')
                 LIMIT 1",
                [$uploader, $botUserId]
            );
            if ($shared) {
                return true;
            }
        }
        return $this->isFileReferenced((string) ($media['file_id'] ?? ''), $botUserId);
    }

    public function canUserAccessMedia(array $media, int $userId): bool
    {
        if ((int) ($media['user_id'] ?? 0) === $userId) {
            return true;
        }
        // File uploaded by a bot the user shares a chat with, or referenced in a chat where the user is a member.
        $uploaderBot = (int) ($media['owner_bot_id'] ?? 0);
        if ($uploaderBot > 0) {
            $shared = $this->db->rawFetch(
                "SELECT 1 AS ok
                 FROM chat_members me
                 JOIN chat_members bot ON bot.chat_id = me.chat_id AND bot.user_id = ?
                 WHERE me.user_id = ? AND me.status IN ('creator','administrator','member','restricted')
                 LIMIT 1",
                [$uploaderBot, $userId]
            );
            if ($shared) {
                return true;
            }
        }
        return $this->isFileReferenced((string) ($media['file_id'] ?? ''), $userId);
    }

    /**
     * True when the file is attached as media in a non-deleted message of a chat
     * where the accessor is an active member. Only structured media payloads are
     * matched (exact file_id in content_data), never user-writable text/captions.
     */
    private function isFileReferenced(string $fileId, int $accessorUserId): bool
    {
        if ($fileId === '') {
            return false;
        }
        $needle = addcslashes($fileId, '\\%_');
        $rows = $this->db->rawFetchAll(
            "SELECT m.content_data
             FROM messages m
             JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = ?
             WHERE m.deleted_at IS NULL
               AND cm.status IN ('creator','administrator','member','restricted')
               AND m.content_data IS NOT NULL
               AND m.content_data LIKE ?",
            [$accessorUserId, '%' . $needle . '%']
        );
        foreach ($rows as $row) {
            $data = json_decode((string) ($row['content_data'] ?? ''), true);
            if (is_array($data) && $this->containsFileId($data, $fileId)) {
                return true;
            }
        }
        return false;
    }

    /** Recursively look for an exact "file_id" value inside a decoded content_data payload. */
    private function containsFileId(array $node, string $fileId): bool
    {
        foreach ($node as $key => $value) {
            if ($key === 'file_id' && is_string($value) && $value === $fileId) {
                return true;
            }
            if (is_array($value) && $this->containsFileId($value, $fileId)) {
                return true;
            }
        }
        return false;
    }
}
