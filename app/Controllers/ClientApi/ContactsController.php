<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\ClientApi\ClientProfileService;

/**
 * Client API — contacts, blocks, close friends and common chats.
 * Every `{id}` segment in this controller is a target user id.
 */
class ContactsController extends ClientApiController
{
    private ClientProfileService $profiles;

    public function __construct()
    {
        parent::__construct();
        $this->profiles = new ClientProfileService($this->db, $this->ser);
    }

    /** GET /api/contacts?limit=&offset=&q= */
    public function index(Request $request): Response
    {
        $uid = $this->userId($request);
        $q = trim((string) $request->input('q', ''));
        $limit = (int) $request->input('limit', 100);
        $limit = max(1, min(500, $limit));
        $offset = max(0, (int) $request->input('offset', 0));

        $where = 'c.user_id = ?';
        $params = [$uid];
        if ($q !== '') {
            $like = '%' . $this->escapeLike($q) . '%';
            $where .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR u.username LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like);
        }

        $countRow = $this->db->rawFetch(
            "SELECT COUNT(*) AS n FROM contacts c JOIN users u ON u.id = c.contact_user_id WHERE {$where}",
            $params
        );
        $total = (int) ($countRow['n'] ?? 0);
        $rows = $this->db->rawFetchAll(
            "SELECT c.* FROM contacts c JOIN users u ON u.id = c.contact_user_id
             WHERE {$where} ORDER BY c.first_name ASC, c.id ASC LIMIT {$limit} OFFSET {$offset}",
            $params
        );

        $contacts = [];
        foreach ($rows as $row) {
            $contacts[] = $this->profiles->contactPayload($row);
        }
        return $this->ok(['contacts' => $contacts, 'total_count' => $total]);
    }

    /** POST /api/contacts */
    public function store(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);

        $hasUserId = $this->hasNonEmpty($request, 'user_id');
        $hasUsername = $this->hasNonEmpty($request, 'username');
        $hasPhone = $this->hasNonEmpty($request, 'phone');
        if (!$hasUserId && !$hasUsername && !$hasPhone) {
            throw TelegramApiException::badRequest('user_id, username or phone is required');
        }

        $target = $this->resolveTargetUser($request, $uid);
        if (!$target) {
            throw TelegramApiException::badRequest('user not found');
        }
        $targetId = (int) $target['id'];
        if ($targetId === $uid) {
            throw TelegramApiException::badRequest("can't add yourself");
        }
        if ($this->profiles->contactRow($uid, $targetId)) {
            throw TelegramApiException::badRequest('contact already exists');
        }

        $first = (string) ($target['first_name'] ?? '');
        if ($request->has('first_name')) {
            $first = trim((string) $request->input('first_name'));
            if (mb_strlen($first) > 128) {
                throw TelegramApiException::badRequest('first_name is too long');
            }
            if ($first === '') {
                $first = (string) ($target['first_name'] ?? '');
            }
        }

        $last = ($target['last_name'] ?? null) !== null && $target['last_name'] !== '' ? (string) $target['last_name'] : null;
        if ($request->has('last_name')) {
            $lastRaw = trim((string) $request->input('last_name'));
            if (mb_strlen($lastRaw) > 128) {
                throw TelegramApiException::badRequest('last_name is too long');
            }
            $last = $lastRaw === '' ? null : $lastRaw;
        }

        $note = null;
        if ($request->has('note')) {
            $noteRaw = trim((string) $request->input('note'));
            if (mb_strlen($noteRaw) > 255) {
                throw TelegramApiException::badRequest('note is too long');
            }
            $note = $noteRaw === '' ? null : $noteRaw;
        }

        $row = [
            'user_id' => $uid,
            'contact_user_id' => $targetId,
            'first_name' => mb_substr($first, 0, 128),
            'last_name' => $last,
            'note' => $note,
            'is_close_friend' => $request->bool('is_close_friend', false) ? 1 : 0,
            'share_phone' => $request->bool('share_phone', false) ? 1 : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $id = $this->db->table('contacts')->insert($row);
        $fresh = $this->db->table('contacts')->where('id', $id)->first();
        return $this->ok($this->profiles->contactPayload($fresh, $target));
    }

    /** POST /api/contacts/import */
    public function import(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $items = $this->jsonArrayInput($request, 'contacts');
        if ($items === null || count($items) < 1 || count($items) > 500) {
            throw TelegramApiException::badRequest('contacts must be an array of 1-500 items');
        }

        $imported = 0;
        $skipped = 0;
        $contacts = [];
        $seen = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                $skipped++;
                continue;
            }
            $target = $this->resolveTargetUserArray($item, $uid);
            if (!$target) {
                $skipped++;
                continue;
            }
            $targetId = (int) $target['id'];
            if ($targetId === $uid || isset($seen[$targetId]) || $this->profiles->contactRow($uid, $targetId)) {
                $skipped++;
                continue;
            }

            $first = trim((string) ($item['first_name'] ?? ''));
            if ($first === '') {
                $first = (string) ($target['first_name'] ?? '');
            }
            if (mb_strlen($first) > 128) {
                $skipped++;
                continue;
            }
            $last = null;
            if (array_key_exists('last_name', $item) && $item['last_name'] !== null) {
                $lastRaw = trim((string) $item['last_name']);
                if (mb_strlen($lastRaw) > 128) {
                    $skipped++;
                    continue;
                }
                $last = $lastRaw === '' ? null : $lastRaw;
            }
            $note = null;
            if (array_key_exists('note', $item) && $item['note'] !== null) {
                $noteRaw = trim((string) $item['note']);
                if (mb_strlen($noteRaw) > 255) {
                    $skipped++;
                    continue;
                }
                $note = $noteRaw === '' ? null : $noteRaw;
            }

            try {
                $id = $this->db->table('contacts')->insert([
                    'user_id' => $uid,
                    'contact_user_id' => $targetId,
                    'first_name' => mb_substr($first, 0, 128),
                    'last_name' => $last,
                    'note' => $note,
                    'is_close_friend' => 0,
                    'share_phone' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (\Throwable) {
                $skipped++;
                continue;
            }
            $seen[$targetId] = true;
            $imported++;
            $fresh = $this->db->table('contacts')->where('id', $id)->first();
            if ($fresh) {
                $contacts[] = $this->profiles->contactPayload($fresh, $target);
            }
        }

        return $this->ok(['imported' => $imported, 'skipped' => $skipped, 'contacts' => $contacts]);
    }

    /** GET /api/contacts/search?q= */
    public function search(Request $request): Response
    {
        $uid = $this->userId($request);
        $q = trim((string) $request->input('q', ''));
        if ($q === '') {
            throw TelegramApiException::badRequest('query is required');
        }
        $like = '%' . $this->escapeLike($q) . '%';
        $rows = $this->db->rawFetchAll(
            "SELECT c.* FROM contacts c JOIN users u ON u.id = c.contact_user_id
             WHERE c.user_id = ?
               AND (c.first_name LIKE ? OR c.last_name LIKE ? OR u.username LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?)
             ORDER BY c.first_name ASC, c.id ASC LIMIT 50",
            [$uid, $like, $like, $like, $like, $like]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->profiles->contactPayload($row);
        }
        return $this->ok($out);
    }

    /** GET /api/contacts/blocked */
    public function blocked(Request $request): Response
    {
        $uid = $this->userId($request);
        $rows = $this->db->table('user_blocks')->where('user_id', $uid)->orderBy('id', 'DESC')->get();
        $users = [];
        foreach ($rows as $row) {
            $user = $this->profiles->findUser((int) $row['blocked_user_id']);
            if (!$user) {
                continue;
            }
            $serialized = $this->ser->user($user);
            if ($serialized !== null) {
                $users[] = $serialized;
            }
        }
        return $this->ok(['users' => $users, 'total_count' => count($users)]);
    }

    /** GET /api/contacts/close-friends */
    public function closeFriends(Request $request): Response
    {
        $uid = $this->userId($request);
        $rows = $this->db->table('contacts')
            ->where('user_id', $uid)
            ->where('is_close_friend', 1)
            ->orderBy('first_name', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->profiles->contactPayload($row);
        }
        return $this->ok($out);
    }

    /** GET /api/contacts/{id} */
    public function show(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $contact = $this->requireContact($uid, $this->routeInt($id, 'user id'));
        return $this->ok($this->profiles->contactPayload($contact));
    }

    /** POST|PATCH /api/contacts/{id} */
    public function update(Request $request, string $id): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $contact = $this->requireContact($uid, $this->routeInt($id, 'user id'));

        $updates = [];
        if ($request->has('first_name')) {
            $first = trim((string) $request->input('first_name'));
            if (mb_strlen($first) > 128) {
                throw TelegramApiException::badRequest('first_name is too long');
            }
            $updates['first_name'] = $first;
        }
        if ($request->has('last_name')) {
            $last = trim((string) $request->input('last_name'));
            if (mb_strlen($last) > 128) {
                throw TelegramApiException::badRequest('last_name is too long');
            }
            $updates['last_name'] = $last === '' ? null : $last;
        }
        if ($request->has('note')) {
            $note = trim((string) $request->input('note'));
            if (mb_strlen($note) > 255) {
                throw TelegramApiException::badRequest('note is too long');
            }
            $updates['note'] = $note === '' ? null : $note;
        }
        if ($request->has('is_close_friend')) {
            $updates['is_close_friend'] = $request->bool('is_close_friend', false) ? 1 : 0;
        }
        if ($request->has('share_phone')) {
            $updates['share_phone'] = $request->bool('share_phone', false) ? 1 : 0;
        }
        if ($updates === []) {
            throw TelegramApiException::badRequest('no fields to update');
        }
        $updates['updated_at'] = now();
        $this->db->table('contacts')->where('id', $contact['id'])->update($updates);
        $fresh = $this->db->table('contacts')->where('id', $contact['id'])->first();
        return $this->ok($this->profiles->contactPayload($fresh));
    }

    /** DELETE /api/contacts/{id} */
    public function destroy(Request $request, string $id): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $contact = $this->requireContact($uid, $this->routeInt($id, 'user id'));
        $this->db->table('contacts')->where('id', $contact['id'])->delete();
        return $this->ok(true);
    }

    /** POST /api/contacts/{id}/block */
    public function block(Request $request, string $id): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $targetId = $this->routeInt($id, 'user id');
        if ($targetId === $uid) {
            throw TelegramApiException::badRequest("can't block yourself");
        }
        if (!$this->profiles->findUser($targetId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        $this->db->raw(
            'INSERT IGNORE INTO user_blocks (user_id, blocked_user_id, created_at) VALUES (?, ?, ?)',
            [$uid, $targetId, now()]
        );
        return $this->ok(true);
    }

    /** DELETE /api/contacts/{id}/block */
    public function unblock(Request $request, string $id): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $targetId = $this->routeInt($id, 'user id');
        $this->db->table('user_blocks')
            ->where('user_id', $uid)
            ->where('blocked_user_id', $targetId)
            ->delete();
        return $this->ok(true);
    }

    /** POST /api/contacts/{id}/close-friend */
    public function addCloseFriend(Request $request, string $id): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $contact = $this->requireContact($uid, $this->routeInt($id, 'user id'));
        $this->db->table('contacts')->where('id', $contact['id'])->update([
            'is_close_friend' => 1,
            'updated_at' => now(),
        ]);
        $fresh = $this->db->table('contacts')->where('id', $contact['id'])->first();
        return $this->ok($this->profiles->contactPayload($fresh));
    }

    /** DELETE /api/contacts/{id}/close-friend */
    public function removeCloseFriend(Request $request, string $id): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $contact = $this->requireContact($uid, $this->routeInt($id, 'user id'));
        $this->db->table('contacts')->where('id', $contact['id'])->update([
            'is_close_friend' => 0,
            'updated_at' => now(),
        ]);
        $fresh = $this->db->table('contacts')->where('id', $contact['id'])->first();
        return $this->ok($this->profiles->contactPayload($fresh));
    }

    /** GET /api/contacts/{id}/common-chats */
    public function commonChats(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $targetId = $this->routeInt($id, 'user id');
        if (!$this->profiles->findUser($targetId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        return $this->ok($this->profiles->commonChats($uid, $targetId));
    }

    private function requireContact(int $uid, int $contactUserId): array
    {
        $contact = $this->profiles->contactRow($uid, $contactUserId);
        if (!$contact) {
            throw TelegramApiException::badRequest('contact not found');
        }
        return $contact;
    }

    private function hasNonEmpty(Request $request, string $key): bool
    {
        if (!$request->has($key)) {
            return false;
        }
        $value = $request->input($key);
        if (is_string($value)) {
            return trim($value) !== '';
        }
        return $value !== null;
    }

    /** Resolve the target user from POST /api/contacts body (user_id, username or phone). */
    private function resolveTargetUser(Request $request, int $uid): ?array
    {
        $userIdRaw = $request->input('user_id');
        $usernameRaw = $request->input('username');
        $phoneRaw = $request->input('phone');

        if ($userIdRaw !== null && $userIdRaw !== '') {
            if (!is_numeric($userIdRaw)) {
                throw TelegramApiException::badRequest('invalid user_id');
            }
            return $this->profiles->findUser((int) $userIdRaw);
        }
        if (is_string($usernameRaw) && trim($usernameRaw) !== '') {
            return $this->client->findUserByUsername($usernameRaw);
        }
        if (is_string($phoneRaw) && trim($phoneRaw) !== '') {
            return $this->findUserByPhone(trim($phoneRaw), $uid);
        }
        return null;
    }

    /**
     * Resolve the target user from one import item array.
     *
     * @param array<string, mixed> $item
     */
    private function resolveTargetUserArray(array $item, int $uid): ?array
    {
        $userIdRaw = $item['user_id'] ?? null;
        $usernameRaw = $item['username'] ?? null;
        $phoneRaw = $item['phone'] ?? null;

        if ($userIdRaw !== null && $userIdRaw !== '') {
            if (!is_numeric($userIdRaw)) {
                return null;
            }
            return $this->profiles->findUser((int) $userIdRaw);
        }
        if (is_string($usernameRaw) && trim($usernameRaw) !== '') {
            return $this->client->findUserByUsername($usernameRaw);
        }
        if (is_string($phoneRaw) && trim($phoneRaw) !== '') {
            return $this->findUserByPhone(trim($phoneRaw), $uid);
        }
        return null;
    }

    /** Phone lookup respects the target user's phone_number privacy setting. */
    private function findUserByPhone(string $phone, int $uid): ?array
    {
        $user = $this->db->table('users')->where('phone', $phone)->first();
        if (!$user) {
            return null;
        }
        if (!$this->profiles->privacyAllows((int) $user['id'], $uid, 'phone_number')) {
            return null;
        }
        return $user;
    }

    private function escapeLike(string $q): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    }
}
