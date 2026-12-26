<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\MediaAccessService;
use App\Services\ClientApi\ClientProfileService;
use App\Services\FileService;

/**
 * Client API — the authenticated user's own profile, settings, stars, gifts and emoji status.
 */
class MeController extends ClientApiController
{
    private const PRIVACY_VALUES = ['everybody', 'contacts', 'nobody'];

    /** GET /api/me */
    public function show(Request $request): Response
    {
        $uid = $this->userId($request);
        $user = $this->db->table('users')->where('id', $uid)->first();
        if (!$user) {
            throw TelegramApiException::unauthorized();
        }
        return $this->ok($this->profile($user));
    }

    /** POST|PATCH /api/me/update */
    public function update(Request $request): Response
    {
        $request->all(); // surface malformed JSON body as 400
        $uid = $this->userId($request);
        $user = $this->db->table('users')->where('id', $uid)->first();
        if (!$user) {
            throw TelegramApiException::unauthorized();
        }

        $updates = [];

        if ($request->has('first_name')) {
            $first = trim((string) $request->input('first_name'));
            if ($first === '' || mb_strlen($first) > 64) {
                throw TelegramApiException::badRequest('first_name must be 1-64 characters');
            }
            $updates['first_name'] = $first;
        }

        if ($request->has('last_name')) {
            $last = trim((string) $request->input('last_name'));
            if (mb_strlen($last) > 64) {
                throw TelegramApiException::badRequest('last_name must be at most 64 characters');
            }
            $updates['last_name'] = $last === '' ? null : $last;
        }

        if ($request->has('username')) {
            $username = ltrim(trim((string) $request->input('username')), '@');
            if ($username === '') {
                $updates['username'] = null;
            } else {
                if (preg_match('/^[A-Za-z][A-Za-z0-9_]{2,31}$/', $username) !== 1) {
                    throw TelegramApiException::badRequest('invalid username');
                }
                $taken = $this->db->table('users')
                    ->where('username', $username)
                    ->where('id', '<>', $uid)
                    ->first();
                $takenChat = $this->db->rawFetch(
                    'SELECT id FROM chats WHERE LOWER(username) = LOWER(?) LIMIT 1',
                    [$username]
                );
                if ($taken || $takenChat) {
                    throw TelegramApiException::badRequest('username is already taken');
                }
                $updates['username'] = $username;
            }
        }

        if ($request->has('bio')) {
            $bio = trim((string) $request->input('bio'));
            if (mb_strlen($bio) > 255) {
                throw TelegramApiException::badRequest('bio must be at most 255 characters');
            }
            $updates['bio'] = $bio === '' ? null : $bio;
        }

        if ($updates === []) {
            throw TelegramApiException::badRequest('no fields to update');
        }

        $updates['updated_at'] = now();
        $this->db->table('users')->where('id', $uid)->update($updates);

        $fresh = $this->db->table('users')->where('id', $uid)->first();
        return $this->ok($this->profile($fresh));
    }

    /** GET /api/me/username/available?username= */
    public function usernameAvailable(Request $request): Response
    {
        $raw = $request->input('username', '');
        if (!is_string($raw)) {
            throw TelegramApiException::badRequest('invalid username');
        }
        $username = ltrim(trim($raw), '@');
        if ($username === '' || preg_match('/^[A-Za-z][A-Za-z0-9_]{2,31}$/', $username) !== 1) {
            throw TelegramApiException::badRequest('invalid username');
        }
        $takenUser = $this->db->rawFetch('SELECT id FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1', [$username]);
        $takenChat = $this->db->rawFetch('SELECT id FROM chats WHERE LOWER(username) = LOWER(?) LIMIT 1', [$username]);
        return $this->ok([
            'username' => $username,
            'available' => $takenUser === null && $takenChat === null,
        ]);
    }

    /** POST /api/me/photo — multipart photo/file or file_id (image only). */
    public function setPhoto(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $files = new FileService();

        $file = null;
        foreach (['photo', 'file'] as $field) {
            $candidate = $request->file($field);
            if ($candidate !== null && (int) ($candidate['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $file = $candidate;
                break;
            }
        }

        if ($file !== null) {
            $mime = $files->inspectUpload($file);
            if (!str_starts_with(strtolower($mime), 'image/') || strtolower($mime) === 'image/svg+xml') {
                throw TelegramApiException::badRequest('wrong file type for photo');
            }
            $stored = $files->storeUpload($file, $uid, 'photo_');
            $media = $files->findByFileId((string) $stored['file_id']);
            if (!$media) {
                throw TelegramApiException::badRequest('failed to upload file');
            }
        } else {
            $raw = $request->input('file_id');
            if (!is_string($raw) || trim($raw) === '') {
                throw TelegramApiException::badRequest('file is required');
            }
            $media = $files->findByFileId(trim($raw));
            if (!$media) {
                throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
            }
            $mime = strtolower((string) ($media['mime_type'] ?? ''));
            if (!str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
                throw TelegramApiException::badRequest('wrong file type for photo');
            }
            $uploaderId = (int) ($media['user_id'] ?? 0);
            $access = new MediaAccessService($this->db);
            if ($uploaderId !== $uid && !$access->canUserAccessMedia($media, $uid)) {
                throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
            }
        }

        $fileId = (string) $media['file_id'];
        $this->db->table('users')->where('id', $uid)->update([
            'avatar_file_id' => $fileId,
            'updated_at' => now(),
        ]);

        $existing = $this->db->table('profile_photos')
            ->where('user_id', $uid)
            ->where('file_id', $fileId)
            ->first();
        if (!$existing) {
            $posRow = $this->db->rawFetch(
                'SELECT COALESCE(MAX(position), 0) + 1 AS p FROM profile_photos WHERE user_id = ?',
                [$uid]
            );
            $this->db->table('profile_photos')->insert([
                'user_id' => $uid,
                'file_id' => $fileId,
                'file_unique_id' => (string) $media['file_unique_id'],
                'width' => (int) ($media['width'] ?? 0),
                'height' => (int) ($media['height'] ?? 0),
                'file_size' => (int) ($media['file_size'] ?? 0),
                'position' => (int) ($posRow['p'] ?? 1),
                'created_at' => now(),
            ]);
        }

        return $this->ok([
            'file_id' => $fileId,
            'file_unique_id' => (string) $media['file_unique_id'],
            'width' => (int) ($media['width'] ?? 0),
            'height' => (int) ($media['height'] ?? 0),
            'file_size' => (int) ($media['file_size'] ?? 0),
        ]);
    }

    /** DELETE /api/me/photo */
    public function deletePhoto(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $this->db->table('users')->where('id', $uid)->update([
            'avatar_file_id' => null,
            'updated_at' => now(),
        ]);
        $this->db->table('profile_photos')->where('user_id', $uid)->delete();
        return $this->ok(true);
    }

    /** GET /api/me/photos */
    public function photos(Request $request): Response
    {
        $uid = $this->userId($request);
        $profiles = new ClientProfileService($this->db, $this->ser);
        return $this->ok($profiles->profilePhotos($uid));
    }

    /** GET /api/me/settings */
    public function settings(Request $request): Response
    {
        return $this->ok($this->currentSettings($this->userId($request)));
    }

    /** POST|PATCH /api/me/settings */
    public function updateSettings(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $privacyInput = $this->jsonArrayInput($request, 'privacy');
        $notificationsInput = $this->jsonArrayInput($request, 'notifications');

        $current = $this->currentSettings($uid);
        $recognized = false;

        if ($privacyInput !== null) {
            foreach ($current['privacy'] as $key => $old) {
                if (!array_key_exists($key, $privacyInput)) {
                    continue;
                }
                $value = $privacyInput[$key];
                if (!is_string($value) || !in_array($value, self::PRIVACY_VALUES, true)) {
                    throw TelegramApiException::badRequest("invalid privacy value for {$key}");
                }
                $current['privacy'][$key] = $value;
                $recognized = true;
            }
        }

        if ($notificationsInput !== null) {
            foreach ($current['notifications'] as $key => $old) {
                if (!array_key_exists($key, $notificationsInput)) {
                    continue;
                }
                $parsed = $this->boolOrNull($notificationsInput[$key]);
                if ($parsed === null) {
                    throw TelegramApiException::badRequest("invalid notification value for {$key}");
                }
                $current['notifications'][$key] = $parsed;
                $recognized = true;
            }
        }

        if (!$recognized) {
            throw TelegramApiException::badRequest('no fields to update');
        }

        $this->db->table('user_settings')->upsert([
            'user_id' => $uid,
            'privacy' => json_encode($current['privacy'], JSON_UNESCAPED_UNICODE),
            'notifications' => json_encode($current['notifications'], JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ], ['privacy', 'notifications', 'updated_at']);

        return $this->ok($current);
    }

    /** GET /api/me/star-balance */
    public function starBalance(Request $request): Response
    {
        $user = $this->currentUserRow($this->userId($request));
        return $this->ok(['amount' => (int) ($user['star_balance'] ?? 0)]);
    }

    /** GET /api/me/star-transactions?limit=&offset= */
    public function starTransactions(Request $request): Response
    {
        $uid = $this->userId($request);
        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));
        $offset = max(0, (int) $request->input('offset', 0));

        $total = $this->db->table('star_transactions')->where('user_id', $uid)->count();
        $rows = $this->db->table('star_transactions')
            ->where('user_id', $uid)
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->offset($offset)
            ->get();

        $transactions = [];
        foreach ($rows as $row) {
            $payload = json_decode_array($row['payload'] ?? null, []);
            $transactions[] = [
                'id' => (int) $row['id'],
                'amount' => (int) ($row['amount'] ?? 0),
                'type' => (string) ($row['type'] ?? ''),
                'source' => $row['source'] ?? null,
                'receiver_id' => ($row['receiver_id'] ?? null) !== null ? (int) $row['receiver_id'] : null,
                'description' => $row['description'] ?? null,
                'invoice_id' => ($row['invoice_id'] ?? null) !== null ? (int) $row['invoice_id'] : null,
                'date' => !empty($row['created_at']) ? strtotime((string) $row['created_at']) : null,
                'payload' => $payload === [] ? null : $payload,
            ];
        }
        return $this->ok(['transactions' => $transactions, 'total_count' => $total]);
    }

    /** GET /api/me/gifts?limit=&offset= */
    public function gifts(Request $request): Response
    {
        $uid = $this->userId($request);
        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));
        $offset = max(0, (int) $request->input('offset', 0));

        $total = $this->db->table('user_gifts')
            ->where('owner_user_id', $uid)
            ->whereNull('owner_chat_id')
            ->count();
        $rows = $this->db->table('user_gifts')
            ->where('owner_user_id', $uid)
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

    /** GET /api/me/emoji-status */
    public function emojiStatus(Request $request): Response
    {
        $user = $this->currentUserRow($this->userId($request));
        return $this->ok($this->emojiStatusPayload($user));
    }

    /** POST /api/me/emoji-status */
    public function setEmojiStatus(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $raw = $request->input('custom_emoji_id');
        if (!is_string($raw) || trim($raw) === '') {
            throw TelegramApiException::badRequest('custom_emoji_id is required');
        }
        $emojiId = trim($raw);
        if (mb_strlen($emojiId) > 64) {
            throw TelegramApiException::badRequest('custom_emoji_id is too long');
        }

        $expiration = null;
        $expRaw = $request->input('expiration_date');
        if ($expRaw !== null && $expRaw !== '') {
            if (!is_numeric($expRaw)) {
                throw TelegramApiException::badRequest('invalid expiration_date');
            }
            $exp = (int) $expRaw;
            if ($exp !== 0) {
                if ($exp <= time()) {
                    throw TelegramApiException::badRequest('expiration_date must be in the future');
                }
                $expiration = $exp;
            }
        }

        $this->db->table('users')->where('id', $uid)->update([
            'emoji_status_custom_emoji_id' => $emojiId,
            'emoji_status_expiration_date' => $expiration,
            'updated_at' => now(),
        ]);
        return $this->ok($this->emojiStatusPayload($this->currentUserRow($uid)));
    }

    /** DELETE /api/me/emoji-status */
    public function deleteEmojiStatus(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $this->db->table('users')->where('id', $uid)->update([
            'emoji_status_custom_emoji_id' => null,
            'emoji_status_expiration_date' => null,
            'updated_at' => now(),
        ]);
        return $this->ok(['custom_emoji_id' => null, 'expiration_date' => null]);
    }

    private function profile(array $user): array
    {
        $out = $this->ser->user($user) ?? [];
        $out['bio'] = $user['bio'] ?? null;
        $out['phone'] = $user['phone'] ?? null;
        $out['star_balance'] = (int) ($user['star_balance'] ?? 0);
        $out['has_photo'] = !empty($user['avatar_file_id']);
        $out['is_verified'] = (bool) ($user['is_verified'] ?? false);
        $out['created_at'] = !empty($user['created_at']) ? strtotime((string) $user['created_at']) : null;
        return $out;
    }

    private function currentUserRow(int $uid): array
    {
        $user = $this->db->table('users')->where('id', $uid)->first();
        if (!$user) {
            throw TelegramApiException::unauthorized();
        }
        return $user;
    }

    /** @return array{custom_emoji_id: ?string, expiration_date: ?int} */
    private function emojiStatusPayload(array $user): array
    {
        $emoji = $user['emoji_status_custom_emoji_id'] ?? null;
        $exp = $user['emoji_status_expiration_date'] ?? null;
        return [
            'custom_emoji_id' => $emoji !== null && $emoji !== '' ? (string) $emoji : null,
            'expiration_date' => $exp !== null ? (int) $exp : null,
        ];
    }

    /** @return array<string, string> */
    private function defaultPrivacy(): array
    {
        return [
            'last_seen' => 'everybody',
            'profile_photo' => 'everybody',
            'stories' => 'everybody',
            'calls' => 'everybody',
            'voice_messages' => 'everybody',
            'bio' => 'everybody',
            'gifts' => 'everybody',
            'phone_number' => 'nobody',
        ];
    }

    /** @return array<string, bool> */
    private function defaultNotifications(): array
    {
        return [
            'private_chats' => true,
            'groups' => true,
            'channels' => true,
            'stories' => true,
            'calls' => true,
            'previews' => true,
            'sound' => true,
        ];
    }

    /** @return array{privacy: array<string, string>, notifications: array<string, bool>} */
    private function currentSettings(int $uid): array
    {
        $privacy = $this->defaultPrivacy();
        $notifications = $this->defaultNotifications();
        $row = $this->db->table('user_settings')->where('user_id', $uid)->first();
        if ($row) {
            $storedPrivacy = json_decode_array($row['privacy'] ?? null, []);
            foreach ($privacy as $key => $default) {
                if (isset($storedPrivacy[$key]) && is_string($storedPrivacy[$key]) && in_array($storedPrivacy[$key], self::PRIVACY_VALUES, true)) {
                    $privacy[$key] = $storedPrivacy[$key];
                }
            }
            $storedNotifications = json_decode_array($row['notifications'] ?? null, []);
            foreach ($notifications as $key => $default) {
                if (array_key_exists($key, $storedNotifications)) {
                    $notifications[$key] = (bool) $storedNotifications[$key];
                }
            }
        }
        return ['privacy' => $privacy, 'notifications' => $notifications];
    }

    private function boolOrNull(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1) {
            return $value === 1;
        }
        if (is_string($value)) {
            $filtered = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $filtered;
        }
        return null;
    }
}
