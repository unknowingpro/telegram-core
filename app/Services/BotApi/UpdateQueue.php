<?php
declare(strict_types=1);

namespace App\Services\BotApi;

use App\Core\Database;

/**
 * Central update queue writer.
 *
 * Updates are stored in `updates` for every recipient (bot user or human user).
 * Bots fetch pending updates via getUpdates (long polling) or receive them through
 * the webhook worker when a webhook is active. Human clients fetch the same queue
 * through the client API long-polling endpoint.
 */
class UpdateQueue
{
    public const TYPES = [
        'message', 'edited_message', 'channel_post', 'edited_channel_post',
        'business_connection', 'business_message', 'edited_business_message',
        'deleted_business_messages', 'guest_message', 'message_reaction',
        'message_reaction_count', 'inline_query', 'chosen_inline_result',
        'callback_query', 'widget_query', 'shared_widget_query', 'shipping_query',
        'pre_checkout_query', 'purchased_paid_media', 'poll', 'poll_answer',
        'my_chat_member', 'chat_member', 'chat_join_request', 'chat_boost',
        'removed_chat_boost',
    ];

    private Database $db;
    private TelegramSerializer $ser;

    public function __construct(?Database $db = null, ?TelegramSerializer $ser = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = $ser ?? new TelegramSerializer($this->db);
    }

    /** Push a raw update to a recipient's queue. Returns the update_id. */
    public function push(int $recipientUserId, string $type, array $payload): int
    {
        $updateId = (int) $this->db->table('updates')->insert([
            'user_id' => $recipientUserId,
            'update_type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'is_read' => 0,
            'status' => 'pending',
            'available_at' => now(),
            'created_at' => now(),
        ]);

        $webhook = $this->db->table('webhooks')
            ->where('user_id', $recipientUserId)
            ->where('is_active', 1)
            ->first();
        if ($webhook) {
            $this->db->table('webhooks')->where('id', $webhook['id'])->increment('pending_update_count');
        }

        return $updateId;
    }

    /**
     * Queue a serialized message update to every active chat member except the sender.
     * Bots receive "channel_post"/"edited_channel_post" in channels and
     * "message"/"edited_message" elsewhere; human clients always receive
     * "message"/"edited_message".
     */
    public function queueMessage(array $row, bool $edited = false, ?int $excludeUserId = null): void
    {
        $chatId = (int) $row['chat_id'];
        $chat = $this->ser->findChat($chatId);
        $isChannel = $chat && $chat['type'] === 'channel';

        $message = $this->ser->message($row);
        $exclude = $excludeUserId ?? (int) ($row['sender_id'] ?? 0);

        $members = $this->db->table('chat_members')
            ->where('chat_id', $chatId)
            ->whereIn('status', ['creator', 'administrator', 'member', 'restricted'])
            ->get();

        foreach ($members as $member) {
            $uid = (int) $member['user_id'];
            if ($uid === $exclude || (int) ($member['is_sender_chat'] ?? 0) === 1) {
                continue;
            }
            $user = $this->ser->findUser($uid);
            if (!$user) {
                continue;
            }
            if ((int) $user['is_bot'] === 1) {
                $type = $isChannel
                    ? ($edited ? 'edited_channel_post' : 'channel_post')
                    : ($edited ? 'edited_message' : 'message');
            } else {
                $type = $edited ? 'edited_message' : 'message';
            }
            $this->push($uid, $type, $message);
        }
    }

    /** Queue an update to all active administrators of a chat (e.g. chat_member, chat_join_request). */
    public function pushToChatAdmins(int $chatId, string $type, array $payload, ?int $excludeUserId = null): void
    {
        $admins = $this->db->table('chat_members')
            ->where('chat_id', $chatId)
            ->whereIn('status', ['creator', 'administrator'])
            ->get();
        foreach ($admins as $admin) {
            $uid = (int) $admin['user_id'];
            if ($uid === $excludeUserId) {
                continue;
            }
            $user = $this->ser->findUser($uid);
            if ($user) {
                $this->push($uid, $type, $payload);
            }
        }
    }
}
