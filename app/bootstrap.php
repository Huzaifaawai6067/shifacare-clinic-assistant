<?php
declare(strict_types=1);

/**
 * Application bootstrap: config, autoloader, error handling, session.
 * APP_ROOT is the private folder that contains app/, config/ and storage/.
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

$configFile = APP_ROOT . '/config/config.php';
if (!is_file($configFile)) {
    // Fall back to the template so the app can still boot with env vars (tests, CI).
    $configFile = APP_ROOT . '/config/config.example.php';
}
require $configFile;

// Safe defaults for any setting missing from an older config.php.
foreach ([
    'GROQ_API_KEY' => '', 'GROQ_MODELS' => 'openai/gpt-oss-120b,qwen/qwen3.6-27b',
    'GEMINI_API_KEY' => '', 'GEMINI_MODELS' => 'gemini-3.8-flash,gemini-flash-latest',
    'OPENROUTER_API_KEY' => '', 'OPENROUTER_MODELS' => 'openrouter/free',
    'OPENROUTER_URL' => 'https://openrouter.ai/api/v1/chat/completions',
    'AI_CONNECT_TIMEOUT' => 5, 'AI_REQUEST_TIMEOUT' => 10, 'AI_TOTAL_BUDGET' => 25,
    'APP_PUBLIC_URL' => 'https://example.com', 'APP_DEBUG' => false,
    'SESSION_IDLE_MINUTES' => 120, 'CONFIRMATION_TTL_MINUTES' => 10,
    'RATE_LIMIT_LOGIN_PER_5_MIN' => 20, 'RATE_LIMIT_CHAT_PER_MIN' => 20,
    'MAX_REQUEST_BYTES' => 16384, 'MAX_CHAT_CHARS' => 500,
    'CLINIC_TIMEZONE' => 'Asia/Karachi', 'CLINIC_NAME' => 'ShifaCare Family Clinic, Islamabad',
] as $constant => $default) {
    if (!defined($constant)) {
        define($constant, $default);
    }
}

date_default_timezone_set(CLINIC_TIMEZONE);

// PSR-4 style autoloader: App\Services\Foo -> app/Services/Foo.php
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $path = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

require APP_ROOT . '/app/helpers.php';

// Never show PHP errors to visitors; log them privately instead.
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
