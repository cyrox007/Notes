<?php

declare(strict_types=1);

namespace App\Middlewares;

use App\Services\RequestRateLimiter;
use Core\Request;
use Core\RequestOrigin;
use Core\ServiceLog;
use Throwable;

/** Ограничивает обращения с предъявленным ключом до проверки Bearer в БД. */
final class ApiCredentialRateLimit
{
    public function handle(Request $request): bool
    {
        $header = $request->server('HTTP_AUTHORIZATION', '');
        if (!is_string($header) || trim($header) === '') {
            // Нельзя менять ответ без ключа или совместимый режим сессии Tasks.
            return true;
        }
        unset($header);

        $ip = RequestOrigin::clientIp($request->all()['server']);
        $packed = @inet_pton($ip);
        $subject = $packed === false ? 'unknown' : bin2hex($packed);
        $adjusted = filter_var(getenv('API_V1_CREDENTIAL_ATTEMPTS_PER_MINUTE'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 60000],
        ]);
        $limit = $adjusted === false ? 600 : $adjusted;

        try {
            // Сообщения файловой системы не должны попадать в ответ API.
            $result = @RequestRateLimiter::consume('api-v1-credential', $subject, $limit, 60);
        } catch (Throwable $error) {
            ServiceLog::emit('api.credential_rate_limiter_unavailable', 'error', 'api-credential-rate-limit', [
                'error_type' => $error::class,
            ]);
            return self::reject(503, 'service_unavailable');
        }

        if (!$result['allowed']) {
            header('Retry-After: ' . $result['retry_after']);
            return self::reject(429, 'rate_limited');
        }

        return true;
    }

    private static function reject(int $status, string $error): bool
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['error' => $error], JSON_THROW_ON_ERROR);
        return false;
    }
}
