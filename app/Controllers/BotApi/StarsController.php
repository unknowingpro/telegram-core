<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\BotApi\TelegramSerializer;

/**
 * Telegram Stars / gifts controller (Bot API 10.5).
 *
 * Balances live in bot_accounts.star_balance / users.star_balance /
 * business_accounts.star_balance, mirrored by the star_transactions ledger.
 * Gifts use the local `gifts`, `unique_gifts` and `user_gifts` tables.
 */
class StarsController extends BotApiController
{
    /** getMyStarBalance — current bot Star balance as StarAmount. */
    public function getMyStarBalance(Request $request, string $token = ''): Response
    {
        $bot = $this->bot($request);
        return $this->ok(['amount' => (int) $bot['star_balance']]);
    }

    /** sendGift — send a catalog gift to a user or chat (charged from the bot balance). */
    public function sendGift(Request $request, string $token = ''): Response
    {
        $giftId = (string) $this->strParam($request, 'gift_id');
        $meta = $this->giftRow($giftId);
        if (!$meta) {
            throw TelegramApiException::badRequest('gift not found');
        }

        $userId = $this->intParam($request, 'user_id');
        $hasChat = $request->has('chat_id') && $request->input('chat_id') !== null && $request->input('chat_id') !== '';
        if ($userId === null && !$hasChat) {
            throw TelegramApiException::badRequest('user_id or chat_id is required');
        }

        $ownerUserId = null;
        $ownerChatId = null;
        if ($userId !== null) {
            if (!$this->ser->findUser($userId)) {
                throw TelegramApiException::badRequest('user not found');
            }
            $ownerUserId = $userId;
        } else {
            $targetChat = $this->requireChat($this->chatId($request, 'chat_id'));
            if ($targetChat['type'] === 'private') {
                $ownerUserId = (int) $targetChat['id'];
            } else {
                $ownerChatId = (int) $targetChat['id'];
            }
        }

        $payUpgrade = $this->boolParam($request, 'pay_for_upgrade');
        $text = $this->strParam($request, 'text');
        if ($text !== null && mb_strlen($text) > 128) {
            throw TelegramApiException::badRequest('text must be 0-128 characters');
        }
        $textEntities = $request->has('text_entities') ? $this->arrayParam($request, 'text_entities') : null;
        if ($request->has('text_parse_mode')) {
            $this->strParam($request, 'text_parse_mode'); // accepted; entities are stored as provided
        }

        $starCount = (int) ($meta['star_count'] ?? 0);
        $upgradeCost = $payUpgrade ? (int) ($meta['upgrade_star_count'] ?? 0) : 0;
        $totalCost = $starCount + $upgradeCost;

        $botId = $this->botUserId($request);
        $sticker = json_decode_array($meta['sticker'] ?? null, []);
        $ownedGiftId = 'og_' . bin2hex(random_bytes(12));
        $isUpgradeable = isset($meta['upgrade_star_count']) && $meta['upgrade_star_count'] !== null ? 1 : 0;

        $this->db->transaction(function (Database $db) use ($botId, $totalCost, $ownerUserId, $ownerChatId, $giftId, $payUpgrade, $sticker, $text, $textEntities, $ownedGiftId, $starCount, $isUpgradeable): void {
            $bot = $db->table('bot_accounts')->where('user_id', $botId)->first();
            if (!$bot || (int) $bot['star_balance'] < $totalCost) {
                throw TelegramApiException::badRequest('not enough stars to send the gift');
            }
            $db->table('bot_accounts')->where('id', $bot['id'])->increment('star_balance', -$totalCost);
            $db->table('star_transactions')->insert([
                'user_id' => $botId,
                'receiver_id' => $ownerUserId ?? $ownerChatId,
                'amount' => -$totalCost,
                'type' => 'gift',
                'source' => 'send_gift',
                'description' => 'Gift ' . $giftId,
                'payload' => json_encode(['gift_id' => $giftId, 'pay_for_upgrade' => $payUpgrade], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
            $db->table('user_gifts')->insert([
                'owned_gift_id' => $ownedGiftId,
                'gift_id' => $giftId,
                'owner_user_id' => $ownerUserId,
                'owner_chat_id' => $ownerChatId,
                'sender_user_id' => null,
                'sender_bot_id' => $botId,
                'star_count' => $starCount,
                'gift_type' => 'regular',
                'sticker' => $sticker ? json_encode($sticker, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'text' => $text,
                'text_entities' => $textEntities !== null ? json_encode($textEntities, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'is_private' => 0,
                'is_saved' => $ownerUserId !== null ? 1 : 0,
                'is_upgradeable' => $isUpgradeable,
                'is_transferred' => 0,
                'is_converted' => 0,
                'created_at' => now(),
            ]);
        });

        return $this->ok(true);
    }

    /** getAvailableGifts — catalog of active gifts. */
    public function getAvailableGifts(Request $request, string $token = ''): Response
    {
        $rows = $this->db->table('gifts')->orderBy('id', 'ASC')->get();
        return $this->ok(['gifts' => array_map([self::class, 'giftObject'], $rows)]);
    }

    /** getChatGifts — gifts owned by a chat (channel/supergroup) or its peer user. */
    public function getChatGifts(Request $request, string $token = ''): Response
    {
        $chatId = $this->chatId($request);
        $chat = $this->requireChat($chatId);
        $botId = $this->botUserId($request);

        $member = $this->access->getMember($chatId, $botId);
        if (!$this->access->isActiveMember($member) && empty($chat['username'])) {
            throw TelegramApiException::forbidden('bot is not a member of the chat');
        }

        $rows = $this->db->table('user_gifts')
            ->whereRaw('(owner_chat_id = ? OR owner_user_id = ?)', [$chatId, $chatId])
            ->orderBy('id', 'DESC')
            ->get();

        return $this->ok(self::ownedGiftsResponse($request, $rows, $this->db, $this->ser, 'chat'));
    }

    /** getUserGifts — gifts owned by a user. */
    public function getUserGifts(Request $request, string $token = ''): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }

        $rows = $this->db->table('user_gifts')
            ->where('owner_user_id', $userId)
            ->orderBy('id', 'DESC')
            ->get();

        return $this->ok(self::ownedGiftsResponse($request, $rows, $this->db, $this->ser, 'user'));
    }

    /** convertGiftToStars — convert a regular business gift into Stars on the business balance. */
    public function convertGiftToStars(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_convert_gifts_to_stars');

        $ownedGiftId = (string) $this->strParam($request, 'owned_gift_id');
        $gift = $this->ownedGiftForBusiness($biz, $ownedGiftId);
        if (($gift['gift_type'] ?? 'regular') === 'unique') {
            throw TelegramApiException::badRequest('only regular gifts can be converted to Stars');
        }

        $value = (int) ($gift['star_count'] ?: (($this->giftRow((string) $gift['gift_id'])['star_count'] ?? 0)));
        $botId = $this->botUserId($request);

        $this->db->transaction(function (Database $db) use ($biz, $gift, $value, $botId, $ownedGiftId): void {
            $db->table('business_accounts')->where('id', $biz['id'])->increment('star_balance', $value);
            $db->table('user_gifts')->where('id', $gift['id'])->update([
                'is_converted' => 1,
                'is_saved' => 0,
                'is_upgradeable' => 0,
                'updated_at' => now(),
            ]);
            $db->table('star_transactions')->insert([
                'user_id' => (int) $biz['user_id'],
                'receiver_id' => $botId,
                'amount' => $value,
                'type' => 'gift_convert',
                'source' => 'convert_gift_to_stars',
                'description' => 'Gift converted to Stars: ' . $ownedGiftId,
                'payload' => json_encode(['owned_gift_id' => $ownedGiftId, 'business_connection_id' => $biz['business_connection_id']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
        });

        return $this->ok(true);
    }

    /** transferGift — transfer an owned gift to another chat. */
    public function transferGift(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_transfer_and_upgrade_gifts');

        $ownedGiftId = (string) $this->strParam($request, 'owned_gift_id');
        $gift = $this->ownedGiftForBusiness($biz, $ownedGiftId);
        $newOwnerChatId = (int) $this->intParam($request, 'new_owner_chat_id');
        $targetChat = $this->requireChat($newOwnerChatId);
        $starCount = $this->intParam($request, 'star_count', 0) ?? 0;
        if ($starCount < 0 || $starCount > 10000) {
            throw TelegramApiException::badRequest('star_count must be between 1 and 10000');
        }

        $this->db->transaction(function (Database $db) use ($biz, $gift, $targetChat, $newOwnerChatId, $starCount, $ownedGiftId): void {
            if ($starCount > 0) {
                $fresh = $db->table('business_accounts')->where('id', $biz['id'])->first();
                if (!$fresh || (int) $fresh['star_balance'] < $starCount) {
                    throw TelegramApiException::badRequest('not enough stars on the business account');
                }
                $db->table('business_accounts')->where('id', $biz['id'])->increment('star_balance', -$starCount);
                $db->table('star_transactions')->insert([
                    'user_id' => (int) $biz['user_id'],
                    'amount' => -$starCount,
                    'type' => 'gift_transfer',
                    'source' => 'transfer_gift',
                    'description' => 'Gift transfer fee: ' . $ownedGiftId,
                    'payload' => json_encode(['owned_gift_id' => $ownedGiftId, 'new_owner_chat_id' => $newOwnerChatId], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at' => now(),
                ]);
            }
            $db->table('user_gifts')->where('id', $gift['id'])->update([
                'owner_chat_id' => $newOwnerChatId,
                'owner_user_id' => $targetChat['type'] === 'private' ? $newOwnerChatId : null,
                'is_saved' => 0,
                'is_transferred' => 1,
                'updated_at' => now(),
            ]);
        });

        return $this->ok(true);
    }

    /** upgradeGift — upgrade a regular business gift to a unique gift. */
    public function upgradeGift(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_transfer_and_upgrade_gifts');

        $ownedGiftId = (string) $this->strParam($request, 'owned_gift_id');
        $gift = $this->ownedGiftForBusiness($biz, $ownedGiftId);
        if (($gift['gift_type'] ?? 'regular') === 'unique') {
            throw TelegramApiException::badRequest('gift is already unique');
        }
        $meta = $this->giftRow((string) $gift['gift_id']);
        $cost = $this->intParam($request, 'star_count');
        if ($cost === null) {
            $cost = (int) ($meta['upgrade_star_count'] ?? 0);
        }
        if ($cost < 0 || $cost > 10000) {
            throw TelegramApiException::badRequest('star_count must be between 1 and 10000');
        }
        $keepDetails = $this->boolParam($request, 'keep_original_details');

        $catalog = $this->db->table('unique_gifts')->orderBy('id', 'ASC')->limit(1)->get()[0] ?? null;
        $uniqueRow = $catalog ?? [
            'gift_id' => (string) $gift['gift_id'],
            'base_name' => (string) ($gift['gift_id'] ?: 'Gift'),
            'name' => (string) ($gift['gift_id'] ?: 'Gift') . ' #1',
            'number' => 1,
            'model' => null,
            'symbol' => null,
            'backdrop' => null,
            'is_premium' => 0,
            'is_burned' => 0,
            'is_from_blockchain' => 0,
            'colors' => null,
            'publisher_chat_id' => null,
        ];
        $uniqueObject = self::uniqueGiftObject($uniqueRow, $this->ser);

        $this->db->transaction(function (Database $db) use ($biz, $gift, $cost, $uniqueObject, $keepDetails, $ownedGiftId): void {
            if ($cost > 0) {
                $fresh = $db->table('business_accounts')->where('id', $biz['id'])->first();
                if (!$fresh || (int) $fresh['star_balance'] < $cost) {
                    throw TelegramApiException::badRequest('not enough stars on the business account');
                }
                $db->table('business_accounts')->where('id', $biz['id'])->increment('star_balance', -$cost);
                $db->table('star_transactions')->insert([
                    'user_id' => (int) $biz['user_id'],
                    'amount' => -$cost,
                    'type' => 'gift_upgrade',
                    'source' => 'upgrade_gift',
                    'description' => 'Gift upgrade: ' . $ownedGiftId,
                    'payload' => json_encode(['owned_gift_id' => $ownedGiftId], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at' => now(),
                ]);
            }
            $update = [
                'gift_type' => 'unique',
                'unique_gift' => json_encode($uniqueObject, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'is_upgradeable' => 0,
                'is_saved' => 1,
                'updated_at' => now(),
            ];
            if (!$keepDetails) {
                $update['text'] = null;
                $update['text_entities'] = null;
            }
            $db->table('user_gifts')->where('id', $gift['id'])->update($update);
        });

        return $this->ok(true);
    }

    /** giftPremiumSubscription — gift Telegram Premium to a user. */
    public function giftPremiumSubscription(Request $request, string $token = ''): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $monthCount = (int) $this->intParam($request, 'month_count');
        $starCount = (int) $this->intParam($request, 'star_count');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }
        if (!in_array($monthCount, [3, 6, 12], true)) {
            throw TelegramApiException::badRequest('month_count must be one of 3, 6, or 12');
        }
        if ($starCount <= 0) {
            throw TelegramApiException::badRequest('star_count must be positive');
        }
        $text = $this->strParam($request, 'text');
        if ($text !== null && mb_strlen($text) > 128) {
            throw TelegramApiException::badRequest('text must be 0-128 characters');
        }
        $textEntities = $request->has('text_entities') ? $this->arrayParam($request, 'text_entities') : null;
        if ($request->has('text_parse_mode')) {
            $this->strParam($request, 'text_parse_mode');
        }

        $botId = $this->botUserId($request);
        $until = time() + $monthCount * 30 * 86400;

        $this->db->transaction(function (Database $db) use ($botId, $starCount, $userId, $monthCount, $text, $textEntities, $until): void {
            $bot = $db->table('bot_accounts')->where('user_id', $botId)->first();
            if (!$bot || (int) $bot['star_balance'] < $starCount) {
                throw TelegramApiException::badRequest('not enough stars on the bot balance');
            }
            $db->table('bot_accounts')->where('id', $bot['id'])->increment('star_balance', -$starCount);
            $db->table('star_transactions')->insert([
                'user_id' => $botId,
                'receiver_id' => $userId,
                'amount' => -$starCount,
                'type' => 'premium_gift',
                'source' => 'gift_premium_subscription',
                'description' => 'Premium subscription gift (' . $monthCount . ' months)',
                'payload' => json_encode(['user_id' => $userId, 'month_count' => $monthCount, 'text' => $text, 'text_entities' => $textEntities], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
            $user = $db->table('users')->where('id', $userId)->first();
            $extra = json_decode_array($user['extra'] ?? null, []);
            $extra['premium_until'] = max((int) ($extra['premium_until'] ?? 0), time()) + $monthCount * 30 * 86400;
            $db->table('users')->where('id', $userId)->update([
                'is_premium' => 1,
                'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        });

        return $this->ok(true);
    }

    /** editUserStarSubscription — cancel or re-enable a Star subscription. */
    public function editUserStarSubscription(Request $request, string $token = ''): Response
    {
        $userId = (int) $this->intParam($request, 'user_id');
        $chargeId = (string) $this->strParam($request, 'telegram_payment_charge_id');
        $isCanceled = $this->boolParam($request, 'is_canceled');
        if (!$this->ser->findUser($userId)) {
            throw TelegramApiException::badRequest('user not found');
        }

        $this->db->table('star_transactions')->insert([
            'user_id' => $userId,
            'receiver_id' => $this->botUserId($request),
            'amount' => 0,
            'type' => 'subscription_edit',
            'source' => 'edit_user_star_subscription',
            'description' => 'Subscription ' . ($isCanceled ? 'canceled' : 're-enabled') . ' for charge ' . $chargeId,
            'payload' => json_encode(['telegram_payment_charge_id' => $chargeId, 'is_canceled' => $isCanceled], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ]);

        return $this->ok(true);
    }

    /** getUniqueGift — look up a unique gift by its unique name. */
    public function getUniqueGift(Request $request, string $token = ''): Response
    {
        $name = (string) $this->strParam($request, 'name');
        $row = $this->db->table('unique_gifts')->where('name', $name)->first();
        if (!$row) {
            throw TelegramApiException::badRequest('unique gift not found');
        }
        return $this->ok(self::uniqueGiftObject($row, $this->ser));
    }

    // ------------------------------------------------------------------
    // Business helpers (shared by business-facing gift methods)
    // ------------------------------------------------------------------

    /** Resolve a business connection owned by the calling bot. */
    private function business(Request $request): array
    {
        $connectionId = (string) $this->strParam($request, 'business_connection_id');
        $biz = $this->db->table('business_accounts')->where('business_connection_id', $connectionId)->first();
        if (!$biz || (int) $biz['bot_id'] !== $this->botUserId($request)) {
            throw TelegramApiException::badRequest('BusinessConnection not found');
        }
        return $biz;
    }

    private function requireRight(array $biz, string $right): void
    {
        $rights = json_decode_array($biz['rights'] ?? null, []);
        if (array_key_exists($right, $rights) && !$rights[$right]) {
            throw TelegramApiException::forbidden('not enough rights to perform this action');
        }
    }

    /** Gift owned by the business account owner (by user id or chat id) and not converted. */
    private function ownedGiftForBusiness(array $biz, string $ownedGiftId): array
    {
        $ownerId = (int) $biz['user_id'];
        $gift = $this->db->table('user_gifts')
            ->where('owned_gift_id', $ownedGiftId)
            ->whereRaw('(owner_user_id = ? OR owner_chat_id = ?)', [$ownerId, $ownerId])
            ->where('is_converted', 0)
            ->first();
        if (!$gift) {
            throw TelegramApiException::badRequest('gift not found');
        }
        return $gift;
    }

    private function giftRow(string $giftId): ?array
    {
        return $this->db->table('gifts')->where('gift_id', $giftId)->first();
    }

    // ------------------------------------------------------------------
    // Static serializers (also used by BusinessController)
    // ------------------------------------------------------------------

    /**
     * Build OwnedGifts {total_count, gifts, next_offset?} applying all spec filters.
     *
     * @param array<int, array<string, mixed>> $rows user_gifts rows
     * @return array<string, mixed>
     */
    public static function ownedGiftsResponse(Request $request, array $rows, Database $db, TelegramSerializer $ser, string $context = 'user'): array
    {
        $flag = static function (Request $r, string $key): bool {
            $value = $r->input($key, false);
            if (is_bool($value)) {
                return $value;
            }
            if (is_string($value)) {
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
            return (bool) $value;
        };

        $excludeUnsaved = $flag($request, 'exclude_unsaved');
        $excludeSaved = $flag($request, 'exclude_saved');
        $excludeUnlimited = $flag($request, 'exclude_unlimited');
        $excludeLimitedUpgradable = $flag($request, 'exclude_limited_upgradable');
        $excludeLimitedNonUpgradable = $flag($request, 'exclude_limited_non_upgradable');
        $excludeUnique = $flag($request, 'exclude_unique');
        $excludeFromBlockchain = $flag($request, 'exclude_from_blockchain');
        $sortByPrice = $flag($request, 'sort_by_price');

        $metaCache = [];
        $filtered = [];
        foreach ($rows as $row) {
            if ((int) ($row['is_converted'] ?? 0) === 1) {
                continue;
            }
            $giftId = (string) ($row['gift_id'] ?? '');
            if (!array_key_exists($giftId, $metaCache)) {
                $metaCache[$giftId] = $db->table('gifts')->where('gift_id', $giftId)->first();
            }
            $meta = $metaCache[$giftId];
            $isUnique = ($row['gift_type'] ?? 'regular') === 'unique' || !empty($row['unique_gift']);

            if ($excludeUnique && $isUnique) {
                continue;
            }
            $isSaved = (int) ($row['is_saved'] ?? 0) === 1;
            if ($excludeUnsaved && !$isSaved) {
                continue;
            }
            if ($excludeSaved && $isSaved) {
                continue;
            }

            if (!$isUnique) {
                $isUnlimited = $meta === null || $meta['total_count'] === null;
                $isUpgradable = $meta !== null && $meta['upgrade_star_count'] !== null;
                if ($excludeUnlimited && $isUnlimited) {
                    continue;
                }
                if ($excludeLimitedUpgradable && !$isUnlimited && $isUpgradable) {
                    continue;
                }
                if ($excludeLimitedNonUpgradable && !$isUnlimited && !$isUpgradable) {
                    continue;
                }
            } elseif ($excludeFromBlockchain) {
                $unique = json_decode_array($row['unique_gift'] ?? null, []);
                if (!empty($unique['is_from_blockchain'])) {
                    continue;
                }
            }

            $filtered[] = ['row' => $row, 'meta' => $meta];
        }

        if ($sortByPrice) {
            usort($filtered, static function (array $a, array $b): int {
                $pa = (int) ($a['meta']['star_count'] ?? $a['row']['star_count'] ?? 0);
                $pb = (int) ($b['meta']['star_count'] ?? $b['row']['star_count'] ?? 0);
                return $pb <=> $pa;
            });
        }

        $offset = max(0, (int) ($request->input('offset', '') !== '' ? $request->input('offset', 0) : 0));
        $limit = $request->input('limit');
        $limit = $limit === null || $limit === '' ? 100 : (int) $limit;
        if ($limit < 1 || $limit > 100) {
            throw TelegramApiException::badRequest('limit must be between 1 and 100');
        }

        $total = count($filtered);
        $slice = array_slice($filtered, $offset, $limit);
        $gifts = array_map(
            static fn (array $item): array => self::ownedGiftRow($item['row'], $db, $ser, $item['meta']),
            $slice
        );

        $out = ['total_count' => $total, 'gifts' => $gifts];
        if ($offset + $limit < $total) {
            $out['next_offset'] = (string) ($offset + $limit);
        }
        return $out;
    }

    /** Serialize one user_gifts row into OwnedGiftRegular / OwnedGiftUnique. */
    public static function ownedGiftRow(array $row, Database $db, TelegramSerializer $ser, ?array $meta = null): array
    {
        $giftId = (string) ($row['gift_id'] ?? '');
        if ($meta === null && $giftId !== '') {
            $meta = $db->table('gifts')->where('gift_id', $giftId)->first();
        }
        $isUnique = ($row['gift_type'] ?? 'regular') === 'unique' || !empty($row['unique_gift']);
        $sendDate = (int) (strtotime((string) ($row['created_at'] ?? '')) ?: time());

        if ($isUnique) {
            $unique = json_decode_array($row['unique_gift'] ?? null, []);
            if (!$unique) {
                $catalog = $db->table('unique_gifts')->where('gift_id', $giftId)->first();
                if ($catalog) {
                    $unique = self::uniqueGiftObject($catalog, $ser);
                }
            }
            if (!$unique) {
                $unique = self::uniqueGiftObject([
                    'gift_id' => $giftId ?: 'gift',
                    'base_name' => 'Gift',
                    'name' => 'Gift #1',
                    'number' => 1,
                ], $ser);
            }
            $out = ['type' => 'unique', 'gift' => $unique, 'send_date' => $sendDate];
        } else {
            $gift = $meta !== null
                ? self::giftObject($meta)
                : self::giftObject([
                    'gift_id' => $giftId ?: 'gift',
                    'sticker' => json_decode_array($row['sticker'] ?? null, []),
                    'star_count' => (int) ($row['star_count'] ?? 0),
                ]);
            $out = ['type' => 'regular', 'gift' => $gift, 'send_date' => $sendDate];
        }

        if (!empty($row['owned_gift_id'])) {
            $out['owned_gift_id'] = (string) $row['owned_gift_id'];
        }
        if (!empty($row['sender_user_id'])) {
            $sender = $ser->findUser((int) $row['sender_user_id']);
            if ($sender) {
                $out['sender_user'] = $ser->user($sender);
            }
        }
        if (isset($row['text']) && $row['text'] !== null && $row['text'] !== '') {
            $out['text'] = (string) $row['text'];
        }
        $entities = json_decode_array($row['text_entities'] ?? null, []);
        if ($entities) {
            $out['entities'] = $entities;
        }
        if ((int) ($row['is_private'] ?? 0) === 1) {
            $out['is_private'] = true;
        }
        if ((int) ($row['is_saved'] ?? 0) === 1) {
            $out['is_saved'] = true;
        }
        if ($isUnique) {
            if ((int) ($row['is_transferred'] ?? 0) === 0) {
                $out['can_be_transferred'] = true;
            }
        } else {
            if ((int) ($row['is_upgradeable'] ?? 0) === 1) {
                $out['can_be_upgraded'] = true;
            }
            if (!empty($row['unique_gift_number'])) {
                $out['unique_gift_number'] = (int) $row['unique_gift_number'];
            }
        }

        return $out;
    }

    /** Normalize a Gift object from a `gifts` row. */
    public static function giftObject(array $row): array
    {
        $giftId = (string) ($row['gift_id'] ?? ($row['id'] ?? 'gift'));
        $sticker = json_decode_array($row['sticker'] ?? null, []);
        if (!$sticker) {
            $sticker = [
                'file_id' => 'gift_sticker_' . $giftId,
                'file_unique_id' => 'gs_' . substr(md5($giftId), 0, 16),
            ];
        }
        $out = [
            'id' => $giftId,
            'sticker' => self::stickerObject($sticker),
            'star_count' => (int) ($row['star_count'] ?? 0),
        ];
        foreach (['upgrade_star_count' => 'int', 'total_count' => 'int', 'remaining_count' => 'int', 'personal_total_count' => 'int', 'personal_remaining_count' => 'int', 'unique_gift_variant_count' => 'int', 'published_date' => 'int'] as $field => $type) {
            if (isset($row[$field]) && $row[$field] !== null) {
                $out[$field] = (int) $row[$field];
            }
        }
        if (!empty($row['is_premium'])) {
            $out['is_premium'] = true;
        }
        if (!empty($row['has_colors'])) {
            $out['has_colors'] = true;
        }
        $background = json_decode_array($row['background'] ?? null, []);
        if ($background) {
            $out['background'] = $background;
        }
        return $out;
    }

    /** Normalize a UniqueGift object from a `unique_gifts` row. */
    public static function uniqueGiftObject(array $row, ?TelegramSerializer $ser = null): array
    {
        $model = json_decode_array($row['model'] ?? null, []);
        $symbol = json_decode_array($row['symbol'] ?? null, []);
        $backdrop = json_decode_array($row['backdrop'] ?? null, []);

        $modelOut = [
            'name' => (string) ($model['name'] ?? 'Model'),
            'sticker' => self::stickerObject(is_array($model['sticker'] ?? null) ? $model['sticker'] : []),
            'rarity_per_mille' => (int) ($model['rarity_per_mille'] ?? 0),
            'rarity' => (string) ($model['rarity'] ?? 'Common'),
        ];
        $symbolOut = [
            'name' => (string) ($symbol['name'] ?? 'Symbol'),
            'sticker' => self::stickerObject(is_array($symbol['sticker'] ?? null) ? $symbol['sticker'] : []),
            'rarity_per_mille' => (int) ($symbol['rarity_per_mille'] ?? 0),
        ];
        $colors = is_array($backdrop['colors'] ?? null) ? $backdrop['colors'] : [];
        $backdropOut = [
            'name' => (string) ($backdrop['name'] ?? 'Backdrop'),
            'colors' => [
                'center_color' => (int) ($colors['center_color'] ?? 0),
                'edge_color' => (int) ($colors['edge_color'] ?? 0),
                'symbol_color' => (int) ($colors['symbol_color'] ?? 0),
                'text_color' => (int) ($colors['text_color'] ?? 0),
            ],
            'rarity_per_mille' => (int) ($backdrop['rarity_per_mille'] ?? 0),
        ];

        $out = [
            'gift_id' => (string) ($row['gift_id'] ?? ''),
            'base_name' => (string) ($row['base_name'] ?? 'Gift'),
            'name' => (string) ($row['name'] ?? 'Gift #1'),
            'number' => (int) ($row['number'] ?? 1),
            'model' => $modelOut,
            'symbol' => $symbolOut,
            'backdrop' => $backdropOut,
        ];
        if (!empty($row['is_premium'])) {
            $out['is_premium'] = true;
        }
        if (!empty($row['is_burned'])) {
            $out['is_burned'] = true;
        }
        if (!empty($row['is_from_blockchain'])) {
            $out['is_from_blockchain'] = true;
        }
        $giftColors = json_decode_array($row['colors'] ?? null, []);
        if ($giftColors && isset($giftColors['light_theme_main_color'])) {
            $out['colors'] = $giftColors;
        }
        if (!empty($row['publisher_chat_id']) && $ser) {
            $chat = $ser->chat((int) $row['publisher_chat_id']);
            if ($chat) {
                $out['publisher_chat'] = $chat;
            }
        }
        return $out;
    }

    /** Minimal valid Sticker object (sticker, model/symbol stickers in gifts). */
    public static function stickerObject(array $sticker): array
    {
        $out = [
            'file_id' => (string) ($sticker['file_id'] ?? ''),
            'file_unique_id' => (string) ($sticker['file_unique_id'] ?? ''),
            'type' => (string) ($sticker['type'] ?? 'regular'),
            'width' => (int) ($sticker['width'] ?? 512),
            'height' => (int) ($sticker['height'] ?? 512),
            'is_animated' => (bool) ($sticker['is_animated'] ?? false),
            'is_video' => (bool) ($sticker['is_video'] ?? false),
        ];
        foreach (['emoji', 'set_name', 'custom_emoji_id'] as $field) {
            if (!empty($sticker[$field])) {
                $out[$field] = (string) $sticker[$field];
            }
        }
        if (!empty($sticker['emoji_list'])) {
            $out['emoji_list'] = is_array($sticker['emoji_list']) ? $sticker['emoji_list'] : json_decode_array($sticker['emoji_list'], []);
        }
        if (!empty($sticker['keywords'])) {
            $out['keywords'] = is_array($sticker['keywords']) ? $sticker['keywords'] : json_decode_array($sticker['keywords'], []);
        }
        if (!empty($sticker['mask_position'])) {
            $out['mask_position'] = is_array($sticker['mask_position']) ? $sticker['mask_position'] : json_decode_array($sticker['mask_position'], []);
        }
        if (isset($sticker['file_size']) && $sticker['file_size'] !== null) {
            $out['file_size'] = (int) $sticker['file_size'];
        }
        if (!empty($sticker['thumbnail']) && is_array($sticker['thumbnail'])) {
            $out['thumbnail'] = $sticker['thumbnail'];
        }
        return $out;
    }
}
