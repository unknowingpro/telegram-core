<?php
declare(strict_types=1);

namespace App\Services\BotApi;

use App\Core\Database;
use App\Core\Request;
use App\Core\TelegramApiException;

/**
 * Builds the OwnedGifts list response for getUserGifts / getChatGifts /
 * getBusinessAccountGifts: applies the Bot API filters, sorting and pagination,
 * and serializes each row through TelegramSerializer::ownedGift().
 */
class OwnedGiftsService
{
    private Database $db;
    private TelegramSerializer $ser;

    public function __construct(?Database $db = null, ?TelegramSerializer $ser = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = $ser ?? new TelegramSerializer($this->db);
    }

    /**
     * @param array<int, array<string, mixed>> $rows user_gifts rows
     * @return array<string, mixed>
     */
    public function build(Request $request, array $rows): array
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
                $metaCache[$giftId] = $this->db->table('gifts')->where('gift_id', $giftId)->first();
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

        $offsetRaw = $request->input('offset', '');
        $offset = max(0, (int) ($offsetRaw !== null && $offsetRaw !== '' ? $offsetRaw : 0));
        $limit = $request->input('limit');
        $limit = $limit === null || $limit === '' ? 100 : (int) $limit;
        if ($limit < 1 || $limit > 100) {
            throw TelegramApiException::badRequest('limit must be between 1 and 100');
        }

        $total = count($filtered);
        $slice = array_slice($filtered, $offset, $limit);
        $gifts = array_map(
            fn (array $item): array => $this->ser->ownedGift($item['row'], $item['meta']),
            $slice
        );

        $out = ['total_count' => $total, 'gifts' => $gifts];
        if ($offset + $limit < $total) {
            $out['next_offset'] = (string) ($offset + $limit);
        }
        return $out;
    }
}
