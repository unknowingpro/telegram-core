<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — invite links, joining chats and join requests.
 */
class InviteController extends ClientApiController
{
    /** GET /api/chats/{id}/invite-links */
    public function index(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_invite_users', 'manage invite links');

        $rows = $this->db->table('invite_links')
            ->where('chat_id', $chat['id'])
            ->where('is_revoked', 0)
            ->orderBy('id', 'DESC')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->serializeLink($row);
        }
        return $this->ok($out);
    }

    /** POST /api/chats/{id}/invite-links */
    public function store(Request $request, string $id): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_invite_users', 'manage invite links');

        $name = $this->nameInput($request);
        $expireDate = $this->expireDateInput($request);
        $memberLimit = $this->memberLimitInput($request);
        $createsJoinRequest = $request->bool('creates_join_request', false);
        if ($createsJoinRequest && $memberLimit !== null) {
            throw TelegramApiException::badRequest("member_limit can't be specified if creates_join_request is true");
        }

        $linkId = $this->db->table('invite_links')->insert([
            'chat_id' => $chat['id'],
            'creator_id' => $this->userId($request),
            'invite_link' => $this->generateInviteLink(),
            'name' => $name,
            'expire_date' => $expireDate,
            'member_limit' => $memberLimit,
            'creates_join_request' => $createsJoinRequest ? 1 : 0,
            'is_primary' => 0,
            'is_revoked' => 0,
            'created_at' => now(),
        ]);
        $row = $this->db->table('invite_links')->where('id', $linkId)->first();
        return $this->ok($this->serializeLink($row));
    }

    /** POST|PATCH /api/chats/{id}/invite-links/{linkId} */
    public function update(Request $request, string $id, string $linkId): Response
    {
        $request->all();
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_invite_users', 'manage invite links');

        $row = $this->linkRow((int) $chat['id'], $this->routeInt($linkId, 'link id'));
        if ((int) $row['is_revoked'] === 1) {
            throw TelegramApiException::badRequest('invite link is revoked');
        }

        $updates = [];
        if ($request->has('name')) {
            $updates['name'] = $this->nameInput($request);
        }
        if ($request->has('expire_date')) {
            $updates['expire_date'] = $this->expireDateInput($request);
        }
        if ($request->has('member_limit')) {
            $updates['member_limit'] = $this->memberLimitInput($request);
        }
        if ($request->has('creates_join_request')) {
            $updates['creates_join_request'] = $request->bool('creates_join_request', false) ? 1 : 0;
        }

        $finalCreates = (int) ($updates['creates_join_request'] ?? $row['creates_join_request']);
        $finalLimit = array_key_exists('member_limit', $updates) ? $updates['member_limit'] : $row['member_limit'];
        if ($finalCreates === 1 && $finalLimit !== null) {
            throw TelegramApiException::badRequest("member_limit can't be specified if creates_join_request is true");
        }

        if ($updates !== []) {
            $this->db->table('invite_links')->where('id', $row['id'])->update($updates);
            $row = $this->db->table('invite_links')->where('id', $row['id'])->first();
        }
        return $this->ok($this->serializeLink($row));
    }

    /** DELETE /api/chats/{id}/invite-links/{linkId} */
    public function destroy(Request $request, string $id, string $linkId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_invite_users', 'manage invite links');

        $row = $this->linkRow((int) $chat['id'], $this->routeInt($linkId, 'link id'));
        if ((int) $row['is_revoked'] !== 1) {
            $this->db->table('invite_links')->where('id', $row['id'])->update(['is_revoked' => 1]);
        }
        return $this->ok(true);
    }

    /** POST /api/chats/join — body: invite_link OR username OR chat_id */
    public function join(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);

        $inviteRaw = $request->input('invite_link');
        $usernameRaw = $request->input('username');
        $chatIdRaw = $request->input('chat_id');
        $hasLink = is_string($inviteRaw) && trim($inviteRaw) !== '';
        $hasUsername = is_string($usernameRaw) && trim($usernameRaw) !== '';
        $hasChatId = $chatIdRaw !== null && $chatIdRaw !== '';
        if (!$hasLink && !$hasUsername && !$hasChatId) {
            throw TelegramApiException::badRequest('invite_link, username or chat_id is required');
        }

        $linkRow = null;
        if ($hasLink) {
            $link = trim((string) $inviteRaw);
            $linkRow = $this->db->table('invite_links')->where('invite_link', $link)->first();
            if (!$linkRow) {
                throw TelegramApiException::badRequest('invite link not found');
            }
            if ((int) $linkRow['is_revoked'] === 1) {
                throw TelegramApiException::badRequest('invite link is revoked');
            }
            if ($linkRow['expire_date'] !== null && (int) $linkRow['expire_date'] <= time()) {
                throw TelegramApiException::badRequest('invite link expired');
            }
            $chat = $this->chatRow((int) $linkRow['chat_id']);
            $chatId = (int) $chat['id'];
            if ($linkRow['member_limit'] !== null) {
                $active = $this->db->table('chat_members')
                    ->where('chat_id', $chatId)
                    ->where('is_sender_chat', 0)
                    ->whereIn('status', ['creator', 'administrator', 'member', 'restricted'])
                    ->count();
                if ($active >= (int) $linkRow['member_limit']) {
                    throw TelegramApiException::badRequest('invite link expired');
                }
            }
        } elseif ($hasUsername) {
            $username = ltrim(trim((string) $usernameRaw), '@');
            $chat = $this->db->rawFetch(
                'SELECT * FROM chats WHERE LOWER(username) = LOWER(?) LIMIT 1',
                [$username]
            );
            if (!$chat || $chat['type'] === 'private') {
                throw TelegramApiException::badRequest('chat not found');
            }
            $chatId = (int) $chat['id'];
        } else {
            if (!is_numeric($chatIdRaw)) {
                throw TelegramApiException::badRequest('invalid chat_id');
            }
            $chat = $this->chatRow((int) $chatIdRaw);
            if ($chat['type'] === 'private') {
                throw TelegramApiException::badRequest("can't join a private chat");
            }
            $chatId = (int) $chat['id'];
            // Joining by raw chat id is only allowed for public chats (or when already a member).
            $existingByChatId = $this->access->getMember($chatId, $uid);
            if (!($existingByChatId && $this->access->isActiveMember($existingByChatId))
                && trim((string) ($chat['username'] ?? '')) === '') {
                throw TelegramApiException::badRequest('chat is not public');
            }
        }

        if ($chat['type'] === 'private') {
            throw TelegramApiException::badRequest("can't join a private chat");
        }

        $existing = $this->access->getMember($chatId, $uid);
        if ($existing && $this->access->isActiveMember($existing)) {
            return $this->ok(['joined' => true, 'request_pending' => false, 'chat' => $this->ser->chatFullInfo($chat)]);
        }
        if ($existing && $existing['status'] === 'kicked') {
            throw TelegramApiException::badRequest('you are banned from this chat');
        }

        if ($linkRow !== null && (int) $linkRow['creates_join_request'] === 1) {
            $bioRaw = $request->input('bio');
            $bio = is_scalar($bioRaw) ? trim((string) $bioRaw) : '';
            if ($bio !== '' && mb_strlen($bio) > 255) {
                throw TelegramApiException::badRequest('bio is too long');
            }
            $previous = $this->db->table('chat_join_requests')
                ->where('chat_id', $chatId)
                ->where('user_id', $uid)
                ->first();
            $this->db->table('chat_join_requests')->upsert([
                'chat_id' => $chatId,
                'user_id' => $uid,
                'date' => time(),
                'bio' => $bio === '' ? null : $bio,
                'invite_link' => (string) $linkRow['invite_link'],
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ], ['date', 'bio', 'invite_link', 'status']);
            if (!$previous || $previous['status'] !== 'pending') {
                $this->db->table('invite_links')->where('id', $linkRow['id'])->increment('pending_join_request_count', 1);
            }
            $freshChat = $this->db->table('chats')->where('id', $chatId)->first();
            return $this->ok(['joined' => false, 'request_pending' => true, 'chat' => $this->ser->chatFullInfo($freshChat)]);
        }

        $this->access->addMember($chatId, $uid, 'member');
        $this->access->refreshMemberCount($chatId);
        $freshChat = $this->db->table('chats')->where('id', $chatId)->first();
        return $this->ok(['joined' => true, 'request_pending' => false, 'chat' => $this->ser->chatFullInfo($freshChat)]);
    }

    /** GET /api/chats/{id}/join-requests */
    public function joinRequests(Request $request, string $id): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_invite_users', 'manage join requests');

        $rows = $this->db->rawFetchAll(
            "SELECT * FROM chat_join_requests WHERE chat_id = ? AND status = 'pending' ORDER BY date ASC, id ASC",
            [$chat['id']]
        );
        $requests = [];
        foreach ($rows as $row) {
            $userRow = $this->ser->findUser((int) $row['user_id']);
            if (!$userRow) {
                continue;
            }
            $requests[] = [
                'user' => $this->ser->user($userRow),
                'user_id' => (int) $row['user_id'],
                'date' => (int) $row['date'],
                'bio' => $row['bio'] ?? null,
                'invite_link' => $row['invite_link'] ?? null,
            ];
        }
        return $this->ok(['count' => count($requests), 'requests' => $requests]);
    }

    /** POST /api/chats/{id}/join-requests/{userId}/approve */
    public function approve(Request $request, string $id, string $userId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_invite_users', 'manage join requests');
        $chatId = (int) $chat['id'];
        $targetId = $this->routeInt($userId, 'user id');

        $row = $this->pendingRequest($chatId, $targetId);
        $existing = $this->access->getMember($chatId, $targetId);
        if ($existing && $existing['status'] === 'kicked') {
            throw TelegramApiException::badRequest('user is banned from this chat');
        }
        if (!($existing && $this->access->isActiveMember($existing)) && !empty($row['invite_link'])) {
            $link = $this->db->table('invite_links')->where('invite_link', (string) $row['invite_link'])->first();
            if ($link && $link['member_limit'] !== null) {
                $active = $this->db->table('chat_members')
                    ->where('chat_id', $chatId)
                    ->where('is_sender_chat', 0)
                    ->whereIn('status', ['creator', 'administrator', 'member', 'restricted'])
                    ->count();
                if ($active >= (int) $link['member_limit']) {
                    throw TelegramApiException::badRequest('invite link expired');
                }
            }
        }

        $this->access->addMember($chatId, $targetId, 'member');
        $this->access->refreshMemberCount($chatId);
        $this->db->table('chat_join_requests')->where('id', $row['id'])->update([
            'status' => 'approved',
            'updated_at' => now(),
        ]);
        $this->decrementPendingLink($row['invite_link'] ?? null);
        return $this->ok(true);
    }

    /** POST /api/chats/{id}/join-requests/{userId}/decline */
    public function decline(Request $request, string $id, string $userId): Response
    {
        [$chat, $member] = $this->requireMember($request, $id);
        $this->requireRight($member, 'can_invite_users', 'manage join requests');
        $chatId = (int) $chat['id'];
        $targetId = $this->routeInt($userId, 'user id');

        $row = $this->pendingRequest($chatId, $targetId);
        $this->db->table('chat_join_requests')->where('id', $row['id'])->update([
            'status' => 'declined',
            'updated_at' => now(),
        ]);
        $this->decrementPendingLink($row['invite_link'] ?? null);
        return $this->ok(true);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function linkRow(int $chatId, int $linkId): array
    {
        $row = $this->db->table('invite_links')
            ->where('id', $linkId)
            ->where('chat_id', $chatId)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('invite link not found');
        }
        return $row;
    }

    private function serializeLink(array $row): array
    {
        $creator = $this->ser->findUser((int) $row['creator_id']);
        $link = $this->ser->chatInviteLink($row, $creator);
        // Client API exposes the DB id so links can be edited or revoked via {linkId}.
        $link['id'] = (int) $row['id'];
        return $link;
    }

    private function pendingRequest(int $chatId, int $userId): array
    {
        $row = $this->db->table('chat_join_requests')
            ->where('chat_id', $chatId)
            ->where('user_id', $userId)
            ->where('status', 'pending')
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('join request not found');
        }
        return $row;
    }

    private function decrementPendingLink(?string $inviteLink): void
    {
        $inviteLink = trim((string) $inviteLink);
        if ($inviteLink === '') {
            return;
        }
        $link = $this->db->table('invite_links')->where('invite_link', $inviteLink)->first();
        if (!$link) {
            return;
        }
        $current = (int) ($link['pending_join_request_count'] ?? 0);
        if ($current > 0) {
            $this->db->table('invite_links')->where('id', $link['id'])->update([
                'pending_join_request_count' => $current - 1,
            ]);
        }
    }

    /** Optional invite link name; returns null when absent/empty. */
    private function nameInput(Request $request): ?string
    {
        $raw = $request->input('name');
        if ($raw === null) {
            return null;
        }
        if (!is_scalar($raw)) {
            throw TelegramApiException::badRequest('invalid invite link name');
        }
        $name = trim((string) $raw);
        if (mb_strlen($name) > 32) {
            throw TelegramApiException::badRequest('invite link name is too long');
        }
        return $name === '' ? null : $name;
    }

    /** Optional expire date: 0/null/empty = none, past = 400. */
    private function expireDateInput(Request $request): ?int
    {
        $raw = $request->input('expire_date');
        if ($raw === null || $raw === '' || $raw === 0 || $raw === '0') {
            return null;
        }
        if (!is_numeric($raw)) {
            throw TelegramApiException::badRequest('invalid expire_date');
        }
        $expireDate = (int) $raw;
        if ($expireDate <= time()) {
            throw TelegramApiException::badRequest('invite link expire date is in the past');
        }
        return $expireDate;
    }

    /** Optional member limit: null/empty = none, otherwise 1..99999. */
    private function memberLimitInput(Request $request): ?int
    {
        $raw = $request->input('member_limit');
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_numeric($raw)) {
            throw TelegramApiException::badRequest('invalid member_limit');
        }
        $limit = (int) $raw;
        if ($limit < 1 || $limit > 99999) {
            throw TelegramApiException::badRequest('member_limit must be between 1 and 99999');
        }
        return $limit;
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
        throw new \RuntimeException('Unable to generate a unique invite link');
    }
}
