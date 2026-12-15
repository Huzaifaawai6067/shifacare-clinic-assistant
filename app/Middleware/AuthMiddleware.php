<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Response;
use App\Core\Session;
use App\Models\User;

/**
 * Central authentication + role check. The role always comes from the
 * database row of the logged-in user, never from the client or the AI.
 */
final class AuthMiddleware
{
    public const ANY = 'ANY';
    public const PATIENT = 'PATIENT';
    public const RECEPTION = 'RECEPTION';

    public static function require(string $role): array
    {
        $userId = Session::userId();
        if ($userId === null) {
            $expired = (bool) Session::get('expired', false);
            Response::error(
                $expired ? 'SESSION_EXPIRED' : 'UNAUTHENTICATED',
                $expired ? 'Your session has expired. Please log in again.' : 'Please log in first.',
                401
            );
        }
        $user = (new User())->findById($userId);
        if ($user === null) {
            Session::logout();
            Response::error('UNAUTHENTICATED', 'Please log in first.', 401);
        }
        if ($role !== self::ANY && $user['role'] !== $role) {
            Response::error('FORBIDDEN', 'You do not have permission to do that.', 403);
        }
        return $user;
    }
}
