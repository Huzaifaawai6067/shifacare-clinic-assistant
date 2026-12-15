<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Single shared PDO connection (prepared statements only, exceptions on error).
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                DB_HOST,
                DB_PORT,
                DB_NAME
            );
            self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 5,
            ]);
            // Keep NOW() aligned with Pakistan time for expiry checks.
            self::$pdo->exec("SET time_zone = '+05:00'");
            self::$pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");
        }
        return self::$pdo;
    }

    /** Run $work inside a transaction; rolls back on any exception and rethrows it. */
    public static function transaction(callable $work): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $work($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** True when a PDOException is a duplicate-key violation (our double-booking guard). */
    public static function isDuplicateKey(\Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }
        $info = $e->errorInfo ?? [];
        return ($e->getCode() === '23000') && ((int) ($info[1] ?? 0) === 1062);
    }
}
