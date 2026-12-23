<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\UpdateQueue;
use App\Services\MessagingService;

/**
 * Messaging controller — 48 Telegram Bot API 10.5 methods for sending,
 * forwarding, copying, editing, deleting messages, reactions, polls,
 * checklists, rich messages, widgets and ephemeral messages.
 */
class MessagingController extends BotApiController
{
    /** Message content types that can carry a caption (editMessageCaption). */
    private const CAPTION_CONTENT_TYPES = ['animation', 'audio', 'document', 'live_photo', 'paid_media', 'photo', 'video', 'voice'];

    private MessagingService $msg;

    public function __construct()
    {
        parent::__construct();
        $this->msg = new MessagingService($this->db);
    }

    // ==================================================================
    // Text message
    // ==================================================================

    public function sendMessage(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->msg->resolveSendChat($request, $botId);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        [$text, $entities] = $this->msg->parseTextEntities(
            (string) $request->input('text'),
            $this->msg->str($request, 'parse_mode'),
            $this->msg->arrayOrNull($request, 'entities')
        );
        if (mb_strlen($text) > 4096) {
            throw TelegramApiException::badRequest('message is too long');
        }
        $payload['text'] = $text;
        if ($entities) {
            $payload['entities'] = $entities;
        }
        $lpo = $request->input('link_preview_options');
        if (is_array($lpo)) {
            $payload['link_preview_options'] = $lpo;
        }

        $row = $this->msg->createMessage($chatId, $botId, 'text', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    // ==================================================================
    // Media messages
    // ==================================================================

    public function sendPhoto(Request $request, string $token): Response
    {
        return $this->sendMedia($request, 'photo', 'photo', 'photo_');
    }

    public function sendAudio(Request $request, string $token): Response
    {
        return $this->sendMedia($request, 'audio', 'audio', 'audio_');
    }

    public function sendDocument(Request $request, string $token): Response
    {
        return $this->sendMedia($request, 'document', 'document', 'document_');
    }

    public function sendVideo(Request $request, string $token): Response
    {
        return $this->sendMedia($request, 'video', 'video', 'video_');
    }

    public function sendAnimation(Request $request, string $token): Response
    {
        return $this->sendMedia($request, 'animation', 'animation', 'animation_');
    }

    public function sendVoice(Request $request, string $token): Response
    {
        return $this->sendMedia($request, 'voice', 'voice', 'voice_');
    }

    public function sendVideoNote(Request $request, string $token): Response
    {
        return $this->sendMedia($request, 'video_note', 'video_note', 'video_note_');
    }

    public function sendSticker(Request $request, string $token): Response
    {
        return $this->sendMedia($request, 'sticker', 'sticker', 'sticker_');
    }

    public function sendLivePhoto(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->msg->resolveSendChat($request, $botId);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $input = $request->all();
        $input['live_photo'] = $request->input('live_photo');
        $input['photo'] = $request->input('photo');
        $this->mergeExtraFiles($input, $request);

        $built = $this->msg->buildMediaContent('live_photo', $input, $request, $botId);
        $this->applyCaptionFields($payload, $built);
        $payload['content_data'] = $built['content_data'];

        $row = $this->msg->createMessage($chatId, $botId, 'live_photo', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    private function sendMedia(Request $request, string $field, string $type, string $prefix): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->msg->resolveSendChat($request, $botId);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $input = $request->all();
        $input['media'] = $request->input($field);
        $this->mergeExtraFiles($input, $request);
        if ($type === 'sticker') {
            $emoji = $this->msg->str($request, 'emoji');
            if ($emoji !== null) {
                $input['emoji'] = $emoji;
            }
        }

        $built = $this->msg->buildMediaContent($type, $input, $request, $botId);
        $this->applyCaptionFields($payload, $built);
        $payload['content_data'] = $built['content_data'];

        $row = $this->msg->createMessage($chatId, $botId, $built['content_type'], $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    private function mergeExtraFiles(array &$input, Request $request): void
    {
        foreach (['thumbnail', 'cover'] as $field) {
            if ((!isset($input[$field]) || $input[$field] === '') && $request->has($field)) {
                $input[$field] = $request->input($field);
            }
        }
    }

    private function applyCaptionFields(array &$payload, array $built): void
    {
        if (($built['caption'] ?? null) !== null) {
            $payload['caption'] = $built['caption'];
            if (!empty($built['caption_entities'])) {
                $payload['caption_entities'] = $built['caption_entities'];
            }
        }
        if (!empty($built['show_caption_above_media'])) {
            $payload['show_caption_above_media'] = true;
        }
        if (!empty($built['has_media_spoiler'])) {
            $payload['has_media_spoiler'] = true;
        }
    }

    // ==================================================================
    // Location / venue / contact / dice / chat action
    // ==================================================================

    public function sendLocation(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->msg->resolveSendChat($request, $botId);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $location = [
            'latitude' => (float) $request->input('latitude'),
            'longitude' => (float) $request->input('longitude'),
        ];
        if ($request->has('horizontal_accuracy')) {
            $location['horizontal_accuracy'] = (float) $request->input('horizontal_accuracy');
        }
        if ($request->has('live_period')) {
            $lp = (int) $request->input('live_period');
            if ($lp < 60 || $lp > 86400) {
                throw TelegramApiException::badRequest('live_period must be between 60 and 86400 seconds');
            }
            $location['live_period'] = $lp;
        }
        if ($request->has('heading')) {
            $heading = (int) $request->input('heading');
            if ($heading < 1 || $heading > 360) {
                throw TelegramApiException::badRequest('heading must be between 1 and 360');
            }
            $location['heading'] = $heading;
        }
        if ($request->has('proximity_alert_radius')) {
            $location['proximity_alert_radius'] = (int) $request->input('proximity_alert_radius');
        }
        $payload['content_data'] = $location;

        $row = $this->msg->createMessage($chatId, $botId, 'location', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    public function sendVenue(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->msg->resolveSendChat($request, $botId);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $venue = [
            'location' => [
                'latitude' => (float) $request->input('latitude'),
                'longitude' => (float) $request->input('longitude'),
            ],
            'title' => (string) $request->input('title'),
            'address' => (string) $request->input('address'),
        ];
        foreach (['foursquare_id', 'foursquare_type', 'google_place_id', 'google_place_type'] as $field) {
            $v = $this->msg->str($request, $field);
            if ($v !== null) {
                $venue[$field] = $v;
            }
        }
        $payload['content_data'] = $venue;

        $row = $this->msg->createMessage($chatId, $botId, 'venue', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    public function sendContact(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->msg->resolveSendChat($request, $botId);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $contact = [
            'phone_number' => (string) $request->input('phone_number'),
            'first_name' => (string) $request->input('first_name'),
        ];
        $lastName = $this->msg->str($request, 'last_name');
        if ($lastName !== null) {
            $contact['last_name'] = $lastName;
        }
        $vcard = $this->msg->str($request, 'vcard');
        if ($vcard !== null) {
            $contact['vcard'] = $vcard;
        }
        $payload['content_data'] = $contact;

        $row = $this->msg->createMessage($chatId, $botId, 'contact', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    public function sendDice(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->msg->resolveSendChat($request, $botId);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $emoji = $this->msg->str($request, 'emoji') ?? '🎲';
        $maxima = ['🎲' => 6, '🎯' => 6, '🏀' => 5, '⚽' => 5, '🎳' => 6, '🎰' => 64];
        if (!isset($maxima[$emoji])) {
            throw TelegramApiException::badRequest('unsupported dice');
        }
        $payload['content_data'] = ['emoji' => $emoji, 'value' => random_int(1, $maxima[$emoji])];

        $row = $this->msg->createMessage($chatId, $botId, 'dice', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    public function sendChatAction(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $action = (string) $request->input('action');
        $valid = [
            'typing', 'upload_photo', 'record_video', 'upload_video', 'record_voice', 'upload_voice',
            'upload_document', 'choose_sticker', 'find_location', 'record_video_note', 'upload_video_note',
        ];
        if (!in_array($action, $valid, true)) {
            throw TelegramApiException::badRequest('wrong action');
        }
        $thread = $this->msg->intVal($request, 'message_thread_id');
        // Chat actions are transient; nothing is persisted. Membership was verified above.
        return $this->ok(true);
    }

    // ==================================================================
    // Polls / checklists / rich messages / drafts
    // ==================================================================

    public function sendPoll(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $built = $this->msg->buildPoll($request->all(), $chatId);
        $payload['content_data'] = $built['poll'];

        $row = $this->msg->createMessage($chatId, $botId, 'poll', $payload, $options);
        $this->db->table('polls')->where('id', $built['poll_id'])->update(['message_id' => $row['id']]);

        return $this->ok($this->ser->message($row));
    }

    public function sendChecklist(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);
        $payload['content_data'] = $this->msg->buildChecklist($request->input('checklist'));

        $row = $this->msg->createMessage($chatId, $botId, 'checklist', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    public function sendRichMessage(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->msg->resolveSendChat($request, $botId);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);
        $payload['content_data'] = $this->msg->buildRichMessage($request->input('rich_message'));

        $row = $this->msg->createMessage($chatId, $botId, 'rich_message', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    public function sendMessageDraft(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chatId = (int) $request->input('chat_id');
        $chat = $this->requireChat($chatId);
        $this->access->requireBotMember($chat, $botId);

        $draftId = (int) $request->input('draft_id');
        if ($draftId === 0) {
            throw TelegramApiException::badRequest('draft_id must be non-zero');
        }
        $text = $request->input('text');
        if (!is_string($text) || trim($text) === '') {
            throw TelegramApiException::badRequest('message text is empty');
        }
        [$parsed, $entities] = $this->msg->parseTextEntities(
            $text,
            $this->msg->str($request, 'parse_mode'),
            $this->msg->arrayOrNull($request, 'entities')
        );
        if (mb_strlen($parsed) > 4096) {
            throw TelegramApiException::badRequest('message is too long');
        }
        // Drafts are ephemeral client-side previews; nothing is persisted as a message.
        return $this->ok(true);
    }

    public function sendRichMessageDraft(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chatId = (int) $request->input('chat_id');
        $chat = $this->requireChat($chatId);
        $this->access->requireBotMember($chat, $botId);

        if ((int) $request->input('draft_id') === 0) {
            throw TelegramApiException::badRequest('draft_id must be non-zero');
        }
        $this->msg->buildRichMessage($request->input('rich_message'));
        return $this->ok(true);
    }

    // ==================================================================
    // Media groups / paid media
    // ==================================================================

    public function sendMediaGroup(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $items = $request->input('media');
        if (!is_array($items) || count($items) < 2 || count($items) > 10) {
            throw TelegramApiException::badRequest('media group must contain 2-10 items');
        }

        $groupId = 'mg_' . bin2hex(random_bytes(8));
        $rows = [];
        foreach (array_values($items) as $item) {
            if (!is_array($item) || empty($item['type']) || !isset($item['media'])) {
                throw TelegramApiException::badRequest("can't parse media");
            }
            $type = strtolower((string) $item['type']);
            if (!in_array($type, ['photo', 'video', 'audio', 'document', 'live_photo'], true)) {
                throw TelegramApiException::badRequest("can't parse media: unsupported type \"{$type}\"");
            }
            $built = $this->msg->buildMediaContent($type, $item, $request, $botId);

            $p = $payload;
            $p['media_group_id'] = $groupId;
            $p['content_data'] = $built['content_data'];
            $this->applyCaptionFields($p, $built);

            $rows[] = $this->msg->createMessage($chatId, $botId, $built['content_type'], $p, $options);
        }

        return $this->ok(array_map(fn (array $row): array => $this->ser->message($row), $rows));
    }

    public function sendPaidMedia(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $starCount = (int) $request->input('star_count');
        if ($starCount < 1) {
            throw TelegramApiException::badRequest('star_count must be positive');
        }
        $items = $request->input('media');
        if (!is_array($items) || count($items) < 1 || count($items) > 10) {
            throw TelegramApiException::badRequest('media must contain 1-10 items');
        }

        $mapping = ['photo' => 'paid_photo', 'video' => 'paid_video', 'live_photo' => 'paid_live_photo'];
        $paidMedia = [];
        foreach (array_values($items) as $item) {
            if (!is_array($item) || empty($item['type']) || !isset($item['media'])) {
                throw TelegramApiException::badRequest("can't parse media");
            }
            $type = strtolower((string) $item['type']);
            if (!isset($mapping[$type])) {
                throw TelegramApiException::badRequest("can't parse media: unsupported paid media type \"{$type}\"");
            }
            $built = $this->msg->buildMediaContent($mapping[$type], $item, $request, $botId);
            $paidMedia[] = $built['content_data'];
        }

        // Charge the bot's star balance atomically.
        $this->db->transaction(function ($db) use ($botId, $starCount): void {
            $bot = $db->table('bot_accounts')->where('user_id', $botId)->first();
            if (!$bot || (int) $bot['star_balance'] < $starCount) {
                throw TelegramApiException::badRequest('not enough stars');
            }
            $db->table('bot_accounts')->where('user_id', $botId)->update([
                'star_balance' => (int) $bot['star_balance'] - $starCount,
            ]);
            $db->table('star_transactions')->insert([
                'user_id' => $botId,
                'amount' => -$starCount,
                'type' => 'paid_media',
                'source' => 'paid_media',
                'description' => 'Paid media message',
                'created_at' => now(),
            ]);
        });

        $payload['content_data'] = ['star_count' => $starCount, 'paid_media' => $paidMedia];
        $payload['is_paid_post'] = true;
        $payload['paid_star_count'] = $starCount;

        if ($request->has('caption') && $request->input('caption') !== null) {
            [$caption, $captionEntities] = $this->msg->parseTextEntities(
                (string) $request->input('caption'),
                $this->msg->str($request, 'parse_mode'),
                $this->msg->arrayOrNull($request, 'caption_entities')
            );
            if (mb_strlen($caption) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
            $payload['caption'] = $caption;
            if ($captionEntities) {
                $payload['caption_entities'] = $captionEntities;
            }
        }
        if ($this->msg->boolVal($request, 'show_caption_above_media')) {
            $payload['show_caption_above_media'] = true;
        }

        $row = $this->msg->createMessage($chatId, $botId, 'paid_media', $payload, $options);
        return $this->ok($this->ser->message($row));
    }

    // ==================================================================
    // Forward / copy
    // ==================================================================

    private function loadForwardSource(Request $request, int $botId, bool $blockProtected): array
    {
        $fromChat = $this->requireChat($this->chatId($request, 'from_chat_id'));
        $this->access->requireBotMember($fromChat, $botId);
        $messageId = $this->intParam($request, 'message_id') ?? 0;
        $source = $this->requireMessage((int) $fromChat['id'], $messageId, 'message to forward not found');
        if ($blockProtected && !empty($source['has_protected_content'])) {
            throw TelegramApiException::badRequest("message can't be forwarded");
        }
        return $source;
    }

    public function forwardMessage(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $source = $this->loadForwardSource($request, $botId, true);
        $toChat = $this->requireBotChat($request);

        $row = $this->msg->forwardOne($source, (int) $toChat['id'], $botId, $request);
        return $this->ok($this->ser->message($row));
    }

    public function forwardMessages(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $fromChat = $this->requireChat($this->chatId($request, 'from_chat_id'));
        $this->access->requireBotMember($fromChat, $botId);
        $toChat = $this->requireBotChat($request);

        $ids = $request->input('message_ids');
        if (!is_array($ids) || $ids === [] || count($ids) > 100) {
            throw TelegramApiException::badRequest('message_ids must contain 1-100 ids');
        }

        $sources = [];
        foreach (array_values($ids) as $id) {
            $source = $this->requireMessage((int) $fromChat['id'], (int) $id, 'message to forward not found');
            if (!empty($source['has_protected_content'])) {
                throw TelegramApiException::badRequest("message can't be forwarded");
            }
            $sources[] = $source;
        }

        $result = [];
        foreach ($sources as $source) {
            $row = $this->msg->forwardOne($source, (int) $toChat['id'], $botId, $request);
            $result[] = $this->ser->messageId($row);
        }
        return $this->ok($result);
    }

    public function copyMessage(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $source = $this->loadForwardSource($request, $botId, false);
        $toChat = $this->requireBotChat($request);

        $override = [
            'caption' => $request->has('caption') ? $request->input('caption') : null,
            'parse_mode' => $this->msg->str($request, 'parse_mode'),
            'caption_entities' => $this->msg->arrayOrNull($request, 'caption_entities'),
            'show_caption_above_media' => $request->has('show_caption_above_media') ? $this->msg->boolVal($request, 'show_caption_above_media') : null,
        ];
        if (!$request->has('caption')) {
            unset($override['caption']);
        }

        $row = $this->msg->copyOne($source, (int) $toChat['id'], $botId, $request, false, $override);
        return $this->ok($this->ser->messageId($row));
    }

    public function copyMessages(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $fromChat = $this->requireChat($this->chatId($request, 'from_chat_id'));
        $this->access->requireBotMember($fromChat, $botId);
        $toChat = $this->requireBotChat($request);

        $ids = $request->input('message_ids');
        if (!is_array($ids) || $ids === [] || count($ids) > 100) {
            throw TelegramApiException::badRequest('message_ids must contain 1-100 ids');
        }
        $removeCaption = $this->msg->boolVal($request, 'remove_caption');

        $sources = [];
        foreach (array_values($ids) as $id) {
            $sources[] = $this->requireMessage((int) $fromChat['id'], (int) $id, 'message to copy not found');
        }

        $result = [];
        foreach ($sources as $source) {
            $row = $this->msg->copyOne($source, (int) $toChat['id'], $botId, $request, $removeCaption);
            $result[] = $this->ser->messageId($row);
        }
        return $this->ok($result);
    }

    // ==================================================================
    // Edit messages
    // ==================================================================

    public function editMessageText(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $target = $this->msg->resolveEditTarget($request, $botId);
        if ($target['inline']) {
            return $this->ok(true);
        }
        if (!in_array((string) ($target['message']['content_type'] ?? 'text'), ['text', 'rich_message'], true)) {
            throw TelegramApiException::badRequest('there is no text in the message to edit');
        }

        $changes = [];
        $rich = $request->input('rich_message');
        if (is_array($rich)) {
            $changes['content_type'] = 'rich_message';
            $changes['content_data'] = $this->msg->buildRichMessage($rich);
            $changes['text'] = null;
            $changes['entities'] = null;
        } else {
            $text = $request->input('text');
            if (!is_string($text) || trim($text) === '') {
                throw TelegramApiException::badRequest('message text is empty');
            }
            [$parsed, $entities] = $this->msg->parseTextEntities(
                $text,
                $this->msg->str($request, 'parse_mode'),
                $this->msg->arrayOrNull($request, 'entities')
            );
            if (mb_strlen($parsed) > 4096) {
                throw TelegramApiException::badRequest('message is too long');
            }
            $changes['text'] = $parsed;
            $changes['entities'] = $entities;
            if (($target['message']['content_type'] ?? 'text') === 'rich_message') {
                $changes['content_type'] = 'text';
                $changes['content_data'] = null;
            }
        }
        if ($request->has('link_preview_options')) {
            $changes['link_preview_options'] = $request->input('link_preview_options');
        }
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        if ($this->msg->isUnchanged($target['message'], $changes)) {
            throw TelegramApiException::badRequest('message is not modified: specified new message content and reply markup are exactly the same as a message content and reply markup in the message');
        }

        $fresh = $this->msg->applyEdit($target['message'], $changes);
        return $this->ok($this->ser->message($fresh));
    }

    public function editMessageCaption(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $target = $this->msg->resolveEditTarget($request, $botId);
        if ($target['inline']) {
            return $this->ok(true);
        }
        if (!in_array((string) ($target['message']['content_type'] ?? 'text'), self::CAPTION_CONTENT_TYPES, true)) {
            throw TelegramApiException::badRequest('there is no caption in the message to edit');
        }

        $changes = [];
        $captionIn = $request->input('caption');
        if ($captionIn === null || $captionIn === '') {
            $changes['caption'] = null;
            $changes['caption_entities'] = null;
        } else {
            [$caption, $captionEntities] = $this->msg->parseTextEntities(
                (string) $captionIn,
                $this->msg->str($request, 'parse_mode'),
                $this->msg->arrayOrNull($request, 'caption_entities')
            );
            if (mb_strlen($caption) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
            $changes['caption'] = $caption;
            $changes['caption_entities'] = $captionEntities;
        }
        if ($request->has('show_caption_above_media')) {
            $changes['show_caption_above_media'] = $this->msg->boolVal($request, 'show_caption_above_media') ? 1 : 0;
        }
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        if ($this->msg->isUnchanged($target['message'], $changes)) {
            throw TelegramApiException::badRequest('message is not modified: specified new message content and reply markup are exactly the same as a message content and reply markup in the message');
        }

        $fresh = $this->msg->applyEdit($target['message'], $changes);
        return $this->ok($this->ser->message($fresh));
    }

    public function editMessageMedia(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $target = $this->msg->resolveEditTarget($request, $botId);
        if ($target['inline']) {
            return $this->ok(true);
        }

        $media = $request->input('media');
        if (!is_array($media)) {
            throw TelegramApiException::badRequest('media is empty');
        }
        $built = $this->msg->buildEditMedia($media, $request, $botId);

        $changes = [
            'content_type' => $built['content_type'],
            'content_data' => $built['content_data'],
            'text' => null,
            'entities' => null,
            'caption' => $built['caption'],
            'caption_entities' => $built['caption_entities'],
            'show_caption_above_media' => !empty($built['show_caption_above_media']) ? 1 : 0,
            'has_media_spoiler' => !empty($built['has_media_spoiler']) ? 1 : 0,
        ];
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        $fresh = $this->msg->applyEdit($target['message'], $changes);
        return $this->ok($this->ser->message($fresh));
    }

    public function editMessageReplyMarkup(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $target = $this->msg->resolveEditTarget($request, $botId);
        if ($target['inline']) {
            return $this->ok(true);
        }

        $rm = $request->input('reply_markup');
        $changes = ['reply_markup' => is_array($rm) && $rm !== [] ? $rm : null];

        if ($this->msg->isUnchanged($target['message'], $changes)) {
            throw TelegramApiException::badRequest('message is not modified: specified new message content and reply markup are exactly the same as a message content and reply markup in the message');
        }

        $fresh = $this->msg->applyEdit($target['message'], $changes);
        return $this->ok($this->ser->message($fresh));
    }

    public function editMessageLiveLocation(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $target = $this->msg->resolveEditTarget($request, $botId);
        if ($target['inline']) {
            return $this->ok(true);
        }
        $message = $target['message'];
        if (($message['content_type'] ?? '') !== 'location') {
            throw TelegramApiException::badRequest("message is not a live location");
        }

        $location = json_decode_array($message['content_data'] ?? null, []);
        $location['latitude'] = (float) $request->input('latitude');
        $location['longitude'] = (float) $request->input('longitude');
        if ($request->has('horizontal_accuracy')) {
            $location['horizontal_accuracy'] = (float) $request->input('horizontal_accuracy');
        }
        if ($request->has('live_period')) {
            $location['live_period'] = (int) $request->input('live_period');
        }
        if ($request->has('heading')) {
            $location['heading'] = (int) $request->input('heading');
        }
        if ($request->has('proximity_alert_radius')) {
            $location['proximity_alert_radius'] = (int) $request->input('proximity_alert_radius');
        }
        $changes = ['content_data' => $location];
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        $fresh = $this->msg->applyEdit($message, $changes);
        return $this->ok($this->ser->message($fresh));
    }

    public function stopMessageLiveLocation(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $target = $this->msg->resolveEditTarget($request, $botId);
        if ($target['inline']) {
            return $this->ok(true);
        }
        $message = $target['message'];
        $location = json_decode_array($message['content_data'] ?? null, []);
        unset($location['live_period'], $location['heading']);
        $changes = ['content_data' => $location];
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        $fresh = $this->msg->applyEdit($message, $changes);
        return $this->ok($this->ser->message($fresh));
    }

    public function editMessageChecklist(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $chat = $this->requireBotChat($request);
        $message = $this->requireMessage((int) $chat['id'], $this->intParam($request, 'message_id') ?? 0, 'message to edit not found');

        $changes = [
            'content_type' => 'checklist',
            'content_data' => $this->msg->buildChecklist($request->input('checklist')),
            'text' => null,
            'entities' => null,
            'caption' => null,
            'caption_entities' => null,
        ];
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        $fresh = $this->msg->applyEdit($message, $changes);
        return $this->ok($this->ser->message($fresh));
    }

    public function stopPoll(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $chat = $this->requireBotChat($request);
        $message = $this->requireMessage((int) $chat['id'], $this->intParam($request, 'message_id') ?? 0, 'message to edit not found');
        if (($message['content_type'] ?? '') !== 'poll') {
            throw TelegramApiException::badRequest('message is not a poll');
        }

        $poll = $this->db->table('polls')->where('message_id', $message['id'])->first();
        if (!$poll) {
            throw TelegramApiException::badRequest('poll not found');
        }

        $this->db->table('polls')->where('id', $poll['id'])->update(['is_closed' => 1]);
        $pollFresh = $this->db->table('polls')->where('id', $poll['id'])->first();
        $pollObject = $this->ser->poll($pollFresh);

        $changes = ['content_data' => $pollObject];
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }
        $this->msg->applyEdit($message, $changes);

        return $this->ok($pollObject);
    }

    // ==================================================================
    // Delete messages
    // ==================================================================

    public function deleteMessage(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];
        $message = $this->access->messageByApiId($chatId, $this->intParam($request, 'message_id') ?? 0);
        if (!$message) {
            throw TelegramApiException::badRequest('message to delete not found');
        }
        $member = $this->access->getMember($chatId, $botId);
        if (!$this->access->canManageMessage($message, $botId, $member, 'can_delete_messages')) {
            throw TelegramApiException::badRequest("message can't be deleted");
        }

        $this->db->table('messages')->where('id', $message['id'])->update(['deleted_at' => now()]);
        return $this->ok(true);
    }

    public function deleteMessages(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];

        $ids = $request->input('message_ids');
        if (!is_array($ids) || $ids === [] || count($ids) > 100) {
            throw TelegramApiException::badRequest('message_ids must contain 1-100 ids');
        }
        $member = $this->access->getMember($chatId, $botId);

        $toDelete = [];
        foreach (array_values($ids) as $id) {
            $message = $this->access->messageByApiId($chatId, (int) $id);
            if (!$message) {
                continue; // bulk delete ignores ids that don't exist (or were already deleted)
            }
            if (!$this->access->canManageMessage($message, $botId, $member, 'can_delete_messages')) {
                throw TelegramApiException::badRequest("message can't be deleted");
            }
            $toDelete[] = $message['id'];
        }

        if ($toDelete !== []) {
            $this->db->table('messages')->whereIn('id', $toDelete)->update(['deleted_at' => now()]);
        }
        return $this->ok(true);
    }

    // ==================================================================
    // Reactions
    // ==================================================================

    public function setMessageReaction(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];
        $message = $this->requireMessage($chatId, $this->intParam($request, 'message_id') ?? 0, 'message not found');

        $reactionIn = $request->input('reaction');
        $reactions = [];
        if (is_array($reactionIn)) {
            foreach ($reactionIn as $rx) {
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
        }
        if (count($reactions) > 100) {
            throw TelegramApiException::badRequest('too many reactions');
        }

        $isBig = $this->msg->boolVal($request, 'is_big');
        $existing = $this->db->table('message_reactions')
            ->where('message_id', $message['id'])
            ->where('user_id', $botId)
            ->whereNull('actor_chat_id')
            ->first();
        $old = $existing ? json_decode_array($existing['reactions'] ?? null, []) : [];

        if ($reactions === []) {
            if ($existing) {
                $this->db->table('message_reactions')->where('id', $existing['id'])->delete();
            }
        } elseif ($existing) {
            $this->db->table('message_reactions')->where('id', $existing['id'])->update([
                'reactions' => $this->msg->json($reactions),
                'is_big' => $isBig ? 1 : 0,
                'date' => time(),
            ]);
        } else {
            $this->db->table('message_reactions')->insert([
                'message_id' => $message['id'],
                'chat_id' => $chatId,
                'user_id' => $botId,
                'actor_chat_id' => null,
                'reactions' => $this->msg->json($reactions),
                'is_big' => $isBig ? 1 : 0,
                'date' => time(),
            ]);
        }

        if ($old != $reactions) {
            (new UpdateQueue($this->db, $this->ser))->pushToChatAdmins($chatId, 'message_reaction', [
                'chat' => $this->ser->chat($chat),
                'message_id' => (int) $message['message_id'],
                'user' => $this->ser->user($botId),
                'date' => time(),
                'old_reaction' => $old,
                'new_reaction' => $reactions,
            ], $botId);
        }

        return $this->ok(true);
    }

    public function deleteMessageReaction(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $message = $this->requireMessage((int) $chat['id'], $this->intParam($request, 'message_id') ?? 0, 'message not found');

        $userId = $this->intParam($request, 'user_id') ?? $botId;
        $actorChatId = $this->intParam($request, 'actor_chat_id');

        $query = $this->db->table('message_reactions')
            ->where('message_id', $message['id'])
            ->where('user_id', $userId);
        if ($actorChatId !== null) {
            $query = $query->where('actor_chat_id', $actorChatId);
        } else {
            $query = $query->whereNull('actor_chat_id');
        }
        $query->delete();
        return $this->ok(true);
    }

    public function deleteAllMessageReactions(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireChat($this->chatId($request));
        $member = $this->access->requireBotMember($chat, $botId);
        if ($chat['type'] !== 'private' && !$this->access->isAdmin($member)) {
            throw TelegramApiException::forbidden('not enough rights to delete reactions');
        }
        $chatId = (int) $chat['id'];

        $userId = $this->intParam($request, 'user_id');
        $actorChatId = $this->intParam($request, 'actor_chat_id');

        if ($userId !== null || $actorChatId !== null) {
            $rows = $this->db->rawFetchAll('SELECT id FROM messages WHERE chat_id = ?', [$chatId]);
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            if ($ids !== []) {
                $query = $this->db->table('message_reactions')->whereIn('message_id', $ids);
                if ($userId !== null) {
                    $query = $query->where('user_id', $userId);
                }
                if ($actorChatId !== null) {
                    $query = $query->where('actor_chat_id', $actorChatId);
                }
                $query->delete();
            }
        } else {
            $this->db->raw(
                'DELETE mr FROM message_reactions mr JOIN messages m ON m.id = mr.message_id WHERE m.chat_id = ?',
                [$chatId]
            );
        }

        return $this->ok(true);
    }

    // ==================================================================
    // Widgets
    // ==================================================================

    public function sendWidget(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $html = (string) $request->input('html');
        if ($html === '' || strlen($html) > 32768) {
            throw TelegramApiException::badRequest('widget html must be 1-32768 bytes');
        }
        $publicData = $this->msg->str($request, 'public_data');
        $chatData = $this->msg->str($request, 'chat_data');
        if ($publicData !== null && strlen($publicData) > 1024) {
            throw TelegramApiException::badRequest('public_data is too long');
        }
        if ($chatData !== null && strlen($chatData) > 1024) {
            throw TelegramApiException::badRequest('chat_data is too long');
        }

        $width = $this->intParam($request, 'width');
        $height = $this->intParam($request, 'height');
        $isShared = $this->msg->boolVal($request, 'is_shared');
        $allowQueries = $this->msg->boolVal($request, 'allow_queries');
        $widgetId = 'w_' . bin2hex(random_bytes(12));

        $widget = ['id' => $widgetId, 'html' => $html];
        if ($width !== null) {
            $widget['width'] = $width;
        }
        if ($height !== null) {
            $widget['height'] = $height;
        }
        if ($publicData !== null) {
            $widget['public_data'] = $publicData;
        }
        if ($chatData !== null) {
            $widget['chat_data'] = $chatData;
        }

        $payload['content_data'] = $widget;
        $caption = null;
        $captionEntities = null;
        if ($request->has('caption') && $request->input('caption') !== null) {
            [$caption, $captionEntities] = $this->msg->parseTextEntities(
                (string) $request->input('caption'),
                $this->msg->str($request, 'parse_mode'),
                $this->msg->arrayOrNull($request, 'caption_entities')
            );
            if (mb_strlen($caption) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
            $payload['caption'] = $caption;
            if ($captionEntities) {
                $payload['caption_entities'] = $captionEntities;
            }
        }
        if ($this->msg->boolVal($request, 'show_caption_above_media')) {
            $payload['show_caption_above_media'] = true;
        }

        $row = $this->msg->createMessage($chatId, $botId, 'widget', $payload, $options);

        $this->db->table('widgets')->insert([
            'widget_id' => $widgetId,
            'bot_id' => $botId,
            'chat_id' => $chatId,
            'message_id' => $row['id'],
            'is_shared' => $isShared ? 1 : 0,
            'html' => $html,
            'width' => $width,
            'height' => $height,
            'public_data' => $publicData,
            'chat_data' => $chatData,
            'caption' => $caption,
            'caption_entities' => $captionEntities ? $this->msg->json($captionEntities) : null,
            'show_caption_above_media' => $this->msg->boolVal($request, 'show_caption_above_media') ? 1 : 0,
            'allow_queries' => $allowQueries ? 1 : 0,
            'created_at' => now(),
        ]);

        if ($isShared) {
            $this->db->table('shared_widgets')->upsert([
                'widget_id' => $widgetId,
                'bot_id' => $botId,
                'html' => $html,
                'width' => $width,
                'height' => $height,
                'public_data' => $publicData,
                'allow_queries' => $allowQueries ? 1 : 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $this->ok($this->ser->message($row));
    }

    public function sendSharedWidget(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);

        $widgetId = (string) $request->input('widget_id');
        $shared = $this->db->table('shared_widgets')
            ->where('widget_id', $widgetId)
            ->where('bot_id', $botId)
            ->first();
        if (!$shared) {
            throw TelegramApiException::badRequest('widget not found');
        }

        $chatData = $this->msg->str($request, 'chat_data');
        if ($chatData !== null && strlen($chatData) > 1024) {
            throw TelegramApiException::badRequest('chat_data is too long');
        }

        $widget = ['id' => $widgetId, 'html' => $shared['html']];
        if ($shared['width'] !== null) {
            $widget['width'] = (int) $shared['width'];
        }
        if ($shared['height'] !== null) {
            $widget['height'] = (int) $shared['height'];
        }
        if (!empty($shared['public_data'])) {
            $widget['public_data'] = (string) $shared['public_data'];
        }
        if ($chatData !== null) {
            $widget['chat_data'] = $chatData;
        }

        $payload['content_data'] = $widget;
        $caption = null;
        $captionEntities = null;
        if ($request->has('caption') && $request->input('caption') !== null) {
            [$caption, $captionEntities] = $this->msg->parseTextEntities(
                (string) $request->input('caption'),
                $this->msg->str($request, 'parse_mode'),
                $this->msg->arrayOrNull($request, 'caption_entities')
            );
            if (mb_strlen($caption) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
            $payload['caption'] = $caption;
            if ($captionEntities) {
                $payload['caption_entities'] = $captionEntities;
            }
        }
        if ($this->msg->boolVal($request, 'show_caption_above_media')) {
            $payload['show_caption_above_media'] = true;
        }

        $row = $this->msg->createMessage($chatId, $botId, 'widget', $payload, $options);

        $this->db->table('widgets')->insert([
            'widget_id' => $widgetId,
            'bot_id' => $botId,
            'chat_id' => $chatId,
            'message_id' => $row['id'],
            'is_shared' => 1,
            'html' => $shared['html'],
            'width' => $shared['width'],
            'height' => $shared['height'],
            'public_data' => $shared['public_data'],
            'chat_data' => $chatData,
            'caption' => $caption,
            'caption_entities' => $captionEntities ? $this->msg->json($captionEntities) : null,
            'show_caption_above_media' => $this->msg->boolVal($request, 'show_caption_above_media') ? 1 : 0,
            'allow_queries' => (int) $shared['allow_queries'],
            'created_at' => now(),
        ]);

        return $this->ok($this->ser->message($row));
    }

    public function editMessageWidgetData(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $inline = $this->msg->str($request, 'inline_message_id');
        if ($inline !== null) {
            return $this->ok(true);
        }

        $chat = $this->requireBotChat($request);
        $message = $this->requireMessage((int) $chat['id'], $this->intParam($request, 'message_id') ?? 0, 'message to edit not found');
        if (($message['content_type'] ?? '') !== 'widget') {
            throw TelegramApiException::badRequest('message is not a widget');
        }

        $widget = json_decode_array($message['content_data'] ?? null, []);
        if ($request->has('public_data')) {
            $publicData = (string) $request->input('public_data');
            if (strlen($publicData) > 1024) {
                throw TelegramApiException::badRequest('public_data is too long');
            }
            $widget['public_data'] = $publicData;
        }
        if ($request->has('chat_data')) {
            $chatData = (string) $request->input('chat_data');
            if (strlen($chatData) > 1024) {
                throw TelegramApiException::badRequest('chat_data is too long');
            }
            $widget['chat_data'] = $chatData;
        }

        $this->msg->applyEdit($message, ['content_data' => $widget]);

        if (!empty($widget['id'])) {
            $this->db->table('widgets')->where('widget_id', $widget['id'])->where('bot_id', $botId)->update([
                'public_data' => $widget['public_data'] ?? null,
                'chat_data' => $widget['chat_data'] ?? null,
            ]);
        }

        return $this->ok(true);
    }

    public function editSharedWidgetData(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $widgetId = (string) $request->input('widget_id');
        $shared = $this->db->table('shared_widgets')
            ->where('widget_id', $widgetId)
            ->where('bot_id', $botId)
            ->first();
        if (!$shared) {
            throw TelegramApiException::badRequest('widget not found');
        }
        $publicData = (string) $request->input('public_data');
        if (strlen($publicData) > 1024) {
            throw TelegramApiException::badRequest('public_data is too long');
        }
        $this->db->table('shared_widgets')->where('id', $shared['id'])->update([
            'public_data' => $publicData,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    // ==================================================================
    // Ephemeral message edits / delete
    // ==================================================================

    public function editEphemeralMessageText(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $found = $this->msg->findEphemeral($request, $botId);

        $changes = [];
        $rich = $request->input('rich_message');
        if (is_array($rich)) {
            $changes['content_type'] = 'rich_message';
            $changes['content_data'] = $this->msg->buildRichMessage($rich);
            $changes['text'] = null;
            $changes['entities'] = null;
        } else {
            $text = $request->input('text');
            if (!is_string($text) || trim($text) === '') {
                throw TelegramApiException::badRequest('message text is empty');
            }
            [$parsed, $entities] = $this->msg->parseTextEntities(
                $text,
                $this->msg->str($request, 'parse_mode'),
                $this->msg->arrayOrNull($request, 'entities')
            );
            if (mb_strlen($parsed) > 4096) {
                throw TelegramApiException::badRequest('message is too long');
            }
            $changes['text'] = $parsed;
            $changes['entities'] = $entities;
            if (($found['message']['content_type'] ?? 'text') === 'rich_message') {
                $changes['content_type'] = 'text';
                $changes['content_data'] = null;
            }
        }
        if ($request->has('link_preview_options')) {
            $changes['link_preview_options'] = $request->input('link_preview_options');
        }
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        $this->msg->updateEphemeral($found, $changes);
        return $this->ok(true);
    }

    public function editEphemeralMessageCaption(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $found = $this->msg->findEphemeral($request, $botId);

        $changes = [];
        $captionIn = $request->input('caption');
        if ($captionIn === null || $captionIn === '') {
            $changes['caption'] = null;
            $changes['caption_entities'] = null;
        } else {
            [$caption, $captionEntities] = $this->msg->parseTextEntities(
                (string) $captionIn,
                $this->msg->str($request, 'parse_mode'),
                $this->msg->arrayOrNull($request, 'caption_entities')
            );
            if (mb_strlen($caption) > 1024) {
                throw TelegramApiException::badRequest('message caption is too long');
            }
            $changes['caption'] = $caption;
            $changes['caption_entities'] = $captionEntities;
        }
        if ($request->has('show_caption_above_media')) {
            $changes['show_caption_above_media'] = $this->msg->boolVal($request, 'show_caption_above_media') ? 1 : 0;
        }
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        $this->msg->updateEphemeral($found, $changes);
        return $this->ok(true);
    }

    public function editEphemeralMessageMedia(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $found = $this->msg->findEphemeral($request, $botId);

        $media = $request->input('media');
        if (!is_array($media)) {
            throw TelegramApiException::badRequest('media is empty');
        }
        $built = $this->msg->buildEditMedia($media, $request, $botId);

        $changes = [
            'content_type' => $built['content_type'],
            'content_data' => $built['content_data'],
            'text' => null,
            'entities' => null,
            'caption' => $built['caption'],
            'caption_entities' => $built['caption_entities'],
            'show_caption_above_media' => !empty($built['show_caption_above_media']) ? 1 : 0,
            'has_media_spoiler' => !empty($built['has_media_spoiler']) ? 1 : 0,
        ];
        if ($request->has('reply_markup')) {
            $rm = $request->input('reply_markup');
            $changes['reply_markup'] = is_array($rm) && $rm !== [] ? $rm : null;
        }

        $this->msg->updateEphemeral($found, $changes);
        return $this->ok(true);
    }

    public function editEphemeralMessageReplyMarkup(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $found = $this->msg->findEphemeral($request, $botId);

        $rm = $request->input('reply_markup');
        $this->msg->updateEphemeral($found, ['reply_markup' => is_array($rm) && $rm !== [] ? $rm : null]);
        return $this->ok(true);
    }

    public function deleteEphemeralMessage(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $found = $this->msg->findEphemeral($request, $botId);

        $this->db->table('ephemeral_messages')->where('id', $found['meta']['id'])->update(['deleted_at' => now()]);
        if ($found['message']) {
            $this->db->table('messages')->where('id', $found['message']['id'])->update(['deleted_at' => now()]);
        }
        return $this->ok(true);
    }
}
