<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;

/**
 * Client API — long polling over the shared updates queue.
 * Works like Bot API getUpdates, but for the authenticated human user.
 */
class UpdateController extends ClientApiController
{
    /** GET /api/updates?offset=&limit=&timeout= */
    public function index(Request $request): Response
    {
        $uid = $this->userId($request);

        $offset = (int) $request->input('offset', 0);
        $limit = (int) $request->input('limit', 100);
        $limit = max(1, min(100, $limit));
        $timeout = (int) $request->input('timeout', 0);
        $timeout = max(0, min(30, $timeout));

        $start = 0;
        if ($offset > 0) {
            $this->confirmBefore($uid, $offset);
            $start = $offset;
        } elseif ($offset < 0) {
            $latestRow = $this->db->rawFetch('SELECT COALESCE(MAX(id), 0) AS m FROM updates WHERE user_id = ?', [$uid]);
            $latest = (int) ($latestRow['m'] ?? 0);
            $start = max(1, $latest + $offset + 1);
            if ($latest > 0) {
                $this->confirmBefore($uid, $start);
            }
        }

        $deadline = microtime(true) + $timeout;
        $rows = [];

        do {
            $query = $this->db->table('updates')
                ->where('user_id', $uid)
                ->whereIn('status', ['pending', 'delivered']);
            if ($start > 0) {
                $query = $query->where('id', '>=', $start);
            }
            $rows = $query->orderBy('id', 'ASC')->limit($limit)->get();
            if ($rows !== [] || microtime(true) >= $deadline) {
                break;
            }
            usleep(200000);
        } while (true);

        if ($rows !== []) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $this->db->table('updates')
                ->whereIn('id', $ids)
                ->where('status', 'pending')
                ->update(['status' => 'delivered', 'delivered_at' => now()]);
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->ser->update($row);
        }
        return $this->ok($out);
    }

    /** Confirm (mark confirmed) all updates with id < offset for this user. */
    private function confirmBefore(int $userId, int $offset): void
    {
        $this->db->raw(
            "UPDATE updates SET status = 'confirmed', is_read = 1
             WHERE user_id = ? AND id < ? AND status IN ('pending', 'delivered')",
            [$userId, $offset]
        );
    }
}
