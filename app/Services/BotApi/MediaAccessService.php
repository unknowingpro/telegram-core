<?php
declare(strict_types=1);

namespace App\Services\BotApi;

use App\Core\Database;

/**
 * File access policy shared by getFile, /file/bot<token>/<path> and /file/{file_id}.
 * A bot may read a file it uploaded, a file uploaded by a user it shares a chat with,
 * or a file referenced in messages of a chat where the bot is an active member.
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
        // Referenced in a message inside a chat where the bot is a member.
        $referenced = $this->db->rawFetch(
            "SELECT 1 AS ok
             FROM messages m
             JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = ?
             WHERE m.deleted_at IS NULL
               AND cm.status IN ('creator','administrator','member','restricted')
               AND (m.content_data LIKE ? OR m.caption LIKE ? OR m.extra LIKE ?)
             LIMIT 1",
            [$botUserId, '%' . $media['file_id'] . '%', '%' . $media['file_id'] . '%', '%' . $media['file_id'] . '%']
        );
        return $referenced !== null;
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
        $referenced = $this->db->rawFetch(
            "SELECT 1 AS ok
             FROM messages m
             JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = ?
             WHERE m.deleted_at IS NULL
               AND cm.status IN ('creator','administrator','member','restricted')
               AND (m.content_data LIKE ? OR m.caption LIKE ? OR m.extra LIKE ?)
             LIMIT 1",
            [$userId, '%' . $media['file_id'] . '%', '%' . $media['file_id'] . '%', '%' . $media['file_id'] . '%']
        );
        return $referenced !== null;
    }
}
