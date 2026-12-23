<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\TelegramApiException;
use App\Services\BotApi\UpdateQueue;

/**
 * Webhook dispatcher.
 *
 * Runs as a background worker (bin/webhook-worker.php). Picks pending updates for
 * bots with an active webhook, filters by allowed_updates, POSTs the JSON update
 * with the X-Telegram-Bot-Api-Secret-Token header, marks confirmed on 2xx and
 * retries with exponential backoff on failure. A MySQL advisory lock prevents
 * concurrent workers from double-delivering.
 */
class WebhookService
{
    private Database $db;
    private bool $running = true;
    private const LOCK_NAME = 'tgbackend_webhook_worker';

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * Main loop. Pass $once = true to process a single pass and return (for tests/cron).
     */
    public function run(bool $once = false): void
    {
        $this->log('Webhook worker started');
        while ($this->running) {
            $processed = 0;
            try {
                $processed = $this->processPendingUpdates();
            } catch (\Throwable $e) {
                $this->log('Error: ' . $e->getMessage());
            }

            if ($once) {
                break;
            }
            usleep($processed > 0 ? 50_000 : 200_000);
        }
        $this->log('Webhook worker stopped');
    }

    /**
     * One delivery pass across all active webhooks. Returns the number of updates handled.
     */
    public function processPendingUpdates(): int
    {
        if (!$this->acquireLock()) {
            return 0;
        }
        try {
            $webhooks = $this->db->table('webhooks')
                ->where('is_active', 1)
                ->orderBy('id', 'ASC')
                ->get();

            $handled = 0;
            foreach ($webhooks as $webhook) {
                if (trim((string) $webhook['url']) === '') {
                    continue;
                }
                $handled += $this->deliverUpdatesForBot($webhook);
            }
            return $handled;
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * Deliver due updates for one bot. Stops at the first failed delivery to keep order.
     */
    private function deliverUpdatesForBot(array $webhook): int
    {
        $botUserId = (int) $webhook['user_id'];
        $webhookId = (int) $webhook['id'];

        $allowed = [];
        if ($webhook['allowed_updates'] !== null && $webhook['allowed_updates'] !== '') {
            $decoded = json_decode((string) $webhook['allowed_updates'], true);
            if (is_array($decoded)) {
                $allowed = array_values(array_filter($decoded, 'is_string'));
            }
        }

        $maxAttempts = max(1, (int) env('WEBHOOK_MAX_ATTEMPTS', 5));
        $retryBase = max(1, (int) env('WEBHOOK_RETRY_BASE_SECONDS', 5));

        $updates = $this->db->rawFetchAll(
            "SELECT * FROM updates
             WHERE user_id = ?
               AND status IN ('pending', 'delivered')
               AND (available_at IS NULL OR available_at <= ?)
             ORDER BY id ASC
             LIMIT 100",
            [$botUserId, now()]
        );

        $handled = 0;
        foreach ($updates as $update) {
            $updateId = (int) $update['id'];

            // Updates of types the bot is not subscribed to are discarded (never starve the queue).
            if ($allowed !== [] && !in_array($update['update_type'], $allowed, true)) {
                $this->db->table('updates')->where('id', $updateId)->update([
                    'status' => 'dropped',
                    'is_read' => 1,
                ]);
                $handled++;
                continue;
            }

            if ((int) $update['attempts'] >= $maxAttempts) {
                $this->db->table('updates')->where('id', $updateId)->update([
                    'status' => 'dropped',
                    'is_read' => 1,
                ]);
                $handled++;
                continue;
            }

            $error = null;
            $success = $this->sendUpdate($webhook, $update, $error);
            $attempts = (int) $update['attempts'] + 1;

            if ($success) {
                $this->db->table('updates')->where('id', $updateId)->update([
                    'status' => 'confirmed',
                    'is_read' => 1,
                    'attempts' => $attempts,
                    'last_error' => null,
                    'delivered_at' => now(),
                ]);
                $this->db->table('webhooks')->where('id', $webhookId)->update([
                    'last_error' => null,
                    'last_error_date' => null,
                ]);
                $handled++;
                continue;
            }

            // Failure: exponential backoff; drop after max attempts.
            $delay = min(3600, $retryBase * (2 ** min(10, $attempts - 1)));
            $availableAt = date('Y-m-d H:i:s', time() + $delay);
            $errorText = $error !== null && $error !== '' ? $error : 'Failed to deliver update #' . $updateId;
            $errorText = mb_substr($errorText, 0, 500);

            $updateData = [
                'attempts' => $attempts,
                'last_error' => $errorText,
                'available_at' => $availableAt,
            ];
            if ($attempts >= $maxAttempts) {
                $updateData['status'] = 'dropped';
                $updateData['is_read'] = 1;
            }
            $this->db->table('updates')->where('id', $updateId)->update($updateData);
            $this->db->table('webhooks')->where('id', $webhookId)->update([
                'last_error' => $errorText,
                'last_error_date' => time(),
            ]);
            $this->log("Delivery failed for update #{$updateId} to {$webhook['url']}: {$errorText}");
            $handled++;
            break; // preserve ordering for this bot
        }

        $this->syncPendingCount($webhookId, $botUserId);
        return $handled;
    }

    /**
     * POST one update to the webhook URL. Returns true on HTTP 2xx.
     */
    private function sendUpdate(array $webhook, array $update, ?string &$error = null): bool
    {
        $payloadArray = is_string($update['payload'])
            ? (json_decode($update['payload'], true) ?? [])
            : ($update['payload'] ?? []);
        $body = json_encode([
            'update_id' => (int) $update['id'],
            $update['update_type'] => $payloadArray,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = ['Content-Type: application/json'];
        $secret = (string) ($webhook['secret_token'] ?? '');
        if ($secret !== '') {
            $headers[] = 'X-Telegram-Bot-Api-Secret-Token: ' . $secret;
        }

        $url = (string) $webhook['url'];
        $ipAddress = trim((string) ($webhook['ip_address'] ?? ''));

        // Re-validate at delivery time (DNS rebinding) and pin the vetted address.
        try {
            WebhookUrlPolicy::validateUrl($url);
            $pins = WebhookUrlPolicy::resolvePins($url, $ipAddress !== '' ? $ipAddress : null);
        } catch (TelegramApiException $e) {
            $error = 'Failed to deliver update #' . $update['id'] . ': ' . $e->getMessage();
            return false;
        }

        $ch = curl_init($url);
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
        ];
        if (defined('CURLOPT_PROTOCOLS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($pins !== []) {
            $parts = parse_url($url);
            $port = (int) ($parts['port'] ?? ((strtolower((string) ($parts['scheme'] ?? 'https')) === 'http') ? 80 : 443));
            $resolve = [];
            foreach ($pins as $pin) {
                $resolve[] = $pin['host'] . ':' . $port . ':' . $pin['ip'];
            }
            $options[CURLOPT_RESOLVE] = $resolve;
        }
        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError !== '' || $httpCode < 200 || $httpCode >= 300) {
            $detail = $curlError !== '' ? $curlError : ('HTTP ' . $httpCode . ' ' . mb_substr((string) $response, 0, 120));
            $error = 'Failed to deliver update #' . $update['id'] . ': ' . $detail;
            return false;
        }

        return true;
    }

    /** Keep webhooks.pending_update_count equal to the live undelivered count. */
    private function syncPendingCount(int $webhookId, int $botUserId): void
    {
        $count = $this->db->rawFetch(
            "SELECT COUNT(*) AS cnt FROM updates WHERE user_id = ? AND status IN ('pending', 'delivered')",
            [$botUserId]
        );
        $this->db->table('webhooks')->where('id', $webhookId)->update([
            'pending_update_count' => (int) ($count['cnt'] ?? 0),
        ]);
    }

    /** Delete updates older than 7 days (any status). */
    public function cleanStaleUpdates(): int
    {
        $cutoff = date('Y-m-d H:i:s', strtotime('-7 days'));
        return $this->db->raw('DELETE FROM updates WHERE created_at < ?', [$cutoff])->rowCount();
    }

    public function stop(): void
    {
        $this->running = false;
    }

    private function acquireLock(): bool
    {
        try {
            $row = $this->db->rawFetch('SELECT GET_LOCK(?, 0) AS locked', [self::LOCK_NAME]);
            return ((int) ($row['locked'] ?? 0)) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private function releaseLock(): void
    {
        try {
            $this->db->rawFetch('SELECT RELEASE_LOCK(?) AS released', [self::LOCK_NAME]);
        } catch (\Throwable) {
            // ignore
        }
    }

    private function log(string $message): void
    {
        echo '[' . date('Y-m-d H:i:s') . "] {$message}\n";
    }
}
