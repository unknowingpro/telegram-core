<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — global search across the caller's chats, users and public chats,
 * plus public @username resolution.
 */
class SearchController extends ClientApiController
{
    /** GET /api/search?q=&limit=&offset= */
    public function index(Request $request): Response
    {
        $uid = $this->userId($request);
        $qRaw = $request->input('q');
        $q = is_string($qRaw) ? trim($qRaw) : '';
        if ($q === '') {
            throw TelegramApiException::badRequest('query is required');
        }
        if (mb_strlen($q) > 256) {
            throw TelegramApiException::badRequest('query is too long');
        }

        $limit = (int) $request->input('limit', 20);
        $limit = max(1, min(50, $limit));
        $offset = max(0, (int) $request->input('offset', 0));

        $like = '%' . addcslashes($q, '\\%_') . '%';

        // Messages from chats where the caller is an active member, respecting per-member cleared history.
        $messageRows = $this->db->rawFetchAll(
            "SELECT m.* FROM messages m
             JOIN chat_members cm ON cm.chat_id = m.chat_id
                AND cm.user_id = ? AND cm.is_sender_chat = 0
                AND cm.status IN ('creator','administrator','member','restricted')
             WHERE m.deleted_at IS NULL AND m.is_ephemeral = 0
               AND m.message_id > COALESCE(cm.cleared_before_message_id, 0)
               AND (m.`text` LIKE ? OR m.caption LIKE ?)
             ORDER BY m.date DESC, m.id DESC
             LIMIT {$limit} OFFSET {$offset}",
            [$uid, $like, $like]
        );
        $messages = [];
        foreach ($messageRows as $row) {
            $messages[] = [
                'chat' => $this->ser->chat((int) $row['chat_id']),
                'message' => $this->ser->message($row),
            ];
        }

        $userRows = $this->db->rawFetchAll(
            "SELECT * FROM users
             WHERE id <> ?
               AND (username LIKE ? OR first_name LIKE ? OR CONCAT(first_name, ' ', COALESCE(last_name, '')) LIKE ?)
             ORDER BY id ASC LIMIT 10",
            [$uid, $like, $like, $like]
        );
        $users = [];
        foreach ($userRows as $row) {
            $user = $this->ser->user($row);
            if ($user !== null) {
                $users[] = $user;
            }
        }

        $chatRows = $this->db->rawFetchAll(
            "SELECT * FROM chats
             WHERE type IN ('group','supergroup','channel')
               AND username IS NOT NULL AND username <> ''
               AND (username LIKE ? OR title LIKE ?)
             ORDER BY id ASC LIMIT 10",
            [$like, $like]
        );
        $chats = [];
        foreach ($chatRows as $row) {
            $chat = $this->ser->chat($row);
            if ($chat !== null) {
                $chats[] = $chat;
            }
        }

        return $this->ok([
            'messages' => $messages,
            'users' => $users,
            'chats' => $chats,
        ]);
    }

    /** GET /api/resolve/{username} */
    public function resolve(Request $request, string $username): Response
    {
        $name = ltrim(trim($username), '@');
        if ($name === '') {
            throw TelegramApiException::badRequest('username not found');
        }

        $chat = $this->db->rawFetch(
            "SELECT * FROM chats WHERE LOWER(username) = LOWER(?) AND type <> 'private' LIMIT 1",
            [$name]
        );
        if ($chat) {
            return $this->ok(['type' => 'chat', 'chat' => $this->ser->chatFullInfo($chat)]);
        }

        $user = $this->db->rawFetch('SELECT * FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1', [$name]);
        if ($user) {
            return $this->ok(['type' => 'user', 'user' => $this->ser->user($user)]);
        }

        throw TelegramApiException::badRequest('username not found');
    }
}
