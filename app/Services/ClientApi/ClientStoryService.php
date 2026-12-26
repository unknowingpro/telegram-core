<?php
declare(strict_types=1);

namespace App\Services\ClientApi;

use App\Core\Database;
use App\Services\BotApi\TelegramSerializer;

/**
 * Builds client-facing Story objects and owns the story visibility rule.
 */
class ClientStoryService
{
    private Database $db;
    private TelegramSerializer $ser;

    public function __construct(?Database $db = null, ?TelegramSerializer $ser = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ser = $ser ?? new TelegramSerializer($this->db);
    }

    /**
     * Client Story object for a `stories` row.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function serialize(array $row, ?int $viewerId): array
    {
        $storyDbId = (int) $row['id'];

        $content = null;
        if (($row['content'] ?? null) !== null && $row['content'] !== '') {
            $decoded = json_decode_array($row['content'], []);
            $content = $decoded === [] ? null : $decoded;
        }
        $captionEntities = null;
        if (($row['caption_entities'] ?? null) !== null && $row['caption_entities'] !== '') {
            $captionEntities = json_decode_array($row['caption_entities'], []);
        }
        $areas = null;
        if (($row['areas'] ?? null) !== null && $row['areas'] !== '') {
            $areas = json_decode_array($row['areas'], []);
        }

        $viewsCount = $this->db->table('story_views')->where('story_db_id', $storyDbId)->count();
        $reactionsCount = $this->db->table('story_reactions')->where('story_db_id', $storyDbId)->count();

        $isViewed = false;
        $myReaction = null;
        if ($viewerId !== null) {
            $isViewed = $this->db->table('story_views')
                ->where('story_db_id', $storyDbId)
                ->where('viewer_user_id', $viewerId)
                ->exists();
            $reactionRow = $this->db->table('story_reactions')
                ->where('story_db_id', $storyDbId)
                ->where('user_id', $viewerId)
                ->first();
            if ($reactionRow) {
                $reaction = json_decode_array($reactionRow['reaction'] ?? null, []);
                if (isset($reaction['emoji']) && is_string($reaction['emoji']) && $reaction['emoji'] !== '') {
                    $myReaction = $reaction['emoji'];
                }
            }
        }

        $caption = $row['caption'] ?? null;

        return [
            'id' => $storyDbId,
            'story_id' => (int) ($row['story_id'] ?? 0),
            'chat_id' => (int) ($row['chat_id'] ?? 0),
            'user' => $this->ser->user((int) ($row['chat_id'] ?? 0)),
            'content' => $content,
            'caption' => $caption !== null && $caption !== '' ? (string) $caption : null,
            'caption_entities' => $captionEntities,
            'active_period' => isset($row['active_period']) ? (int) $row['active_period'] : null,
            'areas' => $areas,
            'date' => isset($row['date']) ? (int) $row['date'] : null,
            'expire_date' => isset($row['expire_date']) ? (int) $row['expire_date'] : null,
            'posted_at' => isset($row['posted_at']) ? (int) $row['posted_at'] : null,
            'edited_at' => isset($row['edited_at']) ? (int) $row['edited_at'] : null,
            'is_edited' => !empty($row['edited_at']),
            'views_count' => $viewsCount,
            'reactions_count' => $reactionsCount,
            'my_reaction' => $myReaction,
            'is_viewed' => $isViewed,
        ];
    }

    /** Deleted stories are hidden everywhere; owners see their own stories even when expired. */
    public function isVisible(array $row, ?int $viewerId): bool
    {
        if ((int) ($row['is_deleted'] ?? 0) === 1) {
            return false;
        }
        $authorId = (int) ($row['chat_id'] ?? 0);
        if ($viewerId !== null && $authorId === $viewerId) {
            return true;
        }
        if ((int) ($row['expire_date'] ?? 0) <= time()) {
            return false;
        }
        return $this->privacyAllows($authorId, $viewerId, 'stories');
    }

    /** Author privacy (user_settings.privacy.stories): everybody / contacts / nobody. */
    private function privacyAllows(int $authorId, ?int $viewerId, string $key): bool
    {
        $row = $this->db->table('user_settings')->where('user_id', $authorId)->first();
        $stored = $row ? json_decode_array($row['privacy'] ?? null, []) : [];
        $value = isset($stored[$key]) && is_string($stored[$key]) ? $stored[$key] : 'everybody';
        if ($value === 'everybody') {
            return true;
        }
        if ($value === 'contacts' && $viewerId !== null) {
            return $this->db->table('contacts')
                ->where('user_id', $authorId)
                ->where('contact_user_id', $viewerId)
                ->exists();
        }
        return false;
    }

    public function findVisible(int $id, ?int $viewerId): ?array
    {
        $row = $this->db->table('stories')->where('id', $id)->first();
        if (!$row || !$this->isVisible($row, $viewerId)) {
            return null;
        }
        return $row;
    }
}
