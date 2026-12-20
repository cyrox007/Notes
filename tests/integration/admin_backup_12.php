<?php

declare(strict_types=1);

// Приёмка операторской копии 1.3: одноразовая MySQL и приватные файлы.
$root = dirname(__DIR__, 2);
require_once $root . '/core/Environment.php';
require_once $root . '/core/UpdatePath.php';
require_once $root . '/modules/admin/services/AdminBackupService.php';
require_once $root . '/app/services/MaintenanceModeService.php';

use App\Services\AdminBackupService;
use Core\UpdatePath;

$prefix = (string) (getenv('DBPREFIX') ?: '');
$dbname = (string) getenv('DBNAME');
if (getenv('CI') !== 'true' || getenv('DBHOST') !== '127.0.0.1'
    || $dbname !== 'notes_backup_ci' || !in_array($prefix, ['', 'test_'], true)) {
    throw new RuntimeException('Испытание разрешено только на одноразовой БД CI');
}
if (PHP_VERSION_ID < 80400 || \Core\Version::VERSION_CODE < 13000 || \Core\Version::VERSION_CODE >= 14000) {
    throw new RuntimeException('Требуется PHP 8.4+ и линия 1.3');
}
$versionHash = hash_file('sha256', $root . '/core/Version.php');

function backupReject(callable $operation, string $reason): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), $reason)) {
            throw new RuntimeException('Неожиданный отказ: ' . $error->getMessage(), 0, $error);
        }
        return;
    }
    throw new RuntimeException('Не получен обязательный отказ: ' . $reason);
}
$db = new mysqli(
    (string) getenv('DBHOST'),
    (string) getenv('DBUSER'),
    (string) getenv('DBPASS'),
    $dbname,
    (int) getenv('DBPORT')
);
$db->set_charset('utf8mb4');
$table = $prefix . 'notes';
$quoted = chr(96) . $table . chr(96);
$db->query('CREATE TABLE ' . $quoted
    . ' (id INT NOT NULL PRIMARY KEY, value_text VARCHAR(200) NOT NULL) ENGINE=InnoDB');
$db->query("INSERT INTO {$quoted}(id,value_text) VALUES(1,'исходное состояние')");

// Минимальная схема источника и производного состояния для проверки восстановления.
$calendarSource = chr(96) . $prefix . 'calendar_events' . chr(96);
$calendarProjection = chr(96) . $prefix . 'workspace_search_metadata' . chr(96);
$calendarState = chr(96) . $prefix . 'workspace_search_generation_state' . chr(96);
$taskSource = chr(96) . $prefix . 'tasks' . chr(96);
$db->query("CREATE TABLE {$calendarSource} (id INT PRIMARY KEY, title VARCHAR(190)) ENGINE=InnoDB");
$db->query("CREATE TABLE {$taskSource} (id INT PRIMARY KEY, title VARCHAR(190)) ENGINE=InnoDB");
$db->query("CREATE TABLE {$calendarProjection} (id INT PRIMARY KEY, title VARCHAR(190)) ENGINE=InnoDB");
$db->query("CREATE TABLE {$calendarState} (owner_user_id INT NOT NULL, module_id VARCHAR(64) NOT NULL,
    revision BIGINT UNSIGNED NOT NULL, published_generation BIGINT UNSIGNED NULL, published_revision BIGINT UNSIGNED NULL,
    PRIMARY KEY(owner_user_id,module_id)) ENGINE=InnoDB");
$db->query("INSERT INTO {$calendarSource} VALUES(1,'Исходное событие')");
$db->query("INSERT INTO {$calendarProjection} VALUES(1,'Исходное событие')");
// Копия старой схемы включает остаточные метаданные эксперимента.
$db->query("INSERT INTO {$taskSource} VALUES(1,'Исходная задача')");
$db->query("INSERT INTO {$calendarProjection} VALUES(2,'Исходная задача')");
$db->query("INSERT INTO {$calendarState} VALUES(1,'calendar',5,7,5),(2,'calendar',3,NULL,NULL),(1,'notes',8,9,7),
    (1,'tasks',11,12,11),(2,'tasks',4,NULL,NULL),(1,'files',9,10,9)");
$assertLegacyTablesRestore = static function (string $title, int $revision, string $taskTitle, int $taskRevision)
    use ($db, $calendarSource, $calendarProjection, $calendarState, $taskSource): void {
    $rows = $db->query("SELECT owner_user_id,revision,published_generation,published_revision FROM {$calendarState}
        WHERE module_id='calendar' ORDER BY owner_user_id")->fetch_all(MYSQLI_ASSOC);
    $notes = $db->query("SELECT revision,published_generation,published_revision FROM {$calendarState}
        WHERE owner_user_id=1 AND module_id='notes'")->fetch_assoc();
    if (!$notes || (int) $notes['revision'] !== 8 || (int) $notes['published_generation'] !== 9 || (int) $notes['published_revision'] !== 7
        || count($rows) !== 2 || (int) $rows[0]['revision'] !== $revision || (int) $rows[1]['revision'] !== 3
        || (int) $rows[0]['published_generation'] !== 7 || (int) $rows[0]['published_revision'] !== 5
        || $rows[1]['published_generation'] !== null || $rows[1]['published_revision'] !== null
        || $db->query("SELECT title FROM {$calendarSource} WHERE id=1")->fetch_row()[0] !== $title
        || $db->query("SELECT title FROM {$calendarProjection} WHERE id=1")->fetch_row()[0] !== 'Исходное событие') {
        throw new RuntimeException('Восстановление изменило исторические строки Calendar/Notes или исходные данные');
    }
    $tasks = $db->query("SELECT owner_user_id,revision,published_generation,published_revision FROM {$calendarState}
        WHERE module_id='tasks' ORDER BY owner_user_id")->fetch_all(MYSQLI_ASSOC);
    $other = $db->query("SELECT revision,published_generation,published_revision FROM {$calendarState}
        WHERE owner_user_id=1 AND module_id='files'")->fetch_assoc();
    if (count($tasks) !== 2 || (int) $tasks[0]['owner_user_id'] !== 1 || (int) $tasks[1]['owner_user_id'] !== 2
        || (int) $tasks[0]['revision'] !== $taskRevision || (int) $tasks[1]['revision'] !== 4
        || (int) $tasks[0]['published_generation'] !== 12 || (int) $tasks[0]['published_revision'] !== 11
        || $tasks[1]['published_generation'] !== null || $tasks[1]['published_revision'] !== null
        || $db->query("SELECT title FROM {$taskSource} WHERE id=1")->fetch_row()[0] !== $taskTitle
        || $db->query("SELECT title FROM {$calendarProjection} WHERE id=2")->fetch_row()[0] !== 'Исходная задача'
        || !$other || (int) $other['revision'] !== 9 || (int) $other['published_generation'] !== 10
        || (int) $other['published_revision'] !== 9) {
        throw new RuntimeException('Восстановление изменило источник или исторические строки Tasks/Files');
    }
};

if ($prefix !== '') {
    $db->query('CREATE TABLE foreign_unrelated (id INT PRIMARY KEY) ENGINE=InnoDB');
    $db->query('INSERT INTO foreign_unrelated(id) VALUES(55)');
}

$private = sys_get_temp_dir() . '/notes-operator-backup-' . bin2hex(random_bytes(6));
if (!mkdir($private . '/user-data', 0700, true)) {
    throw new RuntimeException('Не удалось создать временное хранилище');
}
putenv('UPDATE_STATE_PATH=' . $private . '/updates');
file_put_contents($private . '/user-data/document.txt', "Содержимое вложения №1\n");
$legacyName = 'operator-fixture-' . bin2hex(random_bytes(6));
$legacyDirectory = $root . '/uploads/' . $legacyName;
if (!mkdir($legacyDirectory, 0700, true)) {
    throw new RuntimeException('Не удалось создать старое вложение для проверки');
}
file_put_contents($legacyDirectory . '/avatar.jpg', 'исходный старый аватар');

try {
    $service = new AdminBackupService($root, $private);
    $backup = $service->create();
    if (($backup['manifest']['files'][0]['path'] ?? '') !== 'user-data/document.txt') {
        throw new RuntimeException('Отсутствует вложение в резервной копии');
    }
    $verified = $service->verify($backup['id']);
    if (count($verified['manifest']['files']) !== 1 || count($service->list()) !== 1) {
        throw new RuntimeException('Неверное содержимое реестра резервных копий');
    }

    // Путь передаётся строго по идентификатору, а не произвольной строкой.
    try {
        $service->verify('../../.env');
        throw new RuntimeException('Произвольный путь не был отклонён');
    } catch (RuntimeException $expected) {
        if (str_contains($expected->getMessage(), 'Произвольный путь')) throw $expected;
    }

    // Проверяем контроль целостности и отказ от повреждённого снимка.
    $bad = $service->create();
    file_put_contents(
        $private . '/admin-backups/' . $bad['id'] . '/private/user-data/document.txt',
        'повреждено'
    );
    try {
        $service->verify($bad['id']);
        throw new RuntimeException('Повреждённая копия принята');
    } catch (RuntimeException $expected) {
        if (str_contains($expected->getMessage(), 'Повреждённая копия принята')) throw $expected;
    }

    $db->query("UPDATE {$quoted} SET value_text='изменённое состояние' WHERE id=1");
    $db->query("UPDATE {$calendarSource} SET title='Изменённое событие' WHERE id=1");
    $db->query("UPDATE {$calendarState} SET revision=6 WHERE owner_user_id=1 AND module_id='calendar'");
    $db->query("UPDATE {$taskSource} SET title='Изменённая задача' WHERE id=1");
    $db->query("UPDATE {$calendarState} SET revision=12 WHERE owner_user_id=1 AND module_id='tasks'");
    file_put_contents($private . '/user-data/document.txt', 'Изменённое вложение');
    file_put_contents($private . '/user-data/extra.txt', 'Лишний файл');
    file_put_contents($legacyDirectory . '/avatar.jpg', 'изменённый старый аватар');

    $maintenance = new App\Services\MaintenanceModeService($private . '/updates', $root);
    // Независимый дескриптор имитирует уже выполняющийся HTTP-запрос.
    $reader = fopen($private . '/updates/.operator-http.lock', 'c');
    if ($reader === false || !flock($reader, LOCK_SH | LOCK_NB)) {
        throw new RuntimeException('Не удалось подготовить активный запрос');
    }
    $barrierOwner = 'operator-barrier-fixture';
    $maintenance->enter($barrierOwner, 'Проверка барьера активных запросов');
    try {
        backupReject(
            fn () => \Core\OperatorRequestBarrier::exclusive($maintenance, $barrierOwner, 0),
            'Активные веб-запросы не завершились'
        );
        fclose($reader);
        $reader = null;
        $lease = \Core\OperatorRequestBarrier::exclusive($maintenance, $barrierOwner, 0);
        \Core\OperatorRequestBarrier::release($lease);
    } finally {
        if (is_resource($reader)) fclose($reader);
        $maintenance->leave($barrierOwner);
    }
    $background = \Core\OperatorRequestBarrier::sharedOperation($maintenance);
    if (!is_resource($background)) throw new RuntimeException('Фоновая операция не получила блокировку');
    $maintenance->enter($barrierOwner, 'Проверка фоновой операции');
    try {
        if (\Core\OperatorRequestBarrier::sharedOperation($maintenance) !== false) {
            throw new RuntimeException('Новый фоновый проход допущен при обслуживании');
        }
        backupReject(
            fn () => \Core\OperatorRequestBarrier::exclusive($maintenance, $barrierOwner, 0),
            'Активные веб-запросы не завершились'
        );
        \Core\OperatorRequestBarrier::finishOperation($background);
        $background = null;
        $lease = \Core\OperatorRequestBarrier::exclusive($maintenance, $barrierOwner, 0);
        \Core\OperatorRequestBarrier::release($lease);
    } finally {
        \Core\OperatorRequestBarrier::finishOperation($background);
        $maintenance->leave($barrierOwner);
    }
    $background = \Core\OperatorRequestBarrier::sharedOperation($maintenance);
    if (!is_resource($background)) throw new RuntimeException('Фоновая работа не возобновилась');
    \Core\OperatorRequestBarrier::finishOperation($background);
    echo 'Подтверждён отказ при активном запросе и получение исключительной блокировки после его завершения.' . PHP_EOL;
    $beforeCount = count($service->list());
    $beforeRow = $db->query("SELECT value_text FROM {$quoted} WHERE id=1")->fetch_row()[0];
    $beforeFile = file_get_contents($private . '/user-data/document.txt');

    // Повреждённая копия не должна начинать восстановление или создавать
    // новый защитный снимок. Текущие данные и режим обслуживания неизменны.
    backupReject(fn () => $service->restore($bad['id']), 'Контрольные суммы или состав файлов резервной копии не совпали');
    if ($maintenance->state()['active'] || count($service->list()) !== $beforeCount
        || $db->query("SELECT value_text FROM {$quoted} WHERE id=1")->fetch_row()[0] !== $beforeRow
        || file_get_contents($private . '/user-data/document.txt') !== $beforeFile) {
        throw new RuntimeException('Отказ повреждённой копии изменил рабочие данные');
    }

    // Другая операция уже владеет общим режимом обслуживания.
    $owner = 'operator-fixture-lock';
    $held = $maintenance->enter($owner, 'Контроль конкурирующего обслуживания');
    try {
        backupReject(fn () => $service->create(), 'Maintenance mode is already owned');
        backupReject(fn () => $service->restore($backup['id']), 'Maintenance mode is already owned');
        if ($maintenance->state() !== $held || count($service->list()) !== $beforeCount
            || $db->query("SELECT value_text FROM {$quoted} WHERE id=1")->fetch_row()[0] !== $beforeRow
            || file_get_contents($private . '/user-data/document.txt') !== $beforeFile) {
            throw new RuntimeException('Конкурирующая операция изменила данные или чужой маркер обслуживания');
        }
    } finally {
        $maintenance->leave($owner);
    }

    $result = $service->restore($backup['id']);
    if ($result['id'] !== $backup['id']) throw new RuntimeException('Восстановлена не та копия');
    $assertLegacyTablesRestore('Исходное событие', 5, 'Исходная задача', 11);
    $row = $db->query("SELECT value_text FROM {$quoted} WHERE id=1")->fetch_assoc();
    if (($row['value_text'] ?? '') !== 'исходное состояние') {
        throw new RuntimeException('Строка в MySQL не восстановлена');
    }
    if (file_get_contents($private . '/user-data/document.txt') !== "Содержимое вложения №1\n") {
        throw new RuntimeException('Вложение не восстановлено');
    }
    if (file_exists($private . '/user-data/extra.txt')) {
        throw new RuntimeException('Лишние файлы не удалены при восстановлении');
    }
    if (file_get_contents($legacyDirectory . '/avatar.jpg') !== 'исходный старый аватар') {
        throw new RuntimeException('Старый аватар из uploads не восстановлен');
    }
    if ($prefix !== '') {
        if ((int) $db->query('SELECT COUNT(*) AS c FROM foreign_unrelated')->fetch_assoc()['c'] !== 1) {
            throw new RuntimeException('Восстановление затронуло чужие таблицы');
        }
    }
    if (!is_file($private . '/admin-backups/' . $result['safety_id'] . '/operator.json')) {
        throw new RuntimeException('Не сохранена защитная копия до восстановления');
    }
    if ((new App\Services\MaintenanceModeService($private . '/updates', $root))->state()['active']) {
        throw new RuntimeException('Режим обслуживания не снят после успеха');
    }
    // Защитная копия должна не просто существовать, а возвращать состояние
    // непосредственно перед восстановлением, включая ранее удалённый файл.
    $service->restore($result['safety_id']);
    $assertLegacyTablesRestore('Изменённое событие', 6, 'Изменённая задача', 12);
    if ($db->query("SELECT value_text FROM {$quoted} WHERE id=1")->fetch_row()[0] !== $beforeRow
        || file_get_contents($private . '/user-data/document.txt') !== $beforeFile
        || file_get_contents($private . '/user-data/extra.txt') !== 'Лишний файл'
        || file_get_contents($legacyDirectory . '/avatar.jpg') !== 'изменённый старый аватар') {
        throw new RuntimeException('Защитный снимок не восстановил предыдущее состояние');
    }
    $service->restore($backup['id']);
    $assertLegacyTablesRestore('Исходное событие', 5, 'Исходная задача', 11);
    if ($db->query("SELECT value_text FROM {$quoted} WHERE id=1")->fetch_row()[0] !== 'исходное состояние'
        || file_get_contents($private . '/user-data/document.txt') !== "Содержимое вложения №1\n"
        || file_exists($private . '/user-data/extra.txt')
        || file_get_contents($legacyDirectory . '/avatar.jpg') !== 'исходный старый аватар'
        || $maintenance->state()['active']
        || hash_file('sha256', $root . '/core/Version.php') !== $versionHash
        || ($prefix !== '' && (int) $db->query('SELECT id FROM foreign_unrelated')->fetch_row()[0] !== 55)) {
        throw new RuntimeException('Повторное восстановление изменило версию, чужие данные или не вернуло исходное состояние');
    }
    // Моделируем частично изменённую БД после прерывания процесса:
    // журнал защитной точки записан, активный маркер оставлен, рабочая таблица исчезла.
    $transaction = 'restore-' . bin2hex(random_bytes(10));
    $journal = new App\Services\AdminRestoreRecovery($private . '/admin-backups');
    $maintenance->enter($transaction, 'Стенд прерванного восстановления');
    $journal->record($transaction, $result['safety_id']);
    backupReject(fn () => $service->recoverInterrupted('restore-' . str_repeat('0', 20)), 'Нет совпадающей');
    $journal->locked(function () use ($service, $transaction): void {
        backupReject(fn () => $service->recoverInterrupted($transaction), 'Другое восстановление ещё выполняется');
    });
    $db->query("DROP TABLE {$quoted}");
    file_put_contents($private . '/user-data/document.txt', 'Неполное восстановление');
    $recovered = $service->recoverInterrupted($transaction);
    $assertLegacyTablesRestore('Изменённое событие', 6, 'Изменённая задача', 12);
    if ($recovered['safety_id'] !== $result['safety_id']
        || $db->query("SELECT value_text FROM {$quoted} WHERE id=1")->fetch_row()[0] !== $beforeRow
        || file_get_contents($private . '/user-data/document.txt') !== $beforeFile
        || file_get_contents($private . '/user-data/extra.txt') !== 'Лишний файл'
        || file_get_contents($legacyDirectory . '/avatar.jpg') !== 'изменённый старый аватар'
        || $maintenance->state()['active']
        || hash_file('sha256', $root . '/core/Version.php') !== $versionHash
        || ($prefix !== '' && (int) $db->query('SELECT id FROM foreign_unrelated')->fetch_row()[0] !== 55)) {
        throw new RuntimeException('Аварийный возврат не восстановил защитный снимок');
    }
    backupReject(fn () => $service->recoverInterrupted($transaction), 'Нет совпадающей');
    echo 'Подтверждён сброс указателей Calendar/Notes/Tasks при обычном, повторном и аварийном восстановлении.' . PHP_EOL;
    echo 'Подтверждён аварийный возврат защитного снимка после частичного изменения БД.' . PHP_EOL;
    echo 'Подтверждены отказ повреждения, конкурирующая операция, возврат защитного снимка и повтор без смены версии.' . PHP_EOL;
    echo "[OK] Резервная копия, повреждение, восстановление MySQL и файлов; префикс: "
        . ($prefix === '' ? 'нет' : $prefix) . "\n";
} finally {
    $db->close();
    UpdatePath::removeTree($private);
    UpdatePath::removeTree($legacyDirectory);
}
