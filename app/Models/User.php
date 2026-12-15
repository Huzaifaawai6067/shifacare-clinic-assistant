<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

final class User
{
    public function findByEmail(string $email): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, email, full_name, role, password_hash FROM users WHERE email = ?');
        $stmt->execute([strtolower(trim($email))]);
        return $stmt->fetch() ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, email, full_name, role FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /** Names and emails of every user except $exceptId - used only to scrub AI replies. */
    public function otherIdentities(int $exceptId): array
    {
        $stmt = Database::pdo()->prepare('SELECT full_name, email FROM users WHERE id <> ?');
        $stmt->execute([$exceptId]);
        return $stmt->fetchAll();
    }

    /** Public shape of a user (never includes the hash). */
    public static function publicView(array $user): array
    {
        return [
            'id'    => (int) $user['id'],
            'name'  => $user['full_name'],
            'email' => $user['email'],
            'role'  => $user['role'],
        ];
    }
}
