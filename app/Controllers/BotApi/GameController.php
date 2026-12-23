<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\MessageStore;

/**
 * Games controller — sendGame, setGameScore, getGameHighScores.
 */
class GameController extends BotApiController
{
    /** sendGame — send a game message and return it. */
    public function sendGame(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotChat($request);
        $shortName = (string) $this->strParam($request, 'game_short_name');
        if ($shortName === '' || mb_strlen($shortName) > 64) {
            throw TelegramApiException::badRequest('game_short_name is invalid');
        }

        $businessConnectionId = $this->strParam($request, 'business_connection_id');
        if ($businessConnectionId !== null && $businessConnectionId !== '') {
            $biz = $this->db->table('business_accounts')->where('business_connection_id', $businessConnectionId)->first();
            if (!$biz || (int) $biz['bot_id'] !== $this->botUserId($request)) {
                throw TelegramApiException::badRequest('BusinessConnection not found');
            }
        }

        $game = [
            'title' => $shortName,
            'description' => 'Game ' . $shortName,
            'photo' => [[
                'file_id' => 'game_photo_' . $shortName,
                'file_unique_id' => substr(md5('game_photo_' . $shortName), 0, 16),
                'width' => 320,
                'height' => 320,
            ]],
        ];

        $replyMarkup = $request->has('reply_markup')
            ? $this->jsonParam($request, 'reply_markup')
            : ['inline_keyboard' => [[['text' => 'Play ' . $shortName, 'callback_game' => new \stdClass()]]]];

        $payload = [
            'content_data' => $game,
            'message_thread_id' => $this->intParam($request, 'message_thread_id'),
            'business_connection_id' => $businessConnectionId,
            'has_protected_content' => $this->boolParam($request, 'protect_content'),
            'effect_id' => $this->strParam($request, 'message_effect_id'),
            'reply_markup' => $replyMarkup,
        ];
        $replyTo = $this->replyToMessageId($request);
        if ($replyTo !== null) {
            $payload['reply_to_message_id'] = $replyTo;
        }

        $row = (new MessageStore($this->db))->create((int) $chat['id'], $this->botUserId($request), $payload, ['content_type' => 'game']);

        return $this->ok($this->ser->message($row));
    }

    /** setGameScore — store a player's high score; returns the edited Message or True for inline games. */
    public function setGameScore(Request $request, string $token = ''): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $score = $this->intParam($request, 'score');
        if ($score === null || $score < 0) {
            throw TelegramApiException::badRequest('score must be non-negative');
        }
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }

        $force = $this->boolParam($request, 'force');
        $disableEdit = $this->boolParam($request, 'disable_edit_message');
        $inlineMessageId = $this->strParam($request, 'inline_message_id');
        $chatId = $this->intParam($request, 'chat_id');
        $messageId = $this->intParam($request, 'message_id');

        $messageRow = null;
        if ($inlineMessageId !== null && $inlineMessageId !== '') {
            $chatKey = 0;
            $messageKey = null;
            $shortName = 'inline';
        } else {
            if ($chatId === null || $messageId === null) {
                throw TelegramApiException::badRequest('chat_id and message_id are required if inline_message_id is not specified');
            }
            $messageRow = $this->requireMessage($chatId, $messageId, 'message not found');
            $content = json_decode_array($messageRow['content_data'] ?? null, []);
            $shortName = (string) ($content['game_short_name'] ?? 'default');
            $chatKey = (int) $chatId;
            $messageKey = (int) $messageId;
        }

        $existing = $this->db->table('game_scores')
            ->where('game_short_name', $shortName)
            ->where('user_id', $userId)
            ->where('chat_id', $chatKey)
            ->first();

        if ($existing) {
            if (!$force && (int) $score <= (int) $existing['score']) {
                throw TelegramApiException::badRequest('BOT_SCORE_NOT_MODIFIED');
            }
            $update = ['score' => (int) $score, 'forced' => $force ? 1 : 0, 'updated_at' => now()];
            if ($messageKey !== null) {
                $update['message_id'] = $messageKey;
            }
            $this->db->table('game_scores')->where('id', $existing['id'])->update($update);
        } else {
            $this->db->table('game_scores')->insert([
                'game_short_name' => $shortName,
                'user_id' => $userId,
                'chat_id' => $chatKey,
                'message_id' => $messageKey,
                'score' => (int) $score,
                'forced' => $force ? 1 : 0,
                'created_at' => now(),
            ]);
        }

        if ($inlineMessageId !== null && $inlineMessageId !== '') {
            return $this->ok(true);
        }

        $fresh = $this->db->table('messages')->where('id', $messageRow['id'])->first();
        if (!$disableEdit && $fresh) {
            // Game messages carry no editable text, but we bump edit_date for parity.
            $this->db->table('messages')->where('id', $fresh['id'])->update(['edit_date' => time()]);
            $fresh['edit_date'] = time();
        }

        return $this->ok($this->ser->message($fresh ?? $messageRow));
    }

    /** getGameHighScores — return the high score table for a game message. */
    public function getGameHighScores(Request $request, string $token = ''): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $inlineMessageId = $this->strParam($request, 'inline_message_id');
        $chatId = $this->intParam($request, 'chat_id');
        $messageId = $this->intParam($request, 'message_id');

        if ($inlineMessageId !== null && $inlineMessageId !== '') {
            $shortName = 'inline';
            $chatKey = 0;
        } else {
            if ($chatId === null || $messageId === null) {
                throw TelegramApiException::badRequest('chat_id and message_id are required if inline_message_id is not specified');
            }
            $messageRow = $this->requireMessage($chatId, $messageId, 'message not found');
            $content = json_decode_array($messageRow['content_data'] ?? null, []);
            $shortName = (string) ($content['game_short_name'] ?? 'default');
            $chatKey = (int) $chatId;
        }

        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }

        $scores = $this->db->table('game_scores')
            ->where('game_short_name', $shortName)
            ->where('chat_id', $chatKey)
            ->orderBy('score', 'DESC')
            ->orderBy('id', 'ASC')
            ->limit(10)
            ->get();

        $result = [];
        $position = 0;
        $targetIncluded = false;
        foreach ($scores as $scoreRow) {
            $position++;
            $user = $this->ser->findUser((int) $scoreRow['user_id']);
            if (!$user) {
                continue;
            }
            $result[] = [
                'position' => $position,
                'user' => $this->ser->user($user),
                'score' => (int) $scoreRow['score'],
            ];
            if ((int) $scoreRow['user_id'] === $userId) {
                $targetIncluded = true;
            }
        }

        if (!$targetIncluded) {
            $target = $this->ser->findUser($userId);
            $result[] = [
                'position' => 0,
                'user' => $this->ser->user($target),
                'score' => 0,
            ];
        }

        return $this->ok($result);
    }

    private function replyToMessageId(Request $request): ?int
    {
        $reply = $this->jsonParam($request, 'reply_parameters');
        if (is_array($reply) && isset($reply['message_id']) && is_numeric($reply['message_id'])) {
            return (int) $reply['message_id'];
        }
        return null;
    }
}
