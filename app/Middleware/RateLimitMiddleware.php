<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

/**
 * Token-bucket style rate limiter backed by the MySQL rate_limits table.
 *
 * Bot routes: per-bot (RATE_LIMIT_BOT_PER_SECOND, default 100/s) and per-chat
 * (RATE_LIMIT_CHAT_PER_SECOND, default 5/s) limits. Set either env var to 0 to
 * disable that dimension. Read-only polling methods are never limited.
 * Client /api routes: per-IP limit (RATE_LIMIT_MAX per RATE_LIMIT_WINDOW seconds).
 * Exceeding a limit returns Telegram's 429 envelope with parameters.retry_after.
 */
class RateLimitMiddleware
{
    public function handle(Request $request): ?Response
    {
        $uri = $request->uri();

        if (preg_match('#^/bot/?([^/]+)/([^/?]+)#', $uri, $m)) {
            $method = strtolower($m[2]);
            if (in_array($method, ['getme', 'getupdates', 'getwebhookinfo'], true)) {
                return null;
            }
            $bot = $request->attribute('bot');
            if (!is_array($bot)) {
                return null; // BotAuthMiddleware handles invalid tokens first.
            }

            $botId = (int) $bot['user_id'];

            $botLimit = (int) env('RATE_LIMIT_BOT_PER_SECOND', 100);
            if ($botLimit > 0) {
                $retry = $this->hit("bot:{$botId}", $botLimit, 1);
                if ($retry !== null) {
                    return Response::error(
                        'Too Many Requests: retry after ' . $retry,
                        429,
                        ['retry_after' => $retry]
                    );
                }
            }

            $chat = $request->has('chat_id') ? $request->input('chat_id') : null;
            $key = $this->chatBucketKey($chat);
            if ($key !== null) {
                $chatLimit = (int) env('RATE_LIMIT_CHAT_PER_SECOND', 5);
                if ($chatLimit > 0) {
                    $retry = $this->hit("chat:{$botId}:{$key}", $chatLimit, 1);
                    if ($retry !== null) {
                        return Response::error(
                            'Too Many Requests: retry after ' . $retry,
                            429,
                            ['retry_after' => $retry]
                        );
                    }
                }
            }

            return null;
        }

        if (str_starts_with($uri, '/api')) {
            $limit = (int) env('RATE_LIMIT_MAX', 600);
            $window = max(1, (int) env('RATE_LIMIT_WINDOW', 60));
            if ($limit > 0) {
                $retry = $this->hit('ip:' . $request->ip(), $limit, $window);
                if ($retry !== null) {
                    return Response::error(
                        'Too Many Requests: retry after ' . $retry,
                        429,
                        ['retry_after' => $retry]
                    );
                }
            }
        }

        return null;
    }

    /**
     * Normalize chat_id spellings (" 100002", "0100002", "100002.0", -100…) to one bucket key
     * so that numeric variants of the same chat share the same per-chat limit.
     */
    private function chatBucketKey(mixed $chat): ?string
    {
        if (!is_scalar($chat) || is_bool($chat)) {
            return null;
        }
        $raw = trim((string) $chat);
        if ($raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            return substr((string) (int) (float) $raw, 0, 64);
        }
        return substr('@' . strtolower(ltrim($raw, '@')), 0, 64);
    }

    /**
     * Record a hit and return retry_after seconds when the bucket is over limit.
     */
    private function hit(string $bucket, int $limit, int $window): ?int
    {
        $now = time();
        try {
            $db = Database::getInstance();
            // Fixed window: reset only after $window seconds, otherwise increment within the window.
            $db->raw(
                'INSERT INTO rate_limits (bucket, hits, window_start) VALUES (?, 1, ?)
                 ON DUPLICATE KEY UPDATE
                    hits = IF(window_start <= ? - ?, 1, hits + 1),
                    window_start = IF(window_start <= ? - ?, ?, window_start)',
                [$bucket, $now, $now, $window, $now, $window, $now]
            );
            $row = $db->rawFetch('SELECT hits, window_start FROM rate_limits WHERE bucket = ?', [$bucket]);
        } catch (\Throwable) {
            return null; // Never take the API down because the limiter storage failed.
        }

        if ($row && (int) $row['hits'] > $limit) {
            $elapsed = $now - (int) $row['window_start'];
            return max(1, $window - $elapsed);
        }
        return null;
    }
}
