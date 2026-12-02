<?php

declare(strict_types=1);

namespace Core;

use JsonException;
use Throwable;

/**
 * Общий минимальный bootstrap CLI-команд.
 *
 * Команды сами подключают доменные сервисы; здесь остаются только окружение,
 * runtime-autoloader и единый формат аварийного завершения.
 */
final class CliRuntime
{
    private const string MINIMUM_PHP_VERSION = '8.4.0';

    public static function projectRoot(): string
    {
        return dirname(__DIR__);
    }

    public static function assertCli(int $exitCode = 2): void
    {
        if (PHP_SAPI !== 'cli') {
            fwrite(STDERR, "Команда доступна только из CLI.\n");
            exit($exitCode);
        }

        // PHP использует UTF-8 для исходников и машинного JSON. Не меняем
        // кодировку перенаправленных потоков и не запускаем shell.
        if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_cp_set')) {
            @sapi_windows_cp_set(65001);
        }

        if (version_compare(PHP_VERSION, self::MINIMUM_PHP_VERSION, '>=')) {
            return;
        }

        fwrite(
            STDERR,
            sprintf(
                "Для команд Workspace Organizer 1.3 требуется PHP %s или новее; запущен PHP %s.\n",
                self::MINIMUM_PHP_VERSION,
                PHP_VERSION
            )
        );
        exit($exitCode);
    }

    /**
     * Запрещает web-вызов служебной команды без раскрытия её существования.
     */
    public static function assertCliHidden(): void
    {
        if (PHP_SAPI !== 'cli') {
            http_response_code(404);
            exit;
        }

        // PHP использует UTF-8 для исходников и машинного JSON. Не меняем
        // кодировку перенаправленных потоков и не запускаем shell.
        if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_cp_set')) {
            @sapi_windows_cp_set(65001);
        }

        if (version_compare(PHP_VERSION, self::MINIMUM_PHP_VERSION, '>=')) {
            return;
        }

        fwrite(
            STDERR,
            sprintf(
                "Для служебных команд Workspace Organizer 1.3 требуется PHP %s или новее; запущен PHP %s.\n",
                self::MINIMUM_PHP_VERSION,
                PHP_VERSION
            )
        );
        exit(2);
    }

    public static function loadEnvironment(?string $root = null): string
    {
        self::assertCli();
        $root ??= self::projectRoot();

        require_once __DIR__ . '/Environment.php';
        $envFile = $root . '/.env';
        if (is_file($envFile)) {
            Environment::load($envFile);
        }

        return $root;
    }

    /**
     * Одноразовая команда удерживает блокировку до завершения процесса.
     * Планировщик пропускает проход; ручная команда получает ненулевой код.
     */
    public static function admitBackground(string $root, bool $json, bool $scheduled = true): void
    {
        require_once $root . '/app/services/MaintenanceModeService.php';
        require_once $root . '/core/OperatorRequestBarrier.php';
        static $leases = [];
        try {
            $lease = OperatorRequestBarrier::sharedOperation(new \App\Services\MaintenanceModeService(null, $root));
            if ($lease !== false) {
                if (is_resource($lease)) $leases[] = $lease;
                return;
            }
            if ($json) {
                self::writeJson(['status' => 'skipped', 'reason' => 'maintenance_mode']);
            } else {
                echo "Проход пропущен: выполняется техническое обслуживание.\n";
            }
            exit($scheduled ? 0 : 3);
        } catch (Throwable $error) {
            self::fail($error, $json, 'maintenance_barrier_failed');
        }
    }

    public static function registerAutoloader(?string $root = null): string
    {
        $root ??= self::projectRoot();
        require_once __DIR__ . '/RuntimeAutoloader.php';
        RuntimeAutoloader::register($root);

        return $root;
    }

    /** @param array<string,mixed> $payload */
    public static function writeJson(array $payload, bool $pretty = false): void
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        try {
            fwrite(STDOUT, json_encode($payload, $flags) . PHP_EOL);
        } catch (JsonException $exception) {
            fwrite(STDERR, '[FAIL] Не удалось сформировать JSON: ' . $exception->getMessage() . PHP_EOL);
        }
    }

    public static function fail(
        Throwable $exception,
        bool $json,
        string $errorCode,
        int $exitCode = 1
    ): never {
        if ($json) {
            self::writeJson([
                'status' => 'fail',
                'error' => $errorCode,
                'message' => $exception->getMessage(),
            ]);
        } else {
            fwrite(STDERR, '[FAIL] ' . $exception->getMessage() . PHP_EOL);
        }

        exit($exitCode);
    }
}
