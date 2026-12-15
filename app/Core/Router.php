<?php
declare(strict_types=1);

namespace App\Core;

use App\Middleware\AuthMiddleware;

/**
 * Tiny action router for api.php?action=...
 * Each route declares its HTTP method, handler and required role.
 */
final class Router
{
    /** @var array<string, array{method:string, handler:array{0:class-string,1:string}, auth:?string}> */
    private array $routes = [];

    public function add(string $method, string $action, array $handler, ?string $auth = null): void
    {
        $this->routes[$action] = ['method' => $method, 'handler' => $handler, 'auth' => $auth];
    }

    public function dispatch(string $action, string $method): never
    {
        $route = $this->routes[$action] ?? null;
        if ($route === null) {
            Response::error('NOT_FOUND', 'Unknown API action.', 404);
        }
        if ($route['method'] !== $method) {
            header('Allow: ' . $route['method']);
            Response::error('METHOD_NOT_ALLOWED', 'This action requires ' . $route['method'] . '.', 405);
        }
        if ($method === 'POST' && !Session::checkCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            Response::error('CSRF_INVALID', 'Your security token is missing or expired. Please refresh the page.', 403);
        }

        $user = null;
        if ($route['auth'] !== null) {
            $user = AuthMiddleware::require($route['auth']);
        }

        // Release the session lock early for actions that never write to the session,
        // so a slow AI call does not block the loading-message request.
        if (!in_array($action, ['login', 'logout', 'state'], true)) {
            session_write_close();
        }

        [$class, $fn] = $route['handler'];
        (new $class())->$fn($user);
        Response::error('NO_RESPONSE', 'No response produced.', 500);
    }
}
