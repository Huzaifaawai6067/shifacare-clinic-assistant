<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * Chat memory per patient: message history + a small JSON "state"
 * (what we last offered, what we are waiting for).
 */
final class Conversation
{
    public function addMessage(int $userId, string $role, string $content, string $source = 'system'): void
    {
        $stmt = Database::pdo()->prepare('INSERT INTO chat_messages (user_id, role, content, source) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $role, mb_substr($content, 0, 4000), $source]);
    }

    /** Last $limit messages, oldest first. */
    public function recentMessages(int $userId, int $limit = 30): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT role, content, source, created_at FROM chat_messages WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit))
        );
        $stmt->execute([$userId]);
        return array_reverse($stmt->fetchAll());
    }

    public function getState(int $userId): array
    {
        $stmt = Database::pdo()->prepare('SELECT state_json FROM conversation_state WHERE user_id = ?');
        $stmt->execute([$userId]);
        $json = $stmt->fetchColumn();
        $state = $json ? json_decode((string) $json, true) : null;
        return is_array($state) ? $state : [];
    }

    public function saveState(int $userId, array $state): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO conversation_state (user_id, state_json) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE state_json = VALUES(state_json)'
        );
        $stmt->execute([$userId, json_encode($state)]);
    }

    public function clearUser(int $userId): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM chat_messages WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM conversation_state WHERE user_id = ?')->execute([$userId]);
    }

    public function deleteAll(PDO $pdo): void
    {
        $pdo->exec('DELETE FROM chat_messages');
        $pdo->exec('DELETE FROM conversation_state');
    }
}
