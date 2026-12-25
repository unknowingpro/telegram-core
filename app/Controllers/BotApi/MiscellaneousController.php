<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\Messaging\WidgetContentBuilder;

/**
 * Miscellaneous controller — join-request queries, guest queries, suggested posts,
 * subscription invite links, managed bots, member tags, personal chat messages, boosts.
 */
class MiscellaneousController extends BotApiController
{
    private WidgetContentBuilder $widgets;

    public function __construct()
    {
        parent::__construct();
        $this->widgets = new WidgetContentBuilder($this->db);
    }

    /** answerChatJoinRequestQuery — result must be approve | decline | queue */
    public function answerChatJoinRequestQuery(Request $request, string $token): Response
    {
        $queryId = (string) $request->input('chat_join_request_query_id');
        $result = (string) $request->input('result');
        if (!in_array($result, ['approve', 'decline', 'queue'], true)) {
            throw TelegramApiException::badRequest('result must be "approve", "decline" or "queue"');
        }

        $row = $this->db->table('chat_join_request_queries')->where('query_id', $queryId)->first();
        if ($row && !(int) $row['answered']) {
            $this->db->table('chat_join_request_queries')->where('id', $row['id'])->update([
                'answered' => 1,
                'answer' => json_encode(['result' => $result], JSON_UNESCAPED_UNICODE),
                'answered_at' => now(),
            ]);

            // Resolve the underlying join request when the stored payload identifies it.
            $payload = json_decode_array($row['chat_join_request'] ?? null, []);
            $chatId = $payload['chat']['id'] ?? $payload['chat_id'] ?? null;
            $userId = $payload['from']['id'] ?? $payload['user_id'] ?? null;
            if ($result !== 'queue' && $chatId !== null && $userId !== null) {
                $chatId = (int) $chatId;
                $userId = (int) $userId;
                $status = $result === 'approve' ? 'approved' : 'declined';
                $this->db->table('chat_join_requests')
                    ->where('chat_id', $chatId)
                    ->where('user_id', $userId)
                    ->update(['status' => $status, 'updated_at' => now()]);
                if ($result === 'approve' && $this->access->findChat($chatId)) {
                    $this->access->addMember($chatId, $userId, 'member');
                }
            }
        }

        return $this->ok(true);
    }

    /** answerGuestQuery — Returns SentGuestMessage {inline_message_id}. */
    public function answerGuestQuery(Request $request, string $token): Response
    {
        $guestQueryId = (string) $request->input('guest_query_id');
        $result = $this->jsonParam($request, 'result');
        if (!is_array($result) || empty($result['type'])) {
            throw TelegramApiException::badRequest("can't parse result: InlineQueryResult expected");
        }

        $inlineMessageId = 'guest_' . bin2hex(random_bytes(12));
        $botUserId = $this->botUserId($request);

        $this->db->transaction(function ($db) use ($result, $botUserId, $inlineMessageId, $guestQueryId): void {
            $widgetRow = $this->widgets->inlineWidgetRow($result, $botUserId, $inlineMessageId);
            $row = $db->table('guest_queries')->where('guest_query_id', $guestQueryId)->first();
            $answer = json_encode(['result' => $result, 'inline_message_id' => $inlineMessageId], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($row) {
                $oldAnswer = json_decode_array($row['answer'] ?? null, []);
                $oldInline = $oldAnswer['inline_message_id'] ?? null;
                if (is_string($oldInline) && $oldInline !== '') {
                    $db->table('widgets')
                        ->where('inline_message_id', $oldInline)
                        ->where('bot_id', $botUserId)
                        ->delete();
                }
                $db->table('guest_queries')->where('id', $row['id'])->update([
                    'answered' => 1,
                    'answer' => $answer,
                    'answered_at' => now(),
                ]);
            } else {
                $db->table('guest_queries')->insert([
                    'guest_query_id' => $guestQueryId,
                    'bot_id' => $botUserId,
                    'payload' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'answered' => 1,
                    'answer' => $answer,
                    'answered_at' => now(),
                    'created_at' => now(),
                ]);
            }
            if ($widgetRow !== null) {
                $db->table('widgets')->insert($widgetRow);
            }
        });

        return $this->ok(['inline_message_id' => $inlineMessageId]);
    }

    /** approveSuggestedPost */
    public function approveSuggestedPost(Request $request, string $token): Response
    {
        $chat = $this->requireBotChat($request);
        $messageId = (int) $this->intParam($request, 'message_id');
        if ($messageId <= 0) {
            throw TelegramApiException::badRequest('message_id is empty');
        }

        $sendDate = $this->intParam($request, 'send_date');
        if ($sendDate !== null && $sendDate < 0) {
            throw TelegramApiException::badRequest('send_date must be a Unix timestamp');
        }

        $message = $this->access->messageByApiId((int) $chat['id'], $messageId);
        if ($message) {
            $suggested = $this->db->table('suggested_posts')
                ->where('chat_id', $chat['id'])
                ->where('message_db_id', $message['id'])
                ->first();
            if ($suggested) {
                $update = ['state' => 'approved', 'updated_at' => now()];
                if ($sendDate !== null) {
                    $update['send_date'] = $sendDate;
                }
                $this->db->table('suggested_posts')->where('id', $suggested['id'])->update($update);
            }
        }

        return $this->ok(true);
    }

    /** declineSuggestedPost */
    public function declineSuggestedPost(Request $request, string $token): Response
    {
        $chat = $this->requireBotChat($request);
        $messageId = (int) $this->intParam($request, 'message_id');
        if ($messageId <= 0) {
            throw TelegramApiException::badRequest('message_id is empty');
        }
        $comment = $this->strParam($request, 'comment');
        if ($comment !== null && mb_strlen($comment) > 128) {
            throw TelegramApiException::badRequest('comment is too long');
        }

        $message = $this->access->messageByApiId((int) $chat['id'], $messageId);
        if ($message) {
            $suggested = $this->db->table('suggested_posts')
                ->where('chat_id', $chat['id'])
                ->where('message_db_id', $message['id'])
                ->first();
            if ($suggested) {
                $this->db->table('suggested_posts')->where('id', $suggested['id'])->update([
                    'state' => 'declined',
                    'comment' => $comment,
                    'updated_at' => now(),
                ]);
            }
        }

        return $this->ok(true);
    }

    /** createChatSubscriptionInviteLink — Returns ChatInviteLink with subscription_period/price. */
    public function createChatSubscriptionInviteLink(Request $request, string $token): Response
    {
        $chat = $this->requireChat($this->chatId($request));
        $botUserId = $this->botUserId($request);
        $this->access->requireBotAdmin($chat, $botUserId, 'can_invite_users', 'create chat invite links');

        if ($chat['type'] !== 'channel') {
            throw TelegramApiException::badRequest('chat is not a channel');
        }

        $period = $this->intParam($request, 'subscription_period');
        if ($period !== 2592000) {
            throw TelegramApiException::badRequest('subscription_period must be 2592000');
        }
        $price = $this->intParam($request, 'subscription_price');
        if ($price === null || $price < 1 || $price > 10000) {
            throw TelegramApiException::badRequest('subscription_price must be between 1 and 10000');
        }

        $name = $this->strParam($request, 'name');
        if ($name !== null && mb_strlen($name) > 32) {
            throw TelegramApiException::badRequest('name is too long');
        }

        $inviteLink = 'https://t.me/+' . bin2hex(random_bytes(8));
        $id = (int) $this->db->table('invite_links')->insert([
            'chat_id' => $chat['id'],
            'creator_id' => $botUserId,
            'invite_link' => $inviteLink,
            'name' => ($name !== null && $name !== '') ? $name : null,
            'creates_join_request' => 0,
            'is_primary' => 0,
            'is_revoked' => 0,
            'subscription_period' => $period,
            'subscription_price' => $price,
            'created_at' => now(),
        ]);

        $row = $this->db->table('invite_links')->where('id', $id)->first();

        return $this->ok($this->ser->chatInviteLink($row));
    }

    /** editChatSubscriptionInviteLink — Returns the edited ChatInviteLink. */
    public function editChatSubscriptionInviteLink(Request $request, string $token): Response
    {
        $chat = $this->requireChat($this->chatId($request));
        $botUserId = $this->botUserId($request);
        $this->access->requireBotAdmin($chat, $botUserId, 'can_invite_users', 'edit chat invite links');

        $inviteLink = (string) $request->input('invite_link');
        $row = $this->db->table('invite_links')
            ->where('chat_id', $chat['id'])
            ->where('invite_link', $inviteLink)
            ->where('is_revoked', 0)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('invite link not found');
        }
        if ((int) $row['creator_id'] !== $botUserId) {
            throw TelegramApiException::forbidden('invite link is not created by the bot');
        }

        $update = [];
        if ($request->has('name')) {
            $name = (string) $request->input('name');
            if (mb_strlen($name) > 32) {
                throw TelegramApiException::badRequest('name is too long');
            }
            $update['name'] = $name === '' ? null : $name;
        }
        if ($update !== []) {
            $this->db->table('invite_links')->where('id', $row['id'])->update($update);
            $row = $this->db->table('invite_links')->where('id', $row['id'])->first();
        }

        return $this->ok($this->ser->chatInviteLink($row));
    }

    /** getManagedBotAccessSettings — returns BotAccessSettings for a managed bot (or self). */
    public function getManagedBotAccessSettings(Request $request, string $token): Response
    {
        $targetUserId = (int) $this->intParam($request, 'user_id');
        $this->requireManagedBot($request, $targetUserId);

        $row = $this->db->table('managed_bots')
            ->where('bot_id', $this->botUserId($request))
            ->where('user_id', $targetUserId)
            ->first();
        $settings = $row ? json_decode_array($row['access_settings'] ?? null, []) : [];

        $out = ['is_access_restricted' => (bool) ($settings['is_access_restricted'] ?? false)];
        $addedIds = $settings['added_user_ids'] ?? [];
        if (is_array($addedIds) && $addedIds !== []) {
            $users = [];
            foreach ($addedIds as $id) {
                $user = $this->ser->user((int) $id);
                if ($user) {
                    $users[] = $user;
                }
            }
            if ($users !== []) {
                $out['added_users'] = $users;
            }
        }

        return $this->ok($out);
    }

    /** setManagedBotAccessSettings — stores access settings for a managed bot (or self). */
    public function setManagedBotAccessSettings(Request $request, string $token): Response
    {
        $targetUserId = (int) $this->intParam($request, 'user_id');
        $target = $this->requireManagedBot($request, $targetUserId);
        if (!(int) $target['is_bot']) {
            throw TelegramApiException::badRequest('user is not a bot');
        }

        $restricted = $this->boolParam($request, 'is_access_restricted', false);
        $addedIds = [];
        if ($request->has('added_user_ids')) {
            $raw = $this->arrayParam($request, 'added_user_ids');
            if (count($raw) > 10) {
                throw TelegramApiException::badRequest('added_user_ids must contain at most 10 users');
            }
            foreach ($raw as $id) {
                if (!is_numeric($id)) {
                    throw TelegramApiException::badRequest("can't parse added_user_ids: Array of Integer expected");
                }
                $addedIds[] = (int) $id;
            }
            $addedIds = array_values(array_unique($addedIds));
        }
        if (!$restricted) {
            $addedIds = [];
        }

        $settings = json_encode([
            'is_access_restricted' => $restricted,
            'added_user_ids' => $addedIds,
        ], JSON_UNESCAPED_UNICODE);

        $this->db->table('managed_bots')->upsert([
            'bot_id' => $this->botUserId($request),
            'user_id' => $targetUserId,
            'access_settings' => $settings,
            'updated_at' => now(),
        ]);

        return $this->ok(true);
    }

    /** getManagedBotToken — Returns the token as a String. */
    public function getManagedBotToken(Request $request, string $token): Response
    {
        $targetUserId = (int) $this->intParam($request, 'user_id');
        $this->requireManagedBot($request, $targetUserId);

        $botAccount = $this->db->table('bot_accounts')->where('user_id', $targetUserId)->first();
        if (!$botAccount) {
            throw TelegramApiException::badRequest('user is not a bot');
        }

        return $this->ok((string) $botAccount['token']);
    }

    /** replaceManagedBotToken — revokes the managed bot token and returns the new token String. */
    public function replaceManagedBotToken(Request $request, string $token): Response
    {
        $targetUserId = (int) $this->intParam($request, 'user_id');
        $this->requireManagedBot($request, $targetUserId);

        $botAccount = $this->db->table('bot_accounts')->where('user_id', $targetUserId)->first();
        if (!$botAccount) {
            throw TelegramApiException::badRequest('user is not a bot');
        }

        $newToken = $this->generateBotToken($targetUserId);
        $this->db->table('bot_accounts')->where('user_id', $targetUserId)->update([
            'token' => $newToken,
            'is_logged_out' => 0,
            'updated_at' => now(),
        ]);

        return $this->ok($newToken);
    }

    /** setChatMemberTag — admin with can_manage_tags sets/clears a regular member's tag. */
    public function setChatMemberTag(Request $request, string $token): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_manage_tags', 'set chat member tags');
        $userId = (int) $this->intParam($request, 'user_id');

        $member = $this->access->getMember((int) $chat['id'], $userId);
        if (!$member || (int) ($member['is_sender_chat'] ?? 0) === 1) {
            throw TelegramApiException::badRequest('user is not a member of the chat');
        }
        if (!in_array($member['status'], ['member', 'restricted'], true)) {
            throw TelegramApiException::badRequest('user is an administrator of the chat');
        }

        $tag = $request->has('tag') ? (string) $request->input('tag') : null;
        if ($tag !== null) {
            if (mb_strlen($tag) > 16) {
                throw TelegramApiException::badRequest('tag is too long');
            }
            if (preg_match('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{1F1E6}-\x{1F1FF}]/u', $tag) === 1) {
                throw TelegramApiException::badRequest('tag must not contain emoji');
            }
            if ($tag === '') {
                $tag = null;
            }
        }

        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'tag' => $tag,
            'updated_at' => now(),
        ]);

        return $this->ok(true);
    }

    /** getUserPersonalChatMessages — last messages of the user's private chat, as Array of Message. */
    public function getUserPersonalChatMessages(Request $request, string $token): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $user = $this->ser->findUser($userId);
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }
        $limit = (int) $this->intParam($request, 'limit', 20);
        if ($limit < 1 || $limit > 20) {
            throw TelegramApiException::badRequest('limit must be between 1 and 20');
        }

        // Only the calling bot's own private chat with the user is accessible (never chats with other users or bots).
        $chat = $this->access->findPrivateChatWithUser($userId, $this->botUserId($request));
        if (!$chat) {
            throw TelegramApiException::forbidden("user didn't share a private chat with the bot");
        }

        $rows = $this->db->table('messages')
            ->where('chat_id', $chat['id'])
            ->whereNull('deleted_at')
            ->orderBy('message_id', 'DESC')
            ->limit($limit)
            ->get();
        $rows = array_reverse($rows);

        $messages = [];
        foreach ($rows as $row) {
            $messages[] = $this->ser->message($row);
        }

        return $this->ok($messages);
    }

    /** getUserChatBoosts — UserChatBoosts {boosts: ChatBoost[]}; bot must be an admin. */
    public function getUserChatBoosts(Request $request, string $token): Response
    {
        $chat = $this->requireBotAdminChat($request, null, 'get chat boosts');
        $userId = (int) $this->intParam($request, 'user_id');
        $user = $this->ser->findUser($userId);
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }

        $rows = $this->db->table('chat_boosts')
            ->where('chat_id', $chat['id'])
            ->where('user_id', $userId)
            ->orderBy('id', 'DESC')
            ->get();

        $boosts = [];
        foreach ($rows as $row) {
            $source = json_decode_array($row['source'] ?? null, []);
            if (!isset($source['source']) || !in_array($source['source'], ['premium', 'gift_code', 'giveaway'], true)) {
                $source['source'] = 'premium';
            }
            if (isset($source['user']) && is_numeric($source['user'])) {
                $source['user'] = $this->ser->user((int) $source['user']);
            } elseif (!isset($source['user']) || !is_array($source['user'])) {
                if ($source['source'] !== 'giveaway') {
                    $source['user'] = $this->ser->user($user);
                }
            }
            if ($source['source'] === 'giveaway' && !isset($source['giveaway_message_id'])) {
                $source['giveaway_message_id'] = (int) ($row['id'] ?? 0);
            }

            $boosts[] = [
                'boost_id' => (string) ($row['boost_id'] ?: $row['id']),
                'add_date' => (int) ($row['add_date'] ?: strtotime((string) $row['created_at'])),
                'expiration_date' => (int) ($row['expiration_date'] ?? 0),
                'source' => $source,
            ];
        }

        return $this->ok(['boosts' => $boosts]);
    }

    /** sendChatJoinRequestWebApp — registers a Mini App URL for a join-request query. */
    public function sendChatJoinRequestWebApp(Request $request, string $token): Response
    {
        $queryId = (string) $request->input('chat_join_request_query_id');
        $url = (string) $request->input('web_app_url');
        if (!preg_match('#^https?://#i', $url)) {
            throw TelegramApiException::badRequest('web_app_url must be a valid URL');
        }

        $row = $this->db->table('chat_join_request_queries')->where('query_id', $queryId)->first();
        $answer = json_encode(['web_app_url' => $url], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($row) {
            $this->db->table('chat_join_request_queries')->where('id', $row['id'])->update(['answer' => $answer]);
        } else {
            $this->db->table('chat_join_request_queries')->insert([
                'query_id' => $queryId,
                'bot_id' => $this->botUserId($request),
                'chat_join_request' => $answer,
                'answered' => 0,
                'answer' => $answer,
                'created_at' => now(),
            ]);
        }

        return $this->ok(true);
    }

    /**
     * A bot may manage itself or a bot that has a managed_bots relation created by this bot.
     */
    private function requireManagedBot(Request $request, int $targetUserId): array
    {
        $callerId = $this->botUserId($request);
        $target = $this->ser->findUser($targetUserId);
        if (!$target) {
            throw TelegramApiException::badRequest('user not found');
        }
        if ($targetUserId !== $callerId) {
            $relation = $this->db->table('managed_bots')
                ->where('bot_id', $callerId)
                ->where('user_id', $targetUserId)
                ->first();
            if (!$relation) {
                throw TelegramApiException::forbidden('bot is not managed by this bot');
            }
        }
        return $target;
    }
}
