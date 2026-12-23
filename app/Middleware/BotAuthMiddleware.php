<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

/**
 * Authenticates Bot API requests by the token embedded in the URL:
 *   /bot<token>/<method>   and   /bot/<token>/<method>
 *
 * Resolves the token to an active bot_accounts row and attaches "bot" and
 * "bot_user" attributes to the request. Unknown/inactive/logged-out tokens
 * receive Telegram's standard 401 Unauthorized envelope.
 */
class BotAuthMiddleware
{
    public function handle(Request $request): ?Response
    {
        if (!preg_match('#^/bot/?([^/]+)/#', $request->uri(), $m)) {
            return null;
        }

        $token = $m[1];
        $db = Database::getInstance();

        // bot_accounts.token uses utf8mb4_bin collation (exact-case); hash_equals is a second guard.
        $bot = $db->table('bot_accounts')->where('token', $token)->first();
        if (!$bot || !hash_equals((string) $bot['token'], $token)) {
            return Response::error('Unauthorized', 401);
        }
        if (!(int) $bot['is_active'] || (int) ($bot['is_logged_out'] ?? 0)) {
            return Response::error('Unauthorized', 401);
        }

        $user = $db->table('users')->where('id', $bot['user_id'])->first();
        if (!$user) {
            return Response::error('Unauthorized', 401);
        }

        $request->setAttribute('bot', $bot);
        $request->setAttribute('bot_user', $user);

        return null;
    }
}
