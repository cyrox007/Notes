<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/UpdateProcessRunner.php';

use Core\UpdateProcessRunner;

function budgetCheck(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException('Бюджет вывода обновлятора: ' . $description);
    }
}

/** @return array<string,true> */
function budgetFiles(): array
{
    $found = [];
    $dir = rtrim((string) getenv('NOTES_UPDATER_TEMP_DIRECTORY'), '/\\') . DIRECTORY_SEPARATOR;
    foreach (['notes-up-out-*', 'notes-up-err-*', 'notes-up-bounded-*'] as $mask) {
        foreach (glob($dir . $mask) ?: [] as $name) {
            $found[$name] = true;
        }
    }
    return $found;
}

budgetCheck(UpdateProcessRunner::available(), 'proc_open недоступен');
$runner = new UpdateProcessRunner();
$cwd = dirname(__DIR__, 2);
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'notes-up-test-' . bin2hex(random_bytes(6));
budgetCheck(mkdir($dir, 0700), 'не удалось изолировать каталог теста');
putenv('NOTES_UPDATER_TEMP_DIRECTORY=' . $dir);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
        if (is_file($path) && !is_link($path)) @unlink($path);
    }
    @rmdir($dir);
});
$bridge = getenv('NOTES_TEST_POWERSHELL') ?: '/usr/bin/pwsh';
if (PHP_OS_FAMILY !== 'Windows' && !is_file($bridge)) {
    // Без PowerShell проверяем нативный POSIX-путь и формирование команды.
    $normal = $runner->run([PHP_BINARY, '-r', 'fwrite(STDOUT,"out"); fwrite(STDERR,"err"); exit(23);'], $cwd, 10);
    budgetCheck($normal === ['code'=>23,'stdout'=>'out','stderr'=>'err'], 'регрессия POSIX');
    $timeout = $runner->run([PHP_BINARY, '-r', 'sleep(3);'], $cwd, 1);
    budgetCheck($timeout['code'] === 124, 'регрессия тайм-аута POSIX');
    $quote = new ReflectionMethod(UpdateProcessRunner::class, 'quoteWindowsArgument');
    budgetCheck($quote->invoke(null, '') === '""', 'пустой аргумент Windows');
    budgetCheck($quote->invoke(null, 'a"b') === '"a\\"b"', 'кавычка в аргументе Windows');
    budgetCheck($quote->invoke(null, "C:\\a b\\") === "\"C:\\a b\\\\\"", 'конечная обратная косая черта');
    $builder = new ReflectionMethod(UpdateProcessRunner::class, 'windowsBridgeCommand');
    $cmd = $builder->invoke(null, '/not-executed', [PHP_BINARY, '-r', 'echo "hello";'], $cwd, 10,
        ['out'=>'out','err'=>'err','status'=>'status']);
    $encoded = base64_decode($cmd[5], true);
    budgetCheck(is_string($encoded) && strlen($encoded) % 2 === 0, 'кодировка команды PowerShell');
    $script = str_replace("\0", '', $encoded);
    budgetCheck(preg_match("/FromBase64String\\('([A-Za-z0-9+\\/=]+)'\\)/", $script, $matches) === 1,
        'не найден изолированный JSON команды');
    $payload = json_decode(base64_decode($matches[1], true), true, 32, JSON_THROW_ON_ERROR);
    budgetCheck($payload['capture'] === 1048576 && $payload['limit'] === 8388608
        && $payload['total'] === 16777216 && $payload['paths']['status'] === 'status'
        && str_contains($script, '.ReadAsync(') && str_contains($script, '[Math]::Min([long]$n,$remaining)'),
        'ограниченный протокол приёмника');
    $method = new ReflectionMethod(UpdateProcessRunner::class, 'runWithTemporaryFiles');
    $denied = false;
    try {
        $method->invoke($runner, [PHP_BINARY,'-r','echo "must not run";'], $cwd, 2, $dir . '/missing-bridge');
    } catch (RuntimeException) {
        $denied = true;
    }
    budgetCheck($denied && budgetFiles() === [], 'недоступный приёмник не должен оставлять файлы или запускать команду');
    echo "POSIX и PHP-протокол проверены; фактический PowerShell требует отдельного окружения\n";
    exit(0);
}
$method = new ReflectionMethod(UpdateProcessRunner::class, 'runWithTemporaryFiles');
$invoke = static fn (array $command, int $timeout): array => PHP_OS_FAMILY === 'Windows'
    ? $runner->run($command, $cwd, $timeout)
    : $method->invoke($runner, $command, $cwd, $timeout, $bridge);
$before = budgetFiles();

$normal = $invoke([PHP_BINARY, '-r',
    'fwrite(STDOUT, "готово"); fwrite(STDERR, "диагностика");'], 10);
budgetCheck($normal['code'] === 0
    && $normal['stdout'] === 'готово'
    && $normal['stderr'] === 'диагностика',
    'раздельные stdout и stderr штатного процесса');

$tooMuch = $invoke([PHP_BINARY, '-r',
    'fwrite(STDOUT,"PRIVATE_STDOUT"); fwrite(STDERR,"PRIVATE_STDERR"); '
    . '$chunk = str_repeat("X", 1048576); for ($i = 0; $i < 64; $i++) {'
    . ' fwrite(STDOUT, $chunk); fwrite(STDERR, $chunk); }'], 15);
budgetCheck($tooMuch['code'] === 125, 'переполнение должно завершаться отказом с кодом 125');
budgetCheck(strlen($tooMuch['stdout']) <= 1048576
    && strlen($tooMuch['stderr']) <= 1048576,
    'захваченный вывод ограничен одним МиБ на канал');
budgetCheck(str_contains($tooMuch['stderr'], 'Превышен безопасный бюджет'),
    'отказ должен содержать понятную причину');
budgetCheck($tooMuch['stdout'] === '' && !str_contains($tooMuch['stderr'], 'PRIVATE_'),
    'отказ по бюджету не должен раскрывать захваченный вывод');

$timeout = $invoke([PHP_BINARY, '-r',
    'usleep(3000000);'], 1);
budgetCheck($timeout['code'] === 124, 'зависший процесс должен завершаться кодом 124');
budgetCheck(budgetFiles() === $before,
    'временные файлы не должны оставаться после штатного завершения, лимита или тайм-аута');

$path = $dir . DIRECTORY_SEPARATOR
    . 'notes-up-out-' . bin2hex(random_bytes(10));
$handle = fopen($path, 'x');
budgetCheck(is_resource($handle), 'не удалось создать временный файл для проверки уборки');
fwrite($handle, 'устаревший вывод');
fclose($handle);
touch($path, time() - 90000);

try {
    $cleanup = $invoke([PHP_BINARY, '-r', 'echo "ok";'], 10);
    budgetCheck($cleanup['code'] === 0 && !file_exists($path),
        'осиротевший файл старше суток должен быть удалён');
} finally {
    if (file_exists($path)) {
        unlink($path);
    }
}

$fresh = $dir . DIRECTORY_SEPARATOR . 'notes-up-bounded-out-' . bin2hex(random_bytes(10));
file_put_contents($fresh, 'вывод аварийно завершённого родителя');
$foreign = $dir . DIRECTORY_SEPARATOR . 'foreign.log';
file_put_contents($foreign, 'чужой файл');
$restart = $invoke([PHP_BINARY,'-r','echo "restart";'], 10);
budgetCheck($restart['code'] === 0 && $restart['stdout'] === 'restart' && !file_exists($fresh)
    && file_get_contents($foreign) === 'чужой файл', 'немедленная уборка своего осиротевшего вывода');
$arguments = ['', 'a "b"', "C:\\with space\\"];
$quoted = $invoke([PHP_BINARY,'-r','echo json_encode(array_slice($argv,1));','--',...$arguments], 10);
budgetCheck($quoted['code'] === 0 && json_decode($quoted['stdout'],true) === $arguments,
    'передача аргументов с кавычками и конечными обратными косыми чертами');
echo "Бюджет обновлятора: отказ, тайм-аут, отдельные каналы, аргументы и очистка проверены\n";
