<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Stories controller — postStory, editStory, deleteStory, repostStory (Bot API 10.5).
 * Stories are posted on behalf of a business account connected to the calling bot.
 */
class StoriesController extends BotApiController
{
    private const ACTIVE_PERIODS = [21600, 43200, 86400, 172800]; // 6h, 12h, 24h, 48h

    /** postStory — create a story for the business account owner; returns Story. */
    public function postStory(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_manage_stories');

        $content = $this->storyContent($request, $this->botUserId($request));
        $activePeriod = (int) $this->intParam($request, 'active_period');
        if (!in_array($activePeriod, self::ACTIVE_PERIODS, true)) {
            throw TelegramApiException::badRequest('active_period must be one of 21600, 43200, 86400, or 172800');
        }
        $caption = $this->storyCaption($request);
        $areas = $request->has('areas') ? $this->arrayParam($request, 'areas') : null;
        $postToPage = $this->boolParam($request, 'post_to_chat_page');
        $protect = $this->boolParam($request, 'protect_content');

        $chatId = (int) $biz['user_id'];
        $storyId = $this->nextStoryId($chatId);
        $now = time();

        $this->db->table('stories')->insert([
            'story_id' => $storyId,
            'chat_id' => $chatId,
            'business_connection_id' => $biz['business_connection_id'],
            'content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'active_period' => $activePeriod,
            'areas' => $areas !== null ? json_encode($areas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'caption' => $caption['caption'],
            'parse_mode' => $caption['parse_mode'],
            'caption_entities' => $caption['caption_entities'] !== null
                ? json_encode($caption['caption_entities'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null,
            'date' => $now,
            'expire_date' => $now + $activePeriod,
            'posted_at' => $now,
            'is_deleted' => 0,
            'extra' => json_encode(['post_to_chat_page' => $postToPage, 'protect_content' => $protect], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ]);

        return $this->ok($this->storyObject($biz, $storyId));
    }

    /** editStory — replace content/caption/areas of an existing story; returns Story. */
    public function editStory(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_manage_stories');

        $storyId = (int) $this->intParam($request, 'story_id');
        $story = $this->findStory($biz, $storyId);

        $content = $this->storyContent($request, $this->botUserId($request));
        $caption = $this->storyCaption($request);
        $areas = $request->has('areas') ? $this->arrayParam($request, 'areas') : json_decode_array($story['areas'] ?? null, []);

        $this->db->table('stories')->where('id', $story['id'])->update([
            'content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'caption' => $caption['caption'] !== null ? $caption['caption'] : $story['caption'],
            'parse_mode' => $caption['parse_mode'] !== null ? $caption['parse_mode'] : $story['parse_mode'],
            'caption_entities' => $caption['caption_entities'] !== null
                ? json_encode($caption['caption_entities'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : $story['caption_entities'],
            'areas' => $areas !== [] ? json_encode($areas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'edited_at' => time(),
            'updated_at' => now(),
        ]);

        return $this->ok($this->storyObject($biz, $storyId));
    }

    /** deleteStory — soft-delete a story; returns True. */
    public function deleteStory(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_manage_stories');

        $storyId = (int) $this->intParam($request, 'story_id');
        $story = $this->findStory($biz, $storyId);

        $this->db->table('stories')->where('id', $story['id'])->update([
            'is_deleted' => 1,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** repostStory — repost an existing story to the business account; returns Story. */
    public function repostStory(Request $request, string $token = ''): Response
    {
        $biz = $this->business($request);
        $this->requireRight($biz, 'can_manage_stories');

        $fromChatId = (int) $this->intParam($request, 'from_chat_id');
        $fromStoryId = (int) $this->intParam($request, 'from_story_id');
        $activePeriod = (int) $this->intParam($request, 'active_period');
        if (!in_array($activePeriod, self::ACTIVE_PERIODS, true)) {
            throw TelegramApiException::badRequest('active_period must be one of 21600, 43200, 86400, or 172800');
        }
        $postToPage = $this->boolParam($request, 'post_to_chat_page');
        $protect = $this->boolParam($request, 'protect_content');

        $original = $this->db->table('stories')
            ->where('chat_id', $fromChatId)
            ->where('story_id', $fromStoryId)
            ->where('is_deleted', 0)
            ->first();
        if (!$original) {
            throw TelegramApiException::badRequest('story not found');
        }

        $chatId = (int) $biz['user_id'];
        $storyId = $this->nextStoryId($chatId);
        $now = time();

        $this->db->table('stories')->insert([
            'story_id' => $storyId,
            'chat_id' => $chatId,
            'business_connection_id' => $biz['business_connection_id'],
            'content' => $original['content'],
            'active_period' => $activePeriod,
            'areas' => $original['areas'],
            'from_chat_id' => $fromChatId,
            'from_story_id' => $fromStoryId,
            'date' => $now,
            'expire_date' => $now + $activePeriod,
            'posted_at' => $now,
            'is_deleted' => 0,
            'extra' => json_encode(['post_to_chat_page' => $postToPage, 'protect_content' => $protect], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ]);

        return $this->ok($this->storyObject($biz, $storyId));
    }

    // ------------------------------------------------------------------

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

    private function findStory(array $biz, int $storyId): array
    {
        $story = $this->db->table('stories')
            ->where('chat_id', (int) $biz['user_id'])
            ->where('story_id', $storyId)
            ->where('is_deleted', 0)
            ->first();
        if (!$story) {
            throw TelegramApiException::badRequest('story not found');
        }
        return $story;
    }

    private function nextStoryId(int $chatId): int
    {
        $max = (int) ($this->db->rawFetch('SELECT COALESCE(MAX(story_id), 0) AS m FROM stories WHERE chat_id = ?', [$chatId])['m'] ?? 0);
        return $max + 1;
    }

    /** Story object: chat + id (the only required/optional fields in Bot API 10.5). */
    private function storyObject(array $biz, int $storyId): array
    {
        $ownerId = (int) $biz['user_id'];
        $chat = $this->ser->findChat($ownerId);
        if (!$chat) {
            $owner = $this->ser->findUser($ownerId);
            $chat = [
                'id' => $ownerId,
                'type' => 'private',
                'first_name' => (string) ($owner['first_name'] ?? $biz['first_name'] ?? 'User'),
                'last_name' => $owner['last_name'] ?? null,
                'username' => $owner['username'] ?? $biz['username'] ?? null,
            ];
        }
        return [
            'chat' => $this->ser->chat($chat),
            'id' => $storyId,
        ];
    }

    /**
     * Validate InputStoryContent {type: photo|video, photo|video: InputFile|String, ...}
     * and resolve attach:// uploads to stored file ids.
     *
     * @return array<string, mixed> Normalized content object.
     */
    private function storyContent(Request $request, int $botId): array
    {
        $content = $this->jsonParam($request, 'content');
        if (!is_array($content)) {
            throw TelegramApiException::badRequest('content is invalid');
        }
        $type = (string) ($content['type'] ?? '');
        if (!in_array($type, ['photo', 'video'], true)) {
            throw TelegramApiException::badRequest('content.type must be "photo" or "video"');
        }
        $field = $type === 'photo' ? 'photo' : 'video';
        $ref = $content[$field] ?? null;
        if (!is_string($ref) || $ref === '') {
            throw TelegramApiException::badRequest("content.{$field} is required");
        }
        $fileId = $ref;
        if (str_starts_with($ref, 'attach://')) {
            $attachField = substr($ref, 9);
            $resolved = $this->resolveFileUpload($request, $attachField, $botId, 'story');
            if ($resolved === null || str_starts_with($resolved, 'attach://')) {
                throw TelegramApiException::badRequest('story media file is missing');
            }
            $fileId = $resolved;
        }

        $normalized = ['type' => $type, $field => $fileId];
        if ($type === 'video') {
            foreach (['duration', 'cover_frame_timestamp'] as $num) {
                if (isset($content[$num]) && !is_numeric($content[$num])) {
                    throw TelegramApiException::badRequest("content.{$num} must be a number");
                }
            }
            if (isset($content['duration'])) {
                $normalized['duration'] = (float) $content['duration'];
            }
            if (isset($content['cover_frame_timestamp'])) {
                $normalized['cover_frame_timestamp'] = (float) $content['cover_frame_timestamp'];
            }
            $normalized['is_animation'] = !empty($content['is_animation']);
        }
        return $normalized;
    }

    /**
     * @return array{caption: ?string, parse_mode: ?string, caption_entities: ?array}
     */
    private function storyCaption(Request $request): array
    {
        $caption = $this->strParam($request, 'caption');
        if ($caption !== null && mb_strlen($caption) > 2048) {
            throw TelegramApiException::badRequest('caption must be 0-2048 characters');
        }
        $parseMode = $this->strParam($request, 'parse_mode');
        if ($parseMode !== null && !in_array($parseMode, ['HTML', 'Markdown', 'MarkdownV2'], true)) {
            throw TelegramApiException::badRequest('parse_mode is invalid');
        }
        $entities = $request->has('caption_entities') ? $this->arrayParam($request, 'caption_entities') : null;
        return ['caption' => $caption, 'parse_mode' => $parseMode, 'caption_entities' => $entities];
    }
}
