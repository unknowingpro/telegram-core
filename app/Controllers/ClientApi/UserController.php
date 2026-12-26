<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\ClientApi\ClientProfileService;
use App\Services\ClientApi\ClientStoryService;

/**
 * Client API — public user profiles, search and per-user lists.
 */
class UserController extends ClientApiController
{
    private ClientProfileService $profiles;

    public function __construct()
    {
        parent::__construct();
        $this->profiles = new ClientProfileService($this->db, $this->ser);
    }

    /** GET /api/users/{id} */
    public function show(Request $request, string $id): Response
    {
        $userId = $this->routeInt($id, 'user id');
        $user = $this->db->table('users')->where('id', $userId)->first();
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }
        return $this->ok($this->publicUser($user));
    }

    /** GET /api/users?username=alice */
    public function search(Request $request): Response
    {
        $username = ltrim(trim((string) $request->input('username', '')), '@');
        if ($username === '') {
            throw TelegramApiException::badRequest('username is required');
        }
        $user = $this->db->table('users')->where('username', $username)->first();
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }
        return $this->ok($this->publicUser($user));
    }

    /** GET /api/users/search?q= */
    public function searchAll(Request $request): Response
    {
        $uid = $this->userId($request);
        $q = trim((string) $request->input('q', ''));
        if ($q === '') {
            throw TelegramApiException::badRequest('query is required');
        }
        $like = '%' . $this->escapeLike($q) . '%';
        $rows = $this->db->rawFetchAll(
            "SELECT * FROM users
             WHERE id <> ?
               AND (username LIKE ? OR first_name LIKE ? OR CONCAT(first_name, ' ', COALESCE(last_name, '')) LIKE ?)
             ORDER BY id ASC LIMIT 20",
            [$uid, $like, $like, $like]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->publicUser($row);
        }
        return $this->ok($out);
    }

    /** GET /api/users/{id}/full */
    public function full(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $targetId = $this->routeInt($id, 'user id');
        $user = $this->db->table('users')->where('id', $targetId)->first();
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }

        $contact = $this->profiles->contactRow($uid, $targetId);
        $phone = null;
        if ($targetId === $uid) {
            $phone = $user['phone'] ?? null;
        } elseif ($contact && (int) ($contact['share_phone'] ?? 0) === 1) {
            $phone = $user['phone'] ?? null;
        }

        $out = $this->publicUser($user);
        $out['phone'] = $phone;
        $out['is_contact'] = $contact !== null;
        $out['is_blocked'] = $this->profiles->isBlocked($uid, $targetId);
        $out['common_chats_count'] = $this->profiles->commonChatsCount($uid, $targetId);
        $out['photos_count'] = $this->db->table('profile_photos')->where('user_id', $targetId)->count();
        $out['gifts_count'] = $this->db->table('user_gifts')
            ->where('owner_user_id', $targetId)
            ->whereNull('owner_chat_id')
            ->count();
        $out['stories_count'] = $this->db->table('stories')
            ->where('chat_id', $targetId)
            ->where('is_deleted', 0)
            ->where('expire_date', '>', time())
            ->count();
        return $this->ok($out);
    }

    /** GET /api/users/{id}/photos */
    public function photos(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $targetId = $this->routeInt($id, 'user id');
        $target = $this->db->table('users')->where('id', $targetId)->first();
        if (!$target) {
            throw TelegramApiException::badRequest('user not found');
        }
        if ($targetId !== $uid) {
            $settings = $this->db->table('user_settings')->where('user_id', $targetId)->first();
            $privacy = $settings ? json_decode_array($settings['privacy'] ?? null, []) : [];
            $profilePhoto = is_string($privacy['profile_photo'] ?? null) ? $privacy['profile_photo'] : 'everybody';
            if ($profilePhoto === 'nobody') {
                throw TelegramApiException::forbidden('profile photo is hidden');
            }
            if ($profilePhoto === 'contacts' && !$this->profiles->contactRow($uid, $targetId)) {
                throw TelegramApiException::forbidden('profile photo is hidden');
            }
        }
        return $this->ok($this->profiles->profilePhotos($targetId));
    }

    /** GET /api/users/{id}/gifts */
    public function gifts(Request $request, string $id): Response
    {
        $targetId = $this->routeInt($id, 'user id');
        if (!$this->profiles->findUser($targetId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));
        $offset = max(0, (int) $request->input('offset', 0));

        $total = $this->db->table('user_gifts')
            ->where('owner_user_id', $targetId)
            ->whereNull('owner_chat_id')
            ->count();
        $rows = $this->db->table('user_gifts')
            ->where('owner_user_id', $targetId)
            ->whereNull('owner_chat_id')
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->offset($offset)
            ->get();
        $gifts = [];
        foreach ($rows as $row) {
            $gifts[] = $this->ser->ownedGift($row);
        }
        return $this->ok(['gifts' => $gifts, 'total_count' => $total]);
    }

    /** GET /api/users/{id}/stories */
    public function stories(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $targetId = $this->routeInt($id, 'user id');
        if (!$this->profiles->findUser($targetId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        $rows = $this->db->table('stories')
            ->where('chat_id', $targetId)
            ->where('is_deleted', 0)
            ->where('expire_date', '>', time())
            ->orderBy('story_id', 'DESC')
            ->get();

        $out = [];
        if (class_exists(ClientStoryService::class)) {
            $stories = new ClientStoryService($this->db, $this->ser);
            foreach ($rows as $row) {
                $out[] = $stories->serialize($row, $uid);
            }
        } else {
            foreach ($rows as $row) {
                $out[] = $this->fallbackStory($row, $uid);
            }
        }
        return $this->ok($out);
    }

    /** GET /api/users/{id}/common-chats */
    public function commonChats(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $targetId = $this->routeInt($id, 'user id');
        if (!$this->profiles->findUser($targetId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        return $this->ok($this->profiles->commonChats($uid, $targetId));
    }

    private function publicUser(array $user): array
    {
        $out = $this->ser->user($user) ?? [];
        $out['bio'] = $user['bio'] ?? null;
        $out['is_verified'] = (bool) ($user['is_verified'] ?? false);
        $out['last_seen_at'] = !empty($user['last_seen_at']) ? strtotime((string) $user['last_seen_at']) : null;
        return $out;
    }

    /**
     * Minimal story object used only while ClientStoryService is not present.
     */
    private function fallbackStory(array $row, int $viewerId): array
    {
        $id = (int) $row['id'];
        return [
            'id' => $id,
            'story_id' => (int) ($row['story_id'] ?? 0),
            'chat_id' => (int) ($row['chat_id'] ?? 0),
            'content' => json_decode_array($row['content'] ?? null, []) ?: null,
            'caption' => $row['caption'] ?? null,
            'caption_entities' => json_decode_array($row['caption_entities'] ?? null, []) ?: null,
            'active_period' => ($row['active_period'] ?? null) !== null ? (int) $row['active_period'] : null,
            'areas' => json_decode_array($row['areas'] ?? null, []) ?: null,
            'date' => ($row['date'] ?? null) !== null ? (int) $row['date'] : null,
            'expire_date' => ($row['expire_date'] ?? null) !== null ? (int) $row['expire_date'] : null,
            'posted_at' => ($row['posted_at'] ?? null) !== null ? (int) $row['posted_at'] : null,
            'edited_at' => ($row['edited_at'] ?? null) !== null ? (int) $row['edited_at'] : null,
            'is_edited' => ($row['edited_at'] ?? null) !== null,
            'views_count' => $this->db->table('story_views')->where('story_db_id', $id)->count(),
            'is_viewed' => $this->db->table('story_views')
                ->where('story_db_id', $id)
                ->where('viewer_user_id', $viewerId)
                ->exists(),
        ];
    }

    private function escapeLike(string $q): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    }
}
