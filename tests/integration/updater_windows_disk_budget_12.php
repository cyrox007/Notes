<?php

declare(strict_types=1);

// Проверяем файловый вариант обновлятора и в Windows, и в Linux.
// На Linux вызываем его непосредственно через отражение; в Windows
// это штатный путь исполнения UpdateProcessRunner::run().
$root = dirname(__DIR__, 2);
require_once $root . '/core/UpdateProcessRunner.php';

use Core\UpdateProcessRunner;

function assertDiskBudget(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, 'Ограничение диска обновлятора: ' . $message . PHP_EOL);
    exit(1);
}

$runner = new UpdateProcessRunner();
$method = new ReflectionMethod(UpdateProcessRunner::class, 'runWithTemporaryFiles');
$bridge = getenv('NOTES_TEST_POWERSHELL') ?: '/usr/bin/pwsh';
if (PHP_OS_FAMILY !== 'Windows' && !is_file($bridge)) {
    echo "Испытание физической записи требует Windows PowerShell или pwsh; проверка PHP-границы выполняется в update_process_temporary_output_12.php\n";
    exit(0);
}
$invoke = static fn (array $command, int $timeoutSeconds): array => PHP_OS_FAMILY === 'Windows'
    ? $runner->run($command, $root, $timeoutSeconds)
    : $method->invoke($runner, $command, $root, $timeoutSeconds, $bridge);

if (($argv[1] ?? '') === '--crash-parent') {
    $directory = (string) getenv('NOTES_UPDATER_TEMP_DIRECTORY');
    assertDiskBudget(str_starts_with(basename($directory), 'notes-up-budget-') && is_dir($directory),
        'аварийный сценарий разрешён только в тестовом каталоге');
    $invoke([PHP_BINARY, '-r', 'fwrite(STDOUT,str_repeat("P",131072)); sleep(30);'], 40);
    exit(1);
}

$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'notes-up-budget-' . bin2hex(random_bytes(6));
assertDiskBudget(mkdir($base, 0700), 'не удалось изолировать каталог испытания');
putenv('NOTES_UPDATER_TEMP_DIRECTORY=' . $base);
register_shutdown_function(static function () use ($base): void {
    foreach (glob($base . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
        if (is_file($path) && !is_link($path)) @unlink($path);
    }
    @rmdir($base);
});
$tmp = $base . DIRECTORY_SEPARATOR;
$findArtifacts = static function () use ($tmp): array {
    $files = array_merge(
        glob($tmp . 'notes-up-out-*') ?: [],
        glob($tmp . 'notes-up-err-*') ?: [],
        glob($tmp . 'notes-up-bounded-*') ?: [],
    );
    sort($files);
    return $files;
};

$initialArtifacts = $findArtifacts();
$result = $invoke([
    PHP_BINARY,
    '-r',
    'for ($i=0; $i<12; $i++) { fwrite(STDOUT, str_repeat("O", 524288)); '
    . 'fwrite(STDERR, str_repeat("E", 524288)); '
    . 'foreach (glob(getenv("NOTES_UPDATER_TEMP_DIRECTORY").DIRECTORY_SEPARATOR."notes-up-bounded-*") ?: [] as $path) { '
    . 'clearstatcache(true,$path); if (filesize($path)>1048576) exit(77); } } exit(23);',
], 20);
assertDiskBudget($result['code'] === 23, 'вывод до квоты не должен прерывать процесс');
assertDiskBudget(strlen($result['stdout']) === 1048576, 'stdout ограничен 1 МиБ');
assertDiskBudget(strlen($result['stderr']) === 1048576, 'stderr ограничен 1 МиБ');
assertDiskBudget($findArtifacts() === $initialArtifacts, 'после успешной команды остались временные файлы');

// Генерация заведомо больше 8 МиБ через два канала и с задержкой,
// чтобы проверить контроль ещё при работающем дочернем процессе.
$started = microtime(true);
$overBudget = $invoke([
    PHP_BINARY,
    '-r',
    'for ($i=0; $i<48; $i++) { fwrite(STDOUT, str_repeat("A", 524288)); '
    . 'fwrite(STDERR, str_repeat("B", 524288)); usleep(25000); } exit(0);',
], 20);
$elapsed = microtime(true) - $started;
assertDiskBudget($overBudget['code'] === 125, 'превышение квоты обязано возвращать код 125');
assertDiskBudget(str_contains($overBudget['stderr'], 'бюджет временного вывода'),
    'оператор не получил понятную причину остановки');
assertDiskBudget($elapsed < 10, 'процесс не остановился своевременно после превышения лимита');
assertDiskBudget(strlen($overBudget['stdout']) <= 1048576
    && strlen($overBudget['stderr']) <= 1048576, 'при превышении квоты нарушен лимит памяти');
assertDiskBudget($findArtifacts() === $initialArtifacts,
    'после превышения квоты остались временные файлы');

$timedOut = $invoke([PHP_BINARY, '-r', 'sleep(4);'], 1);
assertDiskBudget($timedOut['code'] === 124, 'сохранить отдельный код тайм-аута 124');
assertDiskBudget($findArtifacts() === $initialArtifacts,
    'после тайм-аута остались временные файлы');

$orphanPath = $tmp . 'notes-up-out-' . bin2hex(random_bytes(8));
file_put_contents($orphanPath, 'устаревшая проверочная запись');
touch($orphanPath, time() - 90000);
try {
    $restarted = $invoke([PHP_BINARY, '-r', 'echo "again";'], 5);
    assertDiskBudget($restarted['code'] === 0 && $restarted['stdout'] === 'again',
        'после отказа обычные обновления должны запускаться');
    assertDiskBudget(!file_exists($orphanPath), 'старый временный файл не очищен при новом запуске');
    assertDiskBudget($findArtifacts() === $initialArtifacts,
        'повторный запуск оставил файлы');
} finally {
    @unlink($orphanPath);
}

// Изолированный каталог можно разместить на отдельном томе с квотой ОС.
$separate = $tmp . 'notes-up-isolated-' . bin2hex(random_bytes(6));
assertDiskBudget(mkdir($separate, 0700), 'не удалось создать отдельный каталог');
try {
    putenv('NOTES_UPDATER_TEMP_DIRECTORY=' . $separate);
    $isolated = $invoke([PHP_BINARY, '-r', 'fwrite(STDOUT, "ok"); fwrite(STDERR, "details");'], 10);
    assertDiskBudget($isolated['code'] === 0 && $isolated['stdout'] === 'ok',
        'запуск в отдельном каталоге не работает');
    assertDiskBudget((glob($separate . DIRECTORY_SEPARATOR . 'notes-up-bounded-*') ?: []) === [],
        'в выделенном каталоге остались временные файлы');
    assertDiskBudget($findArtifacts() === $initialArtifacts,
        'отдельный временный каталог затронул основной каталог испытания');

    putenv('NOTES_UPDATER_TEMP_DIRECTORY=' . $separate . DIRECTORY_SEPARATOR . 'missing');
    $denied = false;
    try {
        $invoke([PHP_BINARY, '-r', 'echo "must not run";'], 5);
    } catch (RuntimeException $error) {
        $denied = str_contains($error->getMessage(), 'Временный каталог');
    }
    assertDiskBudget($denied, 'при недоступном каталоге нет безопасного отказа');
} finally {
    putenv('NOTES_UPDATER_TEMP_DIRECTORY=' . $base);
    @unlink($separate . DIRECTORY_SEPARATOR . 'notes-up-bounded.lock');
    @rmdir($separate);
}

$lock = fopen($tmp . 'notes-up-bounded.lock', 'c+b');
assertDiskBudget(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'не удалось подготовить проверку блокировки');
try {
    $blocked = false;
    try { $invoke([PHP_BINARY,'-r','echo "must not run";'], 2); }
    catch (RuntimeException $error) { $blocked = str_contains($error->getMessage(), 'Другой процесс'); }
    assertDiskBudget($blocked && $findArtifacts() === $initialArtifacts, 'параллельный запуск должен безопасно отказывать');
} finally { fclose($lock); }
// Реальное прерывание PHP-родителя: управляющий pipe закрывается ОС.
$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$parent = proc_open([PHP_BINARY, __FILE__, '--crash-parent'], [
    0 => ['file',$nullDevice,'r'], 1 => ['file',$nullDevice,'w'], 2 => ['file',$nullDevice,'w'],
], $pipes, $root, null, ['bypass_shell'=>true]);
assertDiskBudget(is_resource($parent), 'не удалось запустить аварийный сценарий');
try {
    $deadline = microtime(true) + 10;
    $started = false;
    do {
        foreach (glob($tmp . 'notes-up-bounded-out-*') ?: [] as $path) {
            clearstatcache(true,$path);
            if ((int) @filesize($path) > 0) { $started = true; break; }
        }
        if (!$started) usleep(20000);
    } while (!$started && microtime(true)<$deadline);
    assertDiskBudget($started, 'дочерняя команда не начала вывод');
    proc_terminate($parent,9);
    proc_close($parent);
    $parent = null;
    $cancelled = false;
    $deadline = microtime(true) + 10;
    do {
        foreach (glob($tmp . 'notes-up-bounded-status-*') ?: [] as $path) {
            if (@file_get_contents($path) === 'cancelled') { $cancelled = true; break; }
        }
        if (!$cancelled) usleep(20000);
    } while (!$cancelled && microtime(true)<$deadline);
    assertDiskBudget($cancelled, 'после гибели родителя приёмник должен завершить дочернюю команду');
    foreach ($findArtifacts() as $path) {
        clearstatcache(true,$path);
        assertDiskBudget((int) filesize($path)<=1048576, 'остаток аварийного вывода превышает предел');
    }
    // Метка cancelled сообщает об остановке дочерней команды, но
    // приёмник может ещё удерживать унаследованную блокировку до выхода.
    $recoveryLock = fopen($tmp . 'notes-up-bounded.lock', 'c+b');
    assertDiskBudget(is_resource($recoveryLock), 'не удалось открыть блокировку для проверки восстановления');
    try {
        $unlockDeadline = microtime(true) + 10;
        do {
            $released = flock($recoveryLock, LOCK_EX | LOCK_NB);
            if (!$released) usleep(20000);
        } while (!$released && microtime(true) < $unlockDeadline);
        assertDiskBudget($released, 'приёмник не освободил блокировку после отмены');
    } finally {
        fclose($recoveryLock);
    }
    $recovered = $invoke([PHP_BINARY,'-r','echo "recovered";'],10);
    assertDiskBudget($recovered['code']===0 && $recovered['stdout']==='recovered'
        && $findArtifacts()===$initialArtifacts, 'повтор после аварии не очистил ограниченный вывод');
} finally {
    if (is_resource($parent)) { proc_terminate($parent,9); proc_close($parent); }
}
echo 'Временный вывод обновлятора: ограничение записи, timeout, авария, очистка и повтор проверены' . PHP_EOL;
