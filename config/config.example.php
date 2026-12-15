<?php
/**
 * ShifaCare configuration TEMPLATE (safe to commit to GitHub).
 *
 * Copy this file to config.php and fill in the blanks.
 * Every value can also come from a server environment variable with the
 * same name (environment variables win), so real secrets never have to
 * live in the repository.
 */
declare(strict_types=1);

$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
};

// ---------------------------------------------------------------------
// Fixed clinic date (required by the challenge). Change ONLY here.
// ---------------------------------------------------------------------
define('CLINIC_TODAY', $env('CLINIC_TODAY', '2026-12-15'));
define('CLINIC_TIME', $env('CLINIC_TIME', '09:00:00'));
define('CLINIC_TIMEZONE', $env('CLINIC_TIMEZONE', 'Asia/Karachi'));
define('CLINIC_NAME', 'ShifaCare Family Clinic, Islamabad');

// ---------------------------------------------------------------------
// Database (cPanel names look like  cpaneluser_shifacare )
// ---------------------------------------------------------------------
define('DB_HOST', $env('DB_HOST', 'localhost'));
define('DB_PORT', $env('DB_PORT', '3306'));
define('DB_NAME', $env('DB_NAME', ''));      // e.g. cpaneluser_shifacare
define('DB_USER', $env('DB_USER', ''));      // e.g. cpaneluser_shifa
define('DB_PASS', $env('DB_PASS', ''));      // your database user's password

// ---------------------------------------------------------------------
// OpenRouter AI
// ---------------------------------------------------------------------
define('OPENROUTER_API_KEY', $env('OPENROUTER_API_KEY', ''));   // sk-or-v1-...
// Comma separated, tried in order. openrouter/free is OpenRouter's free-model router.
define('OPENROUTER_MODELS', $env('OPENROUTER_MODELS', 'openrouter/free,meta-llama/llama-3.3-70b-instruct:free'));
define('OPENROUTER_URL', 'https://openrouter.ai/api/v1/chat/completions');

// Fallback 1: Groq (OpenAI-compatible). llama-3.3-70b-versatile was retired by Groq in Aug 2026.
define('GROQ_API_KEY', $env('GROQ_API_KEY', ''));                 // gsk_...
define('GROQ_MODELS', $env('GROQ_MODELS', 'openai/gpt-oss-120b,qwen/qwen3.6-27b'));

// Fallback 2: Google Gemini (native API, works with new "AQ." auth keys).
define('GEMINI_API_KEY', $env('GEMINI_API_KEY', ''));             // AQ.... or AIza...
define('GEMINI_MODELS', $env('GEMINI_MODELS', 'gemini-3.8-flash,gemini-flash-latest'));
define('AI_CONNECT_TIMEOUT', (int) $env('AI_CONNECT_TIMEOUT', '5'));   // seconds per attempt
define('AI_REQUEST_TIMEOUT', (int) $env('AI_REQUEST_TIMEOUT', '10'));  // seconds per attempt
define('AI_TOTAL_BUDGET', (int) $env('AI_TOTAL_BUDGET', '25'));        // seconds for ALL providers together
define('APP_PUBLIC_URL', $env('APP_PUBLIC_URL', 'https://example.com/clinic'));

// ---------------------------------------------------------------------
// Security
// ---------------------------------------------------------------------
define('APP_DEBUG', $env('APP_DEBUG', '0') === '1');       // keep 0 on the live site
define('SESSION_IDLE_MINUTES', (int) $env('SESSION_IDLE_MINUTES', '120'));
define('CONFIRMATION_TTL_MINUTES', (int) $env('CONFIRMATION_TTL_MINUTES', '10'));
define('RATE_LIMIT_LOGIN_PER_5_MIN', (int) $env('RATE_LIMIT_LOGIN_PER_5_MIN', '20'));
define('RATE_LIMIT_CHAT_PER_MIN', (int) $env('RATE_LIMIT_CHAT_PER_MIN', '20'));
define('MAX_REQUEST_BYTES', 16384);
define('MAX_CHAT_CHARS', 500);
