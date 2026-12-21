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
    $router->dispatch();
    exit(0);
}

function mobileDiagnosticAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'notes-mobile-diags-' . bin2hex(random_bytes(6));
mobileDiagnosticAssert(mkdir($temp, 0700), 'Не создан изолированный каталог проверки');
try {
    foreach (['disabled', 'public_share', 'calendar', 'files'] as $case) {
        $process = proc_open([PHP_BINARY, __FILE__, 'fixture', $case, $temp], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        mobileDiagnosticAssert(is_resource($process), 'Не запущен процесс диагностической фикстуры');
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        mobileDiagnosticAssert(proc_close($process) === 0, 'Ошибка процесса: ' . $stderr);
    }

    $log = new ServiceLog($temp . '/events.jsonl', $root);
    $lines = $log->tail();
    mobileDiagnosticAssert(count($lines) === 2, 'Обход выключателя или запись публичной ссылки в диагностику');
    $calendar = $lines[0]['context'];
    $files = $lines[1]['context'];
    mobileDiagnosticAssert($calendar['request_id'] === str_repeat('a', 32), 'Не сохранён идентификатор клиента');
    mobileDiagnosticAssert(preg_match('/^[0-9a-f]{32}$/D', $files['request_id']) === 1, 'Неверный вход не заменён новым идентификатором');
    foreach ($lines as $offset => $line) {
        $meta = $line['context'];
        mobileDiagnosticAssert($line['event'] === 'mobile.http_finished' && $line['component'] === ['calendar', 'files'][$offset],
            'Записан сырой маршрут вместо доступной программной категории');
        mobileDiagnosticAssert($meta['http_status'] === 504 && $meta['server_result'] === 'shutdown_reached'
            && $meta['last_phase'] === 'controller' && $meta['phase_ms']['controller'] >= 15,
            'Не записано завершение и время медленного обработчика');
        mobileDiagnosticAssert($meta['db_execution_count'] === 2 && is_numeric($meta['db_execution_ms']),
            'Не записано время обеих форм исполнения SQL');
        mobileDiagnosticAssert(is_numeric($meta['php_lock_wait_ms']) && $meta['php_lock_held_ms'] >= 15
            && $meta['php_lock_observation'] === 'active_at_shutdown' && $meta['disconnect_observed'] === false,
            'Не отражено реально наблюдаемое состояние PHP-сеанса');
    }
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
