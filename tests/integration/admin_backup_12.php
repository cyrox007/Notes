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
    if ($db->query("SELECT value_text FROM {$quoted} WHERE id=1")->fetch_row()[0] !== $beforeRow
        || file_get_contents($private . '/user-data/document.txt') !== $beforeFile
        || file_get_contents($private . '/user-data/extra.txt') !== 'Лишний файл'
        || file_get_contents($legacyDirectory . '/avatar.jpg') !== 'изменённый старый аватар') {
        throw new RuntimeException('Защитный снимок не восстановил предыдущее состояние');
    }
    $service->restore($backup['id']);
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
    echo 'Подтверждён аварийный возврат защитного снимка после частичного изменения БД.' . PHP_EOL;
    echo 'Подтверждены отказ повреждения, конкурирующая операция, возврат защитного снимка и повтор без смены версии.' . PHP_EOL;
    echo "[OK] Резервная копия, повреждение, восстановление MySQL и файлов; префикс: "
        . ($prefix === '' ? 'нет' : $prefix) . "\n";
} finally {
    $db->close();
    UpdatePath::removeTree($private);
    UpdatePath::removeTree($legacyDirectory);
}
