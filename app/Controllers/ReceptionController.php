<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Response;
use App\Models\ChangeLog;
use App\Services\ResetService;

/** Reception-only endpoints (the router enforces the RECEPTION role). */
final class ReceptionController
{
    public function history(array $user): void
    {
        Response::success(['history' => (new ChangeLog())->all()]);
    }

    public function reset(array $user): void
    {
        try {
            $version = (new ResetService())->reset();
        } catch (\Throwable $e) {
            app_log('error', 'Reset failed', ['type' => get_class($e), 'msg' => substr($e->getMessage(), 0, 200)]);
            Response::error('RESET_FAILED', 'Reset failed. No data was changed. Please try again.', 500);
        }
        Response::success(['reset_version' => $version], 'Demo data restored: 3 seed appointments, history and chats cleared.');
    }
}
