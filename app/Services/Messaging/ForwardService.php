<?php
declare(strict_types=1);

namespace App\Services\Messaging;

use App\Core\Request;
use App\Core\TelegramApiException;
use App\Services\BotApi\TelegramSerializer;

/**
 * Forward / copy message helpers: MessageOrigin building and cloning a source
 * message row into a target chat through narrow messaging collaborators.
 */
class ForwardService
{
    private TelegramSerializer $ser;
    private \Closure $buildPayload;
    private \Closure $parseEntities;
    private \Closure $createMessage;

    /**
     * @param callable(Request, int, int, ?array): array $buildPayload builds the shared send payload
     * @param callable(string, ?string, ?array): array $parseEntities parses text with mode/entities
     * @param callable(int, int, string, array, array): array $createMessage persists a message row
     */
    public function __construct(TelegramSerializer $ser, callable $buildPayload, callable $parseEntities, callable $createMessage)
    {
        $this->ser = $ser;
        $this->buildPayload = \Closure::fromCallable($buildPayload);
        $this->parseEntities = \Closure::fromCallable($parseEntities);
        $this->createMessage = \Closure::fromCallable($createMessage);
    }

    /** Build a MessageOrigin object for a forwarded message. */
    public function forwardOrigin(array $source, int $botId): array
    {
        $date = (int) ($source['date'] ?: time());
        if (!empty($source['sender_chat_id'])) {
            $chat = $this->ser->findChat((int) $source['sender_chat_id']);
            if ($chat && $chat['type'] === 'channel') {
                $origin = [
                    'type' => 'channel',
                    'date' => $date,
                    'chat' => $this->ser->chat($chat),
                    'message_id' => (int) $source['message_id'],
                ];
            } else {
                $origin = [
                    'type' => 'chat',
                    'date' => $date,
                    'sender_chat' => $chat ? $this->ser->chat($chat) : ['id' => (int) $source['sender_chat_id'], 'type' => 'supergroup'],
                ];
            }
            if (!empty($source['author_signature'])) {
                $origin['author_signature'] = (string) $source['author_signature'];
            }
            return $origin;
        }

        $sender = $this->ser->findUser((int) ($source['sender_id'] ?? 0));
        if ($sender) {
            return [
                'type' => 'user',
                'date' => $date,
                'sender_user' => $this->ser->user($sender),
            ];
        }
        return [
            'type' => 'hidden_user',
            'date' => $date,
            'sender_user_name' => 'Telegram User',
        ];
    }

    /**
     * Forward one message row into the target chat. Returns the new messages row.
     */
    public function forwardOne(array $source, int $toChatId, int $botId, Request $r, ?array $options = null): array
    {
        $options ??= [];
        $payload = ($this->buildPayload)($r, $toChatId, $botId, $opts);
        // buildSendPayload sets ephemeral/suggested options; forwards don't use ephemeral params.
        unset($opts['ephemeral'], $opts['suggested_post']);

        $payload['forward_origin'] = $this->forwardOrigin($source, $botId);
        if (!empty($source['content_type']) && $source['content_type'] !== 'text') {
            $payload['content_data'] = json_decode_array($source['content_data'] ?? null, []);
            $payload['text'] = $source['text'] ?? null;
            $payload['caption'] = $source['caption'] ?? null;
            $payload['entities'] = json_decode_array($source['entities'] ?? null, []) ?: null;
            $payload['caption_entities'] = json_decode_array($source['caption_entities'] ?? null, []) ?: null;
            $payload['show_caption_above_media'] = !empty($source['show_caption_above_media']);
            $payload['has_media_spoiler'] = !empty($source['has_media_spoiler']);
            $contentType = (string) $source['content_type'];
        } else {
            $payload['text'] = $source['text'] ?? '';
            $payload['entities'] = json_decode_array($source['entities'] ?? null, []) ?: null;
            $contentType = 'text';
        }
        $payload['author_signature'] = $source['author_signature'] ?? null;
        $payload['via_bot_id'] = $source['via_bot_id'] ?? null;
        if (!empty($source['media_group_id'])) {
            $payload['media_group_id'] = null; // forwarded messages start a new album-less message
        }

        $row = ($this->createMessage)($toChatId, $botId, $contentType, $payload, $opts);
        return $row;
    }

    /**
     * Copy one message row into the target chat (no forward origin). Returns the new messages row.
     */
    public function copyOne(array $source, int $toChatId, int $botId, Request $r, bool $removeCaption = false, ?array $override = null): array
    {
        $override ??= [];
        $payload = ($this->buildPayload)($r, $toChatId, $botId, $opts);
        unset($opts['ephemeral'], $opts['suggested_post']);

        $contentType = (string) ($source['content_type'] ?: 'text');
        if ($contentType !== 'text') {
            $payload['content_data'] = json_decode_array($source['content_data'] ?? null, []);
        }
        $payload['text'] = $source['text'] ?? null;
        $payload['entities'] = json_decode_array($source['entities'] ?? null, []) ?: null;
        $payload['caption'] = $source['caption'] ?? null;
        $payload['caption_entities'] = json_decode_array($source['caption_entities'] ?? null, []) ?: null;
        $payload['show_caption_above_media'] = !empty($source['show_caption_above_media']);
        $payload['has_media_spoiler'] = !empty($source['has_media_spoiler']);

        if ($removeCaption) {
            $payload['caption'] = null;
            $payload['caption_entities'] = null;
        }

        // copyMessage caption override (parse caption_entities with the requested parse_mode)
        if (array_key_exists('caption', $override) && $override['caption'] !== null) {
            [$cap, $capEnt] = ($this->parseEntities)(
                (string) $override['caption'],
                isset($override['parse_mode']) && is_string($override['parse_mode']) ? $override['parse_mode'] : null,
                isset($override['caption_entities']) && is_array($override['caption_entities']) ? $override['caption_entities'] : null
            );
            if (mb_strlen($cap) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
            $payload['caption'] = $cap;
            $payload['caption_entities'] = $capEnt;
        }
        if (array_key_exists('show_caption_above_media', $override) && $override['show_caption_above_media'] !== null) {
            $payload['show_caption_above_media'] = !empty($override['show_caption_above_media']);
        }

        return ($this->createMessage)($toChatId, $botId, $contentType, $payload, $opts);
    }
}
