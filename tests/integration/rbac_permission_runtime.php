<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/Config.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/app/services/PermissionService.php';

use App\Services\PermissionService;
use Core\DatabaseManager;

function failRbac(string $message): never
{
    fwrite(STDERR, "RBAC runtime contract failed: {$message}\n");
    exit(1);
}

if (in_array('--isolated', $argv ?? [], true)) {
    require_once $root . '/app/services/RolePolicyService.php';
    $pdo = PDO::connect('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db = DatabaseManager::forConnection($pdo);
    $pdo->exec("CREATE TABLE users(id INTEGER,is_active INTEGER,account_status TEXT);
        CREATE TABLE roles(id INTEGER,code TEXT);
        CREATE TABLE permissions(id INTEGER,code TEXT);
        CREATE TABLE user_roles(user_id INTEGER,role_id INTEGER);
        CREATE TABLE role_permissions(role_id INTEGER,permission_id INTEGER);
        CREATE TABLE role_module_policies(role_id INTEGER,module_id TEXT,policy_key TEXT,value_type TEXT,value_json TEXT);
        INSERT INTO users VALUES(1,1,'active');
        INSERT INTO roles VALUES(1,'user'),(2,'superadmin');
        INSERT INTO permissions VALUES(1,'files.use'),(2,'admin.access');
        INSERT INTO user_roles VALUES(1,1);
        INSERT INTO role_permissions VALUES(1,1);
        INSERT INTO role_module_policies VALUES(1,'files','can_create_folders','bool','false')");
    $permissions = new PermissionService($db);
    $policies = new \App\Services\RolePolicyService($db,$permissions);
    if (!$permissions->hasPermission(1,'files.use') || $permissions->permissionsForUser(1)!==['files.use']
        || $policies->effectiveValue(1,'files','can_create_folders')!==false) failRbac('исходные разрешения');
    $pdo->exec("UPDATE role_module_policies SET value_json='true'; DELETE FROM role_permissions");
    if ($permissions->hasPermission(1,'files.use') || $permissions->permissionsForUser(1)!==[]
        || $policies->effectiveValue(1,'files','can_create_folders')!==true) failRbac('отзыв права или изменение политики не учтено');
    $pdo->exec('UPDATE user_roles SET role_id=2');
    if (!$permissions->hasPermission(1,'admin.access') || $permissions->hasPermission(1,'admin.unknown')
        || $permissions->roleCodesForUser(1)!==['superadmin']) failRbac('новая роль не учтена');
    $pdo->exec("UPDATE users SET account_status='blocked'");
    if ($permissions->hasPermission(1,'admin.access') || $permissions->permissionsForUser(1)!==[]) failRbac('блокировка не учтена');
    $pdo->exec("UPDATE users SET account_status='active',is_active=0");
    if ($permissions->hasPermission(1,'admin.access') || $permissions->permissionsForUser(1)!==[]) failRbac('деактивация не учтена');
    $pdo->exec('UPDATE users SET is_active=1; DELETE FROM user_roles');
    if ($permissions->hasPermission(1,'admin.access') || $permissions->roleCodesForUser(1)!==[]) failRbac('снятие роли не учтено');
    echo "Актуальность RBAC и политик на неизменных экземплярах сервисов: OK\n";
    exit;
}

$db = DatabaseManager::getInstance();
$permissions = new PermissionService($db);

/** @return int */
function userId(DatabaseManager $db, string $username): int
{
    $value = $db->fetchValue('SELECT id FROM users WHERE username = :username LIMIT 1', [':username' => $username]);
    if ($value === null) {
        failRbac("missing fixture user {$username}");
    }
    return (int) $value;
}

$regular = userId($db, 'rbac_user');
$admin = userId($db, 'rbac_admin');
$superadmin = userId($db, 'rbac_superadmin');
$blocked = userId($db, 'rbac_blocked');
$inactive = userId($db, 'rbac_inactive');

if (!$permissions->hasPermission($regular, 'notes.use')) {
    failRbac('regular user must have notes.use');
}
if ($permissions->hasPermission($regular, 'admin.access')) {
    failRbac('regular user must not have admin.access');
}
if (!$permissions->hasPermission($admin, 'admin.access')) {
    failRbac('admin must have admin.access');
}
if (!$permissions->hasPermission($admin, 'admin.users.manage')) {
    failRbac('admin must have admin.users.manage');
}
if ($permissions->hasPermission($admin, 'admin.roles.manage')) {
    failRbac('admin.roles.manage must remain superadmin-only');
}
if (!$permissions->hasPermission($superadmin, 'admin.roles.manage')) {
    failRbac('superadmin must have admin.roles.manage');
}
if ($permissions->hasPermission($superadmin, 'admin.typo-does-not-exist')) {
    failRbac('unknown permission must fail closed even for superadmin');
}
if ($permissions->hasPermission($blocked, 'notes.use')) {
    failRbac('blocked account must have no effective permission');
}
if ($permissions->hasPermission($inactive, 'notes.use')) {
    failRbac('inactive account must have no effective permission');
}

$regularRoles = $permissions->roleCodesForUser($regular);
if ($regularRoles !== ['user']) {
    failRbac('regular fixture must resolve exactly the user role');
}

$adminPermissions = $permissions->permissionsForUser($admin);
foreach (['admin.access', 'admin.settings.manage', 'admin.users.manage', 'files.use', 'messenger.use', 'notes.use', 'profile.use', 'tasks.use'] as $required) {
    if (!in_array($required, $adminPermissions, true)) {
        failRbac("admin permission set is missing {$required}");
    }
}
if (in_array('admin.roles.manage', $adminPermissions, true)) {
    failRbac('admin permission list must not expose superadmin-only role management');
}

echo "RBAC permission runtime contract OK\n";
