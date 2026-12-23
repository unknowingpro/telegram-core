<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\FileService;

/**
 * User controller — profile photos/audios, emoji status, verification, bot profile photo.
 * Mirrors Telegram Bot API 10.5 user methods.
 */
class UserController extends BotApiController
{
    /** getUserProfilePhotos — UserProfilePhotos {total_count, photos: PhotoSize[][]} */
    public function getUserProfilePhotos(Request $request, string $token): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        $offset = max(0, (int) $this->intParam($request, 'offset', 0));
        $limit = (int) $this->intParam($request, 'limit', 100);
        if ($limit < 1 || $limit > 100) {
            throw TelegramApiException::badRequest('limit must be between 1 and 100');
        }

        $total = $this->db->table('profile_photos')->where('user_id', $userId)->count();
        $rows = $this->db->table('profile_photos')
            ->where('user_id', $userId)
            ->orderBy('position', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->offset($offset)
            ->get();

        $photos = [];
        foreach ($rows as $row) {
            $photos[] = [$this->ser->photoSize($row)];
        }

        return $this->ok([
            'total_count' => $total,
            'photos' => $photos,
        ]);
    }

    /** getUserProfileAudios — UserProfileAudios {total_count, audios: Audio[]} */
    public function getUserProfileAudios(Request $request, string $token): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        $offset = max(0, (int) $this->intParam($request, 'offset', 0));
        $limit = (int) $this->intParam($request, 'limit', 100);
        if ($limit < 1 || $limit > 100) {
            throw TelegramApiException::badRequest('limit must be between 1 and 100');
        }

        $total = $this->db->table('profile_audios')->where('user_id', $userId)->count();
        $rows = $this->db->table('profile_audios')
            ->where('user_id', $userId)
            ->orderBy('position', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->offset($offset)
            ->get();

        $audios = [];
        foreach ($rows as $row) {
            $audio = [
                'file_id' => (string) $row['file_id'],
                'file_unique_id' => (string) $row['file_unique_id'],
                'duration' => (int) ($row['duration'] ?? 0),
            ];
            foreach (['performer', 'title', 'file_name', 'mime_type'] as $field) {
                if (isset($row[$field]) && $row[$field] !== '') {
                    $audio[$field] = (string) $row[$field];
                }
            }
            if (isset($row['file_size']) && $row['file_size'] !== null) {
                $audio['file_size'] = (int) $row['file_size'];
            }
            $audios[] = $audio;
        }

        return $this->ok([
            'total_count' => $total,
            'audios' => $audios,
        ]);
    }

    /** setUserEmojiStatus — both parameters are optional; empty custom emoji id removes the status */
    public function setUserEmojiStatus(Request $request, string $token): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $user = $this->ser->findUser($userId);
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }

        $this->requirePrivateChatWithUser($request, $userId);

        $update = [];
        if ($request->has('emoji_status_custom_emoji_id')) {
            $emojiId = (string) $request->input('emoji_status_custom_emoji_id');
            $update['emoji_status_custom_emoji_id'] = $emojiId === '' ? null : $emojiId;
            if ($emojiId === '' && !$request->has('emoji_status_expiration_date')) {
                $update['emoji_status_expiration_date'] = null;
            }
        }
        if ($request->has('emoji_status_expiration_date')) {
            $update['emoji_status_expiration_date'] = $this->intParam($request, 'emoji_status_expiration_date');
        }

        if ($update !== []) {
            $this->db->table('users')->where('id', $userId)->update($update);
        }

        return $this->ok(true);
    }

    /** removeUserVerification */
    public function removeUserVerification(Request $request, string $token): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $user = $this->ser->findUser($userId);
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }
        $this->requirePrivateChatWithUser($request, $userId);
        $extra = json_decode_array($user['extra'] ?? null, []);
        unset($extra['verification']);
        $extra['is_verified'] = false;
        $this->db->table('users')->where('id', $userId)->update([
            'is_verified' => 0,
            'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $this->ok(true);
    }

    /** removeChatVerification */
    public function removeChatVerification(Request $request, string $token): Response
    {
        $chat = $this->requireChat($this->chatId($request));
        $this->access->requireBotMember($chat, $this->botUserId($request));
        $extra = json_decode_array($chat['extra'] ?? null, []);
        unset($extra['verification']);
        $extra['is_verified'] = false;
        $this->db->table('chats')->where('id', $chat['id'])->update([
            'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $this->ok(true);
    }

    /** verifyUser — stores verification details (custom description, parse mode, entities) in users.extra */
    public function verifyUser(Request $request, string $token): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $user = $this->ser->findUser($userId);
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }
        $this->requirePrivateChatWithUser($request, $userId);

        $extra = json_decode_array($user['extra'] ?? null, []);
        $extra['is_verified'] = true;
        $extra['verification'] = $this->verificationPayload($request);

        $this->db->table('users')->where('id', $userId)->update([
            'is_verified' => 1,
            'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $this->ok(true);
    }

    /** verifyChat — stores verification details in chats.extra */
    public function verifyChat(Request $request, string $token): Response
    {
        $chat = $this->requireChat($this->chatId($request));
        $this->access->requireBotMember($chat, $this->botUserId($request));

        $extra = json_decode_array($chat['extra'] ?? null, []);
        $extra['is_verified'] = true;
        $extra['verification'] = $this->verificationPayload($request);

        $this->db->table('chats')->where('id', $chat['id'])->update([
            'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $this->ok(true);
    }

    /** A bot may manage verification/emoji status only for users it shares a private chat with. */
    private function requirePrivateChatWithUser(Request $request, int $userId): void
    {
        if (!$this->access->findPrivateChatWithUser($userId, $this->botUserId($request))) {
            throw TelegramApiException::forbidden("bot doesn't share a private chat with the user");
        }
    }

    /**
     * setMyProfilePhoto — accepts InputProfilePhoto (static/animated) or direct file upload / file_id.
     * Stores avatar_file_id and registers a profile_photos row when the media is known.
     */
    public function setMyProfilePhoto(Request $request, string $token): Response
    {
        $botUserId = $this->botUserId($request);
        $photo = $request->input('photo');
        $fileId = null;

        if (is_array($photo) && isset($photo['tmp_name'])) {
            // Direct multipart upload as the `photo` field (treated as a static profile photo).
            $stored = (new FileService())->storeUpload($photo, $botUserId, 'photo', $botUserId);
            $fileId = $stored['file_id'];
        } elseif (is_array($photo)) {
            $type = (string) ($photo['type'] ?? 'static');
            if ($type === 'animated') {
                $fileId = $this->resolveMediaReference($request, $photo['animation'] ?? null, 'anim');
            } elseif ($type === 'static') {
                $fileId = $this->resolveMediaReference($request, $photo['photo'] ?? null, 'photo');
            } else {
                throw TelegramApiException::badRequest('invalid profile photo type');
            }
        } elseif (is_string($photo) && $photo !== '') {
            $fileId = $this->resolveMediaReference($request, $photo, 'photo');
        }

        if ($fileId === null || $fileId === '') {
            throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
        }

        $this->db->table('users')->where('id', $botUserId)->update(['avatar_file_id' => $fileId]);

        $media = $this->db->table('media')->where('file_id', $fileId)->first();
        if ($media) {
            $existing = $this->db->table('profile_photos')
                ->where('user_id', $botUserId)
                ->where('file_id', $fileId)
                ->first();
            if (!$existing) {
                $posRow = $this->db->rawFetch(
                    'SELECT COALESCE(MAX(position), 0) + 1 AS p FROM profile_photos WHERE user_id = ?',
                    [$botUserId]
                );
                $this->db->table('profile_photos')->insert([
                    'user_id' => $botUserId,
                    'file_id' => $media['file_id'],
                    'file_unique_id' => $media['file_unique_id'],
                    'width' => (int) ($media['width'] ?? 0),
                    'height' => (int) ($media['height'] ?? 0),
                    'file_size' => (int) ($media['file_size'] ?? 0),
                    'position' => (int) ($posRow['p'] ?? 1),
                    'created_at' => now(),
                ]);
            }
        }

        return $this->ok(true);
    }

    /** removeMyProfilePhoto */
    public function removeMyProfilePhoto(Request $request, string $token): Response
    {
        $botUserId = $this->botUserId($request);
        $this->db->table('users')->where('id', $botUserId)->update(['avatar_file_id' => null]);
        $this->db->table('profile_photos')->where('user_id', $botUserId)->delete();

        return $this->ok(true);
    }

    /** Build the verification payload stored in the object's extra JSON. */
    private function verificationPayload(Request $request): array
    {
        $payload = ['date' => time()];

        if ($request->has('custom_description')) {
            $description = (string) $request->input('custom_description');
            if (mb_strlen($description) > 70) {
                throw TelegramApiException::badRequest('custom_description is too long');
            }
            if ($description !== '') {
                $payload['custom_description'] = $description;
            }
        }
        if ($request->has('custom_description_parse_mode')) {
            $mode = (string) $request->input('custom_description_parse_mode');
            if ($mode !== '') {
                $payload['custom_description_parse_mode'] = $mode;
            }
        }
        if ($request->has('custom_description_entities')) {
            $entities = $this->arrayParam($request, 'custom_description_entities');
            if ($entities) {
                $payload['custom_description_entities'] = $entities;
            }
        }

        return $payload;
    }

    /**
     * Resolve an InputFile-or-String reference (upload array, attach://field, or existing file_id).
     */
    private function resolveMediaReference(Request $request, mixed $value, string $prefix): string
    {
        $botUserId = $this->botUserId($request);

        if (is_array($value) && isset($value['tmp_name'])) {
            $stored = (new FileService())->storeUpload($value, $botUserId, $prefix, $botUserId);
            return $stored['file_id'];
        }
        if (is_string($value) && $value !== '') {
            if (str_starts_with($value, 'attach://')) {
                $field = substr($value, 9);
                $fileId = $this->resolveFileUpload($request, $field, $botUserId, $prefix);
                if ($fileId === null || $fileId === '') {
                    throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
                }
                return $fileId;
            }
            return $value;
        }

        throw TelegramApiException::badRequest('wrong file identifier/HTTP URL specified');
    }
}
