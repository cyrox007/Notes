<?php

declare(strict_types=1);

// Изолированная проверка общего файлового пространства на MySQL 8.4.
$root = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'Core\\')) {
        return;
    }
    $path = $root . '/core/' . substr($class, 5) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});
require_once $root . '/modules/files/services/FileSpaceStorageGuard.php';
require_once $root . '/modules/files/services/FileSpaceAccessService.php';
require_once $root . '/modules/files/services/FileSpaceFolderService.php';

use App\Services\Files\FileSpaceAccessService;
use App\Services\Files\FileSpaceFolderService;
use Core\DatabaseOwnership;
use Core\InstallerDatabaseService;

function filespaceCheck(bool $valid, string $message): void
{
    if ($valid) {
        return;
    }
    fwrite(STDERR, 'Ошибка проверки Filespaces 1.2: ' . $message . PHP_EOL);
    exit(1);
}

$database = (string) getenv('FILESPACES_DBNAME');
filespaceCheck(preg_match('/^fsp_[a-z0-9_]+$/D', $database) === 1,
    'запускать только в изолированной FILESPACES_DBNAME');
$host = (string) (getenv('DBHOST') ?: '127.0.0.1');
$port = (int) (getenv('DBPORT') ?: 3306);
$user = (string) (getenv('DBUSER') ?: 'root');
$password = (string) (getenv('DBPASS') ?: '');
putenv('DBNAME=' . $database);

$ownership = DatabaseOwnership::fromPackageRoot($root);
foreach (['file_spaces','file_space_nodes','file_space_acl','file_space_events'] as $table) {
    filespaceCheck(in_array($table, $ownership->tables(), true), 'не зарегистрирована таблица ' . $table);
}
filespaceCheck(in_array('database/migrations/20261018_file_spaces_foundation.sql',
    $ownership->migrationFiles(), true), 'не зарегистрирована миграция Filespaces');

$schemas = array_map(static fn (string $path): string => $root . '/' . $path, $ownership->schemaFiles());
$installer = new InstallerDatabaseService();
$installer->importSchemas($host, $port, $database, $user, $password, $schemas);
$pdo = $installer->connect($host, $port, $database, $user, $password);

// Менеджер с переданным PDO не распоряжается жизненным циклом этого соединения.
$borrowed = \Core\DatabaseManager::forConnection($pdo);
$pdo->beginTransaction();
$borrowed->releaseIdleConnection();
filespaceCheck($borrowed->getPdo() === $pdo,
    'освобождение простоя не отключает переданное соединение');
$borrowed->close();
filespaceCheck($pdo->inTransaction(),
    'закрытие менеджера не откатывает чужую транзакцию');
$pdo->rollBack();

$borrowed = \Core\DatabaseManager::forConnection($pdo);
$borrowed->beginTransaction();
unset($borrowed);
filespaceCheck($pdo->inTransaction(),
    'уничтожение менеджера не откатывает общую транзакцию сервиса');
$pdo->rollBack();
foreach (['fsp-admin','fsp-member','fsp-reader'] as $name) {
    $installer->createAdminUser(
        $pdo, $name, $name . '@example.test', 'filespaces-test-password', 'Test', 'Files'
    );
}
$getId = $pdo->prepare('SELECT id FROM users WHERE username=:username');
$ids = [];
foreach (['fsp-admin','fsp-member','fsp-reader'] as $name) {
    $getId->execute([':username' => $name]);
    $ids[$name] = (int) $getId->fetchColumn();
}
$admin = $ids['fsp-admin'];
$member = $ids['fsp-member'];
$reader = $ids['fsp-reader'];
$regularRole = (int) $pdo->query("SELECT id FROM roles WHERE code='user'")->fetchColumn();
filespaceCheck($regularRole > 0, 'не найдена штатная роль пользователя');

foreach ([$member,$reader] as $id) {
    $pdo->prepare('UPDATE users SET role=888 WHERE id=:id')->execute([':id' => $id]);
    $pdo->prepare('DELETE FROM user_roles WHERE user_id=:id')->execute([':id' => $id]);
    $pdo->prepare('INSERT INTO user_roles (user_id,role_id) VALUES (:id,:role)')
        ->execute([':id' => $id, ':role' => $regularRole]);
}

$db = \Core\DatabaseManager::forConnection($pdo);
filespaceCheck($db->getPdo() === $pdo,
    'менеджер ядра не создаёт второе соединение для тестовой транзакции');
$statement = $db->prepare('SELECT id FROM file_spaces WHERE uid=:uid');
$statement->execute([':uid' => 'global']);
filespaceCheck((int) $statement->fetchColumn() > 0,
    'подготовленные выражения ядра сохраняют префиксы таблиц');
$access = new FileSpaceAccessService($db);
$folders = new FileSpaceFolderService($db, $access);
$space = $access->space();
filespaceCheck($space['uid'] === 'global' && $space['owner_user_id'] === null,
    'общие файлы не должны принадлежать администратору');
filespaceCheck(!$access->decision($member, 'global', null, 'view')['allowed'],
    'до выдачи прав глобальный корень закрыт');
filespaceCheck($access->decision($admin, 'global', null, 'manage_acl')['allowed'],
    'администратор сохраняет восстановительный доступ');

// Старое числовое значение не является назначенной ролью. Проверяем
// тот же экземпляр сервиса до выдачи, после выдачи и после отзыва прав.
$pdo->beginTransaction();
try {
    $pdo->prepare('UPDATE users SET role=111 WHERE id=:id')->execute([':id' => $reader]);
    filespaceCheck(!$access->actor($reader)['is_admin']
        && !$access->decision($reader, 'global', null, 'manage_acl')['allowed'],
        'историческая роль 111 без назначения не даёт управление общими файлами');
    $adminRole = (int) $pdo->query("SELECT id FROM roles WHERE code='admin'")->fetchColumn();
    filespaceCheck($adminRole > 0, 'найдена системная роль администратора');
    $pdo->prepare('INSERT INTO user_roles (user_id,role_id) VALUES (:id,:role)')
        ->execute([':id' => $reader, ':role' => $adminRole]);
    filespaceCheck($access->actor($reader)['is_admin']
        && $access->decision($reader, 'global', null, 'manage_acl')['allowed'],
        'действующее назначение роли даёт восстановительный доступ');
    $pdo->prepare('DELETE FROM user_roles WHERE user_id=:id AND role_id=:role')
        ->execute([':id' => $reader, ':role' => $adminRole]);
    filespaceCheck(!$access->actor($reader)['is_admin']
        && !$access->decision($reader, 'global', null, 'manage_acl')['allowed']
        && (int) $pdo->query('SELECT role FROM users WHERE id=' . $reader)->fetchColumn() === 111,
        'отзыв роли действует немедленно, несмотря на старое числовое поле');
} finally {
    $pdo->rollBack();
}


$grant = static function (?int $folderId, string $subject, int $subjectId,
    string $permission, string $effect, int $version, string $commandId,
    ?bool $inherit = null) use ($folders, $admin): array {
    return $folders->setRule(
        $admin, $folderId, $subject, $subjectId, $permission,
        $effect, $version, $commandId, $inherit
    );
};
$viewGrant = $grant(null, 'everyone', 0, 'view', 'allow', 1, 'fsp-view-all-001');
filespaceCheck($viewGrant['version'] === 2, 'версия корня должна увеличиться');
$listGrant = $grant(null, 'everyone', 0, 'list', 'allow', 2, 'fsp-list-all-001');
filespaceCheck($listGrant['version'] === 3, 'право просмотра списка настроено');
filespaceCheck($access->decision($member, 'global', null, 'view')['allowed'],
    'пользователь получил просмотр пространства');
$rootRights = $access->decisions($member, 'global', null, ['view', 'list', 'create_folder']);
filespaceCheck($rootRights['view']['allowed'] && $rootRights['list']['allowed']
    && !$rootRights['create_folder']['allowed'],
    'пакетная проверка сохраняет независимость прав на чтение и запись');
filespaceCheck(!$access->decision($member, 'global', null, 'create_folder')['allowed'],
    'просмотр не означает право создания');

$roleGrant = $grant(null, 'role', $regularRole, 'create_folder', 'allow', 3, 'fsp-folder-role-001');
filespaceCheck($roleGrant['version'] === 4, 'ролевая политика изменила версию');
filespaceCheck($access->decision($member, 'global', null, 'create_folder')['allowed'],
    'роль пользователя разрешает создание папок');
filespaceCheck($access->decisions($member, 'global', null, ['view', 'create_folder'])
    ['create_folder']['allowed'],
    'после выдачи ACL пакетная проверка видит новые права без устаревшего кеша');

$created = $folders->createFolder($member, null, 'Проект', 4, 'fsp-create-folder-001');
$folderId = (int) ($created['folder_id'] ?? 0);
filespaceCheck($folderId > 0 && $created['version'] === 5,
    'папка создана в общем пространстве');
$replay = $folders->createFolder($member, null, 'Проект', 4, 'fsp-create-folder-001');
filespaceCheck($replay['replayed'] === true && $replay['folder_id'] === $folderId,
    'повтор не создаёт дублирующую папку');
$conflict = $folders->createFolder($member, null, 'Вторая папка', 4, 'fsp-create-folder-002');
filespaceCheck($conflict['error'] === 'version_conflict' && $conflict['current_version'] === 5,
    'устаревшая вкладка получает 409 без создания');
filespaceCheck(count($folders->browse($reader)['items']) === 1,
    'читатель видит доступную папку');

$local = $grant($folderId, 'user', $member, 'view', 'allow', 1, 'fsp-local-view-001', false);
filespaceCheck($local['version'] === 2, 'папка получила собственные правила');
filespaceCheck($access->decision($member, 'global', $folderId, 'view')['allowed'],
    'конкретный пользователь видит закрытую папку');
filespaceCheck(!$access->decision($reader, 'global', $folderId, 'view')['allowed'],
    'остальные не видят закрытую папку');
filespaceCheck(count($folders->browse($reader)['items']) === 0,
    'закрытая папка не появляется в списке');

$deny = $grant($folderId, 'everyone', 0, 'view', 'deny', 2, 'fsp-deny-view-001');
filespaceCheck(!$access->decision($member, 'global', $folderId, 'view')['allowed'],
    'явный запрет сильнее разрешения конкретному пользователю');
$deniedRights = $access->decisions(
    $member, 'global', $folderId, ['view', 'rename_own', 'download']
);
filespaceCheck(!$deniedRights['view']['allowed']
    && $deniedRights['view']['source'] === 'node:' . $folderId,
    'пакетная проверка соблюдает явный запрет на уровне объекта');
$denied = false;
try {
    $folders->browse($member, $folderId);
} catch (\DomainException $error) {
    $denied = $error->getCode() === 404;
}
filespaceCheck($denied, 'нельзя открыть запрещённую папку по прямому URL');

$allowAgain = $grant($folderId, 'everyone', 0, 'view', 'remove', 3, 'fsp-remove-deny-001');
filespaceCheck($allowAgain['version'] === 4, 'запрет удалён');
filespaceCheck($access->decisions($member, 'global', $folderId, ['view'])
    ['view']['allowed'],
    'снятие запрета ACL сразу влияет на следующий пакетный запрос');
$author = $grant($folderId, 'author', 0, 'rename_own', 'allow', 4, 'fsp-author-001');
filespaceCheck($access->decision($member, 'global', $folderId, 'rename_own')['allowed'],
    'автору доступно право управления своим объектом');
filespaceCheck(!$access->decision($reader, 'global', $folderId, 'rename_own')['allowed'],
    'чужие объекты нельзя изменять по правам автора');

$unchanged = $pdo->query('SELECT COUNT(*) FROM user_files')->fetchColumn();
filespaceCheck((int) $unchanged === 0, 'личные файлы не должны создаваться миграцией Filespaces');
$events = (int) $pdo->query('SELECT COUNT(*) FROM file_space_events')->fetchColumn();
filespaceCheck($events >= 7, 'значимые операции записаны в журнал');

// Существующий контракт использует одноразовую БД. Проверяем публичную
// ссылку на вложенную папку без записи файлов и без сохранения фикстур.
require_once $root . '/app/services/PermissionService.php';
require_once $root . '/modules/files/services/FileShareService.php';
$pdo->beginTransaction();
try {
    $insert = $pdo->prepare("INSERT INTO user_files (uid,user_id,parent_id,name,type,is_deleted) VALUES (?,?,?,?,'folder',0)");
    $insert->execute(['share-parent-fixture',$reader,null,'Родитель']);
    $parent = (int) $pdo->lastInsertId();
    $insert->execute(['share-child-fixture',$reader,$parent,'Вложенная папка']);
    $child = (int) $pdo->lastInsertId();
    $token = str_repeat('a',64);
    $pdo->prepare('INSERT INTO file_shares (file_id,owner_user_id,share_token,is_active) VALUES (?,?,?,1)')
        ->execute([$child,$reader,$token]);
    $shares = new \App\Services\FileShareService($db);
    $deniedShare = static function () use ($shares,$token): bool {
        try {
            $shares->resolveRoot($token);
        } catch (\DomainException $error) {
            return $error->getCode() === 404;
        }
        return false;
    };
    filespaceCheck((int) $shares->resolveRoot($token)['id'] === $child, 'действующая ссылка открывается');
    $pdo->prepare("UPDATE users SET account_status='blocked' WHERE id=?")->execute([$reader]);
    filespaceCheck($deniedShare(), 'блокировка владельца закрывает ранее выданную ссылку');
    $pdo->prepare("UPDATE users SET account_status='active' WHERE id=?")->execute([$reader]);
    $pdo->prepare('DELETE FROM user_roles WHERE user_id=?')->execute([$reader]);
    filespaceCheck($deniedShare(), 'отзыв права модуля закрывает ранее выданную ссылку');
    $pdo->prepare('INSERT INTO user_roles (user_id,role_id) VALUES (?,?)')->execute([$reader,$regularRole]);
    $pdo->prepare('UPDATE user_files SET is_deleted=1 WHERE id=?')->execute([$parent]);
    filespaceCheck($deniedShare(), 'удалённый предок закрывает прямую ссылку');
    $pdo->prepare('UPDATE user_files SET is_deleted=0 WHERE id=?')->execute([$parent]);
    $pdo->prepare('UPDATE file_shares SET owner_user_id=? WHERE share_token=?')->execute([$member,$token]);
    filespaceCheck($deniedShare(), 'несовпадение владельца ссылки и объекта запрещено');
    $pdo->prepare('UPDATE file_shares SET owner_user_id=?,is_active=0 WHERE share_token=?')->execute([$reader,$token]);
    filespaceCheck($deniedShare(), 'отозванная ссылка недоступна');
} finally {
    $pdo->rollBack();
}

require __DIR__ . '/filespaces_transfers_12_scenarios.php';
require __DIR__ . '/filespaces_operations_12_scenarios.php';
require __DIR__ . '/filespaces_admin_12_scenarios.php';
require __DIR__ . '/filespaces_purge_12_scenarios.php';
require __DIR__ . '/filespaces_pagination_12_scenarios.php';
require __DIR__ . '/filespaces_bulk_load_12_scenarios.php';
require __DIR__ . '/filespaces_security_12_scenarios.php';
require __DIR__ . '/filespaces_concurrency_12_scenarios.php';

echo "Контракт файловых пространств Files 1.2 выполнен\n";
