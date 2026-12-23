<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Forum topic methods (Bot API 10.5).
 * Every topic operation is scoped to both chat_id and message_thread_id.
 */
class ForumController extends BotApiController
{
    private const ICON_COLORS = [7322096, 16766590, 13338331, 9367192, 16749490, 16478047];
    private const DEFAULT_ICON_COLOR = 7322096;

    // ==================== TOPIC METHODS ====================

    /** createForumTopic — returns ForumTopic. */
    public function createForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $name = trim((string) $this->strParam($request, 'name', ''));
        $length = mb_strlen($name);
        if ($length < 1 || $length > 128) {
            throw TelegramApiException::badRequest('topic name must be 1-128 characters long');
        }

        $iconColor = $this->intParam($request, 'icon_color');
        if ($iconColor === null) {
            $iconColor = self::DEFAULT_ICON_COLOR;
        }
        if (!in_array($iconColor, self::ICON_COLORS, true)) {
            throw TelegramApiException::badRequest('invalid topic icon_color');
        }
        $iconEmojiId = $this->strParam($request, 'icon_custom_emoji_id');
        if ($iconEmojiId === '') {
            $iconEmojiId = null;
        }

        $threadId = $this->db->transaction(function ($db) use ($chat, $name, $iconColor, $iconEmojiId): int {
            $db->raw('SELECT id FROM chats WHERE id = ? FOR UPDATE', [$chat['id']]);
            $max = $db->rawFetch(
                'SELECT COALESCE(MAX(message_thread_id), 0) AS m FROM forum_topics WHERE chat_id = ?',
                [$chat['id']]
            );
            $next = max(1, ((int) ($max['m'] ?? 0)) + 1);
            $db->table('forum_topics')->insert([
                'chat_id' => $chat['id'],
                'message_thread_id' => $next,
                'name' => $name,
                'icon_color' => $iconColor,
                'icon_custom_emoji_id' => $iconEmojiId,
                'is_hidden' => 0,
                'is_closed' => 0,
                'is_general' => 0,
                'created_at' => now(),
            ]);
            return $next;
        });

        $topic = [
            'message_thread_id' => $threadId,
            'name' => $name,
            'icon_color' => $iconColor,
        ];
        if ($iconEmojiId !== null) {
            $topic['icon_custom_emoji_id'] = $iconEmojiId;
        }

        return $this->ok($topic);
    }

    public function editForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $threadId = (int) $this->intParam($request, 'message_thread_id');
        $topic = $this->requireTopic((int) $chat['id'], $threadId);

        $updates = [];
        if ($request->has('name')) {
            $name = trim((string) $this->strParam($request, 'name', ''));
            if ($name !== '') {
                if (mb_strlen($name) > 128) {
                    throw TelegramApiException::badRequest('topic name is too long');
                }
                $updates['name'] = $name;
            }
        }
        if ($request->has('icon_custom_emoji_id')) {
            $emojiId = (string) $this->strParam($request, 'icon_custom_emoji_id', '');
            $updates['icon_custom_emoji_id'] = $emojiId === '' ? null : $emojiId;
        }

        if ($updates !== []) {
            $this->db->table('forum_topics')->where('id', $topic['id'])->update($updates);
        }
        return $this->ok(true);
    }

    public function closeForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $threadId = (int) $this->intParam($request, 'message_thread_id');
        $topic = $this->requireTopic((int) $chat['id'], $threadId);
        $this->db->table('forum_topics')->where('id', $topic['id'])->update(['is_closed' => 1]);
        return $this->ok(true);
    }

    public function reopenForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $threadId = (int) $this->intParam($request, 'message_thread_id');
        $topic = $this->requireTopic((int) $chat['id'], $threadId);
        $this->db->table('forum_topics')->where('id', $topic['id'])->update(['is_closed' => 0]);
        return $this->ok(true);
    }

    public function deleteForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_delete_messages', 'delete messages');
        $threadId = (int) $this->intParam($request, 'message_thread_id');
        $topic = $this->requireTopic((int) $chat['id'], $threadId);

        $this->db->transaction(function ($db) use ($chat, $topic, $threadId): void {
            $messages = $db->table('messages')
                ->where('chat_id', $chat['id'])
                ->where('message_thread_id', $threadId)
                ->get();
            if ($messages !== []) {
                $internalIds = array_map(static fn (array $m): int => (int) $m['id'], $messages);
                foreach (array_chunk($internalIds, 500) as $chunk) {
                    $db->table('pinned_messages')
                        ->where('chat_id', $chat['id'])
                        ->whereIn('message_id', $chunk)
                        ->delete();
                }
            }
            $db->table('messages')
                ->where('chat_id', $chat['id'])
                ->where('message_thread_id', $threadId)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => now()]);
            $db->table('forum_topics')->where('id', $topic['id'])->delete();
        });

        return $this->ok(true);
    }

    public function unpinAllForumTopicMessages(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_pin_messages', 'unpin messages');
        $threadId = (int) $this->intParam($request, 'message_thread_id');
        $this->requireTopic((int) $chat['id'], $threadId);

        $internalIds = $this->db->table('messages')
            ->where('chat_id', $chat['id'])
            ->where('message_thread_id', $threadId)
            ->get();
        $ids = array_map(static fn (array $m): int => (int) $m['id'], $internalIds);
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->table('pinned_messages')
                ->where('chat_id', $chat['id'])
                ->whereIn('message_id', $chunk)
                ->delete();
        }

        return $this->ok(true);
    }

    /** getForumTopicIconStickers — fixed catalog of custom emoji stickers usable as topic icons. */
    public function getForumTopicIconStickers(Request $request, string $token = ''): Response
    {
        $catalog = [
            ['5368324170671202286', '📌'], ['5368324170671202287', '🔥'], ['5368324170671202288', '⭐'],
            ['5368324170671202289', '📢'], ['5368324170671202290', '💡'], ['5368324170671202291', '✅'],
            ['5368324170671202292', '🎯'], ['5368324170671202293', '📚'], ['5368324170671202294', '🎮'],
            ['5368324170671202295', '🎵'], ['5368324170671202296', '⚽'], ['5368324170671202297', '🎉'],
        ];
        $stickers = [];
        foreach ($catalog as [$customEmojiId, $emoji]) {
            $stickers[] = [
                'file_id' => 'forum_icon_' . $customEmojiId,
                'file_unique_id' => 'forum_icon_u_' . substr($customEmojiId, -8),
                'type' => 'custom_emoji',
                'width' => 100,
                'height' => 100,
                'is_animated' => false,
                'is_video' => false,
                'emoji' => $emoji,
                'set_name' => 'forum_topic_icons',
                'custom_emoji_id' => $customEmojiId,
            ];
        }
        return $this->ok($stickers);
    }

    // ==================== GENERAL TOPIC ====================

    public function hideGeneralForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $general = $this->requireGeneralTopic((int) $chat['id']);
        // Hiding automatically closes an open General topic.
        $this->db->table('forum_topics')->where('id', $general['id'])->update([
            'is_hidden' => 1,
            'is_closed' => 1,
        ]);
        return $this->ok(true);
    }

    public function unhideGeneralForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $general = $this->requireGeneralTopic((int) $chat['id']);
        $this->db->table('forum_topics')->where('id', $general['id'])->update(['is_hidden' => 0]);
        return $this->ok(true);
    }

    public function editGeneralForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $general = $this->requireGeneralTopic((int) $chat['id']);
        $name = trim((string) $this->strParam($request, 'name', ''));
        $length = mb_strlen($name);
        if ($length < 1 || $length > 128) {
            throw TelegramApiException::badRequest('topic name must be 1-128 characters long');
        }
        $this->db->table('forum_topics')->where('id', $general['id'])->update(['name' => $name]);
        return $this->ok(true);
    }

    public function closeGeneralForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $general = $this->requireGeneralTopic((int) $chat['id']);
        $this->db->table('forum_topics')->where('id', $general['id'])->update(['is_closed' => 1]);
        return $this->ok(true);
    }

    public function reopenGeneralForumTopic(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_manage_topics', 'manage topics');
        $general = $this->requireGeneralTopic((int) $chat['id']);
        // Reopening also unhides a hidden General topic.
        $this->db->table('forum_topics')->where('id', $general['id'])->update([
            'is_closed' => 0,
            'is_hidden' => 0,
        ]);
        return $this->ok(true);
    }

    public function unpinAllGeneralForumTopicMessages(Request $request, string $token = ''): Response
    {
        $chat = $this->requireForumChat($request, 'can_pin_messages', 'unpin messages');
        $general = $this->requireGeneralTopic((int) $chat['id']);

        $rows = $this->db->table('messages')
            ->where('chat_id', $chat['id'])
            ->where('message_thread_id', $general['message_thread_id'])
            ->get();
        $ids = array_map(static fn (array $m): int => (int) $m['id'], $rows);
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->table('pinned_messages')
                ->where('chat_id', $chat['id'])
                ->whereIn('message_id', $chunk)
                ->delete();
        }

        return $this->ok(true);
    }

    // ==================== PRIVATE HELPERS ====================

    /**
     * Resolve chat_id and enforce forum rules:
     *  - forum supergroup: bot must be an administrator with $permission;
     *  - private chat: bot needs has_topics_enabled and must be a member.
     */
    private function requireForumChat(Request $request, string $permission, string $action): array
    {
        $chat = $this->requireChat($this->chatId($request));
        $botId = $this->botUserId($request);

        if ($chat['type'] === 'private') {
            $this->access->requireBotMember($chat, $botId);
            if (empty($this->bot($request)['has_topics_enabled'])) {
                throw TelegramApiException::badRequest('the chat is not a forum');
            }
            return $chat;
        }

        if ($chat['type'] !== 'supergroup' || empty($chat['is_forum'])) {
            throw TelegramApiException::badRequest('the chat is not a forum');
        }
        $this->access->requireBotAdmin($chat, $botId, $permission, $action);
        return $chat;
    }

    private function requireTopic(int $chatId, int $threadId): array
    {
        $topic = $this->db->table('forum_topics')
            ->where('chat_id', $chatId)
            ->where('message_thread_id', $threadId)
            ->first();
        if (!$topic) {
            throw TelegramApiException::badRequest('topic not found');
        }
        return $topic;
    }

    private function requireGeneralTopic(int $chatId): array
    {
        $topic = $this->db->table('forum_topics')
            ->where('chat_id', $chatId)
            ->where('is_general', 1)
            ->first();
        if (!$topic) {
            throw TelegramApiException::badRequest('general topic not found');
        }
        return $topic;
    }
}
