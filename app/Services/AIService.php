<?php
declare(strict_types=1);

namespace App\Services;

/**
 * AI client with a provider fallback chain:
 *   OpenRouter  ->  Groq  ->  Google Gemini
 * Each provider has its own key and model list. If a provider fails
 * (401/403 bad key, 429 quota, 5xx, timeout, retired model, invalid JSON)
 * we move on, all inside one bounded time budget so the UI never hangs.
 *
 * OpenRouter and Groq use the OpenAI-compatible chat API.
 * Gemini uses its native generateContent API with the x-goog-api-key header,
 * because new "AQ." auth keys are rejected by Gemini's OpenAI-compatible endpoint.
 *
 * The output is treated as untrusted input by ChatService.
 * Raw provider errors and keys never leave this class.
 */
final class AIService
{
    public const ACTIONS = ['BOOK', 'RESCHEDULE', 'CANCEL', 'NONE'];
    public const SAFETY = ['NONE', 'EMERGENCY', 'MEDICAL', 'PRIVACY'];

    /** @var callable(string,array,string,int,int):array{status:int,body:?string,error:?string} */
    private $transport;
    /** @var list<array{name:string,label:string,format:string,url:string,key:string,models:list<string>}> */
    private array $providers;
    private int $budgetSeconds;

    /**
     * @param ?string $apiKey / $models  When given, a single OpenRouter-format provider is used (tests).
     * @param ?array  $providers         Explicit provider list (tests). Default: built from config.
     */
    public function __construct(?callable $transport = null, ?string $apiKey = null, ?array $models = null, ?int $budgetSeconds = null, ?array $providers = null)
    {
        $this->transport = $transport ?? [$this, 'curlTransport'];
        $this->budgetSeconds = $budgetSeconds ?? AI_TOTAL_BUDGET;
        if ($providers !== null) {
            $this->providers = $providers;
        } elseif ($apiKey !== null || $models !== null) {
            $this->providers = [self::provider('openrouter', $apiKey ?? '', $models ?? [])];
        } else {
            $this->providers = [
                self::provider('openrouter', OPENROUTER_API_KEY, self::csv(OPENROUTER_MODELS)),
                self::provider('groq', GROQ_API_KEY, self::csv(GROQ_MODELS)),
                self::provider('gemini', GEMINI_API_KEY, self::csv(GEMINI_MODELS)),
            ];
        }
        // Drop providers without a key or models.
        $this->providers = array_values(array_filter($this->providers, static fn($p) => $p['key'] !== '' && $p['models'] !== []));
    }

    /** Provider definition. */
    public static function provider(string $name, string $key, array $models): array
    {
        return match ($name) {
            'groq' => ['name' => 'groq', 'label' => 'Groq', 'format' => 'openai', 'url' => 'https://api.groq.com/openai/v1/chat/completions', 'key' => $key, 'models' => $models],
            'gemini' => ['name' => 'gemini', 'label' => 'Google Gemini', 'format' => 'gemini', 'url' => 'https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent', 'key' => $key, 'models' => $models],
            default => ['name' => 'openrouter', 'label' => 'OpenRouter', 'format' => 'openai', 'url' => OPENROUTER_URL, 'key' => $key, 'models' => $models],
        };
    }

    private static function csv(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    /** Names of configured providers, in order (no keys). */
    public function providerNames(): array
    {
        return array_map(static fn($p) => $p['label'], $this->providers);
    }

    public function isConfigured(): bool
    {
        return $this->providers !== [];
    }

    /**
     * @param list<array{role:string,content:string}> $history
     * @return array{ok:bool, data?:array, model?:string, provider?:string, error?:string}
     */
    public function interpret(string $systemPrompt, array $history, string $message, array $validDoctorIds): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'AI_NOT_CONFIGURED'];
        }

        $turns = [];
        foreach (array_slice($history, -10) as $h) {
            $turns[] = ['role' => $h['role'] === 'user' ? 'user' : 'assistant', 'content' => mb_substr($h['content'], 0, 600)];
        }
        $turns[] = ['role' => 'user', 'content' => $message];

        $deadline = microtime(true) + $this->budgetSeconds;
        $lastError = 'AI_UNAVAILABLE';

        foreach ($this->providers as $provider) {
            foreach ($provider['models'] as $model) {
                $remaining = (int) floor($deadline - microtime(true));
                if ($remaining < 3) {
                    return ['ok' => false, 'error' => $lastError === 'AI_UNAVAILABLE' ? 'AI_TIMEOUT' : $lastError];
                }
                [$url, $headers, $body] = $this->buildRequest($provider, $model, $systemPrompt, $turns);
                $response = ($this->transport)($url, $headers, $body, AI_CONNECT_TIMEOUT, min(AI_REQUEST_TIMEOUT, $remaining));
                $status = (int) ($response['status'] ?? 0);
                $ctx = ['provider' => $provider['name'], 'model' => $model, 'status' => $status];

                if ($status === 401 || $status === 403) {
                    app_log('warning', 'AI auth failed', $ctx);
                    $lastError = 'AI_AUTH';
                    continue 2;                         // bad key: same for every model of this provider
                }
                if ($status === 429) {
                    app_log('warning', 'AI rate limited', $ctx);
                    $lastError = 'AI_RATE_LIMIT';
                    continue;
                }
                if ($status === 0) {
                    app_log('warning', 'AI network/timeout', $ctx + ['error' => substr((string) ($response['error'] ?? ''), 0, 120)]);
                    $lastError = 'AI_TIMEOUT';
                    continue;
                }
                if ($status >= 400) {
                    app_log('warning', 'AI HTTP error', $ctx);
                    $lastError = $status >= 500 ? 'AI_UNAVAILABLE' : 'AI_MODEL_UNAVAILABLE';
                    continue;
                }
                $parsed = $this->parseProviderBody((string) ($response['body'] ?? ''), $validDoctorIds, $provider['format']);
                if ($parsed === null) {
                    app_log('warning', 'AI invalid response', $ctx);
                    $lastError = 'AI_INVALID_RESPONSE';
                    continue;
                }
                return ['ok' => true, 'data' => $parsed, 'model' => $model, 'provider' => $provider['label']];
            }
        }
        return ['ok' => false, 'error' => $lastError];
    }

    /** @return array{0:string,1:list<string>,2:string} url, headers, json body */
    private function buildRequest(array $provider, string $model, string $systemPrompt, array $turns): array
    {
        if ($provider['format'] === 'gemini') {
            $contents = [];
            foreach ($turns as $t) {
                $contents[] = ['role' => $t['role'] === 'user' ? 'user' : 'model', 'parts' => [['text' => $t['content']]]];
            }
            $body = [
                'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                'contents' => $contents,
                'generationConfig' => ['temperature' => 0.1, 'maxOutputTokens' => 2048, 'responseMimeType' => 'application/json'],
            ];
            return [
                str_replace('{model}', rawurlencode($model), $provider['url']),
                ['x-goog-api-key: ' . $provider['key'], 'Content-Type: application/json'],
                (string) json_encode($body, JSON_UNESCAPED_UNICODE),
            ];
        }

        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        foreach ($turns as $t) {
            $messages[] = $t;
        }
        $body = ['model' => $model, 'messages' => $messages, 'temperature' => 0.1, 'max_tokens' => 1200];
        if ($provider['name'] === 'groq' && str_starts_with($model, 'openai/gpt-oss')) {
            $body['reasoning_effort'] = 'low';          // faster answers from reasoning models
        }
        $headers = ['Authorization: Bearer ' . $provider['key'], 'Content-Type: application/json'];
        if ($provider['name'] === 'openrouter') {
            $headers[] = 'HTTP-Referer: ' . APP_PUBLIC_URL;
            $headers[] = 'X-Title: ShifaCare Clinic Booking Assistant';
        }
        return [$provider['url'], $headers, (string) json_encode($body, JSON_UNESCAPED_UNICODE)];
    }

    /** Extract the assistant text from the provider JSON, then validate our schema. */
    public function parseProviderBody(string $body, array $validDoctorIds, string $format = 'openai'): ?array
    {
        $outer = json_decode($body, true);
        if (!is_array($outer)) {
            return null;
        }
        if (isset($outer['error'])) {
            return null;
        }
        if ($format === 'gemini') {
            $parts = $outer['candidates'][0]['content']['parts'] ?? [];
            $content = is_array($parts)
                ? implode('', array_map(static fn($p) => (is_array($p) && empty($p['thought'])) ? (string) ($p['text'] ?? '') : '', $parts))
                : null;
        } else {
            $content = $outer['choices'][0]['message']['content'] ?? null;
        }
        if (is_array($content)) {   // some providers return content parts
            $content = implode('', array_map(static fn($p) => is_array($p) ? (string) ($p['text'] ?? '') : (string) $p, $content));
        }
        if (!is_string($content) || trim($content) === '') {
            return null;
        }
        return $this->validate($this->decodeLooseJson($content), $validDoctorIds);
    }

    /** Strip ```json fences / chatter and decode the first JSON object found. */
    public function decodeLooseJson(string $content): ?array
    {
        $content = trim($content);
        $content = preg_replace('/^```(?:json|JSON)?\s*|\s*```$/m', '', $content) ?? $content;
        $content = preg_replace('/<think>.*?<\/think>/s', '', $content) ?? $content;
        $decoded = json_decode(trim($content), true);
        if (is_array($decoded)) {
            return $decoded;
        }
        // Find the first balanced {...}
        $start = strpos($content, '{');
        while ($start !== false) {
            $depth = 0;
            $inString = false;
            $escape = false;
            for ($i = $start, $n = strlen($content); $i < $n; $i++) {
                $ch = $content[$i];
                if ($inString) {
                    if ($escape) { $escape = false; } elseif ($ch === '\\') { $escape = true; } elseif ($ch === '"') { $inString = false; }
                    continue;
                }
                if ($ch === '"') { $inString = true; }
                elseif ($ch === '{') { $depth++; }
                elseif ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $decoded = json_decode(substr($content, $start, $i - $start + 1), true);
                        if (is_array($decoded)) {
                            return $decoded;
                        }
                        break;
                    }
                }
            }
            $start = strpos($content, '{', $start + 1);
        }
        return null;
    }

    /** Strict schema validation. Returns a clean array or null. */
    public function validate(?array $raw, array $validDoctorIds): ?array
    {
        if ($raw === null || !array_key_exists('proposed_action', $raw)) {
            return null;
        }
        $action = strtoupper(trim((string) $raw['proposed_action']));
        if (!in_array($action, self::ACTIONS, true)) {
            return null;
        }
        $reply = isset($raw['reply']) && is_string($raw['reply']) ? trim(strip_tags($raw['reply'])) : '';
        $reply = mb_substr($reply, 0, 600);

        $intOrNull = static function ($v): ?int {
            if (is_int($v)) {
                return $v > 0 ? $v : null;
            }
            if (is_string($v) && ctype_digit($v)) {
                return (int) $v > 0 ? (int) $v : null;
            }
            return null;
        };
        $doctorId = $intOrNull($raw['doctor_id'] ?? null);
        if ($doctorId !== null && !in_array($doctorId, $validDoctorIds, true)) {
            $doctorId = null;
        }

        $date = null;
        $time = null;
        $dt = $raw['new_datetime'] ?? null;
        if (is_string($dt) && preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', trim($dt), $m)) {
            [$y, $mo, $d] = array_map('intval', explode('-', $m[1]));
            if (checkdate($mo, $d, $y)) {
                $date = $m[1];
                if (isset($m[2]) && $m[2] !== '') {
                    $h = (int) $m[2];
                    $mi = (int) $m[3];
                    if ($h < 24 && $mi < 60) {
                        $time = sprintf('%02d:%02d', $h, $mi);
                    }
                }
            }
        }
        $safety = strtoupper(trim((string) ($raw['safety'] ?? 'NONE')));
        if (!in_array($safety, self::SAFETY, true)) {
            $safety = 'NONE';
        }
        return [
            'reply'          => $reply,
            'action'         => $action,
            'appointment_id' => $intOrNull($raw['appointment_id'] ?? null),
            'doctor_id'      => $doctorId,
            'date'           => $date,
            'time'           => $time,
            'safety'         => $safety,
        ];
    }

    /** Real HTTP call with bounded timeouts. */
    private function curlTransport(string $url, array $headers, string $body, int $connectTimeout, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => max(1, $connectTimeout),
            CURLOPT_TIMEOUT        => max(2, $timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $responseBody = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($responseBody === false) {
            return ['status' => 0, 'body' => null, 'error' => $error];
        }
        return ['status' => $status, 'body' => (string) $responseBody, 'error' => null];
    }
}
