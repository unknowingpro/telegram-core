<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\BaseModel;

/**
 * Update queue model.
 *
 * Lifecycle of an update row:
 *   pending   → queued, not yet delivered
 *   delivered → returned by getUpdates (still unconfirmed, will be re-sent until confirmed via offset)
 *   confirmed → confirmed by getUpdates offset (or successfully delivered to a webhook)
 *   dropped   → discarded (disallowed update type / webhook retries exhausted / drop_pending_updates)
 * `is_read` mirrors confirmed/dropped and is kept for backwards compatibility.
 */
class UpdateModel extends BaseModel
{
    protected string $table = 'updates';
    protected string $primaryKey = 'id';

    /**
     * Push a new update to the queue (compatibility wrapper around direct insert).
     */
    public function pushUpdate(int|string $userId, string $type, array $payload): string
    {
        return $this->create([
            'user_id' => (int) $userId,
            'update_type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'is_read' => 0,
            'status' => 'pending',
            'available_at' => now(),
            'created_at' => now(),
        ]);
    }

    /** Active webhook row for a bot (user_id = bot's users.id). */
    public function findWebhook(int $botUserId): ?array
    {
        return $this->db->table('webhooks')
            ->where('user_id', $botUserId)
            ->where('is_active', 1)
            ->first();
    }

    public function hasActiveWebhook(int $botUserId): bool
    {
        $webhook = $this->findWebhook($botUserId);
        return $webhook !== null && trim((string) $webhook['url']) !== '';
    }

    /**
     * Confirm (forget) all updates with id < $offset for a recipient.
     */
    public function confirmBefore(int $userId, int $offset): int
    {
        if ($offset <= 0) {
            return 0;
        }
        return $this->db->raw(
            "UPDATE {$this->table}
             SET status = 'confirmed', is_read = 1
             WHERE user_id = ? AND id < ? AND status IN ('pending', 'delivered')",
            [$userId, $offset]
        )->rowCount();
    }

    /**
     * Get updates starting from $fromId (inclusive), including re-delivery of
     * previously delivered-but-unconfirmed rows.
     *
     * @param array<int, string>|null $allowedTypes
     */
    public function getPending(int $userId, int $fromId, int $limit, ?array $allowedTypes = null): array
    {
        $db = $this->db;
        $query = $db->table($this->table)
            ->where('user_id', $userId)
            ->whereIn('status', ['pending', 'delivered'])
            ->where('id', '>=', max(1, $fromId));

        if ($allowedTypes !== null && $allowedTypes !== []) {
            $query = $query->whereIn('update_type', $allowedTypes);
        }

        $rows = $query->orderBy('id', 'ASC')->limit($limit)->get();

        return array_map(static function (array $update): array {
            if (is_string($update['payload'])) {
                $update['payload'] = json_decode($update['payload'], true) ?? [];
            }
            return $update;
        }, $rows);
    }

    /**
     * @param array<int, int|string> $ids
     */
    public function markDelivered(array $ids): int
    {
        $ids = array_values(array_map('intval', $ids));
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        return $this->db->raw(
            "UPDATE {$this->table}
             SET status = 'delivered', delivered_at = ?
             WHERE id IN ({$placeholders}) AND status = 'pending'",
            array_merge([now()], $ids)
        )->rowCount();
    }

    /**
     * Mark pending/delivered updates as confirmed or dropped.
     */
    public function markAll(int $userId, string $status = 'confirmed'): int
    {
        $status = in_array($status, ['confirmed', 'dropped'], true) ? $status : 'confirmed';
        return $this->db->raw(
            "UPDATE {$this->table}
             SET status = ?, is_read = 1
             WHERE user_id = ? AND status IN ('pending', 'delivered')",
            [$status, $userId]
        )->rowCount();
    }

    /** Number of updates not yet confirmed (used by getWebhookInfo / pending_update_count). */
    public function countUndelivered(int $userId): int
    {
        return $this->db->table($this->table)
            ->where('user_id', $userId)
            ->whereIn('status', ['pending', 'delivered'])
            ->count();
    }

    /** Delete all pending/delivered updates for a recipient (drop_pending_updates). */
    public function dropPending(int $userId): int
    {
        return $this->db->table($this->table)
            ->where('user_id', $userId)
            ->whereIn('status', ['pending', 'delivered'])
            ->delete();
    }

    /** Keep is_read in sync for backwards compatibility. */
    public function markAsRead(int|string $userId, int $offset): int
    {
        return $this->confirmBefore((int) $userId, $offset + 1);
    }

    /** Latest update id ever queued for a recipient. */
    public function getLatestUpdateId(int|string $userId): int
    {
        $result = $this->db->rawFetch(
            "SELECT MAX(id) AS max_id FROM {$this->table} WHERE user_id = ?",
            [(int) $userId]
        );
        return (int) ($result['max_id'] ?? 0);
    }

    public function cleanOld(int $days = 7): int
    {
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        return $this->db->table($this->table)
            ->where('created_at', '<', $cutoff)
            ->delete();
    }

    public function toTelegram(array $update): array
    {
        $payload = is_string($update['payload'] ?? null)
            ? (json_decode($update['payload'], true) ?? [])
            : ($update['payload'] ?? []);

        return [
            'update_id' => (int) $update['id'],
            $update['update_type'] => $payload,
        ];
    }
}
