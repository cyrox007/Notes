<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/CliRuntime.php';
\Core\CliRuntime::assertCliHidden();
require_once __DIR__ . '/../core/Source12000Preparation.php';

use Core\Environment;
use Core\InstallerDatabaseService;
use Core\Source12000Preparation;

function requiredOption(array $options, string $key): string
{
    $value = $options[$key] ?? null;
    if (!is_string($value) || trim($value) === '') {
        throw new RuntimeException('Не указан параметр --' . $key);
    }
    return $value;
}

function connectPreparation(string $host, string $user, #[SensitiveParameter] string $password, string $database, int $port): mysqli
{
    $db = new mysqli($host, $user, $password, $database, $port);
    $db->set_charset('utf8mb4');
    if ($db->query('SELECT DATABASE()')->fetch_row()[0] !== $database) {
        throw new RuntimeException('Не подтверждена выбранная база данных.');
    }
    return $db;
}

function assertEmptyReference(mysqli $db): void
{
    foreach ([
        'SHOW FULL TABLES',
        'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()',
        'SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()',
        'SELECT EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()',
    ] as $query) {
        if ($db->query($query)->num_rows !== 0) {
            throw new RuntimeException('Эталонная база должна быть отдельной и пустой.');
        }
    }
}

try {
    $options = getopt('', ['source-root:', 'source-db:', 'source-prefix:', 'reference-db:', 'apply',
        'confirm-fresh-install', 'confirm-offline', 'confirm-restore-tested', 'backup-file:', 'backup-sha256:', 'help'], $end);
    if (isset($options['help'])) {
        echo "Подготовка журнала чистой 1.2 до обновления.\n";
        echo "Без --apply исходная БД не изменяется. Эталонная БД заполняется опубликованной схемой.\n";
        echo "--source-root=ПУТЬ --source-db=ИМЯ --source-prefix=none|ПРЕФИКС --reference-db=ИМЯ\n";
        echo "Для записи: --apply --confirm-fresh-install --confirm-offline --confirm-restore-tested --backup-file=ПУТЬ --backup-sha256=SHA256\n";
        exit(0);
    }
    if ($end !== $argc) {
        throw new RuntimeException('Неизвестный параметр команды.');
    }
    $source = realpath(requiredOption($options, 'source-root'));
    $target = dirname(__DIR__);
    if (!is_string($source) || $source === realpath($target)) {
        throw new RuntimeException('Требуется отдельный каталог установленной 1.2.');
    }
    if (is_file($source . '/.env')) {
        Environment::load($source . '/.env');
    }
    $database = requiredOption($options, 'source-db');
    $referenceName = requiredOption($options, 'reference-db');
    $prefix = requiredOption($options, 'source-prefix');
    $prefix = $prefix === 'none' ? '' : $prefix;
    if (Environment::get('DBNAME') !== $database || (string) Environment::get('DBPREFIX') !== $prefix
        || preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $database) !== 1
        || preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $referenceName) !== 1
        || strcasecmp($database, $referenceName) === 0) {
        throw new RuntimeException('Не совпадают исходная БД/DBPREFIX или эталон не изолирован.');
    }

    $apply = isset($options['apply']);
    if ($apply) {
        if (!isset($options['confirm-fresh-install'], $options['confirm-offline'], $options['confirm-restore-tested'])) {
            throw new RuntimeException('Для записи подтвердите чистую установку, остановку приложения и проверенное восстановление копии.');
        }
        $backup = requiredOption($options, 'backup-file');
        $sha = strtolower(requiredOption($options, 'backup-sha256'));
        if (!is_file($backup) || is_link($backup) || filesize($backup) < 1
            || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1 || !hash_equals($sha, (string) hash_file('sha256', $backup))) {
            throw new RuntimeException('Резервная копия или её контрольная сумма не подтверждена.');
        }
    }

    $service = new Source12000Preparation($source, $target);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $host = (string) (Environment::get('DBHOST') ?: 'localhost');
    $port = (int) (Environment::get('DBPORT') ?: 3306);
    $user = (string) Environment::get('DBUSER');
    $password = (string) Environment::get('DBPASS');
    $live = connectPreparation($host, $user, $password, $database, $port);
    $reference = connectPreparation($host, $user, $password, $referenceName, $port);
    assertEmptyReference($reference);

    // Создаётся только отдельный эталон, без выполнения исходного PHP.
    (new InstallerDatabaseService())->importSchemas($host, $port, $referenceName, $user, $password, $service->schemaPaths());
    $result = $apply ? $service->prepare($live, $reference) : $service->inspect($live, $reference);
    echo json_encode(['status' => 'ok', 'mode' => $apply ? 'prepare' : 'check', ...$result],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    // Не выводим диагностические исключения драйвера с параметрами подключения.
    $message = $error instanceof mysqli_sql_exception ? 'Ошибка обращения к БД, проверьте доступ и состояние эталона.' : $error->getMessage();
    fwrite(STDERR, 'Подготовка остановлена: ' . $message . PHP_EOL);
    exit(1);
}
