<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;
use App\Services\BotApi\MediaAccessService;
use App\Services\ChatPermissionService;
use App\Services\ClientApi\ClientService;
use App\Services\FileService;

/**
 * Client API — chat list, chat creation, membership and read/typing state.
 */
class ChatController extends ClientApiController
{
    private ClientService $chats;
    private ChatPermissionService $permissions;

    public function __construct()
    {
        parent::__construct();
        $this->chats = new ClientService($this->db);
        $this->permissions = new ChatPermissionService($this->db);
    }

    /**
     * GET /api/chats — chats of the current user with last message and unread count.
     * Query: archived=1 (only archived chats; default excludes archived), folder_id=<int>.
     */
    public function index(Request $request): Response
    {
        $uid = $this->userId($request);
        $archived = $request->bool('archived', false);
        $where = "cm.user_id = ? AND cm.is_sender_chat = 0
               AND cm.status IN ('creator','administrator','member','restricted')
               AND cm.is_archived = " . ($archived ? '1' : '0');
        $bindings = [$uid];
        $folderRaw = $request->input('folder_id');
        if ($folderRaw !== null && $folderRaw !== '') {
            if (!is_numeric($folderRaw)) {
                throw TelegramApiException::badRequest('invalid folder_id');
            }
            $where .= ' AND cm.folder_id = ?';
            $bindings[] = (int) $folderRaw;
        }

        $rows = $this->db->rawFetchAll(
            "SELECT c.*, cm.status AS member_status, cm.role AS member_role,
                    cm.custom_title AS member_custom_title, cm.last_read_message_id,
                    cm.is_pinned, cm.is_archived, cm.mute_until, cm.folder_id,
                    cm.cleared_before_message_id, cm.draft_text, cm.draft_date
             FROM chat_members cm
             JOIN chats c ON c.id = cm.chat_id
             WHERE {$where}",
            $bindings
        );

        $items = [];
        foreach ($rows as $row) {
            $chatId = (int) $row['id'];
            $settings = $this->chatSettings($row);
            $clearedBefore = $settings['cleared_before_message_id'] > 0 ? $settings['cleared_before_message_id'] : null;
            $last = $this->chats->lastMessage($chatId, $clearedBefore);
            $lastRead = $row['last_read_message_id'] !== null ? (int) $row['last_read_message_id'] : null;
            $item = [
                'chat' => $this->ser->chat($row),
                'member_status' => $row['member_status'],
                'member_role' => $row['member_role'],
                'last_read_message_id' => $lastRead,
                'unread_count' => $this->chats->unreadCount($chatId, $uid, $lastRead, $clearedBefore),
                'last_message' => $last ? $this->ser->message($last) : null,
            ];
            foreach ($settings as $key => $value) {
                $item[$key] = $value;
            }
            $item['_sort'] = $last
                ? (int) $last['date']
                : (strtotime((string) ($row['updated_at'] ?? $row['created_at'] ?? 'now')) ?: 0);
            $item['_id'] = $chatId;
            $item['_pinned'] = $settings['is_pinned'] ? 1 : 0;
            $items[] = $item;
        }

        usort($items, static function (array $a, array $b): int {
            return ($b['_pinned'] <=> $a['_pinned'])
                ?: (($b['_sort'] <=> $a['_sort']) ?: ($b['_id'] <=> $a['_id']));
        });
        foreach ($items as &$item) {
            unset($item['_sort'], $item['_id'], $item['_pinned']);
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
            $this->assertNotBlocked((int) $chat['id'], $uid);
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

        $settings = $this->chatSettings($member);
        $clearedBefore = $settings['cleared_before_message_id'] > 0 ? $settings['cleared_before_message_id'] : null;

        $out = $this->ser->chatFullInfo($chat);
        $out['membership'] = [
            'status' => $member['status'],
            'role' => $member['role'],
            'custom_title' => $member['custom_title'] ?? null,
            'last_read_message_id' => $lastRead,
            'member_count' => (int) ($chat['member_count'] ?? 0),
            'unread_count' => $this->chats->unreadCount($chatId, $uid, $lastRead, $clearedBefore),
        ];
        $out['settings'] = $settings;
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
        if (!$this->permissions->canInvite($chat, $member)) {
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

    /** POST|PATCH /api/chats/{id} — edit chat title/description. */
    public function update(Request $request, string $id): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        if ($chat['type'] === 'private') {
            throw TelegramApiException::badRequest("chat can't be edited");
        }
        $this->requireRight($member, 'can_change_info', 'change chat info');

        $updates = [];
        if ($request->has('title')) {
            $titleRaw = $request->input('title');
            if ($titleRaw !== null && !is_scalar($titleRaw)) {
                throw TelegramApiException::badRequest('chat title must be 1-128 characters long');
            }
            $title = trim((string) $titleRaw);
            $length = mb_strlen($title);
            if ($length < 1 || $length > 128) {
                throw TelegramApiException::badRequest('chat title must be 1-128 characters long');
            }
            $updates['title'] = $title;
        }
        if ($request->has('description')) {
            $descRaw = $request->input('description');
            if ($descRaw !== null && !is_scalar($descRaw)) {
                throw TelegramApiException::badRequest('description must be at most 255 characters');
            }
            $description = $descRaw === null ? '' : trim((string) $descRaw);
            if (mb_strlen($description) > 255) {
                throw TelegramApiException::badRequest('description must be at most 255 characters');
            }
            $updates['description'] = $description === '' ? null : $description;
        }
        if ($updates === []) {
            throw TelegramApiException::badRequest('no fields to update');
        }

        $this->db->table('chats')->where('id', $chatId)->update($updates);
        $fresh = $this->db->table('chats')->where('id', $chatId)->first();
        return $this->ok($this->ser->chatFullInfo($fresh));
    }

    /** POST /api/chats/{id}/photo — set chat photo from multipart photo/file or file_id. */
    public function setPhoto(Request $request, string $id): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        if ($chat['type'] === 'private') {
            throw TelegramApiException::badRequest("chat photo can't be changed for private chats");
        }
        $this->requireRight($member, 'can_change_info', 'change chat photo');
        $uid = $this->userId($request);
        $media = $this->resolvePhoto($request, $uid);

        $photo = [
            'small_file_id' => $media['file_id'],
            'small_file_unique_id' => $media['file_unique_id'],
            'big_file_id' => $media['file_id'],
            'big_file_unique_id' => $media['file_unique_id'],
        ];
        $this->db->table('chats')->where('id', $chatId)->update([
            'photo_file_id' => $media['file_id'],
            'photo' => json_encode($photo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        return $this->ok(true);
    }

    /** DELETE /api/chats/{id}/photo */
    public function deletePhoto(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_change_info', 'delete chat photo');
        $this->db->table('chats')->where('id', $chat['id'])->update([
            'photo_file_id' => null,
            'photo' => null,
        ]);
        return $this->ok(true);
    }

    /** POST /api/chats/{id}/leave */
    public function leave(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        if ($member['status'] === 'creator' && $chat['type'] !== 'private') {
            throw TelegramApiException::badRequest("chat owner can't leave the chat");
        }
        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'status' => 'left',
            'role' => 'member',
            'is_member' => 0,
            'updated_at' => now(),
        ]);
        $this->access->refreshMemberCount($chatId);
        return $this->ok(true);
    }

    /** DELETE /api/chats/{id} — delete the chat (private: any member; groups/channels: creator only). */
    public function destroy(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $isPrivate = ($chat['type'] ?? '') === 'private';
        if (!$isPrivate) {
            $this->requireOwner($member, 'delete the chat');
        }

        $this->db->transaction(function (Database $db) use ($chatId, $isPrivate): void {
            $msgRows = $db->rawFetchAll('SELECT id FROM messages WHERE chat_id = ?', [$chatId]);
            $msgIds = array_map(static fn (array $r): int => (int) $r['id'], $msgRows);
            $pollIds = [];
            if ($msgIds !== []) {
                $in = implode(',', array_fill(0, count($msgIds), '?'));
                $db->raw("DELETE FROM message_reactions WHERE message_id IN ({$in})", $msgIds);
                $pollRows = $db->rawFetchAll("SELECT id FROM polls WHERE message_id IN ({$in})", $msgIds);
                foreach ($pollRows as $pollRow) {
                    $pollIds[] = (int) $pollRow['id'];
                }
            }
            $chatPollRows = $db->rawFetchAll('SELECT id FROM polls WHERE chat_id = ?', [$chatId]);
            foreach ($chatPollRows as $pollRow) {
                $pollIds[] = (int) $pollRow['id'];
            }
            $pollIds = array_values(array_unique($pollIds));
            if ($pollIds !== []) {
                $pin = implode(',', array_fill(0, count($pollIds), '?'));
                $db->raw("DELETE FROM poll_votes WHERE poll_id IN ({$pin})", $pollIds);
                $db->raw("DELETE FROM polls WHERE id IN ({$pin})", $pollIds);
            }
            $db->raw('DELETE FROM message_reactions WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM pinned_messages WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM ephemeral_messages WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM invite_links WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM chat_join_requests WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM forum_topics WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM chat_folder_chats WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM chat_boosts WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM suggested_posts WHERE chat_id = ?', [$chatId]);
            if (!$isPrivate) {
                $db->raw('DELETE FROM stories WHERE chat_id = ?', [$chatId]);
            }
            $db->raw('DELETE FROM messages WHERE chat_id = ?', [$chatId]);
            $db->raw('DELETE FROM chats WHERE id = ?', [$chatId]);
        });
        return $this->ok(true);
    }

    /** POST /api/chats/{id}/clear-history — hide all current messages for the caller. */
    public function clearHistory(Request $request, string $id): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $row = $this->db->rawFetch(
            'SELECT COALESCE(MAX(message_id), 0) AS m FROM messages WHERE chat_id = ?',
            [$chatId]
        );
        $maxId = (int) ($row['m'] ?? 0);
        $currentCleared = (int) ($member['cleared_before_message_id'] ?? 0);
        $currentRead = (int) ($member['last_read_message_id'] ?? 0);
        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'cleared_before_message_id' => max($currentCleared, $maxId),
            'last_read_message_id' => max($currentRead, $maxId),
            'draft_text' => null,
            'draft_date' => null,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** GET /api/chats/{id}/admins */
    public function admins(Request $request, string $id): Response
    {
        [$chat] = $this->requireMember($request, $id);
        $rows = $this->db->table('chat_members')
            ->where('chat_id', $chat['id'])
            ->where('is_sender_chat', 0)
            ->whereIn('status', ['creator', 'administrator'])
            ->orderBy('id', 'ASC')
            ->get();
        usort($rows, static function (array $a, array $b): int {
            $rank = static fn (array $r): int => ($r['status'] ?? '') === 'creator' ? 0 : 1;
            return ($rank($a) <=> $rank($b)) ?: ((int) $a['id'] <=> (int) $b['id']);
        });
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->ser->chatMember($row);
        }
        return $this->ok($out);
    }

    /** GET /api/chats/{id}/banned */
    public function banned(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireAdminOnly($member, 'view banned members');
        $rows = $this->db->table('chat_members')
            ->where('chat_id', $chat['id'])
            ->where('is_sender_chat', 0)
            ->where('status', 'kicked')
            ->orderBy('id', 'ASC')
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->ser->chatMember($row);
        }
        return $this->ok($out);
    }

    /** GET /api/chats/{id}/settings — per-member chat settings. */
    public function settings(Request $request, string $id): Response
    {
        [, $member] = $this->requireMember($request, $id);
        return $this->ok($this->chatSettings($member));
    }

    /** POST|PATCH /api/chats/{id}/settings */
    public function updateSettings(Request $request, string $id): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $uid = $this->userId($request);
        $updates = [];

        if ($request->has('is_pinned')) {
            $updates['is_pinned'] = $request->bool('is_pinned', false) ? 1 : 0;
        }
        if ($request->has('is_archived')) {
            $updates['is_archived'] = $request->bool('is_archived', false) ? 1 : 0;
        }
        if ($request->has('mute_until')) {
            $muteRaw = $request->input('mute_until');
            if ($muteRaw === null || $muteRaw === '') {
                $updates['mute_until'] = null;
            } else {
                if (!is_numeric($muteRaw)) {
                    throw TelegramApiException::badRequest('invalid mute_until');
                }
                $mute = (int) $muteRaw;
                if ($mute === 0) {
                    $updates['mute_until'] = null;
                } elseif ($mute === -1) {
                    $updates['mute_until'] = 2147483647;
                } elseif ($mute > time()) {
                    $updates['mute_until'] = $mute;
                } else {
                    throw TelegramApiException::badRequest('invalid mute_until');
                }
            }
        }
        if ($request->has('folder_id')) {
            $folderRaw = $request->input('folder_id');
            if ($folderRaw === null || $folderRaw === '') {
                $updates['folder_id'] = null;
            } else {
                if (!is_numeric($folderRaw)) {
                    throw TelegramApiException::badRequest('invalid folder_id');
                }
                $folderId = (int) $folderRaw;
                $folder = $this->db->table('chat_folders')
                    ->where('id', $folderId)
                    ->where('user_id', $uid)
                    ->first();
                if (!$folder) {
                    throw TelegramApiException::badRequest('folder not found');
                }
                $updates['folder_id'] = $folderId;
            }
        }
        if ($request->has('draft_text')) {
            $draftRaw = $request->input('draft_text');
            if ($draftRaw === null) {
                $updates['draft_text'] = null;
                $updates['draft_date'] = null;
            } else {
                if (!is_scalar($draftRaw)) {
                    throw TelegramApiException::badRequest('invalid draft_text');
                }
                $draft = (string) $draftRaw;
                if (mb_strlen($draft) > 4096) {
                    throw TelegramApiException::badRequest('draft_text is too long');
                }
                if ($draft === '') {
                    $updates['draft_text'] = null;
                    $updates['draft_date'] = null;
                } else {
                    $updates['draft_text'] = $draft;
                    $updates['draft_date'] = time();
                }
            }
        }
        if ($updates === []) {
            throw TelegramApiException::badRequest('no fields to update');
        }
        $updates['updated_at'] = now();
        $this->db->table('chat_members')->where('id', $member['id'])->update($updates);
        $fresh = $this->access->getMember($chatId, $uid);
        return $this->ok($this->chatSettings($fresh ?? $member));
    }

    /** GET /api/chats/{id}/boosts */
    public function boosts(Request $request, string $id): Response
    {
        [$chat] = $this->requireMember($request, $id);
        $rows = $this->db->table('chat_boosts')
            ->where('chat_id', $chat['id'])
            ->orderBy('id', 'DESC')
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $source = ($row['source'] ?? null) !== null && $row['source'] !== ''
                ? json_decode_array($row['source'], [])
                : null;
            $out[] = [
                'boost_id' => $row['boost_id'] ?? null,
                'add_date' => ($row['add_date'] ?? null) !== null ? (int) $row['add_date'] : null,
                'expiration_date' => ($row['expiration_date'] ?? null) !== null ? (int) $row['expiration_date'] : null,
                'source' => $source,
                'user_id' => ($row['user_id'] ?? null) !== null ? (int) $row['user_id'] : null,
            ];
        }
        return $this->ok(['count' => count($out), 'boosts' => $out]);
    }

    /** Resolve a chat photo from a multipart upload (photo/file) or an accessible image file_id. */
    private function resolvePhoto(Request $request, int $uid): array
    {
        $files = new FileService();
        $file = $request->file('photo') ?? $request->file('file');
        if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && !empty($file['tmp_name'])) {
            if ((int) ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                throw TelegramApiException::badRequest('failed to upload file');
            }
            $mime = $files->inspectUpload($file);
            if (!str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
                throw TelegramApiException::badRequest('wrong file type for photo');
            }
            return $files->storeUpload($file, $uid, 'chatphoto_');
        }

        $fileId = $request->input('file_id');
        if (!is_string($fileId) || trim($fileId) === '') {
            throw TelegramApiException::badRequest('photo is required');
        }
        $media = $files->findByFileId(trim($fileId));
        if (!$media) {
            throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
        }
        $mediaAccess = new MediaAccessService($this->db);
        if ((int) ($media['user_id'] ?? 0) !== $uid && !$mediaAccess->canUserAccessMedia($media, $uid)) {
            throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
        }
        $mime = (string) ($media['mime_type'] ?? '');
        if (!str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
            throw TelegramApiException::badRequest('wrong file type for photo');
        }
        return $media;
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
