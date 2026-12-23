<?php
declare(strict_types=1);

namespace App\Services\Messaging;

use App\Core\Database;
use App\Core\Request;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;

/**
 * Ephemeral message helpers: id allocation, chat lookup from ephemeral parameters,
 * and mirrored updates across messages / ephemeral_messages rows.
 */
class EphemeralMessageService
{
    private Database $db;
    private ChatAccessService $access;

    public function __construct(?Database $db = null, ?ChatAccessService $access = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->access = $access ?? new ChatAccessService($this->db);
    }

    public function chatIdFromEphemeral(array $eph): ?int
    {
        if (!empty($eph['callback_query_id'])) {
            $cb = $this->db->table('callback_queries')
                ->where('callback_query_id', (string) $eph['callback_query_id'])
                ->first();
            if ($cb) {
                $msg = json_decode_array($cb['message'] ?? null, []);
                if (!empty($msg['chat']['id'])) {
                    return (int) $msg['chat']['id'];
                }
            }
        }
        if (!empty($eph['receiver_user_id'])) {
            return (int) $eph['receiver_user_id'];
        }
        return null;
    }

    public function nextEphemeralId(int $chatId): int
    {
        $max = (int) ($this->db->rawFetch(
            'SELECT COALESCE(MAX(ephemeral_message_id), 0) AS m FROM ephemeral_messages WHERE chat_id = ?',
            [$chatId]
        )['m'] ?? 0);
        return $max + 1;
    }

    /**
     * Find an ephemeral message by (chat_id, receiver_user_id, ephemeral_message_id).
     *
     * @return array{chat: array<string,mixed>, meta: array<string,mixed>, message: ?array<string,mixed>}
     */
    public function findEphemeral(Request $r, int $botId): array
    {
        $chat = $this->access->requireChat($this->access->resolveChatId(
            is_int($r->input('chat_id')) ? $r->input('chat_id') : (string) $r->input('chat_id')
        ));
        $this->access->requireBotMember($chat, $botId);

        $receiverId = (int) $r->input('receiver_user_id');
        $ephemeralId = (int) $r->input('ephemeral_message_id');

        $meta = $this->db->table('ephemeral_messages')
            ->where('chat_id', $chat['id'])
            ->where('ephemeral_message_id', $ephemeralId)
            ->where('receiver_user_id', $receiverId)
            ->whereNull('deleted_at')
            ->first();
        if (!$meta) {
            throw TelegramApiException::badRequest('message not found');
        }
        $message = $this->db->table('messages')
            ->where('chat_id', $chat['id'])
            ->where('ephemeral_message_id', $ephemeralId)
            ->where('is_ephemeral', 1)
            ->whereNull('deleted_at')
            ->first();

        return ['chat' => $chat, 'meta' => $meta, 'message' => $message];
    }

    /**
     * Apply edits to both the messages row and the ephemeral_messages mirror.
     *
     * @param array<string,mixed> $changes column => value (arrays allowed for JSON columns)
     */
    public function updateEphemeral(array $found, array $changes): void
    {
        $metaChanges = [];
        foreach (['text', 'caption', 'entities' => 'entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data', 'content_type'] as $col) {
            if (array_key_exists($col, $changes)) {
                $value = $changes[$col];
                $metaChanges[$col] = in_array($col, ['entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data'], true)
                    ? ($value === null ? null : $this->json($value))
                    : $value;
            }
        }
        $metaChanges['updated_at'] = now();
        $this->db->table('ephemeral_messages')->where('id', $found['meta']['id'])->update($metaChanges);

        if ($found['message']) {
            $rowChanges = $changes;
            foreach (['entities', 'caption_entities', 'reply_markup', 'link_preview_options', 'content_data'] as $col) {
                if (array_key_exists($col, $rowChanges) && is_array($rowChanges[$col])) {
                    $rowChanges[$col] = $this->json($rowChanges[$col]);
                }
            }
            $this->db->table('messages')->where('id', $found['message']['id'])->update($rowChanges);
        }
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }
}
