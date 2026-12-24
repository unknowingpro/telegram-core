<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\MessagingService;

/**
 * Messaging controller — forwarding and copying messages.
 */
class MessageForwardController extends BotApiController
{
    private MessagingService $msg;

    public function __construct()
    {
        parent::__construct();
        $this->msg = new MessagingService($this->db);
    }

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
        $source = $this->loadForwardSource($request, $botId, true);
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
            $source = $this->requireMessage((int) $fromChat['id'], (int) $id, 'message to copy not found');
            if (!empty($source['has_protected_content'])) {
                throw TelegramApiException::badRequest("message can't be forwarded");
            }
            $sources[] = $source;
        }

        $result = [];
        foreach ($sources as $source) {
            $row = $this->msg->copyOne($source, (int) $toChat['id'], $botId, $request, $removeCaption);
            $result[] = $this->ser->messageId($row);
        }
        return $this->ok($result);
    }
}
