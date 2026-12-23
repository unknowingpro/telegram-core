<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — public user profiles.
 */
class UserController extends ClientApiController
{
    /** GET /api/users/{id} */
    public function show(Request $request, string $id): Response
    {
        $userId = $this->routeInt($id, 'user id');
        $user = $this->db->table('users')->where('id', $userId)->first();
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }
        return $this->ok($this->publicUser($user));
    }

    /** GET /api/users?username=alice */
    public function search(Request $request): Response
    {
        $username = ltrim(trim((string) $request->input('username', '')), '@');
        if ($username === '') {
            throw TelegramApiException::badRequest('username is required');
        }
        $user = $this->db->table('users')->where('username', $username)->first();
        if (!$user) {
            throw TelegramApiException::badRequest('user not found');
        }
        return $this->ok($this->publicUser($user));
    }

    private function publicUser(array $user): array
    {
        $out = $this->ser->user($user) ?? [];
        $out['bio'] = $user['bio'] ?? null;
        $out['is_verified'] = (bool) ($user['is_verified'] ?? false);
        $out['last_seen_at'] = !empty($user['last_seen_at']) ? strtotime((string) $user['last_seen_at']) : null;
        return $out;
    }
}
