<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;
use App\Services\BotApi\MessageStore;
use App\Services\BotApi\TelegramSerializer;
use App\Services\BotApi\UpdateQueue;
use App\Services\Messaging\EphemeralMessageService;
use App\Services\Messaging\ForwardService;
use App\Services\Messaging\MediaContentBuilder;
use App\Services\Messaging\PollBuilder;
use App\Services\Messaging\RichContentBuilder;
use App\Services\Messaging\TextEntityParser;

/**
 * Messaging facade used by Bot API controllers and ClientMediaService.
 * Delegates text parsing, media building, polls, rich content, forwarding and
 * ephemeral helpers to focused classes under App\Services\Messaging.
 */
class MessagingService
{
    private Database $db;
    private TelegramSerializer $ser;
    private ChatAccessService $access;
    private MessageStore $store;
    private UpdateQueue $queue;
    private MessageMutationService $mutations;
    private TextEntityParser $parser;
    private MediaContentBuilder $media;
    private PollBuilder $polls;
    private RichContentBuilder $rich;
    private EphemeralMessageService $ephemeral;
    private ForwardService $forward;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = new TelegramSerializer($this->db);
        $this->access = new ChatAccessService($this->db);
        $this->queue = new UpdateQueue($this->db, $this->ser);
        $this->store = new MessageStore($this->db, $this->queue);
        $this->mutations = new MessageMutationService($this->db, $this->ser, $this->queue);
        $this->parser = new TextEntityParser();
        $this->media = new MediaContentBuilder($this->db, $this->ser, null, $this->parser);
        $this->polls = new PollBuilder($this->db, $this->ser, $this->parser);
        $this->rich = new RichContentBuilder($this->parser);
        $this->ephemeral = new EphemeralMessageService($this->db, $this->access);
        $this->forward = new ForwardService($this, $this->ser);
    }

    public function db(): Database
    {
        return $this->db;
    }

    // ------------------------------------------------------------------
    // Small parameter helpers
    // ------------------------------------------------------------------

    public function str(Request $r, string $key): ?string
    {
        $v = $r->input($key);
        return is_scalar($v) && $v !== '' ? (string) $v : null;
    }

    public function intVal(Request $r, string $key): ?int
    {
        $v = $r->input($key);
        if ($v === null || $v === '') {
            return null;
        }
        return is_numeric($v) ? (int) $v : null;
    }

    public function boolVal(Request $r, string $key, bool $default = false): bool
    {
        if (!$r->has($key)) {
            return $default;
        }
        $v = $r->input($key);
        if (is_bool($v)) {
            return $v;
        }
        return filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    public function arrayOrNull(Request $r, string $key): ?array
    {
        $v = $r->input($key);
        return is_array($v) ? $v : null;
    }

    // ------------------------------------------------------------------
    // Chat / business connection resolution
    // ------------------------------------------------------------------

    /**
     * Resolve the target chat for a send* method. chat_id is optional in 10.5 when
     * ephemeral_message_parameters is present (callback query / receiver user).
     */
    public function resolveSendChat(Request $r, int $botId): array
    {
        $chat = null;
        $raw = $r->input('chat_id');
        if ($raw === null || $raw === '') {
            $eph = $r->input('ephemeral_message_parameters');
            if (is_array($eph)) {
                $chatId = $this->ephemeral->chatIdFromEphemeral($eph);
                if ($chatId !== null) {
                    $chat = $this->access->requireChat($chatId);
                }
            }
            if ($chat === null) {
                throw TelegramApiException::badRequest('chat_id is empty');
            }
        } else {
            $chat = $this->access->requireChat(is_int($raw) ? $raw : (string) $raw);
        }

        $this->access->requireBotMember($chat, $botId);
        return $chat;
    }

    public function assertBusinessConnection(?string $bc, int $botId): void
    {
        if ($bc === null || $bc === '') {
            return;
        }
        $row = $this->db->table('business_accounts')
            ->where('business_connection_id', $bc)
            ->where('bot_id', $botId)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('business connection not found');
        }
        if (!(int) ($row['is_enabled'] ?? 1)) {
            throw TelegramApiException::badRequest('business connection is disabled');
        }
    }

    // ------------------------------------------------------------------
    // Common send payload (globals shared by all send* / forward / copy)
    // ------------------------------------------------------------------

    public function buildSendPayload(Request $r, int $chatId, int $botId, ?array &$options = null): array
    {
        $options ??= [];
        $payload = [];
        $extra = [];

        $bc = $this->str($r, 'business_connection_id');
        if ($bc !== null) {
            $this->assertBusinessConnection($bc, $botId);
            $payload['business_connection_id'] = $bc;
        }

        $thread = $this->intVal($r, 'message_thread_id');
        if ($thread !== null) {
            $payload['message_thread_id'] = $thread;
        }

        $dm = $this->intVal($r, 'direct_messages_topic_id');
        if ($dm !== null) {
            $extra['direct_messages_topic'] = ['topic_id' => $dm];
        }

        if ($this->boolVal($r, 'protect_content')) {
            $payload['has_protected_content'] = true;
            $payload['is_protected'] = true;
        }

        $effect = $this->str($r, 'message_effect_id');
        if ($effect !== null) {
            $payload['effect_id'] = $effect;
        }

        $rm = $r->input('reply_markup');
        if (is_array($rm) && $rm !== []) {
            $payload['reply_markup'] = $rm;
        }

        $rp = $r->input('reply_parameters');
        if (is_array($rp)) {
            $this->applyReplyParameters($payload, $rp, $chatId, $botId);
        }

        $spp = $r->input('suggested_post_parameters');
        if (is_array($spp)) {
            $info = ['state' => 'pending'];
            $price = $spp['price'] ?? null;
            if (is_array($price) && isset($price['currency'], $price['amount'])) {
                $info['price'] = ['currency' => (string) $price['currency'], 'amount' => (int) $price['amount']];
            }
            $sendDate = isset($spp['send_date']) ? (int) $spp['send_date'] : null;
            if ($sendDate !== null) {
                $info['send_date'] = $sendDate;
            }
            $extra['suggested_post_info'] = $info;
            $options['suggested_post'] = ['price' => $info['price'] ?? null, 'send_date' => $sendDate];
        }

        if ($extra !== []) {
            $payload['extra'] = $extra;
        }

        $eph = $r->input('ephemeral_message_parameters');
        if (is_array($eph)) {
            $options['ephemeral'] = $eph;
        }

        return $payload;
    }

    private function applyReplyParameters(array &$payload, array $rp, int $chatId, int $botId): void
    {
        $rpChatId = $chatId;
        if (isset($rp['chat_id']) && $rp['chat_id'] !== '' && $rp['chat_id'] !== null) {
            $rpChatId = $this->access->resolveChatId(is_int($rp['chat_id']) ? $rp['chat_id'] : (string) $rp['chat_id']);
        }
        $allowMissing = !empty($rp['allow_sending_without_reply']);

        if (isset($rp['ephemeral_message_id']) && $rp['ephemeral_message_id'] !== null) {
            $eph = $this->db->table('ephemeral_messages')
                ->where('chat_id', $rpChatId)
                ->where('ephemeral_message_id', (int) $rp['ephemeral_message_id'])
                ->whereNull('deleted_at')
                ->first();
            if (!$eph && !$allowMissing) {
                throw TelegramApiException::badRequest('message to be replied not found');
            }
        } elseif (isset($rp['message_id']) && $rp['message_id'] !== null) {
            $target = $this->access->messageByApiId($rpChatId, (int) $rp['message_id']);
            if ($target) {
                $payload['reply_to_message_id'] = (int) $rp['message_id'];
            } elseif (!$allowMissing) {
                throw TelegramApiException::badRequest('message to be replied not found');
            }
        } else {
            throw TelegramApiException::badRequest('message_id is empty');
        }

        if (isset($rp['quote']) && is_string($rp['quote']) && $rp['quote'] !== '') {
            [$qText, $qEntities] = $this->parseTextEntities(
                $rp['quote'],
                isset($rp['quote_parse_mode']) && is_string($rp['quote_parse_mode']) ? $rp['quote_parse_mode'] : null,
                isset($rp['quote_entities']) && is_array($rp['quote_entities']) ? $rp['quote_entities'] : null
            );
            $quote = ['text' => $qText, 'position' => (int) ($rp['quote_position'] ?? 0)];
            if ($qEntities) {
                $quote['entities'] = $qEntities;
            }
            $payload['quote'] = $quote;
        }

        unset($rp['quote'], $rp['quote_parse_mode'], $rp['quote_entities'], $rp['quote_position']);
        $payload['reply_parameters'] = $rp;
    }

    // ------------------------------------------------------------------
    // Message creation (handles ephemeral + suggested posts)
    // ------------------------------------------------------------------

    public function createMessage(int $chatId, int $botId, string $contentType, array $payload, array $options = []): array
    {
        $ephemeral = $options['ephemeral'] ?? null;
        unset($options['ephemeral']);
        $suggestedPost = $options['suggested_post'] ?? null;
        unset($options['suggested_post']);

        $ephemeralId = null;
        if (is_array($ephemeral)) {
            $ephemeralId = $this->ephemeral->nextEphemeralId($chatId);
            $payload['ephemeral_message_id'] = $ephemeralId;
            $options['skip_queue'] = true;
        }

        $options['content_type'] = $contentType;
        $row = $this->store->create($chatId, $botId, $payload, $options);

        if ($ephemeralId !== null) {
            $this->db->table('messages')->where('id', $row['id'])->update(['is_ephemeral' => 1]);
            $row['is_ephemeral'] = 1;
            $this->db->table('ephemeral_messages')->insert([
                'chat_id' => $chatId,
                'ephemeral_message_id' => $ephemeralId,
                'receiver_user_id' => isset($ephemeral['receiver_user_id']) ? (int) $ephemeral['receiver_user_id'] : null,
                'callback_query_id' => isset($ephemeral['callback_query_id']) ? (string) $ephemeral['callback_query_id'] : null,
                'content_type' => $contentType,
                'text' => $payload['text'] ?? null,
                'caption' => $payload['caption'] ?? null,
                'content_data' => isset($payload['content_data']) ? $this->json($payload['content_data']) : null,
                'entities' => isset($payload['entities']) ? $this->json($payload['entities']) : null,
                'caption_entities' => isset($payload['caption_entities']) ? $this->json($payload['caption_entities']) : null,
                'reply_markup' => isset($payload['reply_markup']) ? $this->json($payload['reply_markup']) : null,
                'link_preview_options' => isset($payload['link_preview_options']) ? $this->json($payload['link_preview_options']) : null,
                'payload' => $this->json($ephemeral),
                'created_at' => now(),
            ]);
        }

        if (is_array($suggestedPost)) {
            $this->db->table('suggested_posts')->insert([
                'chat_id' => $chatId,
                'message_db_id' => $row['id'],
                'suggested_by' => $botId,
                'state' => 'pending',
                'send_date' => $suggestedPost['send_date'] ?? null,
                'created_at' => now(),
            ]);
        }

        $fresh = $this->db->table('messages')->where('id', $row['id'])->first();
        return $fresh ?? $row;
    }

    public function nextEphemeralId(int $chatId): int
    {
        return $this->ephemeral->nextEphemeralId($chatId);
    }

    public function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    // ------------------------------------------------------------------
    // Text / media / content builders (delegates)
    // ------------------------------------------------------------------

    /**
     * Parse text with optional parse_mode / entities.
     *
     * @return array{0: string, 1: ?array} [plain text, entities or null]
     */
    public function parseTextEntities(string $text, ?string $parseMode = null, ?array $entities = null): array
    {
        return $this->parser->parseTextEntities($text, $parseMode, $entities);
    }

    /**
     * Resolve a raw InputFile-ish value (upload array, attach://, file_id, URL) to a media row.
     */
    public function resolveMediaValue(mixed $value, Request $r, int $botId, string $prefix): array
    {
        return $this->media->resolveMediaValue($value, $r, $botId, $prefix);
    }

    public function buildThumbnail(mixed $value, Request $r, int $botId): ?array
    {
        return $this->media->buildThumbnail($value, $r, $botId);
    }

    /**
     * Build the Telegram media object for a send / edit / group item.
     *
     * @param array<string,mixed> $input item / request params; must contain 'media' (or live_photo video for live_photo)
     * @return array<string,mixed> ['content_type','content_data','caption','caption_entities','show_caption_above_media','has_media_spoiler']
     */
    public function buildMediaContent(string $type, array $input, Request $r, int $botId): array
    {
        return $this->media->buildMediaContent($type, $input, $r, $botId);
    }

    /**
     * Validate and persist a poll. Returns ['poll_id' => int, 'poll' => Poll object].
     *
     * @param array<string,mixed> $input
     * @return array{poll_id: int, poll: array<string,mixed>}
     */
    public function buildPoll(array $input, int $chatId): array
    {
        return $this->polls->buildPoll($input, $chatId);
    }

    /** @return array<string,mixed> Checklist object */
    public function buildChecklist(mixed $input): array
    {
        return $this->rich->buildChecklist($input);
    }

    /** @return array<string,mixed> RichMessage object */
    public function buildRichMessage(mixed $input): array
    {
        return $this->rich->buildRichMessage($input);
    }

    // ------------------------------------------------------------------
    // Forward / copy (delegates)
    // ------------------------------------------------------------------

    /** Build a MessageOrigin object for a forwarded message. */
    public function forwardOrigin(array $source, int $botId): array
    {
        return $this->forward->forwardOrigin($source, $botId);
    }

    /**
     * Forward one message row into the target chat. Returns the new messages row.
     */
    public function forwardOne(array $source, int $toChatId, int $botId, Request $r, ?array $options = null): array
    {
        return $this->forward->forwardOne($source, $toChatId, $botId, $r, $options);
    }

    /**
     * Copy one message row into the target chat (no forward origin). Returns the new messages row.
     */
    public function copyOne(array $source, int $toChatId, int $botId, Request $r, bool $removeCaption = false, ?array $override = null): array
    {
        return $this->forward->copyOne($source, $toChatId, $botId, $r, $removeCaption, $override);
    }

    // ------------------------------------------------------------------
    // Ephemeral message helpers (delegates)
    // ------------------------------------------------------------------

    /**
     * Find an ephemeral message by (chat_id, receiver_user_id, ephemeral_message_id).
     *
     * @return array{chat: array<string,mixed>, meta: array<string,mixed>, message: ?array<string,mixed>}
     */
    public function findEphemeral(Request $r, int $botId): array
    {
        return $this->ephemeral->findEphemeral($r, $botId);
    }

    /**
     * Apply edits to both the messages row and the ephemeral_messages mirror.
     *
     * @param array<string,mixed> $changes column => value (arrays allowed for JSON columns)
     */
    public function updateEphemeral(array $found, array $changes): void
    {
        $this->ephemeral->updateEphemeral($found, $changes);
    }

    // ------------------------------------------------------------------
    // Edit helpers
    // ------------------------------------------------------------------

    /**
     * Resolve the edit target from chat_id+message_id or inline_message_id.
     * Returns ['inline' => true] for inline edits, otherwise chat/member/message rows.
     *
     * @return array<string,mixed>
     */
    public function resolveEditTarget(Request $r, int $botId): array
    {
        $inline = $this->str($r, 'inline_message_id');
        if ($inline !== null) {
            return ['inline' => true];
        }

        $chatRaw = $r->input('chat_id');
        $messageId = $this->intVal($r, 'message_id');
        if ($chatRaw === null || $chatRaw === '' || $messageId === null) {
            throw TelegramApiException::badRequest('chat_id and message_id are required');
        }

        $chat = $this->access->requireChat(is_int($chatRaw) ? $chatRaw : (string) $chatRaw);
        $member = $this->access->requireBotMember($chat, $botId);
        $message = $this->access->messageByApiId((int) $chat['id'], $messageId);
        if (!$message) {
            throw TelegramApiException::badRequest('message to edit not found');
        }

        $isOwn = (int) ($message['sender_id'] ?? 0) === $botId && empty($message['sender_chat_id']);
        if (!$isOwn && !$this->access->hasPermission($member, 'can_edit_messages')) {
            throw TelegramApiException::badRequest("message can't be edited");
        }

        return [
            'inline' => false,
            'chat' => $chat,
            'member' => $member,
            'message' => $message,
            'chat_id' => (int) $chat['id'],
            'message_id' => $messageId,
        ];
    }

    /**
     * True when every requested change already matches the stored message.
     */
    public function isUnchanged(array $message, array $changes): bool
    {
        return $this->mutations->isUnchanged($message, $changes);
    }

    /**
     * Persist message changes, set edit_date, queue the edited update and return the fresh row.
     */
    public function applyEdit(array $messageRow, array $changes): array
    {
        return $this->mutations->applyEdit($messageRow, $changes);
    }

    /**
     * Normalize an edit media input (InputMedia object) into content fields.
     *
     * @return array<string,mixed> ['content_type','content_data','caption','caption_entities','show_caption_above_media','has_media_spoiler']
     */
    public function buildEditMedia(array $media, Request $r, int $botId): array
    {
        return $this->media->buildEditMedia($media, $r, $botId);
    }
}
