<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\MessagingService;

/**
 * Messaging controller — non-media message content: location, venue, contact, dice, chat action, polls, checklists, rich messages and drafts.
 */
class MessageContentController extends BotApiController
{
    private MessagingService $msg;

    public function __construct()
    {
        parent::__construct();
        $this->msg = new MessagingService($this->db);
    }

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
        $payload['content_data'] = $this->msg->buildRichMessage($request->input('rich_message'), $request, $botId);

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
        $this->msg->buildRichMessage($request->input('rich_message'), $request, $botId);
        return $this->ok(true);
    }
}
