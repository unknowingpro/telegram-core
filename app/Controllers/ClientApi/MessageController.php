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
 * Client API — message history, sending (text and media), editing, deleting, reactions,
 * search, media browsing, forwarding and polls.
 * Edits, deletes and reactions go through the shared MessageMutationService so the client
 * API follows the same content-type rules as the Bot API.
 */
class MessageController extends ClientApiController
{
    /** Content types accepted by the shared-media listing filter. */
    private const MEDIA_FILTER_TYPES = [
        'photo', 'video', 'audio', 'document', 'animation', 'voice', 'video_note', 'sticker', 'live_photo', 'paid_media',
    ];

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
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $cleared = $this->clearedBefore($member);

        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));
        $before = $request->input('before_id');
        $after = $request->input('after_id');

        $query = $this->db->table('messages')
            ->where('chat_id', $chatId)
            ->whereNull('deleted_at')
            ->where('is_ephemeral', 0)
            ->where('message_id', '>', $cleared);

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

        $this->assertNotBlocked($chatId, $uid);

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
        $this->assertNotBlocked($chatId, $uid);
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
        $this->assertNotBlocked($chatId, $uid);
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
        $this->assertNotBlocked($chatId, $uid);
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
        $this->assertNotBlocked($chatId, $this->userId($request));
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

    // ------------------------------------------------------------------
    // Read: single message, context, search, shared media
    // ------------------------------------------------------------------

    /** GET /api/chats/{id}/messages/{messageId} */
    public function show(Request $request, string $id, string $messageId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $mid = $this->routeInt($messageId, 'message id');
        $row = $this->requireVisibleMessage((int) $chat['id'], $mid, $this->clearedBefore($member));
        return $this->ok($this->ser->message($row));
    }

    /** GET /api/chats/{id}/messages/{messageId}/context?limit= */
    public function context(Request $request, string $id, string $messageId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $cleared = $this->clearedBefore($member);
        $mid = $this->routeInt($messageId, 'message id');
        $anchor = $this->requireVisibleMessage($chatId, $mid, $cleared);

        $limit = (int) $request->input('limit', 10);
        $limit = max(1, min(50, $limit));

        $base = $this->db->table('messages')
            ->where('chat_id', $chatId)
            ->whereNull('deleted_at')
            ->where('is_ephemeral', 0)
            ->where('message_id', '>', $cleared);

        $before = $base->where('message_id', '<', $mid)
            ->orderBy('message_id', 'DESC')
            ->limit($limit)
            ->get();
        $before = array_reverse($before);
        $after = $base->where('message_id', '>', $mid)
            ->orderBy('message_id', 'ASC')
            ->limit($limit)
            ->get();

        $out = [];
        foreach (array_merge($before, [$anchor], $after) as $row) {
            $out[] = $this->ser->message($row);
        }
        return $this->ok(['messages' => $out]);
    }

    /** GET /api/chats/{id}/messages/search?q=&limit=&before_id=&after_id= */
    public function search(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];

        $qRaw = $request->input('q');
        $q = is_string($qRaw) ? trim($qRaw) : '';
        if ($q === '') {
            throw TelegramApiException::badRequest('query is required');
        }
        if (mb_strlen($q) > 256) {
            throw TelegramApiException::badRequest('query is too long');
        }

        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));

        $like = $this->likePattern($q);
        $query = $this->db->table('messages')
            ->where('chat_id', $chatId)
            ->whereNull('deleted_at')
            ->where('is_ephemeral', 0)
            ->where('message_id', '>', $this->clearedBefore($member))
            ->whereRaw('`text` LIKE ? OR `caption` LIKE ?', [$like, $like]);

        $before = $request->input('before_id');
        if ($before !== null && $before !== '' && is_numeric($before)) {
            $query = $query->where('message_id', '<', (int) $before);
        }
        $after = $request->input('after_id');
        if ($after !== null && $after !== '' && is_numeric($after)) {
            $query = $query->where('message_id', '>', (int) $after);
        }

        $total = $query->count();
        $rows = $query->orderBy('message_id', 'DESC')->limit($limit)->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->ser->message($row);
        }
        return $this->ok(['total_count' => $total, 'messages' => $out]);
    }

    /** GET /api/chats/{id}/media?type=&limit=&before_id=&after_id= */
    public function media(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];

        $typeRaw = $request->input('type');
        $type = is_string($typeRaw) ? strtolower(trim($typeRaw)) : '';
        if ($type !== '' && !in_array($type, self::MEDIA_FILTER_TYPES, true)) {
            throw TelegramApiException::badRequest('invalid media type');
        }

        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));

        $query = $this->db->table('messages')
            ->where('chat_id', $chatId)
            ->whereNull('deleted_at')
            ->where('is_ephemeral', 0)
            ->where('message_id', '>', $this->clearedBefore($member))
            ->where('content_type', '<>', 'text');
        if ($type !== '') {
            $query = $query->where('content_type', $type);
        }

        $before = $request->input('before_id');
        if ($before !== null && $before !== '' && is_numeric($before)) {
            $query = $query->where('message_id', '<', (int) $before);
        }
        $after = $request->input('after_id');
        if ($after !== null && $after !== '' && is_numeric($after)) {
            $query = $query->where('message_id', '>', (int) $after);
        }

        $total = $query->count();
        $rows = $query->orderBy('message_id', 'DESC')->limit($limit)->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->ser->message($row);
        }
        return $this->ok(['total_count' => $total, 'messages' => $out]);
    }

    // ------------------------------------------------------------------
    // Forwarding
    // ------------------------------------------------------------------

    /** POST /api/chats/{id}/messages/{messageId}/forward {to_chat_id} */
    public function forward(Request $request, string $id, string $messageId): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');
        $source = $this->requireVisibleMessage($chatId, $mid, $this->clearedBefore($member));

        $toChatId = $this->targetChatId($request);
        [$toChat, $toMember] = $this->requireTargetChat($toChatId, $uid);
        $this->assertCanForward($source, $toChat, $toMember, $uid, $toChatId);

        $created = $this->createForwarded($source, $toChatId, $uid);
        return $this->ok($this->ser->message($created));
    }

    /** POST /api/chats/{id}/messages/forward {to_chat_id, message_ids: []} */
    public function forwardMany(Request $request, string $id): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $cleared = $this->clearedBefore($member);

        $toChatId = $this->targetChatId($request);
        [$toChat, $toMember] = $this->requireTargetChat($toChatId, $uid);

        $idsRaw = $request->input('message_ids');
        if (is_string($idsRaw)) {
            $decoded = json_decode($idsRaw, true);
            $idsRaw = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }
        if (!is_array($idsRaw) || $idsRaw === [] || count($idsRaw) > 100) {
            throw TelegramApiException::badRequest('message_ids must be an array of 1-100 message ids');
        }
        $unique = [];
        foreach ($idsRaw as $value) {
            if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
                $unique[(int) $value] = true;
                continue;
            }
            throw TelegramApiException::badRequest('message_ids must be an array of 1-100 message ids');
        }
        $ids = array_keys($unique);
        if ($ids === [] || count($ids) > 100) {
            throw TelegramApiException::badRequest('message_ids must be an array of 1-100 message ids');
        }

        $sources = [];
        foreach ($ids as $mid) {
            $source = $this->access->messageByApiId($chatId, (int) $mid);
            if (!$source || (int) ($source['is_ephemeral'] ?? 0) === 1 || (int) $source['message_id'] <= $cleared) {
                continue; // missing or hidden messages are skipped
            }
            if (!empty($source['has_protected_content'])) {
                throw TelegramApiException::badRequest("message can't be forwarded");
            }
            $sources[] = $source;
        }

        // Check each distinct send permission required by the forwarded content types.
        $checked = [];
        foreach ($sources as $source) {
            $type = $this->sendPermissionType((string) ($source['content_type'] ?? 'text'));
            if (!isset($checked[$type])) {
                $this->perm->assertClientCanSend($toChat, $toMember, $type);
                $checked[$type] = true;
            }
        }
        $this->assertNotBlocked($toChatId, $uid);

        $out = [];
        foreach ($sources as $source) {
            $out[] = $this->ser->message($this->createForwarded($source, $toChatId, $uid));
        }
        return $this->ok($out);
    }

    // ------------------------------------------------------------------
    // Polls
    // ------------------------------------------------------------------

    /** POST /api/chats/{id}/messages/{messageId}/vote {option_ids: []} */
    public function vote(Request $request, string $id, string $messageId): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');
        $message = $this->requireVisibleMessage($chatId, $mid, $this->clearedBefore($member));

        if (!$request->has('option_ids')) {
            throw TelegramApiException::badRequest('invalid option_ids');
        }
        $rawIds = $request->input('option_ids');
        if (is_string($rawIds)) {
            $decoded = json_decode($rawIds, true);
            $rawIds = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }
        if (!is_array($rawIds)) {
            throw TelegramApiException::badRequest('invalid option_ids');
        }
        $unique = [];
        foreach ($rawIds as $value) {
            if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
                $unique[(int) $value] = true;
                continue;
            }
            throw TelegramApiException::badRequest('invalid option_ids');
        }
        $optionIds = array_keys($unique);
        sort($optionIds);

        $poll = $this->db->table('polls')->where('message_id', $message['id'])->first();
        if (!$poll) {
            throw TelegramApiException::badRequest('poll not found');
        }
        $pollId = (int) $poll['id'];
        $options = json_decode_array($poll['options'] ?? null, []);
        $optionCount = count($options);
        foreach ($optionIds as $oid) {
            if ($oid < 0 || $oid >= $optionCount) {
                throw TelegramApiException::badRequest('invalid option_ids');
            }
        }

        if (!empty($poll['is_closed']) || ((int) ($poll['close_date'] ?? 0) > 0 && (int) $poll['close_date'] <= time())) {
            throw TelegramApiException::badRequest('poll has ended');
        }
        if (($poll['type'] ?? 'regular') === 'quiz' && count($optionIds) > 1) {
            throw TelegramApiException::badRequest('too many options');
        }
        if (empty($poll['allows_multiple_answers']) && count($optionIds) > 1) {
            throw TelegramApiException::badRequest('too many options');
        }

        $pollRow = $this->db->transaction(function () use ($pollId, $uid, $optionIds, $optionCount, $message): array {
            $existing = $this->db->rawFetch(
                'SELECT * FROM poll_votes WHERE poll_id = ? AND user_id = ? AND voter_chat_id IS NULL ORDER BY id ASC LIMIT 1',
                [$pollId, $uid]
            );
            $existingIds = $existing ? array_map('intval', json_decode_array($existing['option_ids'] ?? null, [])) : [];
            sort($existingIds);

            // Serialize concurrent votes on the same poll (locks the poll row until commit).
            $pollState = $this->db->rawFetch('SELECT * FROM polls WHERE id = ? FOR UPDATE', [$pollId]);
            if ($existing && empty($pollState['allows_revoting']) && $existingIds !== $optionIds) {
                throw TelegramApiException::badRequest("vote can't be changed");
            }

            if ($optionIds === []) {
                if ($existing) {
                    $this->db->table('poll_votes')->where('id', $existing['id'])->delete();
                }
            } elseif ($existing) {
                $this->db->table('poll_votes')->where('id', $existing['id'])->update([
                    'option_ids' => json_encode($optionIds, JSON_UNESCAPED_UNICODE),
                ]);
            } else {
                $this->db->table('poll_votes')->insert([
                    'poll_id' => $pollId,
                    'user_id' => $uid,
                    'voter_chat_id' => null,
                    'option_ids' => json_encode($optionIds, JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                ]);
            }

            // Recompute voter counts per option and the distinct voter total.
            $votes = $this->db->rawFetchAll('SELECT option_ids FROM poll_votes WHERE poll_id = ?', [$pollId]);
            $counts = array_fill(0, $optionCount, 0);
            foreach ($votes as $voteRow) {
                foreach (json_decode_array($voteRow['option_ids'] ?? null, []) as $idx) {
                    if (is_int($idx) || (is_string($idx) && ctype_digit($idx))) {
                        $idx = (int) $idx;
                        if (isset($counts[$idx])) {
                            $counts[$idx]++;
                        }
                    }
                }
            }
            $currentOptions = json_decode_array($pollState['options'] ?? null, []);
            foreach ($currentOptions as $i => &$opt) {
                if (is_array($opt)) {
                    $opt['voter_count'] = $counts[$i] ?? 0;
                }
            }
            unset($opt);

            $this->db->table('polls')->where('id', $pollId)->update([
                'options' => json_encode($currentOptions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'total_voter_count' => count($votes),
            ]);

            $freshPoll = $this->db->table('polls')->where('id', $pollId)->first();
            $pollObject = $this->ser->poll($freshPoll);
            // Keep the Poll stored inside the message content in sync with the tally.
            $this->db->table('messages')->where('id', $message['id'])->update([
                'content_data' => json_encode($pollObject, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            return $freshPoll;
        });

        return $this->ok($this->ser->poll($pollRow));
    }

    /** GET /api/chats/{id}/messages/{messageId}/poll */
    public function poll(Request $request, string $id, string $messageId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');
        $message = $this->requireVisibleMessage($chatId, $mid, $this->clearedBefore($member));

        $poll = $this->db->table('polls')->where('message_id', $message['id'])->first();
        if (!$poll) {
            throw TelegramApiException::badRequest('poll not found');
        }
        $vote = $this->db->rawFetch(
            'SELECT option_ids FROM poll_votes WHERE poll_id = ? AND user_id = ? AND voter_chat_id IS NULL ORDER BY id ASC LIMIT 1',
            [$poll['id'], $this->userId($request)]
        );
        $voted = $vote ? array_values(array_map('intval', json_decode_array($vote['option_ids'] ?? null, []))) : [];

        return $this->ok([
            'poll' => $this->ser->poll($poll),
            'voted_option_ids' => $voted,
        ]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function clearedBefore(array $member): int
    {
        return max(0, (int) ($member['cleared_before_message_id'] ?? 0));
    }

    private function requireVisibleMessage(int $chatId, int $mid, int $cleared): array
    {
        $row = $this->access->messageByApiId($chatId, $mid);
        if (!$row || (int) ($row['is_ephemeral'] ?? 0) === 1 || (int) $row['message_id'] <= $cleared) {
            throw TelegramApiException::badRequest('message not found');
        }
        return $row;
    }

    private function likePattern(string $q): string
    {
        return '%' . addcslashes($q, '\\%_') . '%';
    }

    private function targetChatId(Request $request): int
    {
        $raw = $request->input('to_chat_id');
        if ($raw === null || $raw === '') {
            $raw = $request->input('chat_id');
        }
        if ($raw === null || $raw === '') {
            throw TelegramApiException::badRequest('to_chat_id is required');
        }
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1)) {
            throw TelegramApiException::badRequest('invalid to_chat_id');
        }
        return (int) $raw;
    }

    /** @return array{0: array, 1: array} [target chat row, caller member row] */
    private function requireTargetChat(int $chatId, int $uid): array
    {
        $targetChat = $this->chatRow($chatId);
        $targetMember = $this->access->getMember($chatId, $uid);
        if (!$this->access->isActiveMember($targetMember)) {
            throw TelegramApiException::forbidden('user is not a member of the chat');
        }
        return [$targetChat, $targetMember];
    }

    private function assertCanForward(array $source, array $toChat, array $toMember, int $uid, int $toChatId): void
    {
        if (!empty($source['has_protected_content'])) {
            throw TelegramApiException::badRequest("message can't be forwarded");
        }
        $type = $this->sendPermissionType((string) ($source['content_type'] ?? 'text'));
        $this->perm->assertClientCanSend($toChat, $toMember, $type);
        $this->assertNotBlocked($toChatId, $uid);
    }

    /** Map a source content type onto a ChatPermissionService send-permission type. */
    private function sendPermissionType(string $contentType): string
    {
        return match ($contentType) {
            'photo', 'video', 'animation', 'video_note', 'audio', 'voice', 'document', 'sticker' => $contentType,
            default => 'text',
        };
    }

    /** Build and persist a forwarded copy of a source message for the given user. */
    private function createForwarded(array $source, int $toChatId, int $uid): array
    {
        $contentType = (string) (($source['content_type'] ?? '') !== '' ? $source['content_type'] : 'text');
        $entities = json_decode_array($source['entities'] ?? null, []);
        $captionEntities = json_decode_array($source['caption_entities'] ?? null, []);
        $contentData = json_decode_array($source['content_data'] ?? null, []);
        $linkPreview = json_decode_array($source['link_preview_options'] ?? null, []);
        $existingOrigin = json_decode_array($source['forward_origin'] ?? null, []);

        $payload = [
            'text' => $source['text'] ?? null,
            'caption' => $source['caption'] ?? null,
            'entities' => $entities !== [] ? $entities : null,
            'caption_entities' => $captionEntities !== [] ? $captionEntities : null,
            'content_data' => $contentData !== [] ? $contentData : null,
            'link_preview_options' => $linkPreview !== [] ? $linkPreview : null,
            'has_media_spoiler' => !empty($source['has_media_spoiler']),
            'show_caption_above_media' => !empty($source['show_caption_above_media']),
            'media_group_id' => !empty($source['media_group_id']) ? (string) $source['media_group_id'] : null,
            'forward_origin' => $existingOrigin !== [] ? $existingOrigin : $this->forwardOrigin($source),
        ];
        if ($contentType === 'text' && ($payload['text'] ?? null) === null) {
            $payload['text'] = '';
        }

        return $this->messages->create($toChatId, $uid, $payload, ['content_type' => $contentType]);
    }

    /** Build a MessageOrigin object for a forwarded message (same shape as the Bot API forward origin). */
    private function forwardOrigin(array $source): array
    {
        $date = (int) (($source['date'] ?? 0) ?: time());
        if (!empty($source['sender_chat_id'])) {
            $originChat = $this->ser->findChat((int) $source['sender_chat_id']);
            if ($originChat && $originChat['type'] === 'channel') {
                $origin = [
                    'type' => 'channel',
                    'date' => $date,
                    'chat' => $this->ser->chat($originChat),
                    'message_id' => (int) $source['message_id'],
                ];
            } else {
                $origin = [
                    'type' => 'chat',
                    'date' => $date,
                    'sender_chat' => $originChat ? $this->ser->chat($originChat) : ['id' => (int) $source['sender_chat_id'], 'type' => 'supergroup'],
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
}
