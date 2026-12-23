<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\BaseController;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TelegramApiException;
use App\Services\AuthService;
use App\Services\BotApi\TelegramSerializer;

/**
 * Auth controller — user registration, login and logout for the client API.
 */
class AuthController extends BaseController
{
    private AuthService $auth;

    public function __construct()
    {
        parent::__construct();
        $this->auth = new AuthService();
    }

    /**
     * POST /api/auth/register
     * Body: phone, password, first_name, [last_name], [username], [language_code]
     */
    public function register(Request $request): Response
    {
        $retry = $this->throttle('register:' . $request->ip(), 10, 900);
        if ($retry !== null) {
            throw TelegramApiException::tooManyRequests($retry);
        }
        try {
            $result = $this->auth->register([
                'phone' => (string) $request->input('phone', ''),
                'password' => (string) $request->input('password', ''),
                'first_name' => (string) $request->input('first_name', ''),
                'last_name' => $request->input('last_name'),
                'username' => $request->input('username'),
                'language_code' => $request->input('language_code', 'en'),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\InvalidArgumentException $e) {
            throw TelegramApiException::badRequest($e->getMessage());
        }

        $ser = new TelegramSerializer($this->db);
        return $this->ok([
            'user' => $ser->user($result['user']),
            'token' => $result['token'],
        ]);
    }

    /**
     * POST /api/auth/login
     * Body: phone, password
     */
    public function login(Request $request): Response
    {
        $phone = (string) $request->input('phone', '');
        $password = (string) $request->input('password', '');
        if (trim($phone) === '' || $password === '') {
            throw TelegramApiException::badRequest('phone and password are required');
        }

        // Per-account throttle: failed attempts are capped regardless of source IP.
        $accountBucket = 'login-account:' . hash('sha256', strtolower(trim($phone)));
        $retry = $this->throttle($accountBucket, 10, 900);
        if ($retry !== null) {
            throw TelegramApiException::tooManyRequests($retry);
        }

        try {
            $result = $this->auth->login($phone, $password, $request->ip(), $request->userAgent());
        } catch (\InvalidArgumentException) {
            return Response::error('Invalid credentials', 401);
        }
        $this->clearBucket($accountBucket);

        $ser = new TelegramSerializer($this->db);
        return $this->ok([
            'user' => $ser->user($result['user']),
            'token' => $result['token'],
        ]);
    }

    /**
     * POST /api/auth/logout (Bearer session token required)
     */
    public function logout(Request $request): Response
    {
        $token = $request->bearerToken();
        if (!$token) {
            return Response::error('Unauthorized', 401);
        }
        return $this->ok($this->auth->logout($token));
    }

    /** Count a hit on a named bucket; returns retry_after seconds when over limit, null otherwise. */
    private function throttle(string $bucket, int $limit, int $window): ?int
    {
        try {
            $db = Database::getInstance();
            $now = time();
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
            return null; // never take auth down because the limiter storage failed
        }
        if ($row && (int) $row['hits'] > $limit) {
            return max(1, $window - ($now - (int) $row['window_start']));
        }
        return null;
    }

    private function clearBucket(string $bucket): void
    {
        try {
            Database::getInstance()->table('rate_limits')->where('bucket', $bucket)->delete();
        } catch (\Throwable) {
            // ignore
        }
    }
}
