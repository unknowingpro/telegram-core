<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\Messaging\WidgetContentBuilder;

/**
 * Inline controller — inline query answers, prepared messages/buttons, web app and widget queries.
 */
class InlineController extends BotApiController
{
    private WidgetContentBuilder $widgets;

    public function __construct()
    {
        parent::__construct();
        $this->widgets = new WidgetContentBuilder($this->db);
    }

    /** answerInlineQuery — stores the answer (max 50 results) and returns True. */
    public function answerInlineQuery(Request $request, string $token): Response
    {
        $queryId = (string) $request->input('inline_query_id');
        $results = $this->arrayParam($request, 'results');

        if (count($results) > 50) {
            throw TelegramApiException::badRequest('too many results, max 50');
        }
        foreach ($results as $result) {
            if (!is_array($result) || empty($result['type'])) {
                throw TelegramApiException::badRequest("can't parse results: Array of InlineQueryResult expected");
            }
        }

        $cacheTime = (int) $this->intParam($request, 'cache_time', 300);
        if ($cacheTime < 0) {
            throw TelegramApiException::badRequest('cache_time must be non-negative');
        }
        $isPersonal = $this->boolParam($request, 'is_personal', false);
        $nextOffset = $this->strParam($request, 'next_offset');
        $button = $request->has('button') ? $this->jsonParam($request, 'button', null) : null;
        $botUserId = $this->botUserId($request);

        $data = [
            'bot_id' => $botUserId,
            'results' => json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'cache_time' => $cacheTime,
            'is_personal' => $isPersonal ? 1 : 0,
            'next_offset' => $nextOffset,
            'button' => $button !== null ? json_encode($button, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'answered_at' => now(),
        ];

        $existing = $this->db->table('inline_queries')->where('query_id', $queryId)->first();
        if ($existing) {
            $this->db->table('inline_queries')->where('id', $existing['id'])->update($data);
        } else {
            $data['query_id'] = $queryId;
            $data['query'] = null;
            $this->db->table('inline_queries')->insert($data);
        }

        return $this->ok(true);
    }

    /** savePreparedInlineMessage — Returns PreparedInlineMessage {id, expiration_date}. */
    public function savePreparedInlineMessage(Request $request, string $token): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        $result = $this->jsonParam($request, 'result');
        if (!is_array($result) || empty($result['type'])) {
            throw TelegramApiException::badRequest("can't parse result: InlineQueryResult expected");
        }

        $id = 'prep_' . bin2hex(random_bytes(12));
        $expirationDate = time() + 86400;

        $payload = [
            'result' => $result,
            'allow_user_chats' => $this->boolParam($request, 'allow_user_chats', false),
            'allow_bot_chats' => $this->boolParam($request, 'allow_bot_chats', false),
            'allow_group_chats' => $this->boolParam($request, 'allow_group_chats', false),
            'allow_channel_chats' => $this->boolParam($request, 'allow_channel_chats', false),
            'expiration_date' => $expirationDate,
        ];

        $this->db->table('inline_queries')->insert([
            'query_id' => $id,
            'bot_id' => $this->botUserId($request),
            'user_id' => $userId,
            'query' => 'prepared_inline',
            'chat_type' => 'prepared',
            'results' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ]);

        return $this->ok([
            'id' => $id,
            'expiration_date' => $expirationDate,
        ]);
    }

    /** savePreparedKeyboardButton — Returns PreparedKeyboardButton {id}. */
    public function savePreparedKeyboardButton(Request $request, string $token): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        $button = $this->jsonParam($request, 'button');
        if (!is_array($button) || empty($button['text'])) {
            throw TelegramApiException::badRequest("can't parse button: KeyboardButton expected");
        }
        $hasRequestField = isset($button['request_users']) || isset($button['request_chat']) || isset($button['request_managed_bot']);
        if (!$hasRequestField) {
            throw TelegramApiException::badRequest('button must request users, a chat, or a managed bot');
        }

        $id = 'kbd_' . bin2hex(random_bytes(12));

        $this->db->table('inline_queries')->insert([
            'query_id' => $id,
            'bot_id' => $this->botUserId($request),
            'user_id' => $userId,
            'query' => 'prepared_keyboard',
            'chat_type' => 'prepared_keyboard',
            'results' => json_encode(['button' => $button], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ]);

        return $this->ok(['id' => $id]);
    }

    /** answerWebAppQuery — Returns SentWebAppMessage {inline_message_id}. */
    public function answerWebAppQuery(Request $request, string $token): Response
    {
        $webAppQueryId = (string) $request->input('web_app_query_id');
        $result = $this->jsonParam($request, 'result');
        if (!is_array($result) || empty($result['type'])) {
            throw TelegramApiException::badRequest("can't parse result: InlineQueryResult expected");
        }

        $inlineMessageId = 'im_' . bin2hex(random_bytes(12));
        $botUserId = $this->botUserId($request);

        $this->db->transaction(function ($db) use ($result, $botUserId, $inlineMessageId, $webAppQueryId): void {
            $widgetRow = $this->widgets->inlineWidgetRow($result, $botUserId, $inlineMessageId);
            $existing = $db->table('web_app_queries')->where('query_id', $webAppQueryId)->first();
            $data = [
                'bot_id' => $botUserId,
                'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'inline_message_id' => $inlineMessageId,
            ];
            if ($existing) {
                if (!empty($existing['inline_message_id'])) {
                    $db->table('widgets')
                        ->where('inline_message_id', (string) $existing['inline_message_id'])
                        ->where('bot_id', $botUserId)
                        ->delete();
                }
                $db->table('web_app_queries')->where('id', $existing['id'])->update($data);
            } else {
                $data['query_id'] = $webAppQueryId;
                $data['created_at'] = now();
                $db->table('web_app_queries')->insert($data);
            }
            if ($widgetRow !== null) {
                $db->table('widgets')->insert($widgetRow);
            }
        });

        return $this->ok(['inline_message_id' => $inlineMessageId]);
    }

    /** answerWidgetQuery (Bot API 10.5) — data is delivered to the widget that sent the query. */
    public function answerWidgetQuery(Request $request, string $token): Response
    {
        $widgetQueryId = (string) $request->input('widget_query_id');
        $data = null;
        if ($request->has('data')) {
            $data = (string) $request->input('data');
            if (strlen($data) > 1024) {
                throw TelegramApiException::badRequest('data is too long');
            }
        }

        $row = $this->db->table('widget_queries')->where('query_id', $widgetQueryId)->first();
        if ($row) {
            $this->db->table('widget_queries')->where('id', $row['id'])->update([
                'answered' => 1,
                'answer' => json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'answered_at' => now(),
            ]);
        }

        return $this->ok(true);
    }
}
