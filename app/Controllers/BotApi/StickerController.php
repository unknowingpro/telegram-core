<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\FileService;

/**
 * Sticker controller — sticker set management (Bot API 10.5).
 * Sticker sets are owned by the bot that created them; other bots can read
 * public sets via getStickerSet but cannot modify them.
 */
class StickerController extends BotApiController
{
    private const FORMATS = ['static', 'animated', 'video'];
    private const STICKER_TYPES = ['regular', 'mask', 'custom_emoji'];
    private const MAX_STICKERS_DEFAULT = 120;
    private const MAX_STICKERS_CUSTOM_EMOJI = 200;
    private const MAX_INITIAL_STICKERS = 50;

    /**
     * getStickerSet — returns a StickerSet with all stickers in order.
     */
    public function getStickerSet(Request $request): Response
    {
        $name = (string) $this->param($request, 'name');
        $set = $this->db->table('sticker_sets')->where('name', $name)->first();
        if (!$set) {
            throw TelegramApiException::badRequest('sticker set not found');
        }

        $rows = $this->db->table('stickers')
            ->where('set_id', $set['id'])
            ->orderBy('position', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();

        $stickers = [];
        foreach ($rows as $row) {
            $row['set_name'] = $set['name'];
            $stickers[] = $this->ser->sticker($row);
        }

        $result = [
            'name' => (string) $set['name'],
            'title' => (string) $set['title'],
            'sticker_type' => (string) $set['sticker_type'],
            'stickers' => $stickers,
        ];
        $thumbnail = $this->resolveThumbnail($set);
        if ($thumbnail !== null) {
            $result['thumbnail'] = $thumbnail;
        }

        return $this->ok($result);
    }

    /**
     * getCustomEmojiStickers — returns stickers for the requested custom emoji identifiers.
     */
    public function getCustomEmojiStickers(Request $request): Response
    {
        $ids = $this->arrayParam($request, 'custom_emoji_ids');
        if (count($ids) > 200) {
            throw TelegramApiException::badRequest('too many custom emoji identifiers');
        }

        $stickers = [];
        foreach ($ids as $id) {
            if (!is_string($id) && !is_int($id)) {
                continue;
            }
            $id = (string) $id;
            $row = $this->db->table('stickers')->where('file_unique_id', $id)->first();
            if (!$row) {
                continue;
            }
            $set = $this->db->table('sticker_sets')->where('id', $row['set_id'])->first();
            if ($set) {
                $row['set_name'] = $set['name'];
            }
            $stickers[] = $this->ser->sticker($row);
        }

        return $this->ok($stickers);
    }

    /**
     * uploadStickerFile — uploads a sticker file for later use and returns the File object.
     */
    public function uploadStickerFile(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $this->intParam($request, 'user_id'); // validated as required by middleware
        $format = (string) $this->param($request, 'sticker_format', '');
        $this->assertFormat($format);

        $fileId = $this->resolveFileUpload($request, 'sticker', $botUserId, 'sticker_');
        if ($fileId === null) {
            throw TelegramApiException::badRequest('sticker file is missing');
        }
        $media = $this->db->table('media')->where('file_id', $fileId)->first();
        if (!$media) {
            throw TelegramApiException::badRequest('invalid sticker file');
        }

        return $this->ok($this->ser->file($media, false));
    }

    /**
     * createNewStickerSet — creates a sticker set owned by the calling bot.
     */
    public function createNewStickerSet(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $this->intParam($request, 'user_id'); // required parameter
        $name = (string) $this->param($request, 'name', '');
        $title = (string) $this->param($request, 'title', '');
        $stickerType = (string) $this->param($request, 'sticker_type', 'regular');
        $stickers = $this->arrayParam($request, 'stickers');
        $needsRepainting = $this->boolParam($request, 'needs_repainting', false);

        $this->assertSetName($name);
        $this->assertTitle($title);
        if (!in_array($stickerType, self::STICKER_TYPES, true)) {
            throw TelegramApiException::badRequest('invalid sticker_type');
        }
        $count = count($stickers);
        if ($count < 1 || $count > self::MAX_INITIAL_STICKERS) {
            throw TelegramApiException::badRequest('stickers must contain 1-50 items');
        }
        if ($this->db->table('sticker_sets')->where('name', $name)->exists()) {
            throw TelegramApiException::badRequest('sticker set already exists');
        }

        $this->db->transaction(function () use ($name, $title, $stickerType, $needsRepainting, $stickers, $botUserId, $request): void {
            $setId = (int) $this->db->table('sticker_sets')->insert([
                'name' => $name,
                'title' => $title,
                'sticker_type' => $stickerType,
                'is_animated' => 0,
                'is_video' => 0,
                'owner_id' => $botUserId,
                'created_at' => now(),
            ]);
            $set = $this->db->table('sticker_sets')->where('id', $setId)->first();

            $flags = ['animated' => false, 'video' => false];
            foreach (array_values($stickers) as $i => $input) {
                $fields = $this->buildStickerFields($set, $input, $request, $botUserId);
                $flags[$fields['format'] === 'animated' ? 'animated' : ($fields['format'] === 'video' ? 'video' : 'static')] = true;
                $fields['set_id'] = $setId;
                $fields['type'] = $stickerType;
                $fields['needs_repainting'] = $needsRepainting ? 1 : 0;
                $fields['position'] = $i;
                $fields['created_at'] = now();
                $this->db->table('stickers')->insert($fields);
            }

            $this->db->table('sticker_sets')->where('id', $setId)->update([
                'is_animated' => !empty($flags['animated']) ? 1 : 0,
                'is_video' => !empty($flags['video']) ? 1 : 0,
            ]);
        });

        return $this->ok(true);
    }

    /**
     * addStickerToSet — adds a sticker to a set owned by the bot.
     */
    public function addStickerToSet(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $this->intParam($request, 'user_id'); // required parameter
        $set = $this->ownedSet((string) $this->param($request, 'name', ''), $botUserId);
        $input = $this->jsonParam($request, 'sticker');

        $existing = $this->db->table('stickers')->where('set_id', $set['id'])->count();
        if ($existing >= $this->maxStickers($set)) {
            throw TelegramApiException::badRequest('too many stickers in the set');
        }

        $fields = $this->buildStickerFields($set, $input, $request, $botUserId);

        // "If exactly the same sticker had already been added to the set, then the set isn't changed."
        $duplicate = $this->db->table('stickers')
            ->where('set_id', $set['id'])
            ->where('file_unique_id', $fields['file_unique_id'])
            ->first();
        if ($duplicate) {
            return $this->ok(true);
        }

        $fields['set_id'] = $set['id'];
        $fields['type'] = $set['sticker_type'];
        $fields['needs_repainting'] = !empty($set['needs_repainting']) ? 1 : 0;
        $fields['position'] = $existing;
        $fields['created_at'] = now();
        $this->db->table('stickers')->insert($fields);

        $this->syncSetFormatFlags($set);

        return $this->ok(true);
    }

    /**
     * setStickerPositionInSet — moves a sticker to a zero-based position and re-indexes the set.
     */
    public function setStickerPositionInSet(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        [$sticker, $set] = $this->ownedSticker((string) $this->param($request, 'sticker', ''), $botUserId);
        $position = $this->intParam($request, 'position', 0) ?? 0;

        $rows = $this->db->table('stickers')
            ->where('set_id', $set['id'])
            ->orderBy('position', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();

        $ordered = [];
        foreach ($rows as $row) {
            if ((int) $row['id'] !== (int) $sticker['id']) {
                $ordered[] = $row;
            }
        }
        $target = max(0, min($position, count($ordered)));
        array_splice($ordered, $target, 0, [$sticker]);

        $this->db->transaction(function () use ($ordered): void {
            foreach ($ordered as $index => $row) {
                $this->db->table('stickers')->where('id', $row['id'])->update(['position' => $index]);
            }
        });

        return $this->ok(true);
    }

    /**
     * deleteStickerFromSet — deletes a sticker from a set owned by the bot and re-indexes the rest.
     */
    public function deleteStickerFromSet(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        [$sticker, $set] = $this->ownedSticker((string) $this->param($request, 'sticker', ''), $botUserId);

        $this->db->transaction(function () use ($sticker, $set): void {
            $this->db->table('stickers')->where('id', $sticker['id'])->delete();
            $rows = $this->db->table('stickers')
                ->where('set_id', $set['id'])
                ->orderBy('position', 'ASC')
                ->orderBy('id', 'ASC')
                ->get();
            foreach ($rows as $index => $row) {
                if ((int) $row['position'] !== $index) {
                    $this->db->table('stickers')->where('id', $row['id'])->update(['position' => $index]);
                }
            }
        });

        $this->syncSetFormatFlags($set);

        return $this->ok(true);
    }

    /**
     * replaceStickerInSet — replaces an existing sticker in a set owned by the bot.
     */
    public function replaceStickerInSet(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $this->intParam($request, 'user_id'); // required parameter
        $set = $this->ownedSet((string) $this->param($request, 'name', ''), $botUserId);
        $oldSticker = (string) $this->param($request, 'old_sticker', '');
        $row = $this->db->table('stickers')
            ->where('set_id', $set['id'])
            ->where('file_id', $oldSticker)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('sticker not found in the sticker set');
        }

        $input = $this->jsonParam($request, 'sticker');
        $fields = $this->buildStickerFields($set, $input, $request, $botUserId);

        $this->db->table('stickers')->where('id', $row['id'])->update($fields);
        $this->syncSetFormatFlags($set);

        return $this->ok(true);
    }

    /**
     * setStickerSetTitle — updates the title of a set owned by the bot.
     */
    public function setStickerSetTitle(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $set = $this->ownedSet((string) $this->param($request, 'name', ''), $botUserId);
        $title = (string) $this->param($request, 'title', '');
        $this->assertTitle($title);

        $this->db->table('sticker_sets')->where('id', $set['id'])->update(['title' => $title]);

        return $this->ok(true);
    }

    /**
     * setStickerSetThumbnail — sets or removes the thumbnail of a regular/mask sticker set.
     */
    public function setStickerSetThumbnail(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $this->intParam($request, 'user_id'); // required parameter
        $set = $this->ownedSet((string) $this->param($request, 'name', ''), $botUserId);
        $format = (string) $this->param($request, 'format', '');
        $this->assertFormat($format);

        $expected = (int) $set['is_video'] ? 'video' : ((int) $set['is_animated'] ? 'animated' : 'static');
        if ($format !== $expected) {
            throw TelegramApiException::badRequest('thumbnail format does not match the sticker format');
        }

        $thumbnail = $request->has('thumbnail') ? $request->input('thumbnail') : null;
        if ($thumbnail === null || $thumbnail === '' || $thumbnail === []) {
            $this->db->table('sticker_sets')->where('id', $set['id'])->update([
                'thumbnail_file_id' => null,
                'thumbnail' => null,
            ]);
            return $this->ok(true);
        }

        if (is_string($thumbnail) && str_starts_with($thumbnail, 'attach://')) {
            $thumbnail = substr($thumbnail, 9);
            $fileId = $this->resolveFileUpload($request, $thumbnail, $botUserId, 'thumb_');
        } elseif (is_array($thumbnail) && isset($thumbnail['tmp_name'])) {
            $fileId = (new FileService())->storeUpload($thumbnail, $botUserId, 'thumb_')['file_id'];
        } else {
            $fileId = $this->resolveFileUpload($request, 'thumbnail', $botUserId, 'thumb_');
        }

        if ($fileId === null) {
            throw TelegramApiException::badRequest('invalid thumbnail file');
        }
        $media = $this->db->table('media')->where('file_id', $fileId)->first();
        if (!$media) {
            throw TelegramApiException::badRequest('invalid thumbnail file');
        }

        $this->db->table('sticker_sets')->where('id', $set['id'])->update([
            'thumbnail_file_id' => $media['file_id'],
            'thumbnail' => json_encode($this->ser->photoSize($media), JSON_UNESCAPED_UNICODE),
        ]);

        return $this->ok(true);
    }

    /**
     * setCustomEmojiStickerSetThumbnail — sets (or clears) a custom emoji sticker set thumbnail.
     */
    public function setCustomEmojiStickerSetThumbnail(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $set = $this->ownedSet((string) $this->param($request, 'name', ''), $botUserId);
        $customEmojiId = $this->strParam($request, 'custom_emoji_id');

        if ($customEmojiId === null || $customEmojiId === '') {
            $this->db->table('sticker_sets')->where('id', $set['id'])->update([
                'thumbnail_file_id' => null,
                'thumbnail' => null,
            ]);
            return $this->ok(true);
        }

        $sticker = $this->db->table('stickers')
            ->where('set_id', $set['id'])
            ->whereRaw('(file_unique_id = ? OR file_id = ?)', [$customEmojiId, $customEmojiId])
            ->first();
        if (!$sticker) {
            throw TelegramApiException::badRequest('custom emoji not found in the sticker set');
        }

        $thumbnail = [
            'file_id' => (string) $sticker['file_id'],
            'file_unique_id' => (string) $sticker['file_unique_id'],
            'width' => (int) $sticker['width'],
            'height' => (int) $sticker['height'],
        ];
        $this->db->table('sticker_sets')->where('id', $set['id'])->update([
            'thumbnail_file_id' => $sticker['file_id'],
            'thumbnail' => json_encode($thumbnail, JSON_UNESCAPED_UNICODE),
        ]);

        return $this->ok(true);
    }

    /**
     * setStickerEmojiList — replaces the emoji list of a sticker owned by the bot.
     */
    public function setStickerEmojiList(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        [$sticker] = $this->ownedSticker((string) $this->param($request, 'sticker', ''), $botUserId);
        $emojiList = $this->arrayParam($request, 'emoji_list');
        if (count($emojiList) < 1 || count($emojiList) > 20) {
            throw TelegramApiException::badRequest('emoji_list must contain 1-20 items');
        }
        $clean = [];
        foreach ($emojiList as $emoji) {
            if (!is_string($emoji) || $emoji === '') {
                throw TelegramApiException::badRequest("can't parse emoji_list");
            }
            $clean[] = $emoji;
        }

        $this->db->table('stickers')->where('id', $sticker['id'])->update([
            'emoji_list' => json_encode($clean, JSON_UNESCAPED_UNICODE),
            'emoji' => implode('', $clean),
        ]);

        return $this->ok(true);
    }

    /**
     * setStickerKeywords — sets or clears search keywords of a sticker owned by the bot.
     */
    public function setStickerKeywords(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        [$sticker] = $this->ownedSticker((string) $this->param($request, 'sticker', ''), $botUserId);

        $raw = $request->has('keywords') ? $request->input('keywords') : null;
        if ($raw === null || $raw === '' || $raw === []) {
            $this->db->table('stickers')->where('id', $sticker['id'])->update(['keywords' => null]);
            return $this->ok(true);
        }

        $keywords = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($keywords)) {
            throw TelegramApiException::badRequest("can't parse keywords");
        }
        if (count($keywords) > 20) {
            throw TelegramApiException::badRequest('too many keywords');
        }
        $total = 0;
        $clean = [];
        foreach ($keywords as $keyword) {
            if (!is_string($keyword) || $keyword === '') {
                throw TelegramApiException::badRequest("can't parse keywords");
            }
            $total += mb_strlen($keyword);
            $clean[] = $keyword;
        }
        if ($total > 64) {
            throw TelegramApiException::badRequest('keywords are too long');
        }

        $this->db->table('stickers')->where('id', $sticker['id'])->update([
            'keywords' => $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_UNICODE),
        ]);

        return $this->ok(true);
    }

    /**
     * setStickerMaskPosition — sets or removes the mask position of a sticker owned by the bot.
     */
    public function setStickerMaskPosition(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        [$sticker] = $this->ownedSticker((string) $this->param($request, 'sticker', ''), $botUserId);

        $raw = $request->has('mask_position') ? $request->input('mask_position') : null;
        if ($raw === null || $raw === '' || $raw === []) {
            $this->db->table('stickers')->where('id', $sticker['id'])->update(['mask_position' => null]);
            return $this->ok(true);
        }

        $mask = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($mask)) {
            throw TelegramApiException::badRequest("can't parse mask_position");
        }
        $this->assertMaskPosition($mask);

        $this->db->table('stickers')->where('id', $sticker['id'])->update([
            'mask_position' => json_encode([
                'point' => (string) $mask['point'],
                'x_shift' => (float) $mask['x_shift'],
                'y_shift' => (float) $mask['y_shift'],
                'scale' => (float) $mask['scale'],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        return $this->ok(true);
    }

    /**
     * deleteStickerSet — deletes a sticker set owned by the bot.
     */
    public function deleteStickerSet(Request $request): Response
    {
        $botUserId = $this->botUserId($request);
        $set = $this->ownedSet((string) $this->param($request, 'name', ''), $botUserId);

        $this->db->transaction(function () use ($set): void {
            $this->db->table('stickers')->where('set_id', $set['id'])->delete();
            $this->db->table('sticker_sets')->where('id', $set['id'])->delete();
        });

        return $this->ok(true);
    }

    // ------------------------------------------------------------------
    // Internal helpers
    // ------------------------------------------------------------------

    private function ownedSet(string $name, int $botUserId): array
    {
        $set = $this->db->table('sticker_sets')->where('name', $name)->first();
        if (!$set) {
            throw TelegramApiException::badRequest('sticker set not found');
        }
        if ((int) $set['owner_id'] !== $botUserId) {
            throw TelegramApiException::forbidden('sticker set is not owned by the bot');
        }
        return $set;
    }

    /** @return array{0: array, 1: array} [sticker row, set row] */
    private function ownedSticker(string $fileId, int $botUserId): array
    {
        $sticker = $this->db->table('stickers')->where('file_id', $fileId)->first();
        if (!$sticker) {
            throw TelegramApiException::badRequest('sticker not found');
        }
        $set = $this->db->table('sticker_sets')->where('id', $sticker['set_id'])->first();
        if (!$set) {
            throw TelegramApiException::badRequest('sticker set not found');
        }
        if ((int) $set['owner_id'] !== $botUserId) {
            throw TelegramApiException::forbidden('sticker set is not owned by the bot');
        }
        return [$sticker, $set];
    }

    private function maxStickers(array $set): int
    {
        return ($set['sticker_type'] ?? 'regular') === 'custom_emoji'
            ? self::MAX_STICKERS_CUSTOM_EMOJI
            : self::MAX_STICKERS_DEFAULT;
    }

    private function assertSetName(string $name): void
    {
        if (
            $name === ''
            || strlen($name) > 64
            || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $name)
            || str_contains($name, '__')
        ) {
            throw TelegramApiException::badRequest('invalid sticker set name');
        }
    }

    private function assertTitle(string $title): void
    {
        $length = mb_strlen($title);
        if ($length < 1 || $length > 64) {
            throw TelegramApiException::badRequest('sticker set title must be 1-64 characters');
        }
    }

    private function assertFormat(string $format): void
    {
        if (!in_array($format, self::FORMATS, true)) {
            throw TelegramApiException::badRequest('invalid sticker format');
        }
    }

    private function assertMaskPosition(array $mask): void
    {
        $points = ['forehead', 'eyes', 'mouth', 'chin'];
        if (!isset($mask['point']) || !in_array($mask['point'], $points, true)) {
            throw TelegramApiException::badRequest("can't parse mask_position: invalid point");
        }
        foreach (['x_shift', 'y_shift', 'scale'] as $field) {
            if (!isset($mask[$field]) || !is_numeric($mask[$field])) {
                throw TelegramApiException::badRequest("can't parse mask_position: {$field} is missing");
            }
        }
    }

    /**
     * Resolve an InputFile reference (upload array, attach://name or existing file_id)
     * to a media row.
     */
    private function resolveStickerMedia(mixed $ref, Request $request, int $botUserId): array
    {
        $fileId = null;

        if (is_array($ref) && isset($ref['tmp_name'])) {
            $fileId = (new FileService())->storeUpload($ref, $botUserId, 'sticker_')['file_id'];
        } elseif (is_string($ref) && str_starts_with($ref, 'attach://')) {
            $fileId = $this->resolveFileUpload($request, substr($ref, 9), $botUserId, 'sticker_');
        } elseif (is_string($ref) && $ref !== '') {
            // Another attach:// reference was not present; fall through to plain file_id.
            $fileId = $ref;
        }

        if ($fileId === null || $fileId === '') {
            throw TelegramApiException::badRequest('invalid sticker file');
        }
        $media = $this->db->table('media')->where('file_id', $fileId)->first();
        if (!$media) {
            throw TelegramApiException::badRequest('invalid sticker file');
        }
        return $media;
    }

    /**
     * Build the stickers row fields (without set_id/type/position) from an InputSticker object.
     *
     * @return array<string, mixed>
     */
    private function buildStickerFields(array $set, mixed $input, Request $request, int $botUserId): array
    {
        if (!is_array($input)) {
            throw TelegramApiException::badRequest("can't parse sticker: object expected");
        }
        $media = $this->resolveStickerMedia($input['sticker'] ?? null, $request, $botUserId);

        $format = (string) ($input['format'] ?? '');
        $this->assertFormat($format);

        $emojiList = $input['emoji_list'] ?? null;
        if (!is_array($emojiList) || $emojiList === []) {
            throw TelegramApiException::badRequest("can't parse sticker: emoji_list is missing");
        }
        if (count($emojiList) > 20) {
            throw TelegramApiException::badRequest('too many emoji in emoji_list');
        }
        $cleanEmoji = [];
        foreach ($emojiList as $emoji) {
            if (!is_string($emoji) || $emoji === '') {
                throw TelegramApiException::badRequest("can't parse sticker: invalid emoji_list");
            }
            $cleanEmoji[] = $emoji;
        }

        $keywords = null;
        if (array_key_exists('keywords', $input) && $input['keywords'] !== null && $input['keywords'] !== []) {
            if (!is_array($input['keywords']) || count($input['keywords']) > 20) {
                throw TelegramApiException::badRequest("can't parse sticker: invalid keywords");
            }
            $total = 0;
            $cleanKeywords = [];
            foreach ($input['keywords'] as $keyword) {
                if (!is_string($keyword) || $keyword === '') {
                    throw TelegramApiException::badRequest("can't parse sticker: invalid keywords");
                }
                $total += mb_strlen($keyword);
                $cleanKeywords[] = $keyword;
            }
            if ($total > 64) {
                throw TelegramApiException::badRequest('sticker keywords are too long');
            }
            $keywords = $cleanKeywords;
        }

        $mask = null;
        if (array_key_exists('mask_position', $input) && is_array($input['mask_position']) && $input['mask_position'] !== []) {
            $this->assertMaskPosition($input['mask_position']);
            $mask = [
                'point' => (string) $input['mask_position']['point'],
                'x_shift' => (float) $input['mask_position']['x_shift'],
                'y_shift' => (float) $input['mask_position']['y_shift'],
                'scale' => (float) $input['mask_position']['scale'],
            ];
        }

        return [
            'file_id' => (string) $media['file_id'],
            'file_unique_id' => (string) $media['file_unique_id'],
            'media_id' => (int) $media['id'],
            'format' => $format,
            'width' => (int) ($media['width'] ?? 512) ?: 512,
            'height' => (int) ($media['height'] ?? 512) ?: 512,
            'is_animated' => $format === 'animated' ? 1 : 0,
            'is_video' => $format === 'video' ? 1 : 0,
            'emoji' => implode('', $cleanEmoji),
            'emoji_list' => json_encode($cleanEmoji, JSON_UNESCAPED_UNICODE),
            'keywords' => $keywords === null ? null : json_encode($keywords, JSON_UNESCAPED_UNICODE),
            'mask_position' => $mask === null ? null : json_encode($mask, JSON_UNESCAPED_UNICODE),
            'file_size' => (int) ($media['file_size'] ?? 0),
            'set_id' => $set['id'],
        ];
    }

    /** Recompute is_animated / is_video flags of a set from its stickers. */
    private function syncSetFormatFlags(array $set): void
    {
        $rows = $this->db->table('stickers')->where('set_id', $set['id'])->get();
        $animated = false;
        $video = false;
        foreach ($rows as $row) {
            if ($row['format'] === 'animated' || (int) $row['is_animated'] === 1) {
                $animated = true;
            }
            if ($row['format'] === 'video' || (int) $row['is_video'] === 1) {
                $video = true;
            }
        }
        $this->db->table('sticker_sets')->where('id', $set['id'])->update([
            'is_animated' => ($animated && !$video) ? 1 : 0,
            'is_video' => $video ? 1 : 0,
        ]);
    }

    /** Thumbnail PhotoSize for a sticker set, or null when unset. */
    private function resolveThumbnail(array $set): ?array
    {
        if (!empty($set['thumbnail'])) {
            $thumb = json_decode_array($set['thumbnail'], []);
            if ($thumb) {
                return $thumb;
            }
        }
        if (!empty($set['thumbnail_file_id'])) {
            $media = $this->db->table('media')->where('file_id', $set['thumbnail_file_id'])->first();
            if ($media) {
                return $this->ser->photoSize($media);
            }
            $sticker = $this->db->table('stickers')->where('file_id', $set['thumbnail_file_id'])->first();
            if ($sticker) {
                return [
                    'file_id' => (string) $sticker['file_id'],
                    'file_unique_id' => (string) $sticker['file_unique_id'],
                    'width' => (int) $sticker['width'],
                    'height' => (int) $sticker['height'],
                ];
            }
        }
        return null;
    }
}
