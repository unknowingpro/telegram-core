<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\MessagingService;
use App\Services\MessageMutationService;

/**
 * Messaging controller — editing and deleting messages: text, caption, media, reply markup, live location, checklist, polls.
 */
class MessageEditController extends BotApiController
{
    private MessagingService $msg;
    private MessageMutationService $mutations;

    public function __construct()
    {
        parent::__construct();
        $this->msg = new MessagingService($this->db);
        $this->mutations = new MessageMutationService($this->db, $this->ser);
    }

    public function editMessageText(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $this->msg->assertBusinessConnection($this->msg->str($request, 'business_connection_id'), $botId);

        $target = $this->msg->resolveEditTarget($request, $botId);
        if ($target['inline']) {
            return $this->ok(true);
        }
        $this->mutations->assertTextEditable($target['message']);

        $changes = [];
        $rich = $request->input('rich_message');
        if (is_array($rich)) {
            $changes['content_type'] = 'rich_message';
            $changes['content_data'] = $this->msg->buildRichMessage($rich, $request, $botId);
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
        $this->mutations->assertCaptionEditable($target['message']);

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

        // editMessageChecklist addresses a chat message; inline_message_id is not a parameter of this method.
        $target = $this->msg->resolveEditTarget($request, $botId, false);
        $message = $target['message'];
        if (($message['content_type'] ?? '') !== 'checklist') {
            throw TelegramApiException::badRequest('message is not a checklist');
        }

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

        $this->mutations->softDelete((int) $message['id']);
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

        $this->mutations->softDeleteMany($toDelete);
        return $this->ok(true);
    }
}
