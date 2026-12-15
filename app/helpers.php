<?php
declare(strict_types=1);

/**
 * Small global helpers used across the app.
 */

/** True when the current request arrived over HTTPS (also behind a proxy). */
function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

/** Read and decode the JSON request body (size-limited). */
function request_json(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $raw = file_get_contents('php://input', false, null, 0, MAX_REQUEST_BYTES + 1);
    if ($raw === false || $raw === '') {
        return $cached = [];
    }
    if (strlen($raw) > MAX_REQUEST_BYTES) {
        \App\Core\Response::error('REQUEST_TOO_LARGE', 'The request is too large.', 413);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        \App\Core\Response::error('INVALID_JSON', 'The request body must be valid JSON.', 400);
    }
    return $cached = $data;
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
}

/**
 * Write a private log line. Never pass passwords, API keys or chat text here.
 */
function app_log(string $level, string $message, array $context = []): void
{
    $dir = APP_ROOT . '/storage/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    // Strip anything that looks like a key or bearer token, just in case.
    $line = sprintf(
        "[%s] %s: %s %s\n",
        date('Y-m-d H:i:s'),
        strtoupper($level),
        $message,
        $context ? json_encode($context, JSON_UNESCAPED_SLASHES) : ''
    );
    $line = preg_replace('/(sk-or-[A-Za-z0-9_\-]+|Bearer\s+\S+)/', '[redacted]', $line) ?? $line;
    @file_put_contents($dir . '/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
}

/** Human date used in every message: "Friday 18 December 2026 at 11:00". */
function human_datetime(string $datetime): string
{
    $dt = new DateTimeImmutable($datetime, new DateTimeZone(CLINIC_TIMEZONE));
    return $dt->format('l j F Y \a\t H:i');
}

/** "Friday 18 December 2026" */
function human_date(string $date): string
{
    $dt = new DateTimeImmutable($date, new DateTimeZone(CLINIC_TIMEZONE));
    return $dt->format('l j F Y');
}

/** Short form for tables/history: "Thu 17 Dec 11:00". */
function short_datetime(?string $datetime): string
{
    if ($datetime === null || $datetime === '') {
        return '-';
    }
    $dt = new DateTimeImmutable($datetime, new DateTimeZone(CLINIC_TIMEZONE));
    return $dt->format('D j M H:i');
}
