<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\ClientApi\ClientInputSanitizer;
use App\Services\ClientApi\ClientMediaService;
use App\Services\ClientApi\ClientStoryService;

/**
 * Client API — user stories (feed, post, view, react, edit, delete).
 */
class StoriesController extends ClientApiController
{
    private const CAPTION_MAX_LENGTH = 1024;
    private const ACTIVE_PERIOD_DEFAULT = 86400;
    private const ACTIVE_PERIOD_MIN = 3600;
    private const ACTIVE_PERIOD_MAX = 172800;
    private const MAX_AREAS = 50;

    private ClientStoryService $stories;
    private ClientMediaService $media;
    private ClientInputSanitizer $sanitizer;

    public function __construct()
    {
        parent::__construct();
        $this->stories = new ClientStoryService($this->db, $this->ser);
        $this->media = new ClientMediaService($this->db);
        $this->sanitizer = new ClientInputSanitizer();
    }

    /** GET /api/stories — active stories of me and my contacts, grouped by author. */
    public function index(Request $request): Response
    {
        $uid = $this->userId($request);

        $authors = [$uid];
        foreach ($this->db->table('contacts')->where('user_id', $uid)->get() as $contact) {
            $authors[] = (int) $contact['contact_user_id'];
        }
        $authors = array_values(array_unique($authors));

        $rows = $this->db->table('stories')
            ->whereIn('chat_id', $authors)
            ->where('is_deleted', 0)
            ->where('expire_date', '>', time())
            ->get();

        $groups = [];
        foreach ($rows as $row) {
            if (!$this->stories->isVisible($row, $uid)) {
                continue;
            }
            $authorId = (int) $row['chat_id'];
            if (!isset($groups[$authorId])) {
                $user = $this->ser->user($authorId);
                if ($user === null) {
                    continue;
                }
                $groups[$authorId] = ['user' => $user, 'stories' => [], '_sort' => 0];
            }
            $groups[$authorId]['stories'][] = $this->stories->serialize($row, $uid);
            $latest = (int) ($row['posted_at'] ?? $row['date'] ?? 0);
            if ($latest > $groups[$authorId]['_sort']) {
                $groups[$authorId]['_sort'] = $latest;
            }
        }

        $out = [];
        foreach ($groups as $group) {
            usort($group['stories'], static fn (array $a, array $b): int => $a['story_id'] <=> $b['story_id']);
            $out[] = $group;
        }
        usort($out, static function (array $a, array $b): int {
            return ($b['_sort'] <=> $a['_sort']) ?: ((int) $a['user']['id'] <=> (int) $b['user']['id']);
        });
        foreach ($out as &$group) {
            unset($group['_sort']);
        }
        unset($group);

        return $this->ok($out);
    }

    /** POST /api/stories — post a photo or video story. */
    public function store(Request $request): Response
    {
        $request->all(); // surface malformed JSON body as 400
        $uid = $this->userId($request);

        $typeRaw = $request->input('type', 'photo');
        if ($typeRaw === null || $typeRaw === '') {
            $typeRaw = 'photo';
        }
        if (!is_string($typeRaw)) {
            throw TelegramApiException::badRequest('invalid story content type');
        }
        $type = strtolower(trim($typeRaw));
        if (!in_array($type, ['photo', 'video'], true)) {
            throw TelegramApiException::badRequest('invalid story content type');
        }

        $activePeriod = self::ACTIVE_PERIOD_DEFAULT;
        $periodRaw = $request->input('active_period');
        if ($periodRaw !== null && $periodRaw !== '') {
            if (!is_numeric($periodRaw)) {
                throw TelegramApiException::badRequest('invalid active_period');
            }
            $activePeriod = (int) $periodRaw;
            if ($activePeriod < self::ACTIVE_PERIOD_MIN || $activePeriod > self::ACTIVE_PERIOD_MAX) {
                throw TelegramApiException::badRequest('invalid active_period');
            }
        }

        $areas = $this->parseAreas($request->has('areas') ? $request->input('areas') : null);

        // Validate caption metadata before resolving the media, so a rejected post never stores an upload.
        $caption = null;
        $captionEntities = null;
        $captionRaw = $request->has('caption') ? $request->input('caption') : null;
        if ($captionRaw !== null && $captionRaw !== '') {
            if (!is_string($captionRaw) && !is_numeric($captionRaw)) {
                throw TelegramApiException::badRequest('invalid caption');
            }
            $caption = (string) $captionRaw;
            if (mb_strlen($caption) > self::CAPTION_MAX_LENGTH) {
                throw TelegramApiException::badRequest('story caption is too long');
            }
            $entitiesRaw = $this->jsonArrayInput($request, 'caption_entities');
            if ($entitiesRaw !== null) {
                $clean = $this->sanitizer->sanitizeEntities($entitiesRaw, $caption);
                $captionEntities = $clean === [] ? null : $clean;
            }
        } else {
            $entitiesRaw = $this->jsonArrayInput($request, 'caption_entities');
            if ($entitiesRaw !== null && $entitiesRaw !== []) {
                throw TelegramApiException::badRequest('caption_entities require a caption');
            }
        }

        $media = $this->media->resolveForMessage($request, $uid, $type);
        $payload = $this->media->buildMessagePayload($type, $request, $uid, (string) $media['file_id'], null);
        $content = ['type' => $type, 'data' => $payload['content_data'] ?? null];

        $now = time();
        $storyDbId = (int) $this->db->transaction(function () use ($uid, $content, $activePeriod, $areas, $caption, $captionEntities, $now): int {
            $max = (int) ($this->db->rawFetch('SELECT COALESCE(MAX(story_id), 0) AS m FROM stories WHERE chat_id = ?', [$uid])['m'] ?? 0);
            return (int) $this->db->table('stories')->insert([
                'story_id' => $max + 1,
                'chat_id' => $uid,
                'content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'active_period' => $activePeriod,
                'areas' => $areas !== null ? json_encode($areas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'caption' => $caption,
                'caption_entities' => $captionEntities !== null
                    ? json_encode($captionEntities, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : null,
                'date' => $now,
                'expire_date' => $now + $activePeriod,
                'posted_at' => $now,
                'is_deleted' => 0,
                'created_at' => now(),
            ]);
        });

        $row = $this->db->table('stories')->where('id', $storyDbId)->first();
        return $this->ok($this->stories->serialize($row, $uid));
    }

    /** GET /api/stories/{id} — one story (owner or active story). */
    public function show(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $storyDbId = $this->routeInt($id, 'story id');
        $row = $this->stories->findVisible($storyDbId, $uid);
        if (!$row) {
            throw TelegramApiException::badRequest('story not found');
        }
        return $this->ok($this->stories->serialize($row, $uid));
    }

    /** POST|PATCH /api/stories/{id} — edit caption/entities/areas of an own story. */
    public function update(Request $request, string $id): Response
    {
        $request->all(); // surface malformed JSON body as 400
        $uid = $this->userId($request);
        $storyDbId = $this->routeInt($id, 'story id');

        $row = $this->db->table('stories')->where('id', $storyDbId)->first();
        if (!$row || (int) ($row['is_deleted'] ?? 0) === 1) {
            throw TelegramApiException::badRequest('story not found');
        }
        if ((int) $row['chat_id'] !== $uid) {
            throw TelegramApiException::forbidden("story can't be edited");
        }

        $changes = [];
        if ($request->has('caption')) {
            $captionRaw = $request->input('caption');
            if ($captionRaw === null || $captionRaw === '') {
                $changes['caption'] = null;
                $changes['caption_entities'] = null;
            } else {
                if (!is_string($captionRaw) && !is_numeric($captionRaw)) {
                    throw TelegramApiException::badRequest('invalid caption');
                }
                $caption = (string) $captionRaw;
                if (mb_strlen($caption) > self::CAPTION_MAX_LENGTH) {
                    throw TelegramApiException::badRequest('story caption is too long');
                }
                $changes['caption'] = $caption;
                // An edit that supplies the caption without entities clears the old formatting.
                $entitiesRaw = $this->jsonArrayInput($request, 'caption_entities');
                $clean = $entitiesRaw !== null ? $this->sanitizer->sanitizeEntities($entitiesRaw, $caption) : [];
                $changes['caption_entities'] = $clean === []
                    ? null
                    : json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        } elseif ($request->has('caption_entities')) {
            $entitiesRaw = $this->jsonArrayInput($request, 'caption_entities');
            if ($entitiesRaw === null || $entitiesRaw === []) {
                $changes['caption_entities'] = null;
            } else {
                $existingCaption = (string) ($row['caption'] ?? '');
                if ($existingCaption === '') {
                    throw TelegramApiException::badRequest('caption_entities require a caption');
                }
                $clean = $this->sanitizer->sanitizeEntities($entitiesRaw, $existingCaption);
                $changes['caption_entities'] = $clean === []
                    ? null
                    : json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        if ($request->has('areas')) {
            $areas = $this->parseAreas($request->input('areas'));
            $changes['areas'] = $areas === null
                ? null
                : json_encode($areas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($changes === []) {
            throw TelegramApiException::badRequest('no fields to update');
        }
        $changes['edited_at'] = time();
        $changes['updated_at'] = now();
        $this->db->table('stories')->where('id', $storyDbId)->update($changes);

        $fresh = $this->db->table('stories')->where('id', $storyDbId)->first();
        return $this->ok($this->stories->serialize($fresh, $uid));
    }

    /** DELETE /api/stories/{id} — soft-delete an own story. */
    public function destroy(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $storyDbId = $this->routeInt($id, 'story id');

        $row = $this->db->table('stories')->where('id', $storyDbId)->first();
        if (!$row || (int) ($row['is_deleted'] ?? 0) === 1) {
            throw TelegramApiException::badRequest('story not found');
        }
        if ((int) $row['chat_id'] !== $uid) {
            throw TelegramApiException::forbidden("story can't be deleted");
        }

        $this->db->table('stories')->where('id', $storyDbId)->update([
            'is_deleted' => 1,
            'updated_at' => now(),
        ]);
        return $this->ok(true);
    }

    /** POST /api/stories/{id}/view — mark a visible story as viewed by me. */
    public function view(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $storyDbId = $this->routeInt($id, 'story id');
        $row = $this->stories->findVisible($storyDbId, $uid);
        if (!$row) {
            throw TelegramApiException::badRequest('story not found');
        }

        $this->db->raw(
            'INSERT IGNORE INTO story_views (story_db_id, viewer_user_id, viewed_at) VALUES (?, ?, ?)',
            [$storyDbId, $uid, now()]
        );
        $count = $this->db->table('story_views')->where('story_db_id', $storyDbId)->count();
        return $this->ok(['views_count' => $count]);
    }

    /** GET /api/stories/{id}/viewers — viewers of an own story. */
    public function viewers(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $storyDbId = $this->routeInt($id, 'story id');

        $row = $this->db->table('stories')->where('id', $storyDbId)->first();
        if (!$row || (int) ($row['is_deleted'] ?? 0) === 1) {
            throw TelegramApiException::badRequest('story not found');
        }
        if ((int) $row['chat_id'] !== $uid) {
            throw TelegramApiException::forbidden('not enough rights to view story viewers');
        }

        $rows = $this->db->table('story_views')
            ->where('story_db_id', $storyDbId)
            ->orderBy('viewed_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->get();

        $viewers = [];
        foreach ($rows as $view) {
            $user = $this->ser->user((int) $view['viewer_user_id']);
            if ($user === null) {
                continue;
            }
            $viewedAt = !empty($view['viewed_at']) ? strtotime((string) $view['viewed_at']) : false;
            $viewers[] = [
                'user' => $user,
                'viewed_at' => $viewedAt === false ? 0 : $viewedAt,
            ];
        }

        return $this->ok(['count' => count($viewers), 'viewers' => $viewers]);
    }

    /** POST /api/stories/{id}/react — set my emoji reaction on a visible story. */
    public function react(Request $request, string $id): Response
    {
        $request->all(); // surface malformed JSON body as 400
        $uid = $this->userId($request);
        $storyDbId = $this->routeInt($id, 'story id');
        $row = $this->stories->findVisible($storyDbId, $uid);
        if (!$row) {
            throw TelegramApiException::badRequest('story not found');
        }

        $raw = $request->input('emoji');
        if (!is_string($raw) || trim($raw) === '') {
            throw TelegramApiException::badRequest('emoji is required');
        }
        $emoji = trim($raw);
        if (mb_strlen($emoji) > 8) {
            throw TelegramApiException::badRequest('invalid emoji');
        }

        $this->db->table('story_reactions')->upsert([
            'story_db_id' => $storyDbId,
            'user_id' => $uid,
            'reaction' => json_encode(['type' => 'emoji', 'emoji' => $emoji], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ], ['reaction', 'created_at']);

        return $this->ok(true);
    }

    /** DELETE /api/stories/{id}/react — remove my reaction from a visible story. */
    public function unreact(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $storyDbId = $this->routeInt($id, 'story id');
        $row = $this->stories->findVisible($storyDbId, $uid);
        if (!$row) {
            throw TelegramApiException::badRequest('story not found');
        }

        $this->db->table('story_reactions')
            ->where('story_db_id', $storyDbId)
            ->where('user_id', $uid)
            ->delete();
        return $this->ok(true);
    }

    /** Validate optional areas (list of at most 50 items; null clears). */
    private function parseAreas(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw TelegramApiException::badRequest('invalid areas');
            }
            $raw = $decoded;
        }
        if (!is_array($raw) || count($raw) > self::MAX_AREAS) {
            throw TelegramApiException::badRequest('invalid areas');
        }
        return $raw === [] ? null : $raw;
    }
}
