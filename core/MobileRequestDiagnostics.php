<?php

declare(strict_types=1);

namespace Core;

/** Метрики выбранного HTTP-запроса; хранилище и очистка данных остаются в ServiceLog. */
final class MobileRequestDiagnostics
{
    private static ?int $started = null;
    private static ?int $phaseStarted = null;
    private static string $phase = 'bootstrap';
    private static string $requestId = '';
    private static string $module = '';
    private static string $method = '';
    /** @var array<string,float> */
    private static array $phases = [];
    private static int $dbCount = 0;
    private static int $dbTime = 0;
    private static ?int $lockStart = null;
    private static ?float $lockWait = null;
    private static ?float $lockHeld = null;
    private static string $lockObservation = 'not_started';

    public static function begin(): void
    {
        if (self::$started !== null || getenv('NOTES_MOBILE_HTTP_DIAGNOSTICS') !== '1') {
            return;
        }

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (!is_string($path)) {
            return;
        }
        $base = '/' . trim((string) (getenv('BASE_PATH') ?: ''), '/');
        if ($base !== '/') {
            if (!str_starts_with($path, $base . '/')) {
                return;
            }
            $path = substr($path, strlen($base));
        }
        $path = rtrim($path, '/');
        self::$module = match (true) {
            $path === '/calendar', preg_match('~^/api/calendar/(?:events|planning)(?:/|$)~D', $path) === 1 => 'calendar',
            $path === '/files', str_starts_with($path, '/files/') && !str_starts_with($path, '/files/shared/') && $path !== '/files/shared' => 'files',
            default => '',
        };
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
        if (self::$module === '' || !in_array($method, ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            return;
        }

        // Не принимаем незаполненный или произвольный текст из заголовка.
        $candidate = (string) ($_SERVER['HTTP_X_NOTES_REQUEST_ID'] ?? '');
        try {
            self::$requestId = preg_match('/^[0-9a-f]{32}$/D', $candidate) === 1
                ? $candidate : bin2hex(random_bytes(16));
        } catch (\Throwable) {
            // Отсутствие корреляции не должно останавливать штатный запрос.
            return;
        }
        self::$method = $method;
        self::$started = self::$phaseStarted = hrtime(true);
        if (!headers_sent()) {
            header('X-Notes-Request-ID: ' . self::$requestId);
        }

        register_shutdown_function(self::finish(...));
    }

    /** Проверяется при начале измерений, не включает диагностику произвольного запроса. */
    public static function active(): bool
    {
        return self::$started !== null;
    }

    public static function phase(string $phase): void
    {
        if (self::$phaseStarted === null || !in_array($phase, ['routing', 'session_open', 'middleware', 'controller'], true)) {
            return;
        }
        $now = hrtime(true);
        self::$phases[self::$phase] = self::milliseconds($now - self::$phaseStarted);
        self::$phase = $phase;
        self::$phaseStarted = $now;
    }

    public static function sqlFinished(int $started): void
    {
        self::$dbCount++;
        self::$dbTime += hrtime(true) - $started;
    }

    public static function sessionOpened(int $started, bool $opened): void
    {
        $now = hrtime(true);
        self::$lockWait = self::milliseconds($now - $started);
        self::$lockStart = $opened ? $now : null;
        self::$lockObservation = $opened ? 'opened' : 'open_failed';
    }

    public static function sessionClosed(): void
    {
        if (self::$lockStart === null || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        self::$lockHeld = self::milliseconds(hrtime(true) - self::$lockStart);
        self::$lockObservation = 'explicit_close';
        self::$lockStart = null;
    }

    private static function finish(): void
    {
        if (self::$started === null || self::$phaseStarted === null) {
            return;
        }

        $now = hrtime(true);
        $phases = self::$phases;
        $phases[self::$phase] = self::milliseconds($now - self::$phaseStarted);
        if (self::$lockStart !== null) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                self::$lockHeld = self::milliseconds($now - self::$lockStart);
                self::$lockObservation = 'active_at_shutdown';
            } else {
                self::$lockObservation = 'release_not_observed';
            }
        }
        $error = error_get_last();
        $fatal = is_array($error) && in_array((int) $error['type'], [
            E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR,
        ], true);
        $status = http_response_code() ?: 200;
        $connection = connection_status();
        ServiceLog::emit('mobile.http_finished', $fatal || $status >= 500 ? 'warning' : 'info', self::$module, [
            'request_id' => self::$requestId,
            'http_method' => self::$method,
            'http_status' => $status,
            'server_result' => $fatal ? 'fatal' : 'shutdown_reached',
            'disconnect_observed' => ($connection & CONNECTION_ABORTED) !== 0,
            'runtime_timeout_observed' => ($connection & CONNECTION_TIMEOUT) !== 0,
            'duration_ms' => self::milliseconds($now - self::$started),
            'last_phase' => self::$phase,
            'phase_ms' => $phases,
            'db_execution_count' => self::$dbCount,
            'db_execution_ms' => self::milliseconds(self::$dbTime),
            'php_lock_wait_ms' => self::$lockWait,
            'php_lock_held_ms' => self::$lockHeld,
            'php_lock_observation' => self::$lockObservation,
        ]);
        // Не учитывать независимые SQL-операции фоновых shutdown callbacks.
        self::$started = null;
    }

    private static function milliseconds(int $nanoseconds): float
    {
        return round($nanoseconds / 1000000, 3);
    }
}
