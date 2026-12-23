<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Callback controller — answerCallbackQuery.
 */
class CallbackController extends BotApiController
{
    /**
     * answerCallbackQuery — records the answer for the callback query (when known) and returns True.
     */
    public function answerCallbackQuery(Request $request, string $token): Response
    {
        $callbackQueryId = (string) $request->input('callback_query_id');

        $text = $this->strParam($request, 'text');
        if ($text !== null && mb_strlen($text) > 200) {
            throw TelegramApiException::badRequest('text is too long');
        }
        $cacheTime = (int) $this->intParam($request, 'cache_time', 0);
        if ($cacheTime < 0) {
            throw TelegramApiException::badRequest('cache_time must be non-negative');
        }
        $url = $this->strParam($request, 'url');
        if ($url !== null && !preg_match('#^https?://#i', $url)) {
            throw TelegramApiException::badRequest('url must be a valid URL');
        }

        $answer = [
            'text' => $text,
            'show_alert' => $this->boolParam($request, 'show_alert', false),
            'url' => $url,
            'cache_time' => $cacheTime,
        ];

        $row = $this->db->table('callback_queries')->where('callback_query_id', $callbackQueryId)->first();
        if ($row) {
            $this->db->table('callback_queries')->where('id', $row['id'])->update([
                'answered' => 1,
                'answer' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'answered_at' => now(),
            ]);
        }

        return $this->ok(true);
    }
}
