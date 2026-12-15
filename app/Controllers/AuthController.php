<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\RateLimiter;
use App\Core\Response;
use App\Core\Session;
use App\Models\Conversation;
use App\Models\Setting;
use App\Models\User;
use App\Services\AIService;
use App\Services\AppointmentService;
use App\Services\DateParserService;

final class AuthController
{
    private const LOGIN_WINDOW = 300;

    public function login(?array $_unused): void
    {
        $body = request_json();
        $email = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        if ($email === '' || $password === '' || strlen($email) > 190 || strlen($password) > 200) {
            Response::error('VALIDATION_ERROR', 'Please enter your email and password.', 422);
        }
        $bucket = 'login:' . client_ip();
        if (RateLimiter::count($bucket, self::LOGIN_WINDOW) >= RATE_LIMIT_LOGIN_PER_5_MIN) {
            Response::error('RATE_LIMITED', 'Too many failed login attempts. Please wait a few minutes and try again.', 429);
        }

        $user = (new User())->findByEmail($email);
        // Always run password_verify to keep timing similar for unknown emails.
        $hash = $user['password_hash'] ?? '$2y$10$abcdefghijklmnopqrstuuGQ0Y9i1P5w0e1u0kq0b1lJk3nE4mQy2';
        if (!password_verify($password, $hash) || $user === null) {
            RateLimiter::hit($bucket, PHP_INT_MAX, self::LOGIN_WINDOW);
            Response::error('INVALID_CREDENTIALS', 'Incorrect email or password.', 401);
        }

        Session::login((int) $user['id']);
        Session::set('reset_version', (new Setting())->resetVersion());
        Response::success($this->statePayload($user), 'Welcome, ' . $user['full_name'] . '.');
    }

    public function logout(?array $_unused): void
    {
        Session::logout();
        Session::start();
        Response::success(['authenticated' => false, 'csrf_token' => Session::csrfToken()], 'You have been logged out.');
    }

    /** Session status + everything the UI needs after a refresh. */
    public function state(?array $_unused): void
    {
        $userId = Session::userId();
        $user = $userId ? (new User())->findById($userId) : null;
        if ($user === null) {
            Response::success([
                'authenticated'   => false,
                'session_expired' => (bool) Session::get('expired', false),
                'csrf_token'      => Session::csrfToken(),
                'clinic'          => self::clinicInfo(),
            ]);
        }
        Response::success($this->statePayload($user));
    }

    public function health(?array $_unused): void
    {
        $db = 'ok';
        try {
            Database::pdo()->query('SELECT 1 FROM settings LIMIT 1')->fetchColumn();
        } catch (\Throwable $e) {
            app_log('error', 'Health DB check failed', ['type' => get_class($e)]);
            $db = 'error';
        }
        $payload = [
            'status'       => $db === 'ok' ? 'ok' : 'degraded',
            'database'     => $db,
            'ai_configured'=> (new AIService())->isConfigured(),
            'ai_providers' => (new AIService())->providerNames(),
            'clinic'       => self::clinicInfo(),
            'time'         => date('c'),
        ];
        if ($db !== 'ok') {
            Response::error('SERVICE_UNAVAILABLE', 'The database is not reachable.', 503, $payload);
        }
        Response::success($payload);
    }

    private function statePayload(array $user): array
    {
        $settings = new Setting();
        $resetVersion = $settings->resetVersion();
        $payload = [
            'authenticated' => true,
            'csrf_token'    => Session::csrfToken(),
            'user'          => User::publicView($user),
            'clinic'        => self::clinicInfo(),
            'reset_version' => $resetVersion,
            'ai_enabled'    => (new AIService())->isConfigured(),
        ];
        $service = new AppointmentService();
        $payload['doctors'] = $service->getDoctors();
        if ($user['role'] === 'PATIENT') {
            $conversation = new Conversation();
            $state = $conversation->getState((int) $user['id']);
            $history = ($state['reset_version'] ?? $resetVersion) === $resetVersion
                ? $conversation->recentMessages((int) $user['id'], 40)
                : [];
            $payload['appointments'] = $service->getMyAppointments((int) $user['id']);
            $payload['chat_history'] = array_map(static fn($m) => ['role' => $m['role'], 'content' => $m['content'], 'source' => $m['source'], 'created_at' => $m['created_at']], $history);
            $payload['pending_confirmation'] = $service->currentPendingCard($user);
        }
        Session::set('reset_version', $resetVersion);
        return $payload;
    }

    public static function clinicInfo(): array
    {
        $now = DateParserService::now();
        return [
            'name'     => CLINIC_NAME,
            'today'    => CLINIC_TODAY,
            'time'     => substr(CLINIC_TIME, 0, 5),
            'timezone' => CLINIC_TIMEZONE,
            'display'  => 'Clinic date: ' . $now->format('D j M Y') . ', ' . $now->format('H:i'),
        ];
    }
}
