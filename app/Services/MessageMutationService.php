<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\TelegramApiException;
use App\Services\BotApi\TelegramSerializer;
use App\Services\BotApi\UpdateQueue;

/**
 * Shared message mutation layer used by both the Bot API and the client API.
 *
 * Owns the content-type edit rules (text vs caption), message edits, soft deletes
 * and reactions so both APIs behave the same way.
 */
class MessageMutationService
{
    /** Content types that hold editable text (editMessageText / client text edit). */
    public const TEXT_CONTENT_TYPES = ['text', 'rich_message'];

    /** Content types that can carry a caption (editMessageCaption / client caption edit). */
    public const CAPTION_CONTENT_TYPES = [
        'animation', 'audio', 'document', 'live_photo', 'paid_media', 'photo', 'video', 'voice',
    ];

    private Database $db;
    private TelegramSerializer $ser;
    private UpdateQueue $queue;

    public function __construct(?Database $db = null, ?TelegramSerializer $ser = null, ?UpdateQueue $queue = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = $ser ?? new TelegramSerializer($this->db);
        $this->queue = $queue ?? new UpdateQueue($this->db, $this->ser);
    }

    // ------------------------------------------------------------------
    // Content-type rules
    // ------------------------------------------------------------------

    private function isTextEditable(array $message): bool
    {
        return in_array((string) ($message['content_type'] ?? 'text'), self::TEXT_CONTENT_TYPES, true);
    }

    private function isCaptionEditable(array $message): bool
    {
        return in_array((string) ($message['content_type'] ?? 'text'), self::CAPTION_CONTENT_TYPES, true);
    }

    public function assertTextEditable(array $message): void
    {
        if (!$this->isTextEditable($message)) {
            throw TelegramApiException::badRequest('there is no text in the message to edit');
        }
    }

    public function assertCaptionEditable(array $message): void
    {
        if (!$this->isCaptionEditable($message)) {
            throw TelegramApiException::badRequest('there is no caption in the message to edit');
        }
    }

    // ------------------------------------------------------------------
    // Edits
    // ------------------------------------------------------------------

    /** True when every requested change already matches the stored message. */
    public function isUnchanged(array $message, array $changes): bool
    {
        $jsonCols = ['entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data'];
        foreach ($changes as $col => $value) {
            $current = $message[$col] ?? null;
            if (in_array($col, $jsonCols, true)) {
                $curArr = $this->decodeNullableJson($current);
                $newArr = is_array($value) ? $value : $this->decodeNullableJson($value);
                if ($curArr != $newArr) {
                    return false;
                }
                continue;
            }
            if ($current === null && $value === null) {
                continue;
            }
            if ((string) $current !== (string) $value) {
                return false;
            }
        }
        return true;
    }

    private function decodeNullableJson(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * Persist message changes, set edit_date, queue the edited update and return the fresh row.
     */
    public function applyEdit(array $messageRow, array $changes): array
    {
        $jsonCols = [
            'entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data',
            'forward_origin', 'quote', 'external_reply', 'reply_to_story', 'extra',
        ];
        foreach ($jsonCols as $col) {
            if (array_key_exists($col, $changes) && is_array($changes[$col])) {
                $changes[$col] = $this->json($changes[$col]);
            }
        }
        $changes['edit_date'] = time();

        $this->db->table('messages')->where('id', $messageRow['id'])->update($changes);
        $fresh = $this->db->table('messages')->where('id', $messageRow['id'])->first() ?? $messageRow;
        $this->queue->queueMessage($fresh, true);
        return $fresh;
    }

    // ------------------------------------------------------------------
    // Deletes
    // ------------------------------------------------------------------

    public function softDelete(int $messageInternalId): void
    {
        $this->db->table('messages')->where('id', $messageInternalId)->update(['deleted_at' => now()]);
    }

    /** @param array<int, int|string> $messageInternalIds */
    public function softDeleteMany(array $messageInternalIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $messageInternalIds)));
        if ($ids === []) {
            return;
        }
        $this->db->table('messages')->whereIn('id', $ids)->update(['deleted_at' => now()]);
    }

    // ------------------------------------------------------------------
    // Reactions
    // ------------------------------------------------------------------

    /**
     * Validate and normalize a list of Reaction objects.
     * A null input is treated as an empty list (no reactions).
     *
     * @return array<int, array<string, string>>
     */
    public function normalizeReactions(mixed $input, int $max): array
    {
        if ($input === null) {
            return [];
        }
        if (!is_array($input)) {
            throw TelegramApiException::badRequest("can't parse reaction");
        }
        $reactions = [];
        foreach ($input as $rx) {
            if (!is_array($rx) || empty($rx['type']) || !is_string($rx['type'])) {
                throw TelegramApiException::badRequest('invalid reaction');
            }
            switch ($rx['type']) {
                case 'emoji':
                    if (empty($rx['emoji']) || !is_string($rx['emoji'])) {
                        throw TelegramApiException::badRequest('invalid reaction emoji');
                    }
                    $reactions[] = ['type' => 'emoji', 'emoji' => $rx['emoji']];
                    break;
                case 'custom_emoji':
                    if (empty($rx['custom_emoji_id'])) {
                        throw TelegramApiException::badRequest('invalid custom emoji reaction');
                    }
                    $reactions[] = ['type' => 'custom_emoji', 'custom_emoji_id' => (string) $rx['custom_emoji_id']];
                    break;
                case 'paid':
                    $reactions[] = ['type' => 'paid'];
                    break;
                default:
                    throw TelegramApiException::badRequest('invalid reaction type');
            }
        }
        if (count($reactions) > $max) {
            throw TelegramApiException::badRequest('too many reactions');
        }
        return $reactions;
    }

    /**
     * Store one actor's reactions on a message and queue a message_reaction update when they change.
     * With $toAdmins the update goes to chat administrators only (Bot API); otherwise to all
     * active chat members except the actor (client API).
     */
    public function setReactions(
        array $message,
        int $chatId,
        int $userId,
        array $reactions,
        bool $isBig = false,
        bool $toAdmins = false
    ): void {
        $existing = $this->db->table('message_reactions')
            ->where('message_id', $message['id'])
            ->where('user_id', $userId)
            ->whereNull('actor_chat_id')
            ->first();
        $old = $existing ? json_decode_array($existing['reactions'] ?? null, []) : [];

        if ($reactions === []) {
            if ($existing) {
                $this->db->table('message_reactions')->where('id', $existing['id'])->delete();
            }
        } elseif ($existing) {
            $this->db->table('message_reactions')->where('id', $existing['id'])->update([
                'chat_id' => $chatId,
                'reactions' => $this->json($reactions),
                'is_big' => $isBig ? 1 : 0,
                'date' => time(),
            ]);
        } else {
            $this->db->table('message_reactions')->insert([
                'message_id' => $message['id'],
                'chat_id' => $chatId,
                'user_id' => $userId,
                'actor_chat_id' => null,
                'reactions' => $this->json($reactions),
                'is_big' => $isBig ? 1 : 0,
                'date' => time(),
            ]);
        }

        if ($old == $reactions) {
            return;
        }

        $payload = [
            'chat' => $this->ser->chat($chatId),
            'message_id' => (int) $message['message_id'],
            'user' => $this->ser->user($userId),
            'date' => time(),
            'old_reaction' => $old,
            'new_reaction' => $reactions,
        ];
        if ($toAdmins) {
            $this->queue->pushToChatAdmins($chatId, 'message_reaction', $payload, $userId);
            return;
        }

        $members = $this->db->table('chat_members')
            ->where('chat_id', $chatId)
            ->whereIn('status', ['creator', 'administrator', 'member', 'restricted'])
            ->get();
        foreach ($members as $member) {
            $uid = (int) $member['user_id'];
            if ($uid === $userId || (int) ($member['is_sender_chat'] ?? 0) === 1) {
                continue;
            }
            if ($this->ser->findUser($uid)) {
                $this->queue->push($uid, 'message_reaction', $payload);
            }
        }
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }
}
