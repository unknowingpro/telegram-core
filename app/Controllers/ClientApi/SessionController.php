<?php
declare(strict_types=1);

namespace App\Controllers\ClientApi;

use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;

/**
 * Client API — sessions (devices) and account password.
 */
class SessionController extends ClientApiController
{
    /** GET /api/sessions */
    public function index(Request $request): Response
    {
        $uid = $this->userId($request);
        $currentHash = $this->currentTokenHash($request);
        $rows = $this->db->table('sessions')
            ->where('user_id', $uid)
            ->where('expires_at', '>', now())
            ->orderBy('id', 'DESC')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $hash = (string) ($row['token'] ?? '');
            $out[] = [
                'id' => (int) $row['id'],
                'ip_address' => $row['ip_address'] ?? null,
                'user_agent' => $row['user_agent'] ?? null,
                'created_at' => !empty($row['created_at']) ? strtotime((string) $row['created_at']) : null,
                'expires_at' => !empty($row['expires_at']) ? strtotime((string) $row['expires_at']) : null,
                'is_current' => $currentHash !== '' && hash_equals($hash, $currentHash),
            ];
        }
        return $this->ok($out);
    }

    /** DELETE /api/sessions/{id} */
    public function delete(Request $request, string $id): Response
    {
        $uid = $this->userId($request);
        $sessionId = $this->routeInt($id, 'session id');
        $row = $this->db->table('sessions')
            ->where('id', $sessionId)
            ->where('user_id', $uid)
            ->first();
        if (!$row) {
            throw TelegramApiException::badRequest('session not found');
        }
        $this->db->table('sessions')->where('id', $sessionId)->where('user_id', $uid)->delete();
        return $this->ok(true);
    }

    /** POST /api/auth/logout-all */
    public function logoutAll(Request $request): Response
    {
        $request->all();
        $uid = $this->userId($request);
        $currentHash = $this->currentTokenHash($request);
        $rows = $this->db->table('sessions')->where('user_id', $uid)->get();
        $revoked = 0;
        foreach ($rows as $row) {
            if ($currentHash !== '' && hash_equals((string) $row['token'], $currentHash)) {
                continue;
            }
            $this->db->table('sessions')->where('id', $row['id'])->delete();
            $revoked++;
        }
        return $this->ok(['revoked' => $revoked]);
    }

    /** POST /api/me/password */
    public function changePassword(Request $request): Response
    {
        $request->all(); // surface malformed JSON body as 400
        $uid = $this->userId($request);
        $user = $this->db->table('users')->where('id', $uid)->first();
        if (!$user) {
            throw TelegramApiException::unauthorized();
        }

        $current = $request->input('current_password', '');
        $new = $request->input('new_password', '');
        if (!is_string($new)) {
            throw TelegramApiException::badRequest('new_password must be a string');
        }
        $length = strlen($new);
        if ($length < 8) {
            throw TelegramApiException::badRequest('password must be at least 8 characters');
        }
        if ($length > 128) {
            throw TelegramApiException::badRequest('password must be at most 128 characters');
        }

        $hash = (string) ($user['password_hash'] ?? '');
        if (!is_string($current) || $hash === '' || !password_verify($current, $hash)) {
            throw TelegramApiException::badRequest('current password is wrong');
        }

        $this->db->table('users')->where('id', $uid)->update([
            'password_hash' => password_hash($new, PASSWORD_DEFAULT),
            'updated_at' => now(),
        ]);

        $currentHash = $this->currentTokenHash($request);
        $rows = $this->db->table('sessions')->where('user_id', $uid)->get();
        foreach ($rows as $row) {
            if ($currentHash !== '' && hash_equals((string) $row['token'], $currentHash)) {
                continue;
            }
            $this->db->table('sessions')->where('id', $row['id'])->delete();
        }

        return $this->ok(true);
    }

    /** SHA-256 hash of the bearer token backing this request ('' when absent). */
    private function currentTokenHash(Request $request): string
    {
        $token = $request->bearerToken();
        return $token !== null && $token !== '' ? hash('sha256', $token) : '';
    }
}
