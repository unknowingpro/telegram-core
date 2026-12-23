<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\ChatPermissionService;
use App\Services\ClientApi\ClientInputSanitizer;
use App\Services\ClientApi\ClientMediaService;
use App\Services\MessageMutationService;

/**
 * Client API — message history, sending (text and media), editing, deleting and reactions.
 * Edits, deletes and reactions go through the shared MessageMutationService so the client
 * API follows the same content-type rules as the Bot API.
 */
class MessageController extends ClientApiController
{
    private MessageMutationService $mutations;
    private ClientMediaService $media;
    private ClientInputSanitizer $sanitizer;
    private ChatPermissionService $permissions;

    public function __construct()
    {
        parent::__construct();
        $this->mutations = new MessageMutationService($this->db, $this->ser, $this->queue);
        $this->media = new ClientMediaService($this->db);
        $this->sanitizer = new ClientInputSanitizer();
        $this->permissions = new ChatPermissionService($this->db);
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

        $mediaType = $this->media->requestedType($request);
        $this->permissions->assertClientCanSend($chat, $member, $mediaType ?? 'text');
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
            $payload['reply_markup'] = $this->sanitizer->sanitizeReplyMarkup($replyMarkup);
        }
        $entities = $this->jsonArrayInput($request, 'entities');
        if ($entities !== null) {
            $payload['entities'] = $this->sanitizer->sanitizeEntities($entities, $text);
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
                $captionEntities = $this->sanitizer->sanitizeEntities($entitiesRaw, $caption);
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
        $sanitizedMarkup = $replyMarkup !== null ? $this->sanitizer->sanitizeReplyMarkup($replyMarkup) : null;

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
            $clean = $entities !== null ? $this->sanitizer->sanitizeEntities($entities, $text) : [];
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
                $clean = $entities !== null ? $this->sanitizer->sanitizeEntities($entities, $caption) : [];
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
                ? $this->sanitizer->sanitizeReplyMarkup($replyMarkup)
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

}
