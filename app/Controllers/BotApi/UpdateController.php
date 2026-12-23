<?php
declare(strict_types=1);

namespace App\Controllers\BotApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Models\UpdateModel;
use App\Services\BotApi\UpdateQueue;
use App\Services\WebhookUrlPolicy;

/**
 * Bot API update methods: getUpdates, setWebhook, deleteWebhook, getWebhookInfo.
 */
class UpdateController extends BotApiController
{
    private UpdateModel $updates;

    public function __construct()
    {
        parent::__construct();
        $this->updates = new UpdateModel();
    }

    /**
     * getUpdates — long polling with Telegram offset/confirmation semantics.
     */
    public function getUpdates(Request $request, string $token = ''): Response
    {
        $botUserId = $this->botUserId($request);

        if ($this->updates->hasActiveWebhook($botUserId)) {
            throw TelegramApiException::conflict(
                "can't use getUpdates method while webhook is active; use deleteWebhook to delete the webhook first"
            );
        }

        $offset = $this->intParam($request, 'offset', 0) ?? 0;
        $limit = $this->intParam($request, 'limit', 100) ?? 100;
        if ($limit < 1 || $limit > 100) {
            throw TelegramApiException::badRequest('limit must be between 1 and 100');
        }
        $timeout = $this->intParam($request, 'timeout', 0) ?? 0;
        $timeout = max(0, min(60, $timeout));

        $allowedTypes = null;
        if ($request->has('allowed_updates')) {
            $rawAllowed = $this->arrayParam($request, 'allowed_updates');
            $allowedTypes = array_values(array_filter($rawAllowed, 'is_string'));
            if ($allowedTypes === []) {
                $allowedTypes = null; // empty list = all update types
            } else {
                $invalid = array_diff($allowedTypes, UpdateQueue::TYPES);
                if ($invalid !== []) {
                    throw TelegramApiException::badRequest(
                        'allowed_updates must be an array of valid update types'
                    );
                }
            }
        }

        // Offset handling: confirm everything before the first requested update.
        $fromId = 1;
        if ($offset > 0) {
            $this->updates->confirmBefore($botUserId, $offset);
            $fromId = $offset;
        } elseif ($offset < 0) {
            $latest = $this->updates->getLatestUpdateId($botUserId);
            $fromId = max(1, $latest + $offset + 1);
            $this->updates->confirmBefore($botUserId, $fromId);
        }

        $deadline = microtime(true) + $timeout;
        $pollIntervalUs = $timeout > 0 ? 200_000 : 0;

        while (true) {
            $rows = $this->updates->getPending($botUserId, $fromId, $limit, $allowedTypes);
            if ($rows !== []) {
                $this->updates->markDelivered(array_column($rows, 'id'));
                $result = array_map([$this->ser, 'update'], $rows);
                return $this->ok($result);
            }

            if ($timeout <= 0 || microtime(true) >= $deadline) {
                break;
            }
            usleep($pollIntervalUs);
        }

        return $this->ok([]);
    }

    /**
     * setWebhook — registers a webhook URL with validation.
     */
    public function setWebhook(Request $request, string $token = ''): Response
    {
        $botUserId = $this->botUserId($request);
        $url = trim((string) $this->strParam($request, 'url', ''));

        // Empty URL removes the webhook integration (Telegram semantics).
        if ($url === '') {
            $this->db->table('webhooks')->where('user_id', $botUserId)->delete();
            if ($this->boolParam($request, 'drop_pending_updates', false)) {
                $this->updates->dropPending($botUserId);
            }
            return $this->ok(true);
        }

        WebhookUrlPolicy::validateUrl($url);

        $ipAddress = $this->strParam($request, 'ip_address');
        if ($ipAddress !== null && $ipAddress !== '') {
            $ipAddress = trim($ipAddress);
            WebhookUrlPolicy::validateIpAddress($ipAddress);
        }

        $maxConnections = $this->intParam($request, 'max_connections', 40) ?? 40;
        if ($maxConnections < 1 || $maxConnections > 100) {
            throw TelegramApiException::badRequest('max_connections must be between 1 and 100');
        }

        $allowedUpdates = null;
        if ($request->has('allowed_updates')) {
            $allowedUpdates = array_values(array_filter($this->arrayParam($request, 'allowed_updates'), 'is_string'));
            $invalid = array_diff($allowedUpdates, UpdateQueue::TYPES);
            if ($invalid !== []) {
                throw TelegramApiException::badRequest('allowed_updates must be an array of valid update types');
            }
        }

        $secretToken = $this->strParam($request, 'secret_token');
        if ($secretToken !== null && $secretToken !== '') {
            if (strlen($secretToken) > 256 || preg_match('/^[A-Za-z0-9_-]+$/', $secretToken) !== 1) {
                throw TelegramApiException::badRequest(
                    'secret_token must contain 1-256 characters A-Z, a-z, 0-9, _ and -'
                );
            }
        } else {
            $secretToken = null;
        }

        $hasCertificate = false;
        $certificate = null;
        $certInput = $request->input('certificate');
        if ($certInput !== null && $certInput !== '') {
            if (is_array($certInput) && !empty($certInput['tmp_name']) && is_file((string) $certInput['tmp_name'])) {
                $contents = file_get_contents((string) $certInput['tmp_name']);
                if ($contents === false) {
                    throw TelegramApiException::badRequest('bad webhook: failed to read certificate');
                }
                $certificate = $contents;
                $hasCertificate = true;
            } elseif (is_string($certInput)) {
                $certificate = $certInput;
                $hasCertificate = true;
            }
        }

        if ($this->boolParam($request, 'drop_pending_updates', false)) {
            $this->updates->dropPending($botUserId);
        }

        $pendingCount = $this->updates->countUndelivered($botUserId);
        $now = now();
        $data = [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates !== null
                ? json_encode($allowedUpdates, JSON_UNESCAPED_UNICODE)
                : null,
            'ip_address' => ($ipAddress !== null && $ipAddress !== '') ? $ipAddress : null,
            'max_connections' => $maxConnections,
            'has_custom_certificate' => $hasCertificate ? 1 : 0,
            'certificate' => $certificate,
            'pending_update_count' => $pendingCount,
            'is_active' => 1,
            'last_error' => null,
            'last_error_date' => null,
            'last_synchronization_error_date' => null,
            'updated_at' => $now,
        ];

        $existing = $this->db->table('webhooks')->where('user_id', $botUserId)->first();
        if ($existing) {
            $this->db->table('webhooks')->where('id', $existing['id'])->update($data);
        } else {
            $data['user_id'] = $botUserId;
            $data['created_at'] = $now;
            $this->db->table('webhooks')->insert($data);
        }

        return $this->ok(true);
    }

    /**
     * deleteWebhook — remove webhook integration, optionally dropping pending updates.
     */
    public function deleteWebhook(Request $request, string $token = ''): Response
    {
        $botUserId = $this->botUserId($request);

        $this->db->table('webhooks')->where('user_id', $botUserId)->delete();

        if ($this->boolParam($request, 'drop_pending_updates', false)) {
            $this->updates->dropPending($botUserId);
        }

        return $this->ok(true);
    }

    /**
     * getWebhookInfo — current webhook status (WebhookInfo object).
     */
    public function getWebhookInfo(Request $request, string $token = ''): Response
    {
        $botUserId = $this->botUserId($request);
        $webhook = $this->db->table('webhooks')->where('user_id', $botUserId)->where('is_active', 1)->first();

        if (!$webhook || trim((string) $webhook['url']) === '') {
            return $this->ok([
                'url' => '',
                'has_custom_certificate' => false,
                'pending_update_count' => 0,
            ]);
        }

        $pendingCount = $this->updates->countUndelivered($botUserId);
        if ((int) ($webhook['pending_update_count'] ?? -1) !== $pendingCount) {
            $this->db->table('webhooks')->where('id', $webhook['id'])->update(['pending_update_count' => $pendingCount]);
        }

        $info = [
            'url' => (string) $webhook['url'],
            'has_custom_certificate' => (bool) $webhook['has_custom_certificate'],
            'pending_update_count' => $pendingCount,
        ];
        if (!empty($webhook['ip_address'])) {
            $info['ip_address'] = (string) $webhook['ip_address'];
        }
        if (!empty($webhook['last_error_date'])) {
            $info['last_error_date'] = (int) $webhook['last_error_date'];
        }
        if (!empty($webhook['last_error'])) {
            $info['last_error_message'] = (string) $webhook['last_error'];
        }
        if (!empty($webhook['last_synchronization_error_date'])) {
            $info['last_synchronization_error_date'] = (int) $webhook['last_synchronization_error_date'];
        }
        $info['max_connections'] = (int) ($webhook['max_connections'] ?? 40);
        if ($webhook['allowed_updates'] !== null) {
            $decoded = json_decode((string) $webhook['allowed_updates'], true);
            if (is_array($decoded)) {
                $info['allowed_updates'] = $decoded;
            }
        }

        return $this->ok($info);
    }
}
