<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — sticker set browsing and per-user installed sticker sets.
 */
class StickerController extends ClientApiController
{
    private const STICKER_TYPES = ['regular', 'mask', 'custom_emoji'];

    /** GET /api/stickers/sets?type=&limit=&offset= */
    public function sets(Request $request): Response
    {
        $uid = $this->userId($request);
        $type = $this->optionalType($request);

        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min(100, $limit));
        $offset = max(0, (int) $request->input('offset', 0));

        $totalQuery = $this->db->table('sticker_sets');
        if ($type !== null) {
            $totalQuery = $totalQuery->where('sticker_type', $type);
        }
        $total = $totalQuery->count();

        $rowsQuery = $this->db->table('sticker_sets');
        if ($type !== null) {
            $rowsQuery = $rowsQuery->where('sticker_type', $type);
        }
        $rows = $rowsQuery->orderBy('id', 'ASC')->limit($limit)->offset($offset)->get();

        $installed = $this->installedMap($uid);
        $counts = $this->stickerCounts();
        $sets = [];
        foreach ($rows as $row) {
            $setId = (int) $row['id'];
            $sets[] = $this->serializeSet($row, isset($installed[$setId]), $counts[$setId] ?? 0);
        }

        return $this->ok(['total_count' => $total, 'sets' => $sets]);
    }

    /** GET /api/stickers/sets/{name} — sticker set with its stickers. */
    public function show(Request $request, string $name): Response
    {
        $uid = $this->userId($request);
        $set = $this->setByName($name);
        $installed = $this->db->table('user_sticker_sets')
            ->where('user_id', $uid)
            ->where('set_id', $set['id'])
            ->exists();

        $stickers = [];
        foreach ($this->stickerRows($set) as $row) {
            $stickers[] = $this->ser->sticker($row);
        }

        return $this->ok([
            'set' => $this->serializeSet($set, $installed),
            'stickers' => $stickers,
        ]);
    }

    /** GET /api/stickers/sets/{name}/stickers */
    public function stickers(Request $request, string $name): Response
    {
        $set = $this->setByName($name);
        $out = [];
        foreach ($this->stickerRows($set) as $row) {
            $out[] = $this->ser->sticker($row);
        }
        return $this->ok($out);
    }

    /** POST /api/stickers/sets/{name}/install */
    public function install(Request $request, string $name): Response
    {
        $uid = $this->userId($request);
        $set = $this->setByName($name);

        $this->db->raw(
            'INSERT IGNORE INTO user_sticker_sets (user_id, set_id, installed_at) VALUES (?, ?, ?)',
            [$uid, (int) $set['id'], now()]
        );

        return $this->ok($this->serializeSet($set, true));
    }

    /** DELETE /api/stickers/sets/{name}/install */
    public function uninstall(Request $request, string $name): Response
    {
        $uid = $this->userId($request);
        $set = $this->setByName($name);

        $this->db->table('user_sticker_sets')
            ->where('user_id', $uid)
            ->where('set_id', $set['id'])
            ->delete();

        return $this->ok($this->serializeSet($set, false));
    }

    /** GET /api/stickers/installed — sticker sets installed by me, in install order. */
    public function installed(Request $request): Response
    {
        $uid = $this->userId($request);
        $rows = $this->db->rawFetchAll(
            'SELECT s.*, (SELECT COUNT(*) FROM stickers st WHERE st.set_id = s.id) AS sticker_count
             FROM user_sticker_sets u
             JOIN sticker_sets s ON s.id = u.set_id
             WHERE u.user_id = ?
             ORDER BY u.installed_at ASC, u.id ASC',
            [$uid]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->serializeSet($row, true, (int) ($row['sticker_count'] ?? 0));
        }
        return $this->ok($out);
    }

    // ------------------------------------------------------------------

    private function optionalType(Request $request): ?string
    {
        $raw = $request->input('type');
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw)) {
            throw TelegramApiException::badRequest('invalid sticker type');
        }
        $type = strtolower(trim($raw));
        if (!in_array($type, self::STICKER_TYPES, true)) {
            throw TelegramApiException::badRequest('invalid sticker type');
        }
        return $type;
    }

    private function setByName(string $name): array
    {
        $set = $this->db->table('sticker_sets')->where('name', $name)->first();
        if (!$set) {
            throw TelegramApiException::badRequest('sticker set not found');
        }
        return $set;
    }

    /** @return array<int, array<string, mixed>> */
    private function stickerRows(array $set): array
    {
        $rows = $this->db->table('stickers')
            ->where('set_id', $set['id'])
            ->orderBy('position', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();
        foreach ($rows as &$row) {
            $row['set_name'] = (string) $set['name'];
        }
        unset($row);
        return $rows;
    }

    /** @return array<int, bool> set_id => true for sets installed by the user */
    private function installedMap(int $uid): array
    {
        $map = [];
        foreach ($this->db->table('user_sticker_sets')->where('user_id', $uid)->get() as $row) {
            $map[(int) $row['set_id']] = true;
        }
        return $map;
    }

    /** @return array<int, int> set_id => sticker count */
    private function stickerCounts(): array
    {
        $map = [];
        foreach ($this->db->rawFetchAll('SELECT set_id, COUNT(*) AS c FROM stickers GROUP BY set_id') as $row) {
            $map[(int) $row['set_id']] = (int) $row['c'];
        }
        return $map;
    }

    private function serializeSet(array $set, bool $installed, ?int $stickerCount = null): array
    {
        $count = $stickerCount ?? $this->db->table('stickers')->where('set_id', $set['id'])->count();
        return [
            'name' => (string) $set['name'],
            'title' => (string) $set['title'],
            'sticker_type' => (string) ($set['sticker_type'] ?? 'regular'),
            'is_animated' => (bool) ($set['is_animated'] ?? false),
            'is_video' => (bool) ($set['is_video'] ?? false),
            'sticker_count' => $count,
            'installed' => $installed,
        ];
    }
}
