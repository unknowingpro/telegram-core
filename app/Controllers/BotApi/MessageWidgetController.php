<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\MessagingService;

/**
 * Messaging controller — widgets: send widgets, send shared widgets and update widget data.
 */
class MessageWidgetController extends BotApiController
{
    private MessagingService $msg;

    public function __construct()
    {
        parent::__construct();
        $this->msg = new MessagingService($this->db);
    }

    public function sendWidget(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];

        $options = [];
        $payload = $this->msg->buildSendPayload($request, $chatId, $botId, $options);
        // Sent widgets automatically have protected content and cannot be forwarded.
        $payload['has_protected_content'] = true;
        $payload['is_protected'] = true;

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

        // Widget.id identifies a shared widget and is omitted when the widget is not shared.
        $widget = $isShared ? ['id' => $widgetId, 'html' => $html] : ['html' => $html];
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
        // Sent widgets automatically have protected content and cannot be forwarded.
        $payload['has_protected_content'] = true;
        $payload['is_protected'] = true;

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
            $widgetRow = $this->db->table('widgets')
                ->where('inline_message_id', $inline)
                ->where('bot_id', $botId)
                ->first();
            if (!$widgetRow) {
                throw TelegramApiException::badRequest('message to edit not found');
            }
            $content = null;
            $this->applyWidgetData($request, $widgetRow, $content, $botId);
            return $this->ok(true);
        }

        $chat = $this->requireBotChat($request);
        $message = $this->requireMessage((int) $chat['id'], $this->intParam($request, 'message_id') ?? 0, 'message to edit not found');
        if (($message['content_type'] ?? '') !== 'widget') {
            throw TelegramApiException::badRequest('message is not a widget');
        }
        $widgetRow = $this->db->table('widgets')->where('message_id', $message['id'])->where('bot_id', $botId)->first();
        if (!$widgetRow) {
            throw TelegramApiException::badRequest("message can't be edited");
        }

        $content = json_decode_array($message['content_data'] ?? null, []);
        $this->applyWidgetData($request, $widgetRow, $content, $botId);
        $this->msg->applyEdit($message, ['content_data' => $content]);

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
        $publicData = $this->widgetDataValue($request, 'public_data');
        $this->syncSharedPublicData($widgetId, $botId, $publicData);
        return $this->ok(true);
    }

    /**
     * Update public_data / chat_data on a widget row and (when given) its message content.
     * Public data of a shared widget is mirrored into every place that shows it.
     */
    private function applyWidgetData(Request $request, array $widgetRow, ?array &$content, int $botId): void
    {
        $update = [];
        $publicProvided = false;
        $publicValue = null;

        if ($request->has('public_data')) {
            $publicProvided = true;
            $publicValue = $this->widgetDataValue($request, 'public_data');
            $update['public_data'] = $publicValue;
            if ($content !== null) {
                if ($publicValue === null) {
                    unset($content['public_data']);
                } else {
                    $content['public_data'] = $publicValue;
                }
            }
        }
        if ($request->has('chat_data')) {
            $chatValue = $this->widgetDataValue($request, 'chat_data');
            $update['chat_data'] = $chatValue;
            if ($content !== null) {
                if ($chatValue === null) {
                    unset($content['chat_data']);
                } else {
                    $content['chat_data'] = $chatValue;
                }
            }
        }

        if ($update !== []) {
            $this->db->table('widgets')->where('id', $widgetRow['id'])->update($update);
        }

        if ($publicProvided && !empty($widgetRow['is_shared']) && !empty($widgetRow['widget_id'])) {
            $this->syncSharedPublicData((string) $widgetRow['widget_id'], $botId, $publicValue);
        }
    }

    /** Widget data value: 0-1024 bytes; an empty string removes the value. */
    private function widgetDataValue(Request $request, string $field): ?string
    {
        $raw = $request->input($field);
        if ($raw === null) {
            return null;
        }
        if (!is_scalar($raw)) {
            throw TelegramApiException::badRequest("can't parse {$field}: String expected");
        }
        $value = (string) $raw;
        if (strlen($value) > 1024) {
            throw TelegramApiException::badRequest($field . ' is too long');
        }
        return $value === '' ? null : $value;
    }

    /**
     * Update the public_data of a shared widget and mirror it into every stored
     * message and inline widget row that shows the widget.
     */
    private function syncSharedPublicData(string $widgetId, int $botId, ?string $publicData): void
    {
        $this->db->table('shared_widgets')->where('widget_id', $widgetId)->where('bot_id', $botId)->update([
            'public_data' => $publicData,
            'updated_at' => now(),
        ]);
        $widgetRows = $this->db->table('widgets')->where('widget_id', $widgetId)->where('bot_id', $botId)->get();
        foreach ($widgetRows as $widgetRow) {
            $this->db->table('widgets')->where('id', $widgetRow['id'])->update(['public_data' => $publicData]);
            if (empty($widgetRow['message_id'])) {
                continue;
            }
            $message = $this->db->table('messages')->where('id', $widgetRow['message_id'])->first();
            if (!$message || ($message['content_type'] ?? '') !== 'widget') {
                continue;
            }
            $content = json_decode_array($message['content_data'] ?? null, []);
            if ($content === []) {
                continue;
            }
            if ($publicData === null) {
                unset($content['public_data']);
            } else {
                $content['public_data'] = $publicData;
            }
            $this->db->table('messages')->where('id', $message['id'])->update([
                'content_data' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }
    }
}
