<?php
/**
 * Single public API entry point:  api.php?action=...
 */
declare(strict_types=1);

require __DIR__ . '/locate_app.php';

use App\Controllers\AppointmentController;
use App\Controllers\AuthController;
use App\Controllers\ChatController;
use App\Controllers\ReceptionController;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Middleware\AuthMiddleware as Auth;

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

set_exception_handler(static function (\Throwable $e): void {
    app_log('error', 'Unhandled exception', ['type' => get_class($e), 'msg' => substr($e->getMessage(), 0, 200), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
    $isDb = $e instanceof \PDOException;
    Response::error(
        $isDb ? 'SERVICE_UNAVAILABLE' : 'SERVER_ERROR',
        $isDb ? 'The clinic database is temporarily unavailable. Please try again.' : 'Something went wrong. Please try again.',
        $isDb ? 503 : 500
    );
});

if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_REQUEST_BYTES) {
    Response::error('REQUEST_TOO_LARGE', 'The request is too large.', 413);
}

Session::start();

$router = new Router();
$router->add('POST', 'login', [AuthController::class, 'login']);
$router->add('POST', 'logout', [AuthController::class, 'logout']);
$router->add('GET', 'state', [AuthController::class, 'state']);
$router->add('GET', 'health', [AuthController::class, 'health']);
$router->add('POST', 'chat', [ChatController::class, 'chat'], Auth::PATIENT);
$router->add('POST', 'interpret', [ChatController::class, 'interpret'], Auth::PATIENT);
$router->add('POST', 'confirm', [AppointmentController::class, 'confirm'], Auth::PATIENT);
$router->add('GET', 'doctors', [AppointmentController::class, 'doctors'], Auth::ANY);
$router->add('GET', 'appointments', [AppointmentController::class, 'appointments'], Auth::ANY);
$router->add('GET', 'history', [ReceptionController::class, 'history'], Auth::RECEPTION);
$router->add('POST', 'reset', [ReceptionController::class, 'reset'], Auth::RECEPTION);

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$router->dispatch($action, strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'));
