<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\ChatPermissionService;

/**
 * Client API — chat administration: promote, demote, restrict, ban, unban and chat permissions.
 */
class ChatAdminController extends ClientApiController
{
    /** POST /api/chats/{id}/members/{userId}/promote */
    public function promote(Request $request, string $id, string $userId): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $uid = $this->userId($request);
        $targetId = $this->routeInt($userId, 'user id');

        $target = $this->memberRow($chatId, $targetId);
        $this->requireRight($member, 'can_promote_members', 'promote chat members');
        if ($target['status'] === 'creator') {
            throw TelegramApiException::badRequest("can't promote chat owner");
        }
        if ($targetId === $uid) {
            throw TelegramApiException::badRequest("can't promote yourself");
        }

        $rights = [];
        foreach (ChatPermissionService::ADMIN_PERMISSION_FLAGS as $flag) {
            $rights[$flag] = $request->bool($flag, false);
        }
        $isAnonymous = $request->bool('is_anonymous', false);

        $this->db->table('chat_members')->where('id', $target['id'])->update([
            'status' => 'administrator',
            'role' => 'admin',
            'is_anonymous' => $isAnonymous ? 1 : 0,
            'permissions' => json_encode($rights, JSON_UNESCAPED_UNICODE),
            'until_date' => null,
            'is_member' => 1,
            'updated_at' => now(),
        ]);
        $fresh = $this->access->getMember($chatId, $targetId);
        return $this->ok($this->ser->chatMember($fresh ?? []));
    }

    /** POST /api/chats/{id}/members/{userId}/demote */
    public function demote(Request $request, string $id, string $userId): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $targetId = $this->routeInt($userId, 'user id');

        $this->requireRight($member, 'can_promote_members', 'demote chat administrators');
        $target = $this->memberRow($chatId, $targetId);
        if ($target['status'] === 'creator') {
            throw TelegramApiException::badRequest("can't demote chat owner");
        }
        if ($target['status'] !== 'administrator') {
            throw TelegramApiException::badRequest('user is not an administrator');
        }

        $this->db->table('chat_members')->where('id', $target['id'])->update([
            'status' => 'member',
            'role' => 'member',
            'permissions' => null,
            'is_anonymous' => 0,
            'until_date' => null,
            'is_member' => 1,
            'updated_at' => now(),
        ]);
        $fresh = $this->access->getMember($chatId, $targetId);
        return $this->ok($this->ser->chatMember($fresh ?? []));
    }

    /** POST /api/chats/{id}/members/{userId}/restrict */
    public function restrict(Request $request, string $id, string $userId): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $targetId = $this->routeInt($userId, 'user id');

        $this->requireRight($member, 'can_restrict_members', 'restrict chat members');
        $target = $this->memberRow($chatId, $targetId);
        if ($target['status'] === 'creator') {
            throw TelegramApiException::badRequest("can't restrict chat owner");
        }
        if ($target['status'] === 'administrator' && $member['status'] !== 'creator') {
            throw TelegramApiException::badRequest("can't restrict chat administrator");
        }

        $raw = $this->jsonArrayInput($request, 'permissions');
        if ($raw === null) {
            throw TelegramApiException::badRequest("can't parse permissions");
        }
        $permissions = $this->normalizePermissions($raw);

        $untilDate = null;
        if ($request->has('until_date')) {
            $untilRaw = $request->input('until_date');
            if ($untilRaw !== null && $untilRaw !== '') {
                if (!is_numeric($untilRaw)) {
                    throw TelegramApiException::badRequest('invalid until_date');
                }
                $until = (int) $untilRaw;
                if ($until !== 0) {
                    if ($until <= time()) {
                        throw TelegramApiException::badRequest('until_date must be in the future');
                    }
                    if ($until > 2147483647) {
                        throw TelegramApiException::badRequest('invalid until_date');
                    }
                    $untilDate = $until;
                }
            }
        }

        $this->db->table('chat_members')->where('id', $target['id'])->update([
            'status' => 'restricted',
            'role' => 'member',
            'permissions' => json_encode($permissions, JSON_UNESCAPED_UNICODE),
            'until_date' => $untilDate,
            'is_member' => 1,
            'is_anonymous' => 0,
            'updated_at' => now(),
        ]);
        $this->access->refreshMemberCount($chatId);
        $fresh = $this->access->getMember($chatId, $targetId);
        return $this->ok($this->ser->chatMember($fresh ?? []));
    }

    /** POST /api/chats/{id}/members/{userId}/ban */
    public function ban(Request $request, string $id, string $userId): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $uid = $this->userId($request);
        $targetId = $this->routeInt($userId, 'user id');

        $this->requireRight($member, 'can_restrict_members', 'ban chat members');
        if ($targetId === $uid) {
            throw TelegramApiException::badRequest("can't ban yourself");
        }
        $target = $this->access->getMember($chatId, $targetId);
        if ($target && $target['status'] === 'creator') {
            throw TelegramApiException::badRequest("can't ban chat owner");
        }
        if ($target && $target['status'] === 'administrator' && $member['status'] !== 'creator') {
            throw TelegramApiException::badRequest("can't ban chat administrator");
        }

        $revokeMessages = $request->bool('revoke_messages', false);
        if ($target) {
            $this->db->table('chat_members')->where('id', $target['id'])->update([
                'status' => 'kicked',
                'role' => 'member',
                'is_member' => 0,
                'is_anonymous' => 0,
                'until_date' => null,
                'updated_at' => now(),
            ]);
        } else {
            $this->db->table('chat_members')->insert([
                'chat_id' => $chatId,
                'user_id' => $targetId,
                'status' => 'kicked',
                'role' => 'member',
                'is_member' => 0,
                'until_date' => null,
                'joined_at' => now(),
            ]);
        }

        if ($revokeMessages) {
            $this->db->table('messages')
                ->where('chat_id', $chatId)
                ->where('sender_id', $targetId)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => now()]);
        }
        $this->access->refreshMemberCount($chatId);
        return $this->ok(true);
    }

    /** POST /api/chats/{id}/members/{userId}/unban */
    public function unban(Request $request, string $id, string $userId): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $chatId = (int) $chat['id'];
        $targetId = $this->routeInt($userId, 'user id');

        $this->requireRight($member, 'can_restrict_members', 'unban chat members');
        $target = $this->access->getMember($chatId, $targetId);
        if (!$target || $target['status'] !== 'kicked') {
            throw TelegramApiException::badRequest('user is not banned');
        }

        $this->db->table('chat_members')->where('id', $target['id'])->update([
            'status' => 'left',
            'role' => 'member',
            'is_member' => 0,
            'until_date' => null,
            'updated_at' => now(),
        ]);
        $this->access->refreshMemberCount($chatId);
        return $this->ok(true);
    }

    /** GET /api/chats/{id}/permissions */
    public function permissions(Request $request, string $id): Response
    {
        [$chat] = $this->requireMember($request, $id);
        $out = ChatPermissionService::defaultPermissions();
        $chatPerms = json_decode_array($chat['permissions'] ?? null, []);
        if ($chatPerms !== []) {
            foreach ($out as $flag => $default) {
                if (array_key_exists($flag, $chatPerms)) {
                    $value = $chatPerms[$flag];
                    $out[$flag] = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
                }
            }
        } else {
            $row = $this->perm->chatPermissionsRow((int) $chat['id']);
            if ($row) {
                foreach ($out as $flag => $default) {
                    if (array_key_exists($flag, $row)) {
                        $out[$flag] = (bool) $row[$flag];
                    }
                }
            }
        }
        return $this->ok($out);
    }

    /** POST|PATCH /api/chats/{id}/permissions */
    public function updatePermissions(Request $request, string $id): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_restrict_members', 'change chat permissions');

        $raw = $this->jsonArrayInput($request, 'permissions');
        if ($raw === null) {
            throw TelegramApiException::badRequest("can't parse permissions");
        }
        $permissions = $this->normalizePermissions($raw);

        $this->db->table('chats')->where('id', $chat['id'])->update([
            'permissions' => json_encode($permissions, JSON_UNESCAPED_UNICODE),
        ]);

        $row = ['chat_id' => (int) $chat['id']];
        foreach ($permissions as $flag => $value) {
            $row[$flag] = $value ? 1 : 0;
        }
        $row = array_merge($row, $this->perm->legacyPermissionColumns($permissions));
        $this->db->table('chat_permissions')->upsert($row);

        return $this->ok($permissions);
    }

    /**
     * Normalize a ChatPermissions input into the full boolean flag map.
     * Provided flags keep their boolean value; missing flags default to false.
     *
     * @param array<string, mixed> $raw
     * @return array<string, bool>
     */
    private function normalizePermissions(array $raw): array
    {
        $out = [];
        foreach (array_keys(ChatPermissionService::defaultPermissions()) as $flag) {
            $value = $raw[$flag] ?? false;
            $out[$flag] = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }
        return $out;
    }
}
