<?php

declare(strict_types=1);

use Core\DatabaseManager;
use Core\MobileRequestDiagnostics;
use Core\Request;
use Core\Router;
use Core\RuntimeAutoloader;
use Core\ServiceLog;

$root = dirname(__DIR__, 2);
require_once $root . '/core/RuntimeAutoloader.php';
RuntimeAutoloader::register($root);

final class MobileDiagnosticFixtureController
{
    public function show(Request $request): void
    {
        $database = DatabaseManager::forConnection(new PDO('sqlite::memory:'));
        $database->execute('SELECT ? AS marker', ['SQL-MARKER-NOT-FOR-LOG']);
        $database->query('SELECT 1');
        usleep(20000);
        http_response_code(504);
        if (($GLOBALS['argv'][2] ?? '') === 'files') {
            require_once dirname(__DIR__, 2) . '/modules/files/services/FileDownloadStream.php';
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, 'FILE-BODY-NOT-FOR-LOG');
            rewind($stream);
            \App\Services\Files\FileDownloadStream::send($stream);
        }
    }
}

if (($argv[1] ?? '') === 'fixture') {
    $case = $argv[2] ?? '';
    $dir = $argv[3] ?? '';
    putenv('PRIVATE_STORAGE_PATH=' . $dir);
    putenv('SERVICE_LOG_PATH=' . $dir . '/events.jsonl');
    putenv('NOTES_MOBILE_HTTP_DIAGNOSTICS=' . ($case === 'disabled' ? '0' : '1'));
    putenv('BASE_PATH=/workspace/');
    session_save_path($dir);
    if ($case === 'holder' || $case === 'waiting') {
        ini_set('session.use_cookies', '0');
        session_cache_limiter('');
        session_id('notes-mobile-lock-shared');
        if ($case === 'holder') {
            session_start();
            fwrite(STDOUT, "READY\n");
            fflush(STDOUT);
            fgets(STDIN);
            session_write_close();
            exit(0);
        }
    }
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = match ($case) {
        'files' => '/workspace/files/quota/?session=PRIVATE-QUERY-NOT-FOR-LOG',
        'public_share' => '/workspace/files/shared/PRIVATE-PATH-NOT-FOR-LOG',
        default => '/workspace/api/calendar/events/PRIVATE-PATH-NOT-FOR-LOG?session=PRIVATE-QUERY-NOT-FOR-LOG',
    };
    $_SERVER['HTTP_X_NOTES_REQUEST_ID'] = $case === 'files' ? 'TOKEN-NOT-FOR-LOG' : str_repeat('a', 32);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer AUTH-NOT-FOR-LOG';
    $_SERVER['HTTP_COOKIE'] = 'test=COOKIE-NOT-FOR-LOG';
    $_GET = ['search' => 'SEARCH-NOT-FOR-LOG'];
    $_POST = ['event' => 'PAYLOAD-NOT-FOR-LOG'];
    $_FILES = [];
    MobileRequestDiagnostics::begin();
    MobileRequestDiagnostics::phase('routing');
    $router = Router::getInstance();
    $route = match ($case) {
        'files' => '/files/quota/',
        'public_share' => '/files/shared/PRIVATE-PATH-NOT-FOR-LOG',
        default => '/api/calendar/events/PRIVATE-PATH-NOT-FOR-LOG',
    };
    $router->add('GET', $route, [MobileDiagnosticFixtureController::class, 'show']);
    if ($case === 'waiting') {
        fwrite(STDERR, "WAITING\n");
        fflush(STDERR);
    }
    $router->dispatch();
    exit(0);
}

function mobileDiagnosticAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{0:resource,1:array<int,resource>} */
function startMobileDiagnosticFixture(string $case, string $dir): array
{
    $process = proc_open([PHP_BINARY, __FILE__, 'fixture', $case, $dir], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    mobileDiagnosticAssert(is_resource($process), 'Не запущен процесс диагностической фикстуры');

    return [$process, $pipes];
}

$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'notes-mobile-diags-' . bin2hex(random_bytes(6));
mobileDiagnosticAssert(mkdir($temp, 0700), 'Не создан изолированный каталог проверки');
try {
    foreach (['disabled', 'public_share', 'calendar', 'files'] as $case) {
        [$process, $pipes] = startMobileDiagnosticFixture($case, $temp);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        mobileDiagnosticAssert(proc_close($process) === 0, 'Ошибка процесса: ' . $stderr);
    }

    // Реальное файловое хранилище PHP-сеанса, два независимых PHP-процесса:
    // фиксируем ожидание до освобождения сессии, не выдавая его за причину тайм-аута старого телефона.
    [$holder, $holderPipes] = startMobileDiagnosticFixture('holder', $temp);
    try {
        mobileDiagnosticAssert(trim((string) fgets($holderPipes[1])) === 'READY', 'Тестовый сеанс не заблокирован');
        [$waiting, $waitingPipes] = startMobileDiagnosticFixture('waiting', $temp);
        $released = false;
        try {
            mobileDiagnosticAssert(trim((string) fgets($waitingPipes[2])) === 'WAITING', 'Второй процесс не начал обработку маршрута');
            usleep(180000);
            fwrite($holderPipes[0], "release\n");
            fflush($holderPipes[0]);
            $released = true;
            stream_get_contents($waitingPipes[1]);
            $error = stream_get_contents($waitingPipes[2]);
            mobileDiagnosticAssert($error === '', 'Обработка параллельного запроса завершилась предупреждением');
        } finally {
            if (!$released) {
                @fwrite($holderPipes[0], "release\n");
                @fflush($holderPipes[0]);
            }
            foreach ($waitingPipes as $pipe) {
                fclose($pipe);
            }
            mobileDiagnosticAssert(proc_close($waiting) === 0, 'Ошибка параллельного запроса');
        }
    } finally {
        foreach ($holderPipes as $pipe) {
            fclose($pipe);
        }
        mobileDiagnosticAssert(proc_close($holder) === 0, 'Тестовый держатель блокировки не завершился');
    }

    $log = new ServiceLog($temp . '/events.jsonl', $root);
    $lines = $log->tail();
    mobileDiagnosticAssert(count($lines) === 3, 'Обход выключателя или запись публичной ссылки в диагностику');
    $calendar = $lines[0]['context'];
    $files = $lines[1]['context'];
    mobileDiagnosticAssert($calendar['request_id'] === str_repeat('a', 32), 'Не сохранён идентификатор клиента');
    mobileDiagnosticAssert(preg_match('/^[0-9a-f]{32}$/D', $files['request_id']) === 1, 'Неверный вход не заменён новым идентификатором');
    foreach ($lines as $offset => $line) {
        $meta = $line['context'];
        mobileDiagnosticAssert($line['event'] === 'mobile.http_finished' && $line['component'] === ['calendar', 'files', 'calendar'][$offset],
            'Записан сырой маршрут вместо доступной программной категории');
        mobileDiagnosticAssert($meta['http_status'] === 504 && $meta['server_result'] === 'shutdown_reached'
            && $meta['last_phase'] === 'controller' && $meta['phase_ms']['controller'] >= 15,
            'Не записано завершение и время медленного обработчика');
        mobileDiagnosticAssert($meta['db_execution_count'] === 2 && is_numeric($meta['db_execution_ms']),
            'Не записано время обеих форм исполнения SQL');
        mobileDiagnosticAssert(is_numeric($meta['php_lock_wait_ms']) && $meta['php_lock_held_ms'] >= 15
            && $meta['php_lock_observation'] === ($offset === 1 ? 'explicit_close' : 'active_at_shutdown')
            && $meta['disconnect_observed'] === false,
            'Не отражено реально наблюдаемое состояние PHP-сеанса');
    }
    mobileDiagnosticAssert($lines[2]['context']['php_lock_wait_ms'] >= 60,
        'Трасса не показала реальное ожидание завершения запроса с той же сессией');
    $raw = (string) file_get_contents($log->path());
    mobileDiagnosticAssert(!str_contains($raw, 'NOT-FOR-LOG') && !str_contains($raw, '/api/calendar')
        && !str_contains($raw, '/files/quota') && !str_contains($raw, 'SELECT'),
        'Чувствительные части запроса или SQL попали в журнал');
    echo "[OK] Мобильный HTTP: выключатель, приватная корреляция, измерения, ошибка и фильтрация данных\n";
} finally {
    foreach (glob($temp . '/*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($temp);
}
