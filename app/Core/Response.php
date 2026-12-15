<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Central JSON response helper. Every API reply goes through here so the
 * shape is always { ok, message?, data? } or { ok:false, error:{code,message} }.
 */
final class Response
{
    public static function success(array $data = [], string $message = '', int $status = 200): never
    {
        $body = ['ok' => true];
        if ($message !== '') {
            $body['message'] = $message;
        }
        $body['data'] = (object) $data;
        self::send($body, $status);
    }

    public static function error(string $code, string $message, int $status = 400, array $extra = []): never
    {
        $body = ['ok' => false, 'error' => ['code' => $code, 'message' => $message]];
        if ($extra !== []) {
            $body['data'] = $extra;
        }
        self::send($body, $status);
    }

    private static function send(array $body, int $status): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
