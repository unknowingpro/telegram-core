<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\ChatAccessService;

/**
 * Chat management methods (Bot API 10.5).
 * All state-changing methods enforce bot membership and the matching administrator rights.
 */
class ChatController extends BotApiController
{
    private const ADMIN_PERMISSION_FLAGS = [
        'can_manage_chat', 'can_delete_messages', 'can_manage_video_chats', 'can_restrict_members',
        'can_promote_members', 'can_change_info', 'can_invite_users', 'can_post_stories',
        'can_edit_stories', 'can_delete_stories', 'can_post_messages', 'can_edit_messages',
        'can_pin_messages', 'can_manage_topics', 'can_manage_direct_messages', 'can_manage_tags',
        'can_send_welcome_messages',
    ];

    // ==================== GETTERS ====================

    /** getChat — returns ChatFullInfo. */
    public function getChat(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotChat($request);
        return $this->ok($this->ser->chatFullInfo($chat));
    }

    /** getChatAdministrators — returns Array of ChatMember. */
    public function getChatAdministrators(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotChat($request);
        $returnBots = $this->boolParam($request, 'return_bots', false);
        $botId = $this->botUserId($request);

        $members = $this->db->table('chat_members')
            ->where('chat_id', $chat['id'])
            ->whereIn('status', ['creator', 'administrator'])
            ->orderBy('id', 'ASC')
            ->get();

        $result = [];
        foreach ($members as $member) {
            $userId = (int) $member['user_id'];
            if (!$returnBots && $userId !== $botId) {
                $user = $this->ser->findUser($userId);
                if ($user && (int) $user['is_bot'] === 1) {
                    continue;
                }
            }
            $result[] = $this->ser->chatMember($member);
        }

        return $this->ok($result);
    }

    /** getChatMember — returns ChatMember for one user. */
    public function getChatMember(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotChat($request);
        $userId = (int) $this->intParam($request, 'user_id');
        $member = $this->access->getMember((int) $chat['id'], $userId);

        if (!$member) {
            $user = $this->ser->findUser($userId);
            if (!$user) {
                throw TelegramApiException::badRequest('user not found');
            }
            return $this->ok(['status' => 'left', 'user' => $this->ser->user($user)]);
        }

        return $this->ok($this->ser->chatMember($member));
    }

    /** getChatMemberCount — returns Integer. */
    public function getChatMemberCount(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotChat($request);
        $count = $this->db->table('chat_members')
            ->where('chat_id', $chat['id'])
            ->whereIn('status', ['creator', 'administrator', 'member', 'restricted'])
            ->count();
        return $this->ok((int) $count);
    }

    // ==================== TITLE / DESCRIPTION / PHOTO ====================

    public function setChatTitle(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_change_info', 'change chat title');
        if ($chat['type'] === 'private') {
            throw TelegramApiException::badRequest("chat title can't be changed for private chats");
        }
        $title = trim((string) $this->strParam($request, 'title', ''));
        $length = mb_strlen($title);
        if ($length < 1 || $length > 128) {
            throw TelegramApiException::badRequest('chat title must be 1-128 characters long');
        }
        $this->db->table('chats')->where('id', $chat['id'])->update(['title' => $title]);
        return $this->ok(true);
    }

    public function setChatDescription(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_change_info', 'change chat description');
        $description = $this->strParam($request, 'description', '');
        $description = $description === null ? '' : trim($description);
        if (mb_strlen($description) > 255) {
            throw TelegramApiException::badRequest('chat description is too long');
        }
        $this->db->table('chats')->where('id', $chat['id'])->update([
            'description' => $description === '' ? null : $description,
        ]);
        return $this->ok(true);
    }

    public function setChatPhoto(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_change_info', 'change chat photo');
        if ($chat['type'] === 'private') {
            throw TelegramApiException::badRequest("chat photo can't be changed for private chats");
        }
        $fileId = $this->resolveFileUpload($request, 'photo', $this->botUserId($request), 'photo');
        if ($fileId === null || $fileId === '') {
            throw TelegramApiException::badRequest('photo is empty');
        }
        $media = $this->db->table('media')->where('file_id', $fileId)->first();
        if (!$media) {
            throw TelegramApiException::badRequest('photo not found');
        }
        $photo = [
            'small_file_id' => $media['file_id'],
            'small_file_unique_id' => $media['file_unique_id'],
            'big_file_id' => $media['file_id'],
            'big_file_unique_id' => $media['file_unique_id'],
        ];
        $this->db->table('chats')->where('id', $chat['id'])->update([
            'photo_file_id' => $media['file_id'],
            'photo' => json_encode($photo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        return $this->ok(true);
    }

    public function deleteChatPhoto(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_change_info', 'delete chat photo');
        $this->db->table('chats')->where('id', $chat['id'])->update([
            'photo_file_id' => null,
            'photo' => null,
        ]);
        return $this->ok(true);
    }

    // ==================== PERMISSIONS / ADMINS ====================

    public function setChatPermissions(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_restrict_members', 'change chat permissions');
        $permissions = $this->normalizePermissions(
            $request->input('permissions'),
            $this->boolParam($request, 'use_independent_chat_permissions', false)
        );

        $this->db->table('chats')->where('id', $chat['id'])->update([
            'permissions' => json_encode($permissions, JSON_UNESCAPED_UNICODE),
        ]);

        $row = ['chat_id' => $chat['id']];
        foreach ($permissions as $flag => $value) {
            $row[$flag] = $value ? 1 : 0;
        }
        $row['can_send_media'] = ($permissions['can_send_audios'] || $permissions['can_send_documents'] || $permissions['can_send_photos'] || $permissions['can_send_videos']) ? 1 : 0;
        $row['can_send_other'] = ($permissions['can_send_other_messages'] || $permissions['can_add_web_page_previews']) ? 1 : 0;
        $row['can_add_members'] = $permissions['can_invite_users'] ? 1 : 0;
        $this->db->table('chat_permissions')->upsert($row);

        return $this->ok(true);
    }

    public function setChatAdministratorCustomTitle(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_promote_members', 'change administrator custom titles');
        $userId = (int) $this->intParam($request, 'user_id');
        $customTitle = (string) $this->strParam($request, 'custom_title', '');

        $member = $this->access->getMember((int) $chat['id'], $userId);
        if (!$member || !in_array($member['status'], ['administrator', 'creator'], true)) {
            throw TelegramApiException::badRequest('user is not an administrator of the chat');
        }
        if (mb_strlen($customTitle) > 16) {
            throw TelegramApiException::badRequest('custom title is too long');
        }
        if (preg_match('/[\x{1F000}-\x{1FAFF}]/u', $customTitle) === 1) {
            throw TelegramApiException::badRequest('custom title must not contain emoji');
        }

        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'custom_title' => $customTitle === '' ? null : $customTitle,
        ]);
        return $this->ok(true);
    }

    // ==================== MENU BUTTON ====================

    public function setChatMenuButton(Request $request, string $token = ''): Response
    {
        $bot = $this->bot($request);
        $botId = (int) $bot['user_id'];
        $button = $this->normalizeMenuButton($request->has('menu_button') ? $request->input('menu_button') : null);

        $chatId = $this->intParam($request, 'chat_id');
        if ($chatId !== null) {
            $chat = $this->requireChat($chatId);
            $this->access->requireBotMember($chat, $botId);
        } else {
            $chatId = 0;
        }

        $json = json_encode($button, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->table('bot_menu_buttons')->upsert([
            'bot_id' => $botId,
            'chat_id' => $chatId,
            'menu_button' => $json,
            'updated_at' => now(),
        ]);
        if ($chatId === 0) {
            $this->db->table('bot_accounts')->where('id', $bot['id'])->update(['menu_button' => $json]);
        }

        return $this->ok(true);
    }

    public function getChatMenuButton(Request $request, string $token = ''): Response
    {
        $bot = $this->bot($request);
        $botId = (int) $bot['user_id'];
        $chatId = $this->intParam($request, 'chat_id');

        if ($chatId !== null) {
            $chat = $this->requireChat($chatId);
            $this->access->requireBotMember($chat, $botId);
            $row = $this->db->table('bot_menu_buttons')
                ->where('bot_id', $botId)
                ->where('chat_id', $chatId)
                ->first();
            if ($row) {
                $decoded = json_decode_array($row['menu_button'], []);
                if ($decoded) {
                    return $this->ok($decoded);
                }
            }
            // Fall through to the bot-wide default button.
        }

        $global = $this->db->table('bot_menu_buttons')
            ->where('bot_id', $botId)
            ->where('chat_id', 0)
            ->first();
        if ($global) {
            $decoded = json_decode_array($global['menu_button'], []);
            if ($decoded) {
                return $this->ok($decoded);
            }
        }
        if (!empty($bot['menu_button'])) {
            $decoded = json_decode_array($bot['menu_button'], []);
            if ($decoded && isset($decoded['type'])) {
                return $this->ok($decoded);
            }
        }

        return $this->ok(['type' => 'default']);
    }

    // ==================== INVITE LINKS ====================

    public function exportChatInviteLink(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_invite_users', 'manage invite links');
        $botId = $this->botUserId($request);

        // Revoke previous primary links and issue a fresh one.
        $this->db->table('invite_links')
            ->where('chat_id', $chat['id'])
            ->where('is_primary', 1)
            ->where('is_revoked', 0)
            ->update(['is_revoked' => 1]);

        $link = $this->generateInviteLink();
        $this->db->table('invite_links')->insert([
            'chat_id' => $chat['id'],
            'creator_id' => $botId,
            'invite_link' => $link,
            'name' => null,
            'is_primary' => 1,
            'is_revoked' => 0,
            'creates_join_request' => 0,
            'created_at' => now(),
        ]);
        $this->db->table('chats')->where('id', $chat['id'])->update(['invite_link' => $link]);

        return $this->ok($link);
    }

    public function createChatInviteLink(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_invite_users', 'manage invite links');
        $botId = $this->botUserId($request);

        $name = $this->strParam($request, 'name');
        if ($name !== null && mb_strlen($name) > 32) {
            throw TelegramApiException::badRequest('invite link name is too long');
        }
        $expireDate = $this->intParam($request, 'expire_date');
        if ($expireDate !== null && $expireDate <= time()) {
            throw TelegramApiException::badRequest('invite link expire date is in the past');
        }
        $memberLimit = $this->intParam($request, 'member_limit');
        if ($memberLimit !== null && ($memberLimit < 1 || $memberLimit > 99999)) {
            throw TelegramApiException::badRequest('member_limit must be between 1 and 99999');
        }
        $createsJoinRequest = $this->boolParam($request, 'creates_join_request', false);
        if ($createsJoinRequest && $memberLimit !== null) {
            throw TelegramApiException::badRequest("member_limit can't be specified if creates_join_request is true");
        }

        $link = $this->generateInviteLink();
        $id = $this->db->table('invite_links')->insert([
            'chat_id' => $chat['id'],
            'creator_id' => $botId,
            'invite_link' => $link,
            'name' => $name === '' ? null : $name,
            'expire_date' => $expireDate,
            'member_limit' => $memberLimit,
            'creates_join_request' => $createsJoinRequest ? 1 : 0,
            'is_primary' => 0,
            'is_revoked' => 0,
            'created_at' => now(),
        ]);
        $row = $this->db->table('invite_links')->where('id', $id)->first();
        return $this->ok($this->ser->chatInviteLink($row));
    }

    public function editChatInviteLink(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_invite_users', 'manage invite links');
        $inviteLink = (string) $this->strParam($request, 'invite_link', '');

        $row = $this->db->table('invite_links')
            ->where('chat_id', $chat['id'])
            ->where('invite_link', $inviteLink)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('invite link not found');
        }
        if ((int) $row['is_revoked'] === 1) {
            throw TelegramApiException::badRequest('invite link is revoked');
        }

        $updates = [];
        if ($request->has('name')) {
            $name = (string) $this->strParam($request, 'name', '');
            if (mb_strlen($name) > 32) {
                throw TelegramApiException::badRequest('invite link name is too long');
            }
            $updates['name'] = $name === '' ? null : $name;
        }
        if ($request->has('expire_date')) {
            $expireDate = $this->intParam($request, 'expire_date');
            if ($expireDate !== null && $expireDate <= time()) {
                throw TelegramApiException::badRequest('invite link expire date is in the past');
            }
            $updates['expire_date'] = $expireDate;
        }
        if ($request->has('member_limit')) {
            $memberLimit = $this->intParam($request, 'member_limit');
            if ($memberLimit !== null && ($memberLimit < 1 || $memberLimit > 99999)) {
                throw TelegramApiException::badRequest('member_limit must be between 1 and 99999');
            }
            $updates['member_limit'] = $memberLimit;
        }
        if ($request->has('creates_join_request')) {
            $updates['creates_join_request'] = $this->boolParam($request, 'creates_join_request', false) ? 1 : 0;
        }

        $finalCreatesJoin = (int) ($updates['creates_join_request'] ?? $row['creates_join_request']);
        $finalMemberLimit = array_key_exists('member_limit', $updates) ? $updates['member_limit'] : $row['member_limit'];
        if ($finalCreatesJoin === 1 && $finalMemberLimit !== null) {
            throw TelegramApiException::badRequest("member_limit can't be specified if creates_join_request is true");
        }

        if ($updates !== []) {
            $this->db->table('invite_links')->where('id', $row['id'])->update($updates);
            $row = $this->db->table('invite_links')->where('id', $row['id'])->first();
        }

        return $this->ok($this->ser->chatInviteLink($row));
    }

    public function revokeChatInviteLink(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_invite_users', 'manage invite links');
        $inviteLink = (string) $this->strParam($request, 'invite_link', '');

        $row = $this->db->table('invite_links')
            ->where('chat_id', $chat['id'])
            ->where('invite_link', $inviteLink)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('invite link not found');
        }
        if ((int) $row['is_revoked'] === 1) {
            return $this->ok($this->ser->chatInviteLink($row));
        }

        $this->db->table('invite_links')->where('id', $row['id'])->update(['is_revoked' => 1]);

        // Telegram generates a new primary link automatically when the primary link is revoked.
        if ((int) $row['is_primary'] === 1) {
            $newLink = $this->generateInviteLink();
            $this->db->table('invite_links')->insert([
                'chat_id' => $chat['id'],
                'creator_id' => $this->botUserId($request),
                'invite_link' => $newLink,
                'is_primary' => 1,
                'is_revoked' => 0,
                'creates_join_request' => 0,
                'created_at' => now(),
            ]);
            $this->db->table('chats')->where('id', $chat['id'])->update(['invite_link' => $newLink]);
        }

        $row['is_revoked'] = 1;
        return $this->ok($this->ser->chatInviteLink($row));
    }

    // ==================== JOIN REQUESTS ====================

    public function approveChatJoinRequest(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_invite_users', 'manage join requests');
        $userId = (int) $this->intParam($request, 'user_id');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        $this->db->table('chat_join_requests')
            ->where('chat_id', $chat['id'])
            ->where('user_id', $userId)
            ->update(['status' => 'approved']);

        $member = $this->access->getMember((int) $chat['id'], $userId);
        if ($this->access->isActiveMember($member)) {
            return $this->ok(true);
        }
        $this->access->addMember((int) $chat['id'], $userId, 'member');
        return $this->ok(true);
    }

    public function declineChatJoinRequest(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_invite_users', 'manage join requests');
        $userId = (int) $this->intParam($request, 'user_id');
        $this->db->table('chat_join_requests')
            ->where('chat_id', $chat['id'])
            ->where('user_id', $userId)
            ->update(['status' => 'declined']);
        return $this->ok(true);
    }

    // ==================== LEAVE / STICKER SET ====================

    public function leaveChat(Request $request, string $token = ''): Response
    {
        $chat = $this->requireChat($this->chatId($request));
        if ($chat['type'] === 'private') {
            throw TelegramApiException::badRequest("the bot can't leave private chats");
        }
        $botId = $this->botUserId($request);
        $member = $this->access->requireBotMember($chat, $botId);
        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'status' => 'left',
            'role' => 'member',
            'is_member' => 0,
            'updated_at' => now(),
        ]);
        $this->access->refreshMemberCount((int) $chat['id']);
        return $this->ok(true);
    }

    public function setChatStickerSet(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_change_info', 'change chat sticker set');
        $name = (string) $this->strParam($request, 'sticker_set_name', '');
        $set = $this->db->table('sticker_sets')->where('name', $name)->first();
        if (!$set) {
            throw TelegramApiException::badRequest('sticker set not found');
        }
        $this->db->table('chats')->where('id', $chat['id'])->update(['sticker_set_name' => $name]);
        return $this->ok(true);
    }

    public function deleteChatStickerSet(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_change_info', 'change chat sticker set');
        $this->db->table('chats')->where('id', $chat['id'])->update(['sticker_set_name' => null]);
        return $this->ok(true);
    }

    // ==================== BAN / RESTRICT / PROMOTE ====================

    public function banChatMember(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_restrict_members', 'ban chat members');
        $botId = $this->botUserId($request);
        $userId = (int) $this->intParam($request, 'user_id');
        $revokeMessages = $this->boolParam($request, 'revoke_messages', false);
        $untilDate = $this->normalizeUntilDate($this->intParam($request, 'until_date'));

        if ($userId === $botId) {
            throw TelegramApiException::badRequest("can't ban the bot itself");
        }
        $target = $this->access->getMember((int) $chat['id'], $userId);
        if ($target && $target['status'] === 'creator') {
            throw TelegramApiException::badRequest("can't remove chat owner");
        }
        if ($target && $target['status'] === 'administrator') {
            $botMember = $this->access->getMember((int) $chat['id'], $botId);
            if (!$botMember || $botMember['status'] !== 'creator') {
                throw TelegramApiException::badRequest("can't remove chat administrator");
            }
        }

        if ($target) {
            $this->db->table('chat_members')->where('id', $target['id'])->update([
                'status' => 'kicked',
                'role' => 'member',
                'is_member' => 0,
                'until_date' => $untilDate,
                'is_sender_chat' => 0,
                'updated_at' => now(),
            ]);
        } else {
            $this->db->table('chat_members')->insert([
                'chat_id' => $chat['id'],
                'user_id' => $userId,
                'status' => 'kicked',
                'role' => 'member',
                'is_member' => 0,
                'until_date' => $untilDate,
                'joined_at' => now(),
            ]);
        }

        if ($revokeMessages) {
            $this->db->table('messages')
                ->where('chat_id', $chat['id'])
                ->where('sender_id', $userId)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => now()]);
        }

        $this->access->refreshMemberCount((int) $chat['id']);
        return $this->ok(true);
    }

    public function unbanChatMember(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_restrict_members', 'unban chat members');
        $userId = (int) $this->intParam($request, 'user_id');
        $onlyIfBanned = $this->boolParam($request, 'only_if_banned', false);

        $member = $this->access->getMember((int) $chat['id'], $userId);
        if (!$member) {
            return $this->ok(true);
        }
        if ($onlyIfBanned && $member['status'] !== 'kicked') {
            return $this->ok(true);
        }
        if ($member['status'] !== 'kicked') {
            return $this->ok(true);
        }

        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'status' => 'left',
            'role' => 'member',
            'is_member' => 0,
            'until_date' => null,
            'updated_at' => now(),
        ]);
        $this->access->refreshMemberCount((int) $chat['id']);
        return $this->ok(true);
    }

    public function restrictChatMember(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_restrict_members', 'restrict chat members');
        $userId = (int) $this->intParam($request, 'user_id');
        $untilDate = $this->normalizeUntilDate($this->intParam($request, 'until_date'));
        $permissions = $this->normalizePermissions(
            $request->input('permissions'),
            $this->boolParam($request, 'use_independent_chat_permissions', false)
        );

        $member = $this->access->getMember((int) $chat['id'], $userId);
        if (!$member || in_array($member['status'], ['left', 'kicked'], true)) {
            throw TelegramApiException::badRequest('user is not a member of the chat');
        }
        if ($member['status'] === 'creator') {
            throw TelegramApiException::badRequest("can't restrict chat owner");
        }
        if ($member['status'] === 'administrator') {
            throw TelegramApiException::badRequest("can't restrict chat administrator");
        }

        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'status' => 'restricted',
            'role' => 'member',
            'is_member' => 1,
            'permissions' => json_encode($permissions, JSON_UNESCAPED_UNICODE),
            'until_date' => $untilDate,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    public function promoteChatMember(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_promote_members', 'promote chat members');
        $userId = (int) $this->intParam($request, 'user_id');

        $member = $this->access->getMember((int) $chat['id'], $userId);
        if (!$member || in_array($member['status'], ['left', 'kicked'], true)) {
            throw TelegramApiException::badRequest('user is not a member of the chat');
        }
        if ($member['status'] === 'creator') {
            return $this->ok(true);
        }

        $rights = [];
        foreach (self::ADMIN_PERMISSION_FLAGS as $flag) {
            $rights[$flag] = $this->boolParam($request, $flag, false);
        }
        $isAnonymous = $this->boolParam($request, 'is_anonymous', false);

        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'status' => 'administrator',
            'role' => 'admin',
            'is_anonymous' => $isAnonymous ? 1 : 0,
            'permissions' => json_encode($rights, JSON_UNESCAPED_UNICODE),
            'until_date' => null,
            'is_member' => 1,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    public function banChatSenderChat(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_restrict_members', 'ban chat sender chats');
        $senderChatId = (int) $this->intParam($request, 'sender_chat_id');
        if ($senderChatId === (int) $chat['id']) {
            throw TelegramApiException::badRequest("can't ban the chat itself");
        }

        $existing = $this->access->getMember((int) $chat['id'], $senderChatId);
        $data = [
            'chat_id' => $chat['id'],
            'user_id' => $senderChatId,
            'status' => 'kicked',
            'role' => 'member',
            'is_sender_chat' => 1,
            'is_member' => 0,
            'until_date' => null,
            'permissions' => null,
            'updated_at' => now(),
        ];
        if ($existing) {
            $this->db->table('chat_members')->where('id', $existing['id'])->update($data);
        } else {
            $data['joined_at'] = now();
            $this->db->table('chat_members')->insert($data);
        }
        $this->access->refreshMemberCount((int) $chat['id']);
        return $this->ok(true);
    }

    public function unbanChatSenderChat(Request $request, string $token = ''): Response
    {
        $chat = $this->requireBotAdminChat($request, 'can_restrict_members', 'unban chat sender chats');
        $senderChatId = (int) $this->intParam($request, 'sender_chat_id');
        $member = $this->access->getMember((int) $chat['id'], $senderChatId);
        if (!$member || (int) $member['is_sender_chat'] !== 1 || $member['status'] !== 'kicked') {
            return $this->ok(true);
        }
        $this->db->table('chat_members')->where('id', $member['id'])->update([
            'status' => 'left',
            'is_member' => 0,
            'until_date' => null,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    // ==================== PINNED MESSAGES ====================

    public function pinChatMessage(Request $request, string $token = ''): Response
    {
        $chat = $this->requireChat($this->chatId($request));
        $this->requirePinRight($request, $chat);
        $messageId = (int) $this->intParam($request, 'message_id');

        $message = $this->access->messageByApiId((int) $chat['id'], $messageId);
        if (!$message) {
            throw TelegramApiException::badRequest('message to pin not found');
        }

        $existing = $this->db->table('pinned_messages')
            ->where('chat_id', $chat['id'])
            ->where('message_id', $message['id'])
            ->first();
        if (!$existing) {
            $count = $this->db->table('pinned_messages')->where('chat_id', $chat['id'])->count();
            if ($count >= 50) {
                throw TelegramApiException::badRequest('pin limit reached');
            }
        }

        $this->db->table('pinned_messages')->upsert([
            'chat_id' => $chat['id'],
            'message_id' => $message['id'],
            'pinned_by' => $this->botUserId($request),
            'disable_notification' => $this->boolParam($request, 'disable_notification', false) ? 1 : 0,
            'business_connection_id' => $this->strParam($request, 'business_connection_id'),
            'pinned_at' => now(),
        ]);
        return $this->ok(true);
    }

    public function unpinChatMessage(Request $request, string $token = ''): Response
    {
        $chat = $this->requireChat($this->chatId($request));
        $this->requirePinRight($request, $chat);
        $messageId = $this->intParam($request, 'message_id');

        if ($messageId !== null) {
            $message = $this->access->messageByApiId((int) $chat['id'], $messageId);
            if ($message) {
                $this->db->table('pinned_messages')
                    ->where('chat_id', $chat['id'])
                    ->where('message_id', $message['id'])
                    ->delete();
            }
            return $this->ok(true);
        }

        $latest = $this->db->table('pinned_messages')
            ->where('chat_id', $chat['id'])
            ->orderBy('id', 'DESC')
            ->first();
        if ($latest) {
            $this->db->table('pinned_messages')->where('id', $latest['id'])->delete();
        }
        return $this->ok(true);
    }

    public function unpinAllChatMessages(Request $request, string $token = ''): Response
    {
        $chat = $this->requireChat($this->chatId($request));
        $this->requirePinRight($request, $chat);
        $this->db->table('pinned_messages')->where('chat_id', $chat['id'])->delete();
        return $this->ok(true);
    }

    // ==================== SHARE THEME BACKDROPS ====================

    public function getChatShareThemeBackdrops(Request $request, string $token = ''): Response
    {
        $rows = $this->db->table('chat_share_theme_backdrops')->orderBy('sort', 'ASC')->orderBy('id', 'ASC')->get();
        $backdrops = [];
        foreach ($rows as $row) {
            $backdrop = json_decode_array($row['backdrop'] ?? null, []);
            $backdrops[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'colors' => $this->backdropColors(is_array($backdrop) ? $backdrop : []),
            ];
        }
        return $this->ok(['backdrops' => $backdrops]);
    }

    // ==================== PRIVATE HELPERS ====================

    /**
     * In groups/channels the bot needs can_pin_messages (or can_edit_messages for channels);
     * in private chats no extra right is needed.
     */
    private function requirePinRight(Request $request, array $chat): void
    {
        $botId = $this->botUserId($request);
        if ($chat['type'] === 'private') {
            $this->access->requireBotMember($chat, $botId);
            return;
        }
        $permission = $chat['type'] === 'channel' ? 'can_edit_messages' : 'can_pin_messages';
        try {
            $this->access->requireBotAdmin($chat, $botId, $permission, 'pin messages');
        } catch (TelegramApiException $e) {
            // Channel admins with can_pin_messages or supergroup admins with can_edit_messages are also accepted.
            $member = $this->access->getMember((int) $chat['id'], $botId);
            $fallback = $chat['type'] === 'channel' ? 'can_pin_messages' : 'can_edit_messages';
            if (!$this->access->isAdmin($member) || !$this->access->hasPermission($member, $fallback)) {
                throw $e;
            }
        }
    }

    /** Normalize & validate a menu_button object. */
    private function normalizeMenuButton(mixed $raw): array
    {
        if ($raw === null) {
            return ['type' => 'default'];
        }
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw) || empty($raw['type'])) {
            throw TelegramApiException::badRequest("can't parse menu_button");
        }
        $type = (string) $raw['type'];
        if ($type === 'default' || $type === 'commands') {
            return ['type' => $type];
        }
        if ($type === 'web_app') {
            $url = $raw['web_app']['url'] ?? null;
            if (!is_string($url) || $url === '' || empty($raw['text'])) {
                throw TelegramApiException::badRequest('menu_button web_app must contain text and web_app.url');
            }
            return [
                'type' => 'web_app',
                'text' => (string) $raw['text'],
                'web_app' => ['url' => $url],
            ];
        }
        throw TelegramApiException::badRequest('unsupported menu_button type');
    }

    /** Normalize ChatPermissions input into a full boolean map. */
    private function normalizePermissions(mixed $raw, bool $independent): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            throw TelegramApiException::badRequest("can't parse permissions");
        }
        $out = [];
        foreach (array_keys(ChatAccessService::defaultPermissions()) as $flag) {
            $value = $raw[$flag] ?? false;
            $out[$flag] = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }
        if (!$independent) {
            if ($out['can_send_other_messages'] || $out['can_add_web_page_previews']) {
                foreach (['can_send_messages', 'can_send_audios', 'can_send_documents', 'can_send_photos', 'can_send_videos', 'can_send_video_notes', 'can_send_voice_notes'] as $flag) {
                    $out[$flag] = true;
                }
            }
            if ($out['can_send_polls']) {
                $out['can_send_messages'] = true;
            }
        }
        return $out;
    }

    /** Telegram treats bans/restrictions shorter than 30s or longer than 366 days as permanent. */
    private function normalizeUntilDate(?int $until): ?int
    {
        if ($until === null || $until <= 0) {
            return null;
        }
        $diff = $until - time();
        if ($diff > 366 * 86400 || $diff < 30) {
            return null;
        }
        return $until;
    }

    private function generateInviteLink(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $hash = '';
            for ($i = 0; $i < 22; $i++) {
                $hash .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $link = 'https://t.me/+' . $hash;
            if (!$this->db->table('invite_links')->where('invite_link', $link)->exists()) {
                return $link;
            }
        }
        throw new \RuntimeException('Failed to generate a unique invite link');
    }

    /**
     * Build UniqueGiftBackdropColors (4 ints) from a stored backdrop JSON.
     *
     * @return array{center_color:int, edge_color:int, symbol_color:int, text_color:int}
     */
    private function backdropColors(array $backdrop): array
    {
        $colors = $backdrop['colors'] ?? null;
        if (is_array($colors) && isset($colors['center_color'])) {
            return [
                'center_color' => (int) ($colors['center_color'] ?? 0),
                'edge_color' => (int) ($colors['edge_color'] ?? 0),
                'symbol_color' => (int) ($colors['symbol_color'] ?? 0),
                'text_color' => (int) ($colors['text_color'] ?? 0),
            ];
        }

        $palette = [];
        if (is_array($colors)) {
            foreach ($colors as $c) {
                if (is_string($c)) {
                    $palette[] = $this->hexToInt($c);
                }
            }
        } elseif (isset($backdrop['color']) && is_string($backdrop['color'])) {
            $palette[] = $this->hexToInt($backdrop['color']);
        }
        $center = $palette[0] ?? 0x5288C1;
        $edge = $palette[1] ?? $center;
        return [
            'center_color' => $center,
            'edge_color' => $edge,
            'symbol_color' => 0xFFFFFF,
            'text_color' => 0xFFFFFF,
        ];
    }

    private function hexToInt(string $hex): int
    {
        $hex = ltrim(trim($hex), '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        return ctype_xdigit($hex) && strlen($hex) === 6 ? (int) hexdec($hex) : 0;
    }
}
