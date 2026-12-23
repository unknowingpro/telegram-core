<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\UserModel;
use App\Models\SessionModel;

/**
 * Auth service — registration, login and session validation for human users.
 */
class AuthService
{
    private UserModel $users;
    private SessionModel $sessions;

    public function __construct()
    {
        $this->users = new UserModel();
        $this->sessions = new SessionModel();
    }

    /**
     * Register a new user and open a session.
     *
     * @return array{user: array, token: string}
     */
    public function register(array $data): array
    {
        $phone = trim((string) ($data['phone'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $firstName = trim((string) ($data['first_name'] ?? ''));
        $lastNameRaw = trim((string) ($data['last_name'] ?? ''));
        $username = ltrim(trim((string) ($data['username'] ?? '')), '@');
        $language = trim((string) ($data['language_code'] ?? 'en')) ?: 'en';

        if ($phone === '' || strlen($phone) < 5 || strlen($phone) > 20 || preg_match('/^\+?[0-9]+$/', $phone) !== 1) {
            throw new \InvalidArgumentException('invalid phone number');
        }
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('password must be at least 8 characters');
        }
        if ($firstName === '' || mb_strlen($firstName) > 64) {
            throw new \InvalidArgumentException('first_name must be 1-64 characters');
        }
        if ($lastNameRaw !== '' && mb_strlen($lastNameRaw) > 64) {
            throw new \InvalidArgumentException('last_name must be at most 64 characters');
        }
        if ($username !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_]{2,31}$/', $username) !== 1) {
            throw new \InvalidArgumentException('invalid username');
        }
        // Same message for both collisions so registration does not reveal which identifier exists.
        if ($this->users->findByPhone($phone) || ($username !== '' && $this->users->findByUsername($username))) {
            throw new \InvalidArgumentException('phone number or username is already in use');
        }

        $userId = $this->users->register([
            'phone' => $phone,
            'password' => $password,
            'first_name' => $firstName,
            'last_name' => $lastNameRaw !== '' ? $lastNameRaw : null,
            'username' => $username !== '' ? $username : null,
            'language_code' => $language,
        ]);

        $user = $this->users->find($userId);
        if (!$user) {
            throw new \RuntimeException('Failed to load the registered user');
        }

        $token = $this->sessions->createSession(
            $userId,
            (string) ($data['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')),
            (string) ($data['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''))
        );

        return ['user' => $user, 'token' => $token];
    }

    /**
     * Login with phone and password.
     *
     * @return array{user: array, token: string}
     */
    public function login(string $phone, string $password, string $ip = '', string $userAgent = ''): array
    {
        $user = $this->users->verifyCredentials(trim($phone), $password);
        if (!$user) {
            throw new \InvalidArgumentException('Invalid credentials');
        }

        $this->users->touchLastSeen($user['id']);
        $token = $this->sessions->createSession($user['id'], $ip, $userAgent);

        return ['user' => $user, 'token' => $token];
    }

    /**
     * Invalidate a session token.
     */
    public function logout(string $token): bool
    {
        return $this->sessions->deleteByToken($token) > 0;
    }

    /**
     * Validate a session token and return the user row.
     */
    public function validateToken(string $token): ?array
    {
        $session = $this->sessions->findValid($token);
        if (!$session) {
            return null;
        }

        $user = $this->users->find($session['user_id']);
        if (!$user) {
            return null;
        }

        $this->users->touchLastSeen($user['id']);
        return $user;
    }

    public function getCurrentUser(?string $token): ?array
    {
        if (!$token) {
            return null;
        }
        return $this->validateToken($token);
    }
}
