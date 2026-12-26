<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — forum topics of a supergroup.
 */
class TopicController extends ClientApiController
{
    private const DEFAULT_ICON_COLOR = 7322096;

    /** GET /api/chats/{id}/topics */
    public function index(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireForum($chat);

        $isAdmin = $this->isAdmin($member);
        $rows = $this->db->table('forum_topics')
            ->where('chat_id', $chat['id'])
            ->orderBy('message_thread_id', 'ASC')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            if ((int) $row['is_hidden'] === 1 && !$isAdmin) {
                continue;
            }
            $out[] = $this->serializeTopic($row);
        }
        return $this->ok($out);
    }

    /** POST /api/chats/{id}/topics */
    public function store(Request $request, string $id): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireForum($chat);
        $this->requireRight($member, 'can_manage_topics', 'manage topics');

        $name = trim((string) $request->input('name', ''));
        $length = mb_strlen($name);
        if ($length < 1 || $length > 128) {
            throw TelegramApiException::badRequest('topic name must be 1-128 characters long');
        }

        $iconColor = self::DEFAULT_ICON_COLOR;
        if ($request->has('icon_color') && $request->input('icon_color') !== '' && $request->input('icon_color') !== null) {
            $rawColor = $request->input('icon_color');
            if (!is_numeric($rawColor)) {
                throw TelegramApiException::badRequest('invalid icon_color');
            }
            $iconColor = (int) $rawColor;
        }

        $emojiId = $this->emojiIdInput($request);
        $chatId = (int) $chat['id'];

        $threadId = $this->db->transaction(function (Database $db) use ($chatId, $name, $iconColor, $emojiId): int {
            $db->raw('SELECT id FROM chats WHERE id = ? FOR UPDATE', [$chatId]);
            $max = $db->rawFetch(
                'SELECT COALESCE(MAX(message_thread_id), 0) AS m FROM forum_topics WHERE chat_id = ?',
                [$chatId]
            );
            $next = max(1, ((int) ($max['m'] ?? 0)) + 1);
            $db->table('forum_topics')->insert([
                'chat_id' => $chatId,
                'message_thread_id' => $next,
                'name' => $name,
                'icon_color' => $iconColor,
                'icon_custom_emoji_id' => $emojiId,
                'is_hidden' => 0,
                'is_closed' => 0,
                'is_general' => 0,
                'created_at' => now(),
            ]);
            return $next;
        });

        $row = $this->topicRow($chatId, $threadId);
        return $this->ok($this->serializeTopic($row));
    }

    /** POST|PATCH /api/chats/{id}/topics/{threadId} */
    public function update(Request $request, string $id, string $threadId): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireForum($chat);
        $this->requireRight($member, 'can_manage_topics', 'manage topics');

        $row = $this->topicRow((int) $chat['id'], $this->routeInt($threadId, 'thread id'));
        $updates = [];

        if ($request->has('name')) {
            $name = trim((string) $request->input('name', ''));
            $length = mb_strlen($name);
            if ($length < 1 || $length > 128) {
                throw TelegramApiException::badRequest('topic name must be 1-128 characters long');
            }
            $updates['name'] = $name;
        }
        if ($request->has('icon_color')) {
            $rawColor = $request->input('icon_color');
            if (!is_numeric($rawColor)) {
                throw TelegramApiException::badRequest('invalid icon_color');
            }
            $updates['icon_color'] = (int) $rawColor;
        }
        if ($request->has('icon_custom_emoji_id')) {
            $updates['icon_custom_emoji_id'] = $this->emojiIdInput($request);
        }
        if ($request->has('is_closed')) {
            $updates['is_closed'] = $request->bool('is_closed', false) ? 1 : 0;
        }
        if ($request->has('is_hidden')) {
            $updates['is_hidden'] = $request->bool('is_hidden', false) ? 1 : 0;
        }
        if ($updates === []) {
            throw TelegramApiException::badRequest('no fields to update');
        }

        $updates['updated_at'] = now();
        $this->db->table('forum_topics')->where('id', $row['id'])->update($updates);
        $fresh = $this->db->table('forum_topics')->where('id', $row['id'])->first();
        return $this->ok($this->serializeTopic($fresh));
    }

    /** DELETE /api/chats/{id}/topics/{threadId} */
    public function destroy(Request $request, string $id, string $threadId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireForum($chat);
        $this->requireRight($member, 'can_manage_topics', 'manage topics');

        $row = $this->topicRow((int) $chat['id'], $this->routeInt($threadId, 'thread id'));
        if ((int) $row['is_general'] === 1) {
            throw TelegramApiException::badRequest("general topic can't be deleted");
        }
        $this->db->table('forum_topics')->where('id', $row['id'])->delete();
        return $this->ok(true);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function requireForum(array $chat): void
    {
        if (($chat['type'] ?? '') !== 'supergroup' || empty($chat['is_forum'])) {
            throw TelegramApiException::badRequest('chat is not a forum');
        }
    }

    private function topicRow(int $chatId, int $threadId): array
    {
        $row = $this->db->table('forum_topics')
            ->where('chat_id', $chatId)
            ->where('message_thread_id', $threadId)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('topic not found');
        }
        return $row;
    }

    /** icon_custom_emoji_id: empty/null clears, max 64 chars. */
    private function emojiIdInput(Request $request): ?string
    {
        $raw = $request->input('icon_custom_emoji_id');
        if ($raw === null) {
            return null;
        }
        if (!is_scalar($raw)) {
            throw TelegramApiException::badRequest('invalid icon_custom_emoji_id');
        }
        $emojiId = trim((string) $raw);
        if ($emojiId === '') {
            return null;
        }
        if (mb_strlen($emojiId) > 64) {
            throw TelegramApiException::badRequest('icon_custom_emoji_id is too long');
        }
        return $emojiId;
    }

    private function serializeTopic(array $row): array
    {
        return [
            'message_thread_id' => (int) $row['message_thread_id'],
            'name' => (string) $row['name'],
            'icon_color' => (int) $row['icon_color'],
            'icon_custom_emoji_id' => $row['icon_custom_emoji_id'] !== null ? (string) $row['icon_custom_emoji_id'] : null,
            'is_closed' => (bool) ($row['is_closed'] ?? false),
            'is_hidden' => (bool) ($row['is_hidden'] ?? false),
            'is_general' => (bool) ($row['is_general'] ?? false),
        ];
    }
}
