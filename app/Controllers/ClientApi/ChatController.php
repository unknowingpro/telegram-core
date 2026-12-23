<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;
use App\Services\ClientApi\ClientService;

/**
 * Client API — chat list, chat creation, membership and read/typing state.
 */
class ChatController extends ClientApiController
{
    private ClientService $chats;

    public function __construct()
    {
        parent::__construct();
        $this->chats = new ClientService($this->db);
    }

    /** GET /api/chats — chats of the current user with last message and unread count. */
    public function index(Request $request): Response
    {
        $uid = $this->userId($request);
        $rows = $this->db->rawFetchAll(
            "SELECT c.*, cm.status AS member_status, cm.role AS member_role,
                    cm.custom_title AS member_custom_title, cm.last_read_message_id
             FROM chat_members cm
             JOIN chats c ON c.id = cm.chat_id
             WHERE cm.user_id = ? AND cm.is_sender_chat = 0
               AND cm.status IN ('creator','administrator','member','restricted')",
            [$uid]
        );

        $items = [];
        foreach ($rows as $row) {
            $chatId = (int) $row['id'];
            $last = $this->chats->lastMessage($chatId);
            $lastRead = $row['last_read_message_id'] !== null ? (int) $row['last_read_message_id'] : null;
            $items[] = [
                'chat' => $this->ser->chat($row),
                'member_status' => $row['member_status'],
                'member_role' => $row['member_role'],
                'last_read_message_id' => $lastRead,
                'unread_count' => $this->chats->unreadCount($chatId, $uid, $lastRead),
                'last_message' => $last ? $this->ser->message($last) : null,
                '_sort' => $last
                    ? (int) $last['date']
                    : (strtotime((string) ($row['updated_at'] ?? $row['created_at'] ?? 'now')) ?: 0),
                '_id' => $chatId,
            ];
        }

        usort($items, static function (array $a, array $b): int {
            return ($b['_sort'] <=> $a['_sort']) ?: ($b['_id'] <=> $a['_id']);
        });
        foreach ($items as &$item) {
            unset($item['_sort'], $item['_id']);
        }
        unset($item);

        return $this->ok($items);
    }

    /** POST /api/chats — create a private/group/supergroup/channel chat. */
    public function store(Request $request): Response
    {
        $request->all(); // surface malformed JSON body as 400
        $uid = $this->userId($request);
        $type = strtolower(trim((string) $request->input('type', 'private')));
        if (!in_array($type, ['private', 'group', 'supergroup', 'channel'], true)) {
            throw TelegramApiException::badRequest('invalid chat type');
        }

        if ($type === 'private') {
            $peerRaw = $request->input('user_id');
            if (!is_numeric($peerRaw)) {
                throw TelegramApiException::badRequest('user_id is required for private chats');
            }
            $peerId = (int) $peerRaw;
            if ($peerId === $uid) {
                throw TelegramApiException::badRequest('cannot create a private chat with yourself');
            }
            $peer = $this->db->table('users')->where('id', $peerId)->first();
            if (!$peer) {
                throw TelegramApiException::badRequest('user not found');
            }
            $chat = $this->chats->ensurePrivateChat($uid, $peerId);
            return $this->ok($this->ser->chatFullInfo($chat));
        }

        $title = trim((string) $request->input('title', ''));
        if ($title === '' || mb_strlen($title) > 128) {
            throw TelegramApiException::badRequest('title must be 1-128 characters');
        }

        $username = ltrim(trim((string) $request->input('username', '')), '@');
        if ($username !== '') {
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $username) !== 1) {
                throw TelegramApiException::badRequest('invalid chat username');
            }
            if ($this->db->table('chats')->where('username', $username)->exists()
                || $this->db->table('users')->where('username', $username)->exists()) {
                throw TelegramApiException::badRequest('username is already taken');
            }
        } else {
            $username = null;
        }

        $descriptionRaw = $request->input('description');
        $description = $descriptionRaw !== null ? trim((string) $descriptionRaw) : '';
        if (mb_strlen($description) > 255) {
            throw TelegramApiException::badRequest('description must be at most 255 characters');
        }

        $isForum = ($type === 'supergroup' && $request->bool('is_forum', false)) ? 1 : 0;

        $memberIds = $this->jsonArrayInput($request, 'member_ids') ?? [];
        $memberIds = array_values(array_unique(array_map(
            'intval',
            array_filter($memberIds, static fn ($v) => is_numeric($v))
        )));
        $memberIds = array_values(array_diff($memberIds, [$uid]));
        foreach ($memberIds as $mid) {
            if (!$this->db->table('users')->where('id', $mid)->exists()) {
                throw TelegramApiException::badRequest('user not found: ' . $mid);
            }
        }

        $chatId = $this->chats->allocateGroupChatId($type);
        $this->db->transaction(function (Database $db) use ($chatId, $type, $title, $username, $description, $isForum, $uid, $memberIds): void {
            $db->table('chats')->insert([
                'id' => $chatId,
                'type' => $type,
                'title' => $title,
                'username' => $username,
                'description' => $description !== '' ? $description : null,
                'is_forum' => $isForum,
                'member_count' => 0,
                'next_message_id' => 1,
                'owner_id' => $uid,
                'accepted_gift_types' => json_encode(ChatAccessService::defaultAcceptedGiftTypes()),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->chats->ensureChatPermissions($chatId);
            $this->access->addMember($chatId, $uid, 'creator');
            foreach ($memberIds as $mid) {
                $this->access->addMember($chatId, $mid, 'member');
            }
            $this->access->refreshMemberCount($chatId);
            if ($isForum === 1) {
                $db->table('forum_topics')->upsert([
                    'chat_id' => $chatId,
                    'message_thread_id' => 1,
                    'name' => 'General',
                    'icon_color' => 7322096,
                    'is_hidden' => 0,
                    'is_closed' => 0,
                    'is_general' => 1,
                ]);
            }
        });

        $chat = $this->db->table('chats')->where('id', $chatId)->first();
        return $this->ok($this->ser->chatFullInfo($chat));
    }

    /** GET /api/chats/{id} */
    public function show(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $lastRead = $member['last_read_message_id'] !== null ? (int) $member['last_read_message_id'] : null;

        $out = $this->ser->chatFullInfo($chat);
        $out['membership'] = [
            'status' => $member['status'],
            'role' => $member['role'],
            'custom_title' => $member['custom_title'] ?? null,
            'last_read_message_id' => $lastRead,
            'member_count' => (int) ($chat['member_count'] ?? 0),
            'unread_count' => $this->chats->unreadCount($chatId, $uid, $lastRead),
        ];
        return $this->ok($out);
    }

    /** GET /api/chats/{id}/members */
    public function members(Request $request, string $id): Response
    {
        [$chat] = $this->requireMember($request, $id);
        $rows = $this->chats->chatMembers((int) $chat['id']);
        $out = [];
        foreach ($rows as $row) {
            if (in_array($row['status'], ['left', 'kicked'], true)) {
                continue;
            }
            $out[] = $this->ser->chatMember($row);
        }
        return $this->ok($out);
    }

    /** POST /api/chats/{id}/members {user_id} or {username} */
    public function addMember(Request $request, string $id): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        if ($chat['type'] === 'private') {
            throw TelegramApiException::badRequest("members can't be added to a private chat");
        }

        $userIdRaw = $request->input('user_id');
        $usernameRaw = $request->input('username');
        $hasUserId = $userIdRaw !== null && $userIdRaw !== '';
        $hasUsername = is_string($usernameRaw) && trim($usernameRaw) !== '';
        if (!$hasUserId && !$hasUsername) {
            throw TelegramApiException::badRequest('user_id or username is required');
        }

        // Check the invite right before resolving the target user (no username oracle).
        if (!$this->canInvite($chat, $member)) {
            throw TelegramApiException::forbidden('not enough rights to invite users');
        }

        if ($hasUserId) {
            if (!is_numeric($userIdRaw)) {
                throw TelegramApiException::badRequest('invalid user_id');
            }
            $targetUser = $this->db->table('users')->where('id', (int) $userIdRaw)->first();
        } else {
            $targetUser = is_string($usernameRaw) ? $this->chats->findUserByUsername($usernameRaw) : null;
        }
        if (!$targetUser) {
            throw TelegramApiException::badRequest('user not found');
        }
        $targetId = (int) $targetUser['id'];

        $existing = $this->access->getMember($chatId, $targetId);
        if ($existing && $this->access->isActiveMember($existing)) {
            return $this->ok($this->ser->chatMember($existing));
        }

        $this->access->addMember($chatId, $targetId, 'member');
        $this->access->refreshMemberCount($chatId);
        $fresh = $this->access->getMember($chatId, $targetId);
        return $this->ok($this->ser->chatMember($fresh));
    }

    private function canInvite(array $chat, array $member): bool
    {
        if ($this->isAdmin($member)) {
            return true;
        }
        if ($chat['type'] === 'channel') {
            return false;
        }
        $perms = json_decode_array($chat['permissions'] ?? null, []);
        if ($perms !== []) {
            return !empty($perms['can_invite_users']);
        }
        $permRow = $this->db->table('chat_permissions')->where('chat_id', $chat['id'])->first();
        return (bool) ($permRow['can_invite_users'] ?? false);
    }

    /** DELETE /api/chats/{id}/members/{userId} */
    public function removeMember(Request $request, string $id, string $userId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $uid = $this->userId($request);
        $chatId = (int) $chat['id'];
        $targetId = $this->routeInt($userId, 'user id');

        $target = $this->access->getMember($chatId, $targetId);
        if (!$target || !$this->access->isActiveMember($target)) {
            throw TelegramApiException::badRequest('user is not a member of the chat');
        }

        if ($targetId === $uid) {
            if ($target['status'] === 'creator' && $chat['type'] !== 'private') {
                throw TelegramApiException::badRequest("chat owner can't leave the chat");
            }
            $this->db->table('chat_members')->where('id', $target['id'])->update([
                'status' => 'left',
                'role' => 'member',
                'is_member' => 0,
                'updated_at' => now(),
            ]);
            $this->access->refreshMemberCount($chatId);
            return $this->ok(true);
        }

        if (!$this->isAdmin($member)) {
            throw TelegramApiException::forbidden('not enough rights to remove members');
        }
        if ($target['status'] === 'creator') {
            throw TelegramApiException::forbidden("chat owner can't be removed");
        }

        $this->db->table('chat_members')->where('id', $target['id'])->update([
            'status' => 'kicked',
            'role' => 'member',
            'is_member' => 0,
            'updated_at' => now(),
        ]);
        $this->access->refreshMemberCount($chatId);
        return $this->ok(true);
    }

    /** POST /api/chats/{id}/read {message_id?} */
    public function read(Request $request, string $id): Response
    {
        $request->all(); // surface malformed JSON body as 400
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];

        $msgRaw = $request->input('message_id');
        if ($msgRaw === null || $msgRaw === '') {
            $row = $this->db->rawFetch(
                'SELECT COALESCE(MAX(message_id), 0) AS m FROM messages WHERE chat_id = ? AND deleted_at IS NULL',
                [$chatId]
            );
            $messageId = (int) ($row['m'] ?? 0);
        } else {
            if (!is_numeric($msgRaw) || (int) $msgRaw < 0) {
                throw TelegramApiException::badRequest('invalid message_id');
            }
            $messageId = (int) $msgRaw;
        }

        $current = (int) ($member['last_read_message_id'] ?? 0);
        if ($messageId > $current) {
            $this->db->table('chat_members')->where('id', $member['id'])->update([
                'last_read_message_id' => $messageId,
                'updated_at' => now(),
            ]);
        }
        return $this->ok(true);
    }

    /** POST /api/chats/{id}/typing {action?} */
    public function typing(Request $request, string $id): Response
    {
        $this->requireMember($request, $id);
        $action = (string) $request->input('action', 'typing');
        $allowed = [
            'typing', 'upload_photo', 'record_video', 'upload_video', 'record_voice', 'upload_voice',
            'upload_document', 'choose_sticker', 'find_location', 'record_video_note', 'upload_video_note',
        ];
        if (!in_array($action, $allowed, true)) {
            throw TelegramApiException::badRequest('invalid action');
        }
        return $this->ok(true);
    }
}
