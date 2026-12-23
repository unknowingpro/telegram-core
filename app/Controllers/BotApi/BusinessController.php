<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\OwnedGiftsService;

/**
 * Business controller — manage business accounts connected to the calling bot.
 * Every method verifies that the business connection belongs to the bot.
 */
class BusinessController extends BotApiController
{
    private const RIGHT_FLAGS = [
        'can_reply', 'can_read_messages', 'can_delete_sent_messages', 'can_delete_all_messages',
        'can_edit_name', 'can_edit_bio', 'can_edit_profile_photo', 'can_edit_username',
        'can_change_gift_settings', 'can_view_gifts_and_stars', 'can_convert_gifts_to_stars',
        'can_transfer_and_upgrade_gifts', 'can_transfer_stars', 'can_manage_stories',
    ];

    /** setBusinessAccountName */
    public function setBusinessAccountName(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_edit_name');

        $firstName = trim((string) $this->strParam($request, 'first_name'));
        $lastName = $this->strParam($request, 'last_name');
        if ($firstName === '' || mb_strlen($firstName) > 64) {
            throw TelegramApiException::badRequest('first_name must be 1-64 characters');
        }
        if ($lastName !== null && mb_strlen($lastName) > 64) {
            throw TelegramApiException::badRequest('last_name must be 0-64 characters');
        }
        $lastName = $lastName !== null && $lastName !== '' ? $lastName : null;
        $fullName = trim($firstName . ' ' . ($lastName ?? ''));

        $this->db->table('business_accounts')->where('id', $biz['id'])->update([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'name' => $fullName,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** setBusinessAccountUsername */
    public function setBusinessAccountUsername(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_edit_username');

        $username = $this->strParam($request, 'username');
        if ($username !== null && $username !== '') {
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $username)) {
                throw TelegramApiException::badRequest('username is invalid');
            }
            $taken = $this->db->table('business_accounts')
                ->where('username', $username)
                ->where('id', '!=', $biz['id'])
                ->exists();
            if ($taken) {
                throw TelegramApiException::badRequest('username is already taken');
            }
        } else {
            $username = null;
        }

        $this->db->table('business_accounts')->where('id', $biz['id'])->update([
            'username' => $username,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** setBusinessAccountBio */
    public function setBusinessAccountBio(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_edit_bio');

        $bio = $this->strParam($request, 'bio');
        if ($bio !== null && mb_strlen($bio) > 140) {
            throw TelegramApiException::badRequest('bio must be 0-140 characters');
        }
        $this->db->table('business_accounts')->where('id', $biz['id'])->update([
            'bio' => $bio !== null && $bio !== '' ? $bio : null,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** setBusinessAccountProfilePhoto */
    public function setBusinessAccountProfilePhoto(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_edit_profile_photo');

        $photo = $this->jsonParam($request, 'photo');
        if (!is_array($photo)) {
            throw TelegramApiException::badRequest('photo is invalid');
        }
        $type = (string) ($photo['type'] ?? '');
        if (!in_array($type, ['static', 'animated'], true)) {
            throw TelegramApiException::badRequest('photo.type must be "static" or "animated"');
        }
        $field = $type === 'animated' ? 'animation' : 'photo';
        $ref = $photo[$field] ?? null;
        if (!is_string($ref) || $ref === '') {
            throw TelegramApiException::badRequest("photo.{$field} is required");
        }

        $botId = $this->botUserId($request);
        $fileId = $ref;
        if (str_starts_with($ref, 'attach://')) {
            $attachField = substr($ref, 9);
            $resolved = $this->resolveFileUpload($request, $attachField, $botId, 'bizphoto');
            if ($resolved === null || str_starts_with($resolved, 'attach://')) {
                throw TelegramApiException::badRequest('photo file is missing');
            }
            $fileId = $resolved;
        }
        if ($type === 'animated' && isset($photo['main_frame_timestamp']) && !is_numeric($photo['main_frame_timestamp'])) {
            throw TelegramApiException::badRequest('photo.main_frame_timestamp must be a number');
        }
        $isPublic = $this->boolParam($request, 'is_public');

        $extra = json_decode_array($biz['extra'] ?? null, []);
        $profilePhoto = [
            'type' => $type,
            'file_id' => $fileId,
            'main_frame_timestamp' => $type === 'animated' && isset($photo['main_frame_timestamp']) ? (float) $photo['main_frame_timestamp'] : null,
        ];
        if ($isPublic) {
            $extra['public_profile_photo'] = $profilePhoto;
        } else {
            $extra['profile_photo'] = $profilePhoto;
        }

        $update = [
            'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ];
        if (!$isPublic) {
            $update['profile_photo_file_id'] = $fileId;
        }
        $this->db->table('business_accounts')->where('id', $biz['id'])->update($update);
        return $this->ok(true);
    }

    /** removeBusinessAccountProfilePhoto */
    public function removeBusinessAccountProfilePhoto(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_edit_profile_photo');

        $isPublic = $this->boolParam($request, 'is_public');
        $extra = json_decode_array($biz['extra'] ?? null, []);
        $update = ['updated_at' => now()];

        if ($isPublic) {
            unset($extra['public_profile_photo']);
        } else {
            unset($extra['profile_photo']);
            $update['profile_photo_file_id'] = null;
        }
        $update['extra'] = json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->table('business_accounts')->where('id', $biz['id'])->update($update);
        return $this->ok(true);
    }

    /** setBusinessAccountGiftSettings */
    public function setBusinessAccountGiftSettings(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_change_gift_settings');

        $showGiftButton = $this->boolParam($request, 'show_gift_button');
        $accepted = $this->arrayParam($request, 'accepted_gift_types');
        $required = ['unlimited_gifts', 'limited_gifts', 'unique_gifts', 'premium_subscription', 'gifts_from_channels'];
        $normalized = [];
        foreach ($required as $key) {
            if (!array_key_exists($key, $accepted)) {
                throw TelegramApiException::badRequest("accepted_gift_types.{$key} is required");
            }
            $normalized[$key] = (bool) $accepted[$key];
        }

        $this->db->table('business_accounts')->where('id', $biz['id'])->update([
            'gift_settings' => json_encode([
                'show_gift_button' => $showGiftButton,
                'accepted_gift_types' => $normalized,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** getBusinessConnection */
    public function getBusinessConnection(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $owner = $this->ser->findUser((int) $biz['user_id']);
        $user = $owner ? $this->ser->user($owner) : [
            'id' => (int) $biz['user_id'],
            'is_bot' => false,
            'first_name' => (string) ($biz['first_name'] ?? $biz['name'] ?? 'Business'),
        ];

        // BusinessBotRights flags are True-typed: include only the granted ones.
        $rightsIn = json_decode_array($biz['rights'] ?? null, []);
        $rights = [];
        foreach (self::RIGHT_FLAGS as $flag) {
            if (!empty($rightsIn[$flag])) {
                $rights[$flag] = true;
            }
        }

        $out = [
            'id' => (string) $biz['business_connection_id'],
            'user' => $user,
            'user_chat_id' => (int) $biz['user_id'],
            'date' => (int) (strtotime((string) $biz['created_at']) ?: time()),
            'is_enabled' => (bool) $biz['is_enabled'],
        ];
        if ($rights) {
            $out['rights'] = $rights;
        }
        return $this->ok($out);
    }

    /** readBusinessMessage */
    public function readBusinessMessage(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_read_messages');

        $chatId = (int) $this->intParam($request, 'chat_id');
        $messageId = (int) $this->intParam($request, 'message_id');

        $member = $this->access->getMember($chatId, (int) $biz['user_id']);
        if (!$this->access->isActiveMember($member)) {
            throw TelegramApiException::forbidden('chat is not accessible for the business account');
        }

        $row = $this->access->messageByApiId($chatId, $messageId);
        if (!$row) {
            throw TelegramApiException::badRequest('message not found');
        }
        $this->db->table('messages')->where('id', $row['id'])->update(['views' => max(1, (int) $row['views'])]);
        return $this->ok(true);
    }

    /** deleteBusinessMessages */
    public function deleteBusinessMessages(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_delete_all_messages');

        $messageIds = $this->arrayParam($request, 'message_ids');
        if ($messageIds === [] || count($messageIds) > 100) {
            throw TelegramApiException::badRequest('message_ids must contain 1-100 identifiers');
        }
        foreach ($messageIds as $id) {
            if (!is_numeric($id)) {
                throw TelegramApiException::badRequest('message_ids must be integers');
            }
        }

        $chatIds = array_map(
            static fn (array $row): int => (int) $row['chat_id'],
            $this->db->table('chat_members')->where('user_id', $biz['user_id'])->get()
        );
        if ($chatIds !== []) {
            foreach ($messageIds as $id) {
                $this->db->table('messages')
                    ->where('message_id', (int) $id)
                    ->whereIn('chat_id', $chatIds)
                    ->whereNull('deleted_at')
                    ->update(['deleted_at' => now()]);
            }
        }
        return $this->ok(true);
    }

    /** deleteBusinessAccountGift — delete a regular gift owned by the business account. */
    public function deleteBusinessAccountGift(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_convert_gifts_to_stars');

        $ownedGiftId = (string) $this->strParam($request, 'owned_gift_id');
        $ownerId = (int) $biz['user_id'];
        $gift = $this->db->table('user_gifts')
            ->where('owned_gift_id', $ownedGiftId)
            ->whereRaw('(owner_user_id = ? OR owner_chat_id = ?)', [$ownerId, $ownerId])
            ->where('is_converted', 0)
            ->first();
        if (!$gift) {
            throw TelegramApiException::badRequest('gift not found');
        }
        if (($gift['gift_type'] ?? 'regular') === 'unique') {
            throw TelegramApiException::badRequest('only regular gifts can be deleted');
        }

        $this->db->table('user_gifts')->where('id', $gift['id'])->update([
            'is_converted' => 1,
            'is_saved' => 0,
            'is_upgradeable' => 0,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** getBusinessAccountStarBalance */
    public function getBusinessAccountStarBalance(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_view_gifts_and_stars');
        return $this->ok(['amount' => (int) $biz['star_balance']]);
    }

    /** transferBusinessAccountStars — transfer Stars from the business account to the bot. */
    public function transferBusinessAccountStars(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_transfer_stars');

        $starCount = (int) $this->intParam($request, 'star_count');
        if ($starCount < 1 || $starCount > 10000) {
            throw TelegramApiException::badRequest('star_count must be between 1 and 10000');
        }
        $botId = $this->botUserId($request);

        $this->db->transaction(function (Database $db) use ($biz, $starCount, $botId): void {
            $fresh = $db->table('business_accounts')->where('id', $biz['id'])->first();
            if (!$fresh || (int) $fresh['star_balance'] < $starCount) {
                throw TelegramApiException::badRequest('not enough stars on the business account');
            }
            $db->table('business_accounts')->where('id', $biz['id'])->increment('star_balance', -$starCount);
            $db->table('bot_accounts')->where('user_id', $botId)->increment('star_balance', $starCount);
            $db->table('star_transactions')->insert([
                'user_id' => (int) $biz['user_id'],
                'receiver_id' => $botId,
                'amount' => -$starCount,
                'type' => 'business_transfer',
                'source' => 'transfer_business_account_stars',
                'description' => 'Stars transferred to bot',
                'payload' => json_encode(['business_connection_id' => $biz['business_connection_id']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
            $db->table('star_transactions')->insert([
                'user_id' => $botId,
                'receiver_id' => (int) $biz['user_id'],
                'amount' => $starCount,
                'type' => 'business_transfer',
                'source' => 'transfer_business_account_stars',
                'description' => 'Stars received from business account',
                'payload' => json_encode(['business_connection_id' => $biz['business_connection_id']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
        });

        return $this->ok(true);
    }

    /** getBusinessAccountGifts — OwnedGifts of the business account owner. */
    public function getBusinessAccountGifts(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_view_gifts_and_stars');

        $ownerId = (int) $biz['user_id'];
        $rows = $this->db->table('user_gifts')
            ->whereRaw('(owner_user_id = ? OR owner_chat_id = ?)', [$ownerId, $ownerId])
            ->orderBy('id', 'DESC')
            ->get();

        return $this->ok((new OwnedGiftsService($this->db, $this->ser))->build($request, $rows));
    }

    // ------------------------------------------------------------------

    /** Resolve a business connection owned by the calling bot, or fail with 400. */
    private function business(Request $request): array
    {
        $connectionId = (string) $this->strParam($request, 'business_connection_id');
        $biz = $this->db->table('business_accounts')->where('business_connection_id', $connectionId)->first();
        if (!$biz || (int) $biz['bot_id'] !== $this->botUserId($request)) {
            throw TelegramApiException::badRequest('BusinessConnection not found');
        }
        return $biz;
    }

    /** Enforce a specific business bot right when the connection declares it explicitly. */
    private function requireRight(array $biz, string $right): void
    {
        $rights = json_decode_array($biz['rights'] ?? null, []);
        if (array_key_exists($right, $rights) && !$rights[$right]) {
            throw TelegramApiException::forbidden('not enough rights to perform this action');
        }
    }
}
