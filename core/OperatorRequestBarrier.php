<?php

declare(strict_types=1);

namespace Core;

use App\Services\MaintenanceModeService;
use RuntimeException;

final class OperatorRequestBarrierBusy extends RuntimeException
{
}

/**
 * Общий файловый барьер обычных HTTP-запросов и операторских копий.
 * Запросы удерживают разделяемую блокировку до окончания PHP-процесса запроса.
 * Оператор после включения обслуживания получает исключительную блокировку.
 */
final class OperatorRequestBarrier
{
    /** @var resource|null */
    private static $requestLease = null;
    private static ?string $requestPath = null;

    public static function admit(MaintenanceModeService $maintenance): bool
    {
        $root = $maintenance->configuredStateRoot();
        if ($root === null) {
            // В старой конфигурации без внешнего состояния операторские
            // копии недоступны; обычный запуск оставляем совместимым.
            return true;
        }
        $path = self::lockPath($root);
        if (is_resource(self::$requestLease)) {
            return self::samePath(self::$requestPath, $path);
        }
        $handle = self::open($path);
        if (!flock($handle, LOCK_SH | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        self::$requestLease = $handle;
        self::$requestPath = $path;
        // Дескриптор намеренно удерживается до завершения запроса, в том числе
        // при exit/redirect и выполнении обработчиков завершения PHP.
        return true;
    }

    /**
     * Короткая разделяемая блокировка для фонового прохода или сообщения.
     * false — обслуживание; null — внешнее состояние ещё не настроено.
     * @return resource|false|null
     */
    public static function sharedOperation(MaintenanceModeService $maintenance)
    {
        if ($maintenance->state()['active']) return false;
        $root = $maintenance->configuredStateRoot();
        if ($root === null) return null;
        $handle = self::open(self::lockPath($root));
        try {
            if (!flock($handle, LOCK_SH | LOCK_NB) || $maintenance->state()['active']) {
                fclose($handle);
                return false;
            }
            return $handle;
        } catch (\Throwable $error) {
            fclose($handle);
            throw $error;
        }
    }

    /** @param resource|null $handle */
    public static function finishOperation($handle): void
    {
        if (is_resource($handle)) fclose($handle);
    }

    /**
     * Вызывается только после установки собственного маркера обслуживания.
     * Ограниченное ожидание не допускает зависания веб-операции.
     *
     * @return resource
     */
    public static function exclusive(MaintenanceModeService $maintenance, string $transaction, int $waitSeconds = 15)
    {
        $state = $maintenance->state();
        if (!$state['active'] || !$state['valid'] || $state['transaction_id'] !== $transaction) {
            throw new RuntimeException('Исключительная блокировка требует собственного режима обслуживания');
        }
        $root = $maintenance->configuredStateRoot();
        if ($root === null) {
            throw new RuntimeException('Не настроен внешний каталог блокировки запросов');
        }
        $path = self::lockPath($root);
        $ownRequest = is_resource(self::$requestLease);
        if ($ownRequest && !self::samePath(self::$requestPath, $path)) {
            throw new RuntimeException('Каталог блокировки запроса не совпадает с обслуживанием');
        }
        $handle = $ownRequest ? self::$requestLease : self::open($path);
        if ($ownRequest) {
            // Иначе оператор ожидал бы собственную разделяемую блокировку.
            flock($handle, LOCK_UN);
        }
        $deadline = hrtime(true) + max(0, min(60, $waitSeconds)) * 1000000000;
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            if (hrtime(true) >= $deadline) {
                break;
            }
            usleep(50000);
        } while (true);

        self::release($handle);
        throw new OperatorRequestBarrierBusy('Активные веб-запросы не завершились или работают фоновые операции; операция отменена до изменения данных');
    }

    /** @param resource $handle */
    public static function release($handle): void
    {
        if ($handle === self::$requestLease) {
            // После операции контроллер ещё может записать журнал/сессию.
            // Возвращаем обычную блокировку до снятия маркера обслуживания.
            if (!flock($handle, LOCK_SH | LOCK_NB)) {
                fclose($handle);
                self::$requestLease = null;
                self::$requestPath = null;
                throw new RuntimeException('Не удалось вернуть блокировку текущего запроса');
            }
            return;
        }
        fclose($handle);
    }

    private static function samePath(?string $first, string $second): bool
    {
        if ($first === null) return false;
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($first, $second) === 0 : $first === $second;
    }

    private static function lockPath(string $root): string
    {
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Не удалось создать каталог блокировки запросов');
        }
        if (is_link($root)) {
            throw new RuntimeException('Каталог блокировки запросов не может быть ссылкой');
        }
        $resolved = realpath($root);
        if (!is_string($resolved) || !is_dir($resolved)) {
            throw new RuntimeException('Не удалось определить общий каталог блокировки запросов');
        }
        // Канонический путь исключает расхождение разделителей в Windows.
        return rtrim(str_replace('\\', '/', $resolved), '/') . '/.operator-http.lock';
    }

    /** @return resource */
    private static function open(string $path)
    {
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Небезопасный файл блокировки запросов');
        }
        $old = umask(0077);
        $handle = @fopen($path, 'c');
        umask($old);
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть блокировку запросов');
        }
        @chmod($path, 0600);
        return $handle;
    }
}
