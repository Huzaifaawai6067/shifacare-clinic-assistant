<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\RateLimiter;
use App\Core\Response;
use App\Services\ChatService;

final class ChatController
{
    public function chat(array $user): void
    {
        $message = $this->message();
        if (!RateLimiter::hit('chat:' . $user['id'], RATE_LIMIT_CHAT_PER_MIN, 60)) {
            Response::error('RATE_LIMITED', 'You are sending messages too quickly. Please wait a moment.', 429);
        }
        @set_time_limit(60);   // AI fallback chain is capped at AI_TOTAL_BUDGET seconds
        try {
            $result = (new ChatService())->handle($user, $message);
        } catch (\Throwable $e) {
            app_log('error', 'Chat failed', ['type' => get_class($e), 'msg' => substr($e->getMessage(), 0, 200), 'line' => $e->getFile() . ':' . $e->getLine()]);
            Response::error('CHAT_FAILED', 'Sorry, something went wrong while handling your message. Nothing was changed. Please try again.', 500);
        }
        Response::success($result);
    }

    /** Fast, local-only preview of what the assistant is about to check (for loading messages). */
    public function interpret(array $user): void
    {
        $message = $this->message();
        if (!RateLimiter::hit('interpret:' . $user['id'], RATE_LIMIT_CHAT_PER_MIN * 2, 60)) {
            Response::success(['loading_steps' => ['Working on your request...']]);
        }
        Response::success(['loading_steps' => (new ChatService())->loadingSteps($user, $message)]);
    }

    private function message(): string
    {
        $body = request_json();
        $message = $body['message'] ?? null;
        if (!is_string($message) || trim($message) === '') {
            Response::error('VALIDATION_ERROR', 'Please type a message.', 422);
        }
        $message = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? '');
        if (mb_strlen($message) > MAX_CHAT_CHARS) {
            Response::error('MESSAGE_TOO_LONG', 'Please keep your message under ' . MAX_CHAT_CHARS . ' characters.', 422);
        }
        return $message;
    }
}
