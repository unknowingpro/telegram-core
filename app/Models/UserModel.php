<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\BaseModel;

/**
 * User model — handles user CRUD and lookups.
 * Mirrors Telegram's User type.
 */
class UserModel extends BaseModel
{
    protected string $table = 'users';
    protected string $primaryKey = 'id';

    /**
     * Create a new human user (registration) and return the new user id.
     *
     * @param array{phone: string, password: string, first_name: string, last_name?: ?string, username?: ?string, language_code?: string} $data
     */
    public function register(array $data): string
    {
        $id = $this->generateUserId();
        $row = [
            'id' => $id,
            'username' => $data['username'] ?? null,
            'phone' => $data['phone'] ?? null,
            'first_name' => (string) ($data['first_name'] ?? ''),
            'last_name' => $data['last_name'] ?? null,
            'password_hash' => password_hash((string) $data['password'], PASSWORD_BCRYPT),
            'language_code' => $data['language_code'] ?? 'en',
            'is_bot' => 0,
            'star_balance' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'last_seen_at' => now(),
        ];

        $this->create($row);
        return (string) $id;
    }

    /**
     * Allocate a collision-free numeric user id (Telegram-style positive integer).
     */
    private function generateUserId(): int
    {
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $id = random_int(2_000_000_000, 9_000_000_000);
            if (!$this->db->table('users')->where('id', $id)->exists()) {
                return $id;
            }
        }
        throw new \RuntimeException('Unable to allocate a unique user id');
    }

    public function findByPhone(string $phone): ?array
    {
        return $this->findBy('phone', $phone);
    }

    public function findByUsername(string $username): ?array
    {
        return $this->findBy('username', ltrim($username, '@'));
    }

    /**
     * Verify login credentials. Bot accounts cannot log in with a password.
     */
    public function verifyCredentials(string $phone, string $password): ?array
    {
        $user = $this->findByPhone($phone);
        if (!$user || (int) ($user['is_bot'] ?? 0) === 1) {
            return null;
        }
        if (empty($user['password_hash']) || !password_verify($password, (string) $user['password_hash'])) {
            return null;
        }
        return $user;
    }

    public function touchLastSeen(int|string $userId): void
    {
        $this->update($userId, ['last_seen_at' => now()]);
    }

    /**
     * Convert a user row to a Telegram User object.
     */
    public function toTelegram(array $user): array
    {
        $out = [
            'id' => (int) $user['id'],
            'is_bot' => (bool) ($user['is_bot'] ?? false),
            'first_name' => (string) ($user['first_name'] ?? ''),
        ];
        if (!empty($user['last_name'])) {
            $out['last_name'] = (string) $user['last_name'];
        }
        if (!empty($user['username'])) {
            $out['username'] = (string) $user['username'];
        }
        if (!empty($user['language_code'])) {
            $out['language_code'] = (string) $user['language_code'];
        }
        if (!empty($user['is_premium'])) {
            $out['is_premium'] = true;
        }
        if (!empty($user['added_to_attachment_menu'])) {
            $out['added_to_attachment_menu'] = true;
        }
        return $out;
    }
}
