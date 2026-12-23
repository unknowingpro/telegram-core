<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\MessagingService;
use App\Services\MessageMutationService;

/**
 * Messaging controller — message reactions: set, delete one actor's reaction and delete all reactions in a chat.
 */
class MessageReactionController extends BotApiController
{
    private MessagingService $msg;
    private MessageMutationService $mutations;

    public function __construct()
    {
        parent::__construct();
        $this->msg = new MessagingService($this->db);
        $this->mutations = new MessageMutationService($this->db, $this->ser);
    }

    public function setMessageReaction(Request $request, string $token): Response
    {
        $botId = $this->botUserId($request);
        $chat = $this->requireBotChat($request);
        $chatId = (int) $chat['id'];
        $message = $this->requireMessage($chatId, $this->intParam($request, 'message_id') ?? 0, 'message not found');

        $reactionIn = $request->input('reaction');
        // A missing or non-array value removes the bot's reactions (Bot API behavior).
        $reactions = is_array($reactionIn) ? $this->mutations->normalizeReactions($reactionIn, 100) : [];
        $isBig = $this->msg->boolVal($request, 'is_big');
        $this->mutations->setReactions($message, $chatId, $botId, $reactions, $isBig, true);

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
}
