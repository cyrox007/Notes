<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/core/Version.php';
require_once $root . '/core/ModuleManifest.php';
require_once $root . '/core/ModuleLifecycleStore.php';

use Core\DatabaseManager;
use Core\ModuleLifecycleStore;
use Core\ModuleManifest;
use Core\Version;

function checkLifecycleNoop(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, 'Согласование модулей: ' . $message . PHP_EOL);
        exit(1);
    }
}

final class LifecycleCountingConnection extends PDO
{
    public int $readCount = 0;
    public ?array $concurrentInsert = null;
    public ?array $insertErrorInfo = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->insertErrorInfo !== null && str_starts_with($query, 'INSERT INTO module_lifecycle ')) {
            $errorInfo = $this->insertErrorInfo;
            $this->insertErrorInfo = null;
            if ($this->concurrentInsert !== null) {
                parent::prepare($query, $options)->execute($this->concurrentInsert);
                $this->concurrentInsert = null;
            }
            // SQLite хранит фактическую строку; код ошибки MySQL моделирует второй INSERT.
            $error = new PDOException('Модель конкурентной регистрации');
            $error->errorInfo = $errorInfo;
            throw $error;
        }
        if (preg_match('/^\\s*SELECT\\s+module_id,installed_version/i', $query) === 1) {
            $this->readCount++;
        }
        return parent::prepare($query, $options);
    }
}

$pdo = new LifecycleCountingConnection('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE module_lifecycle (
    module_id TEXT PRIMARY KEY, installed_version TEXT, manifest_hash TEXT,
    configured_state TEXT NOT NULL, effective_state TEXT NOT NULL,
    last_error TEXT, discovered_at TEXT DEFAULT CURRENT_TIMESTAMP,
    state_changed_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE lifecycle_writes (changes INTEGER NOT NULL)');
$pdo->exec('INSERT INTO lifecycle_writes VALUES (0)');
$pdo->exec('CREATE TRIGGER count_lifecycle_updates AFTER UPDATE ON module_lifecycle
    BEGIN UPDATE lifecycle_writes SET changes = changes + 1; END');

$manifest = ModuleManifest::fromFile($root . '/modules/defects/module.json', 'defects');
$insert = $pdo->prepare('INSERT INTO module_lifecycle
    (module_id,installed_version,manifest_hash,configured_state,effective_state,last_error)
    VALUES (:id,:version,:hash,:configured,:effective,NULL)');
$insert->execute([
    'id' => 'defects',
    'version' => $manifest->version(),
    'hash' => $manifest->integrityHash(),
    'configured' => 'enabled',
    'effective' => 'enabled',
]);

$database = DatabaseManager::forConnection($pdo);
$store = new ModuleLifecycleStore($database);
$modules = ['defects' => $manifest];
$writes = static fn (): int => (int) $database->fetchValue('SELECT changes FROM lifecycle_writes');

$initialReads = $pdo->readCount;
checkLifecycleNoop($store->reconcile($modules, Version::VERSION)['defects']['effective_state'] === 'enabled',
    'корректная композиция неожиданно отключена');
checkLifecycleNoop($pdo->readCount - $initialReads === 1,
    'неизменный состав должен проверяться одной выборкой БД');

$readsBeforeNext = $pdo->readCount;
$store->reconcile($modules, Version::VERSION);
checkLifecycleNoop($pdo->readCount - $readsBeforeNext === 1,
    'повторное согласование должно заново читать состояние, но только один раз');
checkLifecycleNoop($writes() === 0, 'повторная проверка неизменного модуля выполнила SQL UPDATE');

$pdo->exec("UPDATE module_lifecycle SET manifest_hash='старый_отпечаток'");
$pdo->exec('UPDATE lifecycle_writes SET changes=0');
$beforeChanged = $pdo->readCount;
$store->reconcile($modules, Version::VERSION);
checkLifecycleNoop($pdo->readCount - $beforeChanged === 2,
    'при изменённом манифесте необходимо перечитать подтверждённое состояние');
checkLifecycleNoop($writes() === 1, 'изменение контрольной суммы не привело к одной записи');
checkLifecycleNoop((string) $database->fetchValue('SELECT manifest_hash FROM module_lifecycle') === $manifest->integrityHash(),
    'новая контрольная сумма не сохранена');
$store->reconcile($modules, Version::VERSION);
checkLifecycleNoop($writes() === 1, 'проверка после исправления суммы повторно обновила строку');

$pdo->exec("UPDATE module_lifecycle SET installed_version='0.0.1'");
$pdo->exec('UPDATE lifecycle_writes SET changes=0');
$store->reconcile($modules, Version::VERSION);
checkLifecycleNoop($writes() === 1, 'изменение установленной версии не отражено');
checkLifecycleNoop((string) $database->fetchValue('SELECT installed_version FROM module_lifecycle') === $manifest->version(),
    'версия модуля не восстановлена');

$pdo->exec("UPDATE module_lifecycle SET configured_state='disabled',last_error='Прошлая ошибка'");
$pdo->exec('UPDATE lifecycle_writes SET changes=0');
$store->reconcile($modules, Version::VERSION);
checkLifecycleNoop($writes() === 1, 'изменение доступности и ошибки требует ровно одну запись');
$row = $database->fetchOne('SELECT effective_state,last_error FROM module_lifecycle');
checkLifecycleNoop($row['effective_state'] === 'disabled' && $row['last_error'] === null,
    'согласование не обновило доступность или устаревшую ошибку');
$store->reconcile($modules, Version::VERSION);
checkLifecycleNoop($writes() === 1, 'после отключения модуль повторно записывается без изменений');

// Между SELECT и INSERT другой запрос зарегистрировал тот же модуль.
$pdo->exec('DELETE FROM module_lifecycle');
$pdo->exec('UPDATE lifecycle_writes SET changes=0');
$pdo->concurrentInsert = [
    ':module_id' => 'defects',
    ':installed_version' => $manifest->version(),
    ':manifest_hash' => $manifest->integrityHash(),
    ':configured_state' => 'disabled',
    ':effective_state' => 'disabled',
];
$pdo->insertErrorInfo = ['23000', 1062, 'duplicate'];
$registered = $store->reconcile($modules, Version::VERSION)['defects'];
checkLifecycleNoop($registered['configured_state'] === 'disabled' && $registered['effective_state'] === 'disabled',
    'конкурентная регистрация перезаписала состояние модуля');
checkLifecycleNoop((int) $database->fetchValue('SELECT COUNT(*) FROM module_lifecycle') === 1,
    'конкурентная регистрация создала лишнюю строку');
checkLifecycleNoop($writes() === 0, 'конкурентная регистрация изменила уже согласованную строку');

// Дублирование без подтверждённой строки и другие нарушения целостности не скрываются.
foreach ([1062, 1452] as $driverCode) {
    $pdo->exec('DELETE FROM module_lifecycle');
    $pdo->insertErrorInfo = ['23000', $driverCode, 'failure'];
    $caught = false;
    try {
        $store->reconcile($modules, Version::VERSION);
    } catch (PDOException $error) {
        $caught = ($error->errorInfo[1] ?? null) === $driverCode;
    }
    checkLifecycleNoop($caught, 'неподтверждённое нарушение целостности было подавлено');
}
$store->reconcile($modules, Version::VERSION);
checkLifecycleNoop((int) $database->fetchValue('SELECT COUNT(*) FROM module_lifecycle') === 1,
    'обычная регистрация нового модуля перестала работать');

echo 'Согласование модулей: отсутствие лишних UPDATE и сохранение изменений проверены' . PHP_EOL;
