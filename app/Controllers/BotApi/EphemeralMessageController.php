<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\MessagingService;

/**
 * Messaging controller — ephemeral message edits and deletion.
 */
class EphemeralMessageController extends BotApiController
{
    private MessagingService $msg;

    public function __construct()
    {
        parent::__construct();
        $this->msg = new MessagingService($this->db);
    }

    public function editEphemeralMessageText(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $found = $this->msg->findEphemeral($request, $botId);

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
