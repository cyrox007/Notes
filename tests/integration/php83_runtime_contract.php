<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);

function runtimeCheck(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }

    fwrite(STDERR, "Контракт runtime PHP 8.4 нарушен: {$message}\n");
    exit(1);
}

function runtimeRequireMarker(string $root, string $path, string $marker, string $message): void
{
    $content = file_get_contents($root . '/' . $path);
    runtimeCheck(is_string($content) && str_contains($content, $marker), $message);
}

runtimeCheck(PHP_VERSION_ID >= 80400, 'проверка должна выполняться на PHP 8.4 или новее');
runtimeRequireMarker(
    $root,
    'composer.json',
    '"php": ">=8.4"',
    'Composer должен фиксировать минимум PHP 8.4'
);
runtimeRequireMarker(
    $root,
    'composer.lock',
    '"php": ">=8.4"',
    'composer.lock должен совпадать с минимумом PHP 8.4'
);
runtimeRequireMarker(
    $root,
    'core/InstallerEnvironmentService.php',
    "'PHP 8.4+' => version_compare(PHP_VERSION, '8.4.0', '>=')",
    'web-установщик должен отклонять PHP ниже 8.3'
);
runtimeRequireMarker(
    $root,
    'bin/healthcheck.php',
    "version_compare(PHP_VERSION, '8.4.0', '>=')",
    'healthcheck должен проверять минимум PHP 8.4'
);
runtimeRequireMarker(
    $root,
    'core/CliRuntime.php',
    "private const string MINIMUM_PHP_VERSION = '8.4.0';",
    'общий CLI bootstrap должен фиксировать минимум PHP 8.4'
);
runtimeRequireMarker(
    $root,
    'core/UpdateExternalCliSupport.php',
    "private const string MINIMUM_PHP_VERSION = '8.3.0';",
    'автономный восстановитель должен сохранять совместимость с PHP 8.3'
);
runtimeRequireMarker(
    $root,
    'core/UpdatePhpCli.php',
    "version_compare(\$version, \$minimumVersion, '>=')",
    'выбранный UPDATE_PHP_BINARY должен проверяться по реальной версии'
);
runtimeRequireMarker(
    $root,
    'core/UpdateVerifiedStage.php',
    '$stager->assertCompatibility($manifest, Version::VERSION_CODE, PHP_VERSION);',
    'подписанный пакет должен проходить PHP preflight до destructive-фазы'
);

require_once $root . '/core/CliRuntime.php';
$minimumPhpConstant = new ReflectionClassConstant(\Core\CliRuntime::class, 'MINIMUM_PHP_VERSION');
runtimeCheck((string) $minimumPhpConstant->getType() === 'string', 'тип минимальной версии PHP должен проверяться средствами PHP 8.4');

require_once $root . '/core/UpdateExternalCliSupport.php';
require_once $root . '/core/UpdatePhpCli.php';
foreach ([\Core\UpdateExternalCliSupport::class, \Core\UpdatePhpCli::class] as $class) {
    $constant = new ReflectionClassConstant($class, 'MINIMUM_PHP_VERSION');
    runtimeCheck((string) $constant->getType() === 'string', 'константа минимальной версии обновлятора должна иметь тип string');
}

require_once $root . '/core/UpdateProcessRunner.php';
require_once $root . '/core/UpdatePhpCli.php';

runtimeCheck(\Core\UpdateProcessRunner::available(), 'proc_open должен быть доступен в профильном CI 1.3');
$processResult = (new \Core\UpdateProcessRunner())->run(
    [PHP_BINARY, '-r', 'fwrite(STDOUT, "runtime-ok"); exit(23);'],
    $root,
    10
);
runtimeCheck($processResult['code'] === 23, 'должен сохраняться реальный код завершения дочернего PHP-процесса');
runtimeCheck(trim($processResult['stdout']) === 'runtime-ok', 'должен сохраняться stdout дочернего PHP-процесса');

$largeOutput = (new \Core\UpdateProcessRunner())->run(
    [PHP_BINARY, '-r', 'fwrite(STDOUT, str_repeat("A", 2097152)); fwrite(STDERR, str_repeat("B", 2097152)); exit(17);'],
    $root,
    15
);
runtimeCheck($largeOutput['code'] === 17, 'большой вывод не должен изменять код завершения');
runtimeCheck(strlen($largeOutput['stdout']) === 1048576, 'stdout должен быть ограничен одним мегабайтом');
runtimeCheck(strlen($largeOutput['stderr']) === 1048576, 'stderr должен быть ограничен одним мегабайтом');

// Запись двух каналов существенно больше системных pipe-буферов не должна
// блокировать proc_close, терять код завершения или расширять результат.
$beforeStreamingPeak = memory_get_peak_usage(true);
$streaming = (new \Core\UpdateProcessRunner())->run(
    [PHP_BINARY, '-r',
        'for ($i = 0; $i < 12; $i++) { fwrite(STDOUT, str_repeat("S", 524288)); fwrite(STDERR, str_repeat("E", 524288)); } exit(29);'],
    $root,
    20
);
runtimeCheck($streaming['code'] === 29, 'многократный большой вывод не должен блокировать обновлятор');
runtimeCheck(strlen($streaming['stdout']) === 1048576, 'поток stdout не должен расширять буфер');
runtimeCheck(strlen($streaming['stderr']) === 1048576, 'поток stderr не должен расширять буфер');
runtimeCheck(memory_get_peak_usage(true) - $beforeStreamingPeak <= 16777216,
    'большой вывод не должен вызывать рост памяти процесса PHP на десятки мегабайт');

// Windows использует временные файлы вместо потенциально блокирующих каналов.
// Превышение дискового бюджета должно прекращать команду, сохранять
// диагностический код и удалять временные файлы после штатного отказа.
if (PHP_OS_FAMILY === 'Windows') {
    $outputPattern = rtrim(sys_get_temp_dir(), '/\\\\') . DIRECTORY_SEPARATOR . 'notes-up-';
    $temporaryOutputs = static function () use ($outputPattern): array {
        return array_merge(
            glob($outputPattern . 'out-*') ?: [],
            glob($outputPattern . 'err-*') ?: []
        );
    };
    $filesBefore = $temporaryOutputs();
    $oversizedOutput = (new \Core\UpdateProcessRunner())->run(
        [PHP_BINARY, '-r',
            'for ($i = 0; $i < 40; $i++) { fwrite(STDOUT, str_repeat("X", 1048576)); fwrite(STDERR, str_repeat("Y", 1048576)); }'],
        $root,
        30
    );
    runtimeCheck($oversizedOutput['code'] === 125,
        'превышение бюджета временного вывода Windows должно останавливать команду с кодом 125');
    runtimeCheck(str_contains($oversizedOutput['stderr'], 'бюджет'),
        'должно отображаться безопасное объяснение ограничения временного вывода');
    runtimeCheck(strlen($oversizedOutput['stdout']) <= 1048576
        && strlen($oversizedOutput['stderr']) <= 1048576,
        'отказ по дисковому бюджету не должен расширять возвращаемые буферы');
    runtimeCheck($temporaryOutputs() === $filesBefore,
        'временные файлы обновлятора должны удаляться после превышения бюджета');
}

$emptyOutput = (new \Core\UpdateProcessRunner())->run(
    [PHP_BINARY, '-r', 'exit(31);'],
    $root,
    5
);
runtimeCheck($emptyOutput['code'] === 31, 'код завершения команды без вывода не должен теряться');
runtimeCheck($emptyOutput['stdout'] === '' && $emptyOutput['stderr'] === '', 'пустые каналы должны оставаться пустыми');


$previousUpdatePhp = getenv('UPDATE_PHP_BINARY');
putenv('UPDATE_PHP_BINARY=' . PHP_BINARY);
try {
    $resolved = \Core\UpdatePhpCli::resolve();
    runtimeCheck(is_file($resolved), 'совместимый PHP CLI должен успешно разрешаться');

    $rejected = false;
    try {
        \Core\UpdatePhpCli::resolve('99.0.0');
    } catch (RuntimeException $exception) {
        $rejected = str_contains($exception->getMessage(), '99.0.0');
    }
    runtimeCheck($rejected, 'CLI ниже целевого requires_php должен отклоняться до запуска обновления');
} finally {
    if ($previousUpdatePhp === false) {
        putenv('UPDATE_PHP_BINARY');
    } else {
        putenv('UPDATE_PHP_BINARY=' . $previousUpdatePhp);
    }
}

echo 'Контракт эксплуатационного runtime PHP 8.4 выполнен' . PHP_EOL;
