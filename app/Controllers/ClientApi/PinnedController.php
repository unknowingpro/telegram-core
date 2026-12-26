<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — pinned messages of a chat.
 */
class PinnedController extends ClientApiController
{
    /** GET /api/chats/{id}/pinned */
    public function index(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $cleared = (int) ($member['cleared_before_message_id'] ?? 0);

        $rows = $this->db->rawFetchAll(
            'SELECT m.* FROM pinned_messages pm
             JOIN messages m ON m.id = pm.message_id AND m.chat_id = pm.chat_id
             WHERE pm.chat_id = ?
             ORDER BY pm.pinned_at DESC, pm.id DESC',
            [$chatId]
        );

        $out = [];
        foreach ($rows as $row) {
            if (count($out) >= 50) {
                break;
            }
            if ($row['deleted_at'] !== null) {
                continue;
            }
            if ($cleared > 0 && (int) $row['message_id'] <= $cleared) {
                continue;
            }
            $out[] = $this->ser->message($row);
        }
        return $this->ok(['count' => count($out), 'messages' => $out]);
    }

    /** POST /api/chats/{id}/pinned/{messageId} */
    public function pin(Request $request, string $id, string $messageId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requirePinRight($chat, $member);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $message = $this->access->messageByApiId($chatId, $mid);
        if (!$message || !empty($message['is_ephemeral'])) {
            throw TelegramApiException::badRequest('message to pin not found');
        }
        $cleared = (int) ($member['cleared_before_message_id'] ?? 0);
        if ($cleared > 0 && $mid <= $cleared) {
            throw TelegramApiException::badRequest('message to pin not found');
        }

        $existing = $this->db->table('pinned_messages')
            ->where('chat_id', $chatId)
            ->where('message_id', $message['id'])
            ->first();
        if (!$existing) {
            $count = $this->db->table('pinned_messages')->where('chat_id', $chatId)->count();
            if ($count >= 50) {
                throw TelegramApiException::badRequest('pin limit reached');
            }
        }

        $this->db->table('pinned_messages')->upsert([
            'chat_id' => $chatId,
            'message_id' => $message['id'],
            'pinned_by' => $this->userId($request),
            'disable_notification' => 0,
            'business_connection_id' => null,
            'pinned_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** DELETE /api/chats/{id}/pinned/{messageId} */
    public function unpin(Request $request, string $id, string $messageId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requirePinRight($chat, $member);
        $chatId = (int) $chat['id'];
        $mid = $this->routeInt($messageId, 'message id');

        $message = $this->access->messageByApiId($chatId, $mid);
        if ($message) {
            $this->db->table('pinned_messages')
                ->where('chat_id', $chatId)
                ->where('message_id', $message['id'])
                ->delete();
        }
        return $this->ok(true);
    }

    /** DELETE /api/chats/{id}/pinned */
    public function clear(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requirePinRight($chat, $member, 'unpin messages');
        $this->db->table('pinned_messages')->where('chat_id', $chat['id'])->delete();
        return $this->ok(true);
    }

    /** Private chats: any member may pin. Channels also accept can_edit_messages. */
    private function requirePinRight(array $chat, array $member, string $action = 'pin messages'): void
    {
        $type = (string) ($chat['type'] ?? '');
        if ($type === 'private') {
            return;
        }
        if ($this->hasRight($member, 'can_pin_messages')) {
            return;
        }
        if ($type === 'channel' && $this->hasRight($member, 'can_edit_messages')) {
            return;
        }
        $this->requireRight($member, 'can_pin_messages', $action);
    }
}
