<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — the authenticated user's own profile.
 */
class MeController extends ClientApiController
{
    /** GET /api/me */
    public function show(Request $request): Response
    {
        $uid = $this->userId($request);
        $user = $this->db->table('users')->where('id', $uid)->first();
        if (!$user) {
            throw TelegramApiException::unauthorized();
        }
        return $this->ok($this->profile($user));
    }

    /** POST|PATCH /api/me/update */
    public function update(Request $request): Response
    {
        $request->all(); // surface malformed JSON body as 400
        $uid = $this->userId($request);
        $user = $this->db->table('users')->where('id', $uid)->first();
        if (!$user) {
            throw TelegramApiException::unauthorized();
        }

        $updates = [];

        if ($request->has('first_name')) {
            $first = trim((string) $request->input('first_name'));
            if ($first === '' || mb_strlen($first) > 64) {
                throw TelegramApiException::badRequest('first_name must be 1-64 characters');
            }
            $updates['first_name'] = $first;
        }

        if ($request->has('last_name')) {
            $last = trim((string) $request->input('last_name'));
            if (mb_strlen($last) > 64) {
                throw TelegramApiException::badRequest('last_name must be at most 64 characters');
            }
            $updates['last_name'] = $last === '' ? null : $last;
        }

        if ($request->has('username')) {
            $username = ltrim(trim((string) $request->input('username')), '@');
            if ($username === '') {
                $updates['username'] = null;
            } else {
                if (preg_match('/^[A-Za-z][A-Za-z0-9_]{2,31}$/', $username) !== 1) {
                    throw TelegramApiException::badRequest('invalid username');
                }
                $taken = $this->db->table('users')
                    ->where('username', $username)
                    ->where('id', '<>', $uid)
                    ->first();
                if ($taken) {
                    throw TelegramApiException::badRequest('username is already taken');
                }
                $updates['username'] = $username;
            }
        }

        if ($request->has('bio')) {
            $bio = trim((string) $request->input('bio'));
            if (mb_strlen($bio) > 255) {
                throw TelegramApiException::badRequest('bio must be at most 255 characters');
            }
            $updates['bio'] = $bio === '' ? null : $bio;
        }

        if ($updates === []) {
            throw TelegramApiException::badRequest('no fields to update');
        }

        $updates['updated_at'] = now();
        $this->db->table('users')->where('id', $uid)->update($updates);

        $fresh = $this->db->table('users')->where('id', $uid)->first();
        return $this->ok($this->profile($fresh));
    }

    private function profile(array $user): array
    {
        $out = $this->ser->user($user) ?? [];
        $out['bio'] = $user['bio'] ?? null;
        $out['phone'] = $user['phone'] ?? null;
        $out['star_balance'] = (int) ($user['star_balance'] ?? 0);
        $out['has_photo'] = !empty($user['avatar_file_id']);
        $out['is_verified'] = (bool) ($user['is_verified'] ?? false);
        $out['created_at'] = !empty($user['created_at']) ? strtotime((string) $user['created_at']) : null;
        return $out;
    }
}
