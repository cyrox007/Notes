<?php

declare(strict_types=1);

use Core\UpdatePackageStager;
use Core\Version;

$root = dirname(__DIR__, 2);
require_once $root . '/core/Version.php';
require_once $root . '/core/UpdatePackageStager.php';

function transitionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
}

transitionAssert(PHP_VERSION_ID >= 80400, 'Проверка требует PHP 8.4+.');
transitionAssert(Version::VERSION === '1.3.0-alpha.1'
    && Version::VERSION_CODE === 13000 && Version::isAlpha(), 'Неверная идентичность разработки.');
$policy = json_decode((string) file_get_contents($root . '/.github/release-readiness.json'), true, 32, JSON_THROW_ON_ERROR);
transitionAssert(($policy['version'] ?? '') === Version::VERSION
    && ($policy['ready'] ?? null) === false
    && ($policy['stable_release_authorized'] ?? null) === false, 'Разработка не должна публиковаться автоматически.');

$manifest = ['version_code' => Version::VERSION_CODE, 'min_source_version_code' => 12000, 'requires_php' => '8.4.0'];
$stager = new UpdatePackageStager($root);
$stager->assertCompatibility($manifest, 12000, PHP_VERSION);
$rejected = false;
try {
    $stager->assertCompatibility($manifest, 12000, '8.3.99');
} catch (RuntimeException $error) {
    $rejected = str_contains($error->getMessage(), '8.4.0');
}
transitionAssert($rejected, 'Целевой пакет должен отклоняться до изменения установки на PHP 8.3.');

foreach (['index.php', 'install.php', 'ws_server/server.php', 'core.php'] as $path) {
    $source = (string) file_get_contents($root . '/' . $path);
    $guard = strpos($source, 'PHP_VERSION_ID < 80400');
    $include = strpos($source, 'require_once');
    transitionAssert($guard !== false && ($include === false || $guard < $include),
        'Проверка PHP должна предшествовать загрузке приложения: ' . $path);
}
echo 'Идентичность 1.3, барьер публикации и совместимость пакета подтверждены.' . PHP_EOL;


// Проверяем русские сообщения и UTF-8 JSON, в Windows — из двух кодовых страниц.
$cliProbe = <<<'PHP'
require $argv[1] . '/core/CliRuntime.php';
require $argv[1] . '/core/UpdateExternalCliSupport.php';
if (PHP_OS_FAMILY === 'Windows' && !sapi_windows_cp_set((int) $argv[2])) exit(6);
if ($argv[3] === 'external') { \Core\UpdateExternalCliSupport::assertCli(); }
elseif ($argv[3] === 'hidden') { \Core\CliRuntime::assertCliHidden(); }
else { \Core\CliRuntime::assertCli(); }
if (PHP_OS_FAMILY === 'Windows' && sapi_windows_cp_get() !== 65001) exit(7);
\Core\CliRuntime::writeJson(['message'=>'Проверка обновления'], true);
fwrite(STDERR, 'Русская диагностика' . PHP_EOL);
PHP;
foreach ([866, 1251] as $page) {
    foreach (['normal','hidden','external'] as $mode) {
        $process = proc_open([PHP_BINARY, '-r', $cliProbe, $root, (string) $page, $mode],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $root, null, ['bypass_shell'=>true]);
        transitionAssert(is_resource($process), 'Не удалось запустить проверку кодировки CLI');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        transitionAssert($status === 0 && is_string($stdout)
            && json_decode($stdout, true, 16, JSON_THROW_ON_ERROR) === ['message'=>'Проверка обновления']
            && trim((string) $stderr) === 'Русская диагностика',
            'Нарушена кодировка CLI или машинного вывода: ' . $mode . '/' . $page);
    }
}
echo 'Русский CLI и JSON: проверены три входа.' . PHP_EOL;

// Проверяем состав замороженного исполнителя в отдельном процессе,
// без случайной загрузки описаний БД из полного исходного дерева.
require_once $root . '/core/UpdateExternalRuntime.php';
require_once $root . '/core/ModuleManifest.php';
require_once $root . '/core/DatabaseOwnership.php';
require_once $root . '/core/MigrationManifest.php';
$sourceOwnership = Core\DatabaseOwnership::fromPackageRoot($root);
$expected = array_values(array_unique([...$sourceOwnership->tables(), 'schema_migrations']));
$manifest = (new ReflectionMethod(Core\UpdateExternalRuntime::class, 'sourceManifest'))
    ->invoke(new Core\UpdateExternalRuntime($root));
$files = $manifest['files'];
transitionAssert(isset($files['database/migrations/manifest.json']), 'В автономном комплекте нет реестра миграций.');
foreach ($sourceOwnership->moduleIds() as $id) {
    transitionAssert(isset($files['modules/' . $id . '/module.json']), 'Нет описания модуля: ' . $id);
}
foreach ($sourceOwnership->schemaFiles() as $schema) {
    transitionAssert(isset($files[$schema]), 'Нет схемы: ' . $schema);
}
foreach ($sourceOwnership->migrationNamesInCanonicalOrder(
    (new Core\MigrationManifest($root))->names()
) as $migration) {
    transitionAssert(isset($files['database/migrations/' . basename($migration)]), 'Нет миграции: ' . $migration);
}
$frozen = sys_get_temp_dir() . '/notes-frozen-db-13-' . bin2hex(random_bytes(8));
if (!mkdir($frozen, 0700)) {
    throw new RuntimeException('Не удалось создать каталог испытания автономного исполнителя.');
}
try {
    foreach ($files as $relative => $metadata) {
        $dest = $frozen . '/' . $relative;
        if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0700, true)) {
            throw new RuntimeException('Не удалось подготовить копию исполнителя.');
        }
        if (!copy($root . '/' . $relative, $dest)
            || !hash_equals($metadata['sha256'], (string) hash_file('sha256', $dest))) {
            throw new RuntimeException('Неверная копия файла исполнителя: ' . $relative);
        }
    }
    $probe = <<<'PHP'
require $argv[1] . '/core/DatabasePrefix.php';
require $argv[1] . '/core/ModuleManifest.php';
require $argv[1] . '/core/DatabaseOwnership.php';
$expected = json_decode($argv[2], true, 16, JSON_THROW_ON_ERROR);
foreach (['', 'nt13_'] as $prefix) {
    $namespace = new Core\DatabasePrefix($prefix, true);
    foreach ($expected as $name) {
        if (!$namespace->ownsTable($namespace->name($name))) {
            fwrite(STDERR, 'В автономном исполнителе отсутствует таблица: ' . $name . PHP_EOL);
            exit(1);
        }
    }
    if ($namespace->ownsTable($prefix . 'unrelated_ci_table')
        || ($prefix !== '' && $namespace->ownsTable('users'))) {
        fwrite(STDERR, 'Автономный исполнитель захватывает чужую таблицу.' . PHP_EOL);
        exit(1);
    }
}
$actual = array_values(array_unique([
    ...Core\DatabaseOwnership::fromPackageRoot($argv[1])->tables(), 'schema_migrations',
]));
sort($actual);
sort($expected);
if ($actual !== $expected) {
    fwrite(STDERR, 'Состав владельцев таблиц в автономном исполнителе отличается от исходного.' . PHP_EOL);
    exit(1);
}
echo 'Полный состав автономного исполнителя подтверждён: ' . count($actual) . ' таблиц, оба DBPREFIX.' . PHP_EOL;
PHP;
    $process = proc_open([PHP_BINARY, '-r', $probe, $frozen, json_encode($expected, JSON_THROW_ON_ERROR)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Не удалось запустить независимую проверку исполнителя.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    echo $stdout;
    if ($status !== 0) {
        throw new RuntimeException('Проверка состава исполнителя не пройдена: ' . $stderr);
    }
} finally {
    Core\UpdatePath::removeTree($frozen);
}
