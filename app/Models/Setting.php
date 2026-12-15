<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * Single-row settings table. The row doubles as a lock:
 *  - confirmations take a SHARED lock (they can run in parallel),
 *  - reset takes an EXCLUSIVE lock (it waits for confirmations and blocks new ones).
 */
final class Setting
{
    public function resetVersion(): int
    {
        return (int) Database::pdo()->query('SELECT reset_version FROM settings WHERE id = 1')->fetchColumn();
    }

    public function lockShared(PDO $pdo): int
    {
        return (int) $pdo->query('SELECT reset_version FROM settings WHERE id = 1 LOCK IN SHARE MODE')->fetchColumn();
    }

    public function lockExclusive(PDO $pdo): int
    {
        return (int) $pdo->query('SELECT reset_version FROM settings WHERE id = 1 FOR UPDATE')->fetchColumn();
    }

    public function bumpResetVersion(PDO $pdo): int
    {
        $pdo->exec('UPDATE settings SET reset_version = reset_version + 1 WHERE id = 1');
        return (int) $pdo->query('SELECT reset_version FROM settings WHERE id = 1')->fetchColumn();
    }
}
