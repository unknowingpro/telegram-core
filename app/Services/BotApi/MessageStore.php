<?php
declare(strict_types=1);

namespace App\Services\BotApi;

use App\Core\Database;
use App\Core\TelegramApiException;

/**
 * Low-level message persistence shared by Bot API controllers and the client API.
 *
 * Handles per-chat Telegram message ids, content storage, and queuing the resulting
 * update to chat members.
 */
class MessageStore
{
    private Database $db;
    private UpdateQueue $queue;

    public function __construct(?Database $db = null, ?UpdateQueue $queue = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->queue = $queue ?? new UpdateQueue($this->db);
    }

    /**
     * Create a message row.
     *
     * $payload keys (all optional unless noted):
     *   text, caption, entities, caption_entities, reply_markup, link_preview_options,
     *   reply_to_message_id, reply_parameters, media_group_id, message_thread_id,
     *   business_connection_id, sender_chat_id, via_bot_id, forward_origin, quote,
     *   external_reply, reply_to_story, is_topic_message, is_automatic_forward,
     *   has_protected_content, has_media_spoiler, show_caption_above_media,
     *   author_signature, sender_boost_count, sender_business_bot_id, effect_id,
     *   ephemeral_message_id, is_paid_post, paid_star_count, sender_tag, is_protected,
     *   extra (array), date (int), edit_date (int), content_data (for non-text types)
     * $options:
     *   content_type (default "text"), skip_queue (bool), queue_exclude_user_id (int),
     *   update_type (string, default message/edited_message/channel_post)
     *
     * @return array The stored messages row.
     */
    public function create(int $chatId, ?int $senderId, array $payload = [], array $options = []): array
    {
        $chat = $this->db->table('chats')->where('id', $chatId)->first();
        if (!$chat) {
            throw TelegramApiException::badRequest('chat not found');
        }

        $contentType = (string) ($options['content_type'] ?? 'text');
        $date = (int) ($payload['date'] ?? time());

        // Channel posts belong to the channel itself: they carry sender_chat and no personal from.
        $posterId = $senderId;
        if (($chat['type'] ?? '') === 'channel') {
            $payload['sender_chat_id'] = $chatId;
            $senderId = null;
        }

        $jsonFields = [
            'entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'reply_parameters',
            'content_data', 'forward_origin', 'quote', 'external_reply', 'reply_to_story', 'extra',
        ];

        $row = [
            'chat_id' => $chatId,
            'sender_id' => $senderId,
            'sender_chat_id' => $payload['sender_chat_id'] ?? null,
            'date' => $date,
            'business_connection_id' => $payload['business_connection_id'] ?? null,
            'message_thread_id' => $payload['message_thread_id'] ?? null,
            'reply_to_message_id' => $payload['reply_to_message_id'] ?? null,
            'media_group_id' => $payload['media_group_id'] ?? null,
            'content_type' => $contentType,
            'text' => $payload['text'] ?? null,
            'caption' => $payload['caption'] ?? null,
            'edit_date' => $payload['edit_date'] ?? null,
            'is_topic_message' => !empty($payload['message_thread_id']) || !empty($payload['is_topic_message']) ? 1 : 0,
            'is_automatic_forward' => !empty($payload['is_automatic_forward']) ? 1 : 0,
            'has_protected_content' => !empty($payload['has_protected_content']) ? 1 : 0,
            'has_media_spoiler' => !empty($payload['has_media_spoiler']) ? 1 : 0,
            'show_caption_above_media' => !empty($payload['show_caption_above_media']) ? 1 : 0,
            'author_signature' => $payload['author_signature'] ?? null,
            'via_bot_id' => $payload['via_bot_id'] ?? null,
            'sender_boost_count' => $payload['sender_boost_count'] ?? null,
            'sender_business_bot_id' => $payload['sender_business_bot_id'] ?? null,
            'effect_id' => $payload['effect_id'] ?? null,
            'ephemeral_message_id' => $payload['ephemeral_message_id'] ?? null,
            'is_paid_post' => !empty($payload['is_paid_post']) ? 1 : 0,
            'paid_star_count' => $payload['paid_star_count'] ?? null,
            'sender_tag' => $payload['sender_tag'] ?? null,
            'is_protected' => !empty($payload['is_protected']) ? 1 : 0,
            'views' => (int) ($payload['views'] ?? 0),
            'created_at' => date('Y-m-d H:i:s', $date),
        ];

        foreach ($jsonFields as $field) {
            if (array_key_exists($field, $payload) && $payload[$field] !== null) {
                $row[$field] = is_string($payload[$field]) && !in_array($field, ['content_data'], true) && $this->isJsonString($payload[$field])
                    ? $payload[$field]
                    : json_encode($payload[$field], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        if (isset($payload['is_protected'])) {
            $row['is_protected'] = !empty($payload['is_protected']) ? 1 : 0;
        }

        $messageId = 0;
        $internalId = 0;

        $this->db->transaction(function (Database $db) use ($chatId, $row, &$messageId, &$internalId): void {
            // Lock the chat row so per-chat message ids stay sequential under concurrency.
            $chatRow = $db->rawFetch('SELECT id, next_message_id FROM chats WHERE id = ? FOR UPDATE', [$chatId]);
            $maxRow = $db->rawFetch('SELECT COALESCE(MAX(message_id), 0) AS m FROM messages WHERE chat_id = ?', [$chatId]);
            $next = max(1, (int) ($chatRow['next_message_id'] ?? 1), ((int) ($maxRow['m'] ?? 0)) + 1);
            $messageId = $next;
            $row['message_id'] = $messageId;
            $db->table('chats')->where('id', $chatId)->update(['next_message_id' => $next + 1]);
            $internalId = (int) $db->table('messages')->insert($row);
        });

        $stored = $this->db->table('messages')->where('id', $internalId)->first();
        if (!$stored) {
            throw new \RuntimeException('Failed to load stored message');
        }

        if (empty($options['skip_queue'])) {
            $updateType = $options['update_type'] ?? null;
            $edited = is_string($updateType) && str_starts_with($updateType, 'edited_');
            $exclude = $options['queue_exclude_user_id'] ?? $posterId;
            $this->queue->queueMessage($stored, $edited, $exclude !== null ? (int) $exclude : null);
        }

        return $stored;
    }

    private function isJsonString(string $value): bool
    {
        $trimmed = ltrim($value);
        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return false;
        }
        json_decode($value);
        return json_last_error() === JSON_ERROR_NONE;
    }
}
