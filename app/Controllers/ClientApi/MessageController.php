<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\ClientApi\ClientMediaService;
use App\Services\MessageMutationService;

/**
 * Client API — message history, sending (text and media), editing, deleting and reactions.
 * Edits, deletes and reactions go through the shared MessageMutationService so the client
 * API follows the same content-type rules as the Bot API.
 */
class MessageController extends ClientApiController
{
    /** Required send permission flag and label per message content type. */
    private const SEND_PERMISSIONS = [
        'text' => ['can_send_messages', 'text messages'],
        'photo' => ['can_send_photos', 'photos'],
        'video' => ['can_send_videos', 'videos'],
        'animation' => ['can_send_videos', 'animations'],
        'video_note' => ['can_send_video_notes', 'video notes'],
        'audio' => ['can_send_audios', 'audios'],
        'voice' => ['can_send_voice_notes', 'voice notes'],
        'document' => ['can_send_documents', 'documents'],
        'sticker' => ['can_send_other_messages', 'stickers'],
    ];

    private MessageMutationService $mutations;
    private ClientMediaService $media;

    public function __construct()
    {
        parent::__construct();
        $this->mutations = new MessageMutationService($this->db, $this->ser, $this->queue);
        $this->media = new ClientMediaService($this->db);
    }

    /** GET /api/chats/{id}/messages?limit=&before_id=&after_id= */
    public function index(Request $request, string $id): Response
    {
        [$chat] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];

        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));
        $before = $request->input('before_id');
        $after = $request->input('after_id');

        $query = $this->db->table('messages')
            ->where('chat_id', $chatId)
            ->whereNull('deleted_at')
            ->where('is_ephemeral', 0);

        if ($before !== null && $before !== '' && is_numeric($before)) {
            $rows = $query->where('message_id', '<', (int) $before)
                ->orderBy('message_id', 'DESC')
                ->limit($limit)
                ->get();
            $rows = array_reverse($rows);
        } elseif ($after !== null && $after !== '' && is_numeric($after)) {
            $rows = $query->where('message_id', '>', (int) $after)
                ->orderBy('message_id', 'ASC')
                ->limit($limit)
                ->get();
        } else {
            $rows = $query->orderBy('message_id', 'DESC')->limit($limit)->get();
            $rows = array_reverse($rows);
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->ser->message($row);
        }
        return $this->ok($out);
    }

    /**
     * POST /api/chats/{id}/messages — send a text message or a media message
     * (type + multipart file / file_id, optional caption) as the authenticated user.
     */
    public function store(Request $request, string $id): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];

        $mediaType = $this->requestedMediaType($request);
        $this->assertCanSend($chat, $member, $mediaType ?? 'text');
        if ($mediaType !== null) {
            return $this->storeMedia($request, $chatId, $uid, $mediaType);
        }

        $text = $request->input('text');
        if (!is_string($text) || trim($text) === '') {
            throw TelegramApiException::badRequest('message text is empty');
        }
        if (mb_strlen($text) > 4096) {
            throw TelegramApiException::badRequest('message is too long');
        }

        $payload = ['text' => $text];

        $replyId = $this->resolveReplyTo($request, $chatId);
        if ($replyId !== null) {
            $payload['reply_to_message_id'] = $replyId;
        }

        $replyMarkup = $this->jsonArrayInput($request, 'reply_markup');
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $this->sanitizeReplyMarkup($replyMarkup);
        }
        $entities = $this->jsonArrayInput($request, 'entities');
        if ($entities !== null) {
            $payload['entities'] = $this->sanitizeEntities($entities, $text);
        }
        $linkPreview = $this->jsonArrayInput($request, 'link_preview_options');
        if ($linkPreview !== null) {
            $payload['link_preview_options'] = $linkPreview;
        }
        if ($request->has('protect_content') && $request->bool('protect_content', false)) {
            $payload['has_protected_content'] = true;
        }

        $stored = $this->messages->create($chatId, $uid, $payload, ['content_type' => 'text']);
        return $this->ok($this->ser->message($stored));
    }

    /**
     * Detect a media message request and return its media type, or null for a text message.
     * Media is requested by a "type" (or "media_type") param, an uploaded file field, or file_id.
     */
    private function requestedMediaType(Request $request): ?string
    {
        $raw = $request->input('type');
        if ($raw === null || $raw === '') {
            $raw = $request->input('media_type');
        }
        if ($raw !== null && $raw !== '' && !is_string($raw)) {
            throw TelegramApiException::badRequest('invalid media type');
        }
        $type = is_string($raw) ? strtolower(trim($raw)) : '';
        $fileIdIn = $request->input('file_id');
        $mediaIn = $request->input('media');

        $hasMedia = ($raw !== null && $raw !== '')
            || $this->hasUploadedFile($request, 'file')
            || ($fileIdIn !== null && $fileIdIn !== '')
            || ($mediaIn !== null && $mediaIn !== '');
        if (!$hasMedia) {
            foreach (ClientMediaService::MEDIA_TYPES as $candidate) {
                if ($this->hasUploadedFile($request, $candidate)) {
                    $hasMedia = true;
                    if ($type === '') {
                        $type = $candidate;
                    }
                    break;
                }
            }
        }
        if (!$hasMedia) {
            return null;
        }
        if ($type === '') {
            throw TelegramApiException::badRequest('type is required for media messages');
        }
        if (!in_array($type, ClientMediaService::MEDIA_TYPES, true)) {
            throw TelegramApiException::badRequest('invalid media type');
        }
        return $type;
    }

    /** True when the request carries an actual upload in $field (not an empty file input). */
    private function hasUploadedFile(Request $request, string $field): bool
    {
        $file = $request->file($field);
        return $file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    private function storeMedia(Request $request, int $chatId, int $uid, string $type): Response
    {
        $captionEntities = null;
        if ($request->has('caption') && $request->input('caption') !== null && $request->input('caption') !== '') {
            $captionRaw = $request->input('caption');
            if (!is_string($captionRaw) && !is_numeric($captionRaw)) {
                throw TelegramApiException::badRequest('invalid caption');
            }
            $caption = (string) $captionRaw;
            if (mb_strlen($caption) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
            $entitiesRaw = $this->jsonArrayInput($request, 'caption_entities');
            if ($entitiesRaw !== null) {
                $captionEntities = $this->sanitizeEntities($entitiesRaw, $caption);
            }
        } else {
            $entitiesRaw = $this->jsonArrayInput($request, 'caption_entities');
            if ($entitiesRaw !== null && $entitiesRaw !== []) {
                throw TelegramApiException::badRequest('caption_entities require a caption');
            }
        }

        // Validate message metadata before resolving the media so a rejected send never stores an upload.
        $replyId = $this->resolveReplyTo($request, $chatId);
        $replyMarkup = $this->jsonArrayInput($request, 'reply_markup');
        $sanitizedMarkup = $replyMarkup !== null ? $this->sanitizeReplyMarkup($replyMarkup) : null;

        $media = $this->media->resolveForMessage($request, $uid, $type);
        $payload = $this->media->buildMessagePayload($type, $request, $uid, (string) $media['file_id'], $captionEntities);

        if ($replyId !== null) {
            $payload['reply_to_message_id'] = $replyId;
        }
        if ($sanitizedMarkup !== null) {
            $payload['reply_markup'] = $sanitizedMarkup;
        }
        if ($request->has('protect_content') && $request->bool('protect_content', false)) {
            $payload['has_protected_content'] = true;
        }

        $contentType = (string) $payload['content_type'];
        unset($payload['content_type']);
        $stored = $this->messages->create($chatId, $uid, $payload, ['content_type' => $contentType]);
        return $this->ok($this->ser->message($stored));
    }

    private function resolveReplyTo(Request $request, int $chatId): ?int
    {
        $replyRaw = $request->input('reply_to_message_id');
        if ($replyRaw === null || $replyRaw === '') {
            return null;
        }
        if (!is_numeric($replyRaw)) {
            throw TelegramApiException::badRequest('invalid reply_to_message_id');
        }
        $reply = $this->access->messageByApiId($chatId, (int) $replyRaw);
        if (!$reply) {
            throw TelegramApiException::badRequest('reply message not found');
        }
        return (int) $replyRaw;
    }

    private function assertCanSend(array $chat, array $member, string $contentType = 'text'): void
    {
        if ($chat['type'] === 'channel') {
            if (!$this->isAdmin($member)) {
                throw TelegramApiException::forbidden("you can't post messages in this channel");
            }
            if ($member['status'] === 'administrator' && !$this->hasRight($member, 'can_post_messages')) {
                $rights = json_decode_array($member['permissions'] ?? null, []);
                if (array_key_exists('can_post_messages', $rights) && !$rights['can_post_messages']) {
                    throw TelegramApiException::forbidden('not enough rights to post messages in this channel');
                }
            }
            return;
        }

        [$flag, $label] = self::SEND_PERMISSIONS[$contentType] ?? self::SEND_PERMISSIONS['text'];

        if ($member['status'] === 'restricted') {
            $rights = json_decode_array($member['permissions'] ?? null, []);
            if ($this->permissionValue($rights, $flag) === false) {
                throw TelegramApiException::forbidden("not enough rights to send {$label} to the chat");
            }
        }

        if ($this->isAdmin($member)) {
            return;
        }
        $chatPermissions = json_decode_array($chat['permissions'] ?? null, []);
        $allowed = $this->permissionValue($chatPermissions, $flag);
        if ($allowed === null) {
            $permRow = $this->db->table('chat_permissions')->where('chat_id', $chat['id'])->first();
            if ($permRow && array_key_exists($flag, $permRow)) {
                $allowed = (bool) $permRow[$flag];
            }
        }
        if ($allowed === false) {
            throw TelegramApiException::forbidden("not enough rights to send {$label} to the chat");
        }
    }

    /** Read a boolean permission flag from a permissions map; null when the flag is absent. */
    private function permissionValue(array $permissions, string $flag): ?bool
    {
        if (!array_key_exists($flag, $permissions)) {
            return null;
        }
        $value = $permissions[$flag];
        return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * POST|PATCH|PUT /api/chats/{id}/messages/{messageId}
     * Edits text on text messages ({text}) or caption on media messages ({caption}).
     */
    public function update(Request $request, string $id, string $messageId): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $row = $this->access->requireMessage($chatId, $mid, 'message not found');
        if ((int) $row['sender_id'] !== $uid || !empty($row['sender_chat_id'])) {
            throw TelegramApiException::forbidden("message can't be edited");
        }

        $changes = [];
        if ($request->has('text')) {
            $this->mutations->assertTextEditable($row);
            $text = $request->input('text');
            if (!is_string($text) || trim($text) === '') {
                throw TelegramApiException::badRequest('message text is empty');
            }
            if (mb_strlen($text) > 4096) {
                throw TelegramApiException::badRequest('message is too long');
            }
            $changes['text'] = $text;

            // Replace entities on every text edit (omitted entities clear previous formatting, like editMessageText).
            $entities = $this->jsonArrayInput($request, 'entities');
            $clean = $entities !== null ? $this->sanitizeEntities($entities, $text) : [];
            $changes['entities'] = $clean === [] ? null : $clean;
            if (($row['content_type'] ?? 'text') === 'rich_message') {
                $changes['content_type'] = 'text';
                $changes['content_data'] = null;
            }
            if ($request->has('link_preview_options')) {
                $lp = $request->input('link_preview_options');
                $changes['link_preview_options'] = is_array($lp) ? $lp : null;
            }
        } elseif ($request->has('caption')) {
            $this->mutations->assertCaptionEditable($row);
            $captionIn = $request->input('caption');
            if ($captionIn === null || $captionIn === '') {
                $changes['caption'] = null;
                $changes['caption_entities'] = null;
            } else {
                if (!is_string($captionIn) && !is_numeric($captionIn)) {
                    throw TelegramApiException::badRequest('invalid caption');
                }
                $caption = (string) $captionIn;
                if (mb_strlen($caption) > 1024) {
                    throw TelegramApiException::badRequest('message caption is too long');
                }
                $changes['caption'] = $caption;
                $entities = $this->jsonArrayInput($request, 'caption_entities');
                $clean = $entities !== null ? $this->sanitizeEntities($entities, $caption) : [];
                $changes['caption_entities'] = $clean === [] ? null : $clean;
            }
            if ($request->has('show_caption_above_media')) {
                $changes['show_caption_above_media'] = $request->bool('show_caption_above_media') ? 1 : 0;
            }
        } else {
            throw TelegramApiException::badRequest('message text is empty');
        }

        if ($request->has('reply_markup')) {
            $replyMarkup = $this->jsonArrayInput($request, 'reply_markup');
            $changes['reply_markup'] = $replyMarkup !== null && $replyMarkup !== []
                ? $this->sanitizeReplyMarkup($replyMarkup)
                : null;
        }

        if ($this->mutations->isUnchanged($row, $changes)) {
            throw TelegramApiException::badRequest('message is not modified: specified new message content and reply markup are exactly the same as a message content and reply markup in the message');
        }

        $fresh = $this->mutations->applyEdit($row, $changes);
        return $this->ok($this->ser->message($fresh));
    }

    /** DELETE /api/chats/{id}/messages/{messageId} */
    public function delete(Request $request, string $id, string $messageId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $row = $this->access->requireMessage($chatId, $mid, 'message not found');
        $own = (int) $row['sender_id'] === $uid && empty($row['sender_chat_id']);
        if (!$own && !$this->isAdmin($member)) {
            throw TelegramApiException::forbidden("message can't be deleted");
        }

        $this->mutations->softDelete((int) $row['id']);
        return $this->ok(true);
    }

    /** POST /api/chats/{id}/messages/{messageId}/react */
    public function react(Request $request, string $id, string $messageId): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $row = $this->access->requireMessage($chatId, $mid, 'message not found');

        $hasReactionKey = $request->has('reaction');
        $input = $request->input('reaction');
        if (is_string($input)) {
            $decoded = json_decode($input, true);
            $input = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }

        if ($hasReactionKey && is_array($input) && $input === []) {
            $reactions = []; // explicit empty list removes the actor's reactions
        } elseif ($input === null || $input === []) {
            $emoji = $request->input('emoji');
            if (!is_string($emoji) || trim($emoji) === '') {
                throw TelegramApiException::badRequest('reaction is required');
            }
            $reactions = $this->mutations->normalizeReactions([['type' => 'emoji', 'emoji' => trim($emoji)]], 3);
        } else {
            $reactions = $this->mutations->normalizeReactions($input, 3);
        }

        $this->mutations->setReactions($row, $chatId, $uid, $reactions, false, false);
        return $this->ok(true);
    }

    /** GET /api/chats/{id}/messages/{messageId}/reactions */
    public function reactions(Request $request, string $id, string $messageId): Response
    {
        [$chat] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $row = $this->access->requireMessage($chatId, $mid, 'message not found');
        $rows = $this->db->table('message_reactions')->where('message_id', $row['id'])->get();

        $counts = [];
        $order = [];
        foreach ($rows as $reactionRow) {
            foreach (json_decode_array($reactionRow['reactions'] ?? null, []) as $react) {
                if (!is_array($react) || empty($react['type'])) {
                    continue;
                }
                $key = json_encode($react, JSON_UNESCAPED_UNICODE);
                if (!isset($counts[$key])) {
                    $counts[$key] = ['reaction' => [$react], 'total_count' => 0];
                    $order[] = $key;
                }
                $counts[$key]['total_count']++;
            }
        }

        $out = [];
        foreach ($order as $key) {
            $out[] = $counts[$key];
        }
        return $this->ok($out);
    }

    private const ENTITY_TYPES = [
        'mention', 'hashtag', 'cashtag', 'bot_command', 'url', 'email', 'phone_number',
        'bold', 'italic', 'underline', 'strikethrough', 'spoiler', 'blockquote',
        'expandable_blockquote', 'pre', 'text_link', 'text_mention', 'custom_emoji', 'date_time',
    ];

    /**
     * Validate client-supplied MessageEntity[] before storing it: known types only,
     * non-empty ranges inside the text, and whitelisted per-type fields.
     */
    private function sanitizeEntities(array $entities, string $text): array
    {
        if (count($entities) > 100) {
            throw TelegramApiException::badRequest('too many entities');
        }
        $textLength = intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
        $out = [];
        foreach (array_values($entities) as $entity) {
            if (!is_array($entity)) {
                throw TelegramApiException::badRequest("can't parse entities: object expected");
            }
            $type = $entity['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::ENTITY_TYPES, true)) {
                throw TelegramApiException::badRequest("can't parse entities: invalid entity type");
            }
            $offset = $entity['offset'] ?? null;
            $length = $entity['length'] ?? null;
            if (!is_int($offset) && !(is_string($offset) && preg_match('/^\d+$/', $offset) === 1)) {
                throw TelegramApiException::badRequest("can't parse entities: invalid offset");
            }
            if (!is_int($length) && !(is_string($length) && preg_match('/^\d+$/', $length) === 1)) {
                throw TelegramApiException::badRequest("can't parse entities: invalid length");
            }
            $offset = (int) $offset;
            $length = (int) $length;
            if ($offset < 0 || $length <= 0 || $offset + $length > $textLength) {
                throw TelegramApiException::badRequest("can't parse entities: entity out of range");
            }
            $clean = ['type' => $type, 'offset' => $offset, 'length' => $length];
            if (in_array($type, ['pre', 'code'], true) && isset($entity['language']) && is_string($entity['language'])) {
                $clean['language'] = $entity['language'];
            }
            if ($type === 'text_link') {
                $url = $entity['url'] ?? null;
                if (!is_string($url) || preg_match('#^https?://#i', $url) !== 1) {
                    throw TelegramApiException::badRequest("can't parse entities: text_link requires a valid url");
                }
                $clean['url'] = $url;
            } elseif ($type === 'text_mention') {
                $user = $entity['user'] ?? null;
                if (!is_array($user) || empty($user['id']) || !is_numeric($user['id'])) {
                    throw TelegramApiException::badRequest("can't parse entities: text_mention requires a user");
                }
                $clean['user'] = [
                    'id' => (int) $user['id'],
                    'is_bot' => !empty($user['is_bot']),
                    'first_name' => (string) ($user['first_name'] ?? 'User'),
                ];
            } elseif ($type === 'custom_emoji') {
                $emojiId = $entity['custom_emoji_id'] ?? null;
                if (!is_string($emojiId) && !is_int($emojiId)) {
                    throw TelegramApiException::badRequest("can't parse entities: custom_emoji requires custom_emoji_id");
                }
                $clean['custom_emoji_id'] = (string) $emojiId;
            } elseif ($type === 'date_time') {
                $clean['unix_time'] = (int) ($entity['unix_time'] ?? 0);
                if (isset($entity['date_time_format']) && is_string($entity['date_time_format'])) {
                    $clean['date_time_format'] = $entity['date_time_format'];
                }
            }
            $out[] = $clean;
        }
        return $out;
    }

    /** Validate client-supplied ReplyMarkup before storing it (known shapes and fields only). */
    private function sanitizeReplyMarkup(array $markup): array
    {
        if ($markup === []) {
            return [];
        }
        if (isset($markup['inline_keyboard'])) {
            $rows = $markup['inline_keyboard'];
            if (!is_array($rows) || count($rows) > 100) {
                throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid inline_keyboard");
            }
            $cleanRows = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid row");
                }
                $cleanRow = [];
                foreach ($row as $button) {
                    if (!is_array($button) || !isset($button['text']) || !is_string($button['text'])
                        || mb_strlen($button['text']) === 0 || mb_strlen($button['text']) > 64) {
                        throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid button");
                    }
                    $clean = ['text' => $button['text']];
                    if (isset($button['url'])) {
                        if (!is_string($button['url']) || preg_match('#^https?://#i', $button['url']) !== 1) {
                            throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid button url");
                        }
                        $clean['url'] = $button['url'];
                    }
                    if (isset($button['callback_data'])) {
                        if (!is_string($button['callback_data']) || strlen($button['callback_data']) > 64) {
                            throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid callback_data");
                        }
                        $clean['callback_data'] = $button['callback_data'];
                    }
                    foreach (['web_app', 'login_url', 'switch_inline_query', 'switch_inline_query_current_chat', 'switch_inline_query_chosen_chat', 'copy_text'] as $field) {
                        if (array_key_exists($field, $button)) {
                            $clean[$field] = $button[$field];
                        }
                    }
                    $cleanRow[] = $clean;
                }
                $cleanRows[] = $cleanRow;
            }
            return ['inline_keyboard' => $cleanRows];
        }
        if (isset($markup['keyboard'])) {
            $rows = $markup['keyboard'];
            if (!is_array($rows) || count($rows) > 100) {
                throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid keyboard");
            }
            $cleanRows = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid row");
                }
                $cleanRow = [];
                foreach ($row as $key) {
                    if (is_string($key) && $key !== '' && mb_strlen($key) <= 64) {
                        $cleanRow[] = $key;
                    } elseif (is_array($key) && isset($key['text']) && is_string($key['text']) && $key['text'] !== '' && mb_strlen($key['text']) <= 64) {
                        $cleanRow[] = $key;
                    } else {
                        throw TelegramApiException::badRequest("can't parse reply keyboard markup: invalid button");
                    }
                }
                $cleanRows[] = $cleanRow;
            }
            $out = ['keyboard' => $cleanRows];
            foreach (['is_persistent', 'resize_keyboard', 'one_time_keyboard', 'selective', 'input_field_placeholder'] as $field) {
                if (array_key_exists($field, $markup)) {
                    $out[$field] = $markup[$field];
                }
            }
            return $out;
        }
        foreach (['force_reply', 'remove_keyboard'] as $type) {
            if (isset($markup[$type])) {
                $out = [$type => (bool) $markup[$type]];
                foreach (['input_field_placeholder', 'selective'] as $field) {
                    if ($type === 'force_reply' && array_key_exists($field, $markup)) {
                        $out[$field] = $markup[$field];
                    }
                }
                if ($type === 'remove_keyboard' && array_key_exists('selective', $markup)) {
                    $out['selective'] = (bool) $markup['selective'];
                }
                return $out;
            }
        }
        throw TelegramApiException::badRequest("can't parse reply keyboard markup JSON object");
    }
}
