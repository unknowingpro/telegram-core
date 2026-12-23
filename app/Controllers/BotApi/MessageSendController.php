<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\MessagingService;

/**
 * Messaging controller — text and media send methods: text, photos, audio, documents, video, animation, voice, video notes, stickers, live photos, media groups and paid media.
 */
class MessageSendController extends BotApiController
{
    private MessagingService $msg;

    public function __construct()
    {
        parent::__construct();
        $this->msg = new MessagingService($this->db);
    }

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
}
