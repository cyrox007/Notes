<?php

declare(strict_types=1);

// Команды предназначены исключительно для одноразовой базы штатной матрицы.
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true') {
    exit(2);
}
$root = dirname(__DIR__, 2);
require_once $root . '/tests/support/ci_license_fixture.php';
require_once $root . '/core/PrefixPDO.php';
$config = workspaceCiLicenseEnvironment($root);
if ($config['DBHOST'] !== '127.0.0.1' || $config['DBNAME'] !== 'ajax_browser_lifecycle'
    || $config['DBPORT'] !== '3306' || !in_array((string) getenv('DBPREFIX'), ['', 'test_'], true)) {
    throw new RuntimeException('Проверка меню допускается только на одноразовой базе CI');
}
$pdo = new \Core\PrefixPDO(
    'mysql:host=127.0.0.1;port=3306;dbname=ajax_browser_lifecycle;charset=utf8mb4',
    $config['DBUSER'],
    $config['DBPASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$command = $argv[1] ?? '';
$user = 's08-menu-ci';
$role = 's08_menu_ci';
$roleId = static fn (): int => (int) $pdo->query("SELECT id FROM roles WHERE code='s08_menu_ci'")->fetchColumn();
$modules = ['boards', 'auto'];
$states = static fn (): array => $pdo->query(
    "SELECT module_id, configured_state FROM module_lifecycle WHERE module_id IN ('boards','auto')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$activate = static function (array $states) use ($pdo): void {
    $stmt = $pdo->prepare('UPDATE module_lifecycle SET configured_state=? WHERE module_id=?');
    foreach ($states as $module => $state) {
        $stmt->execute([$state, $module]);
    }
};
$setGrants = static function (bool $grant) use ($pdo, $roleId, $root): void {
    $id = $roleId();
    if ($id < 1) {
        throw new RuntimeException('Нет изолированной роли проверки меню');
    }
    define('SITEPATH', $root);
    require_once $root . '/core/RuntimeAutoloader.php';
    \Core\RuntimeAutoloader::register($root);
    $read = new \App\Services\PermissionService(\Core\DatabaseManager::forConnection($pdo));
    $userId = (int) $pdo->query("SELECT id FROM users WHERE username='s08-menu-ci'")->fetchColumn();
    $codes = ['boards.use','auto.use'];
    $roles = $read->roleCodesForUser($userId);
    if ($roles !== ['s08_menu_ci']) {
        throw new RuntimeException('У проверочной учётной записи есть посторонняя роль');
    }
    $permissionIds = $pdo->query(
        "SELECT code,id FROM permissions WHERE code IN ('boards.use','auto.use')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    if (count($permissionIds) !== 2) {
        throw new RuntimeException('Нет обеих штатных регистраций разрешений');
    }
    $pdo->beginTransaction();
    $change = $pdo->prepare($grant
        ? 'INSERT INTO role_permissions(role_id,permission_id) VALUES (?,?)'
        : 'DELETE FROM role_permissions WHERE role_id=? AND permission_id=?');
    foreach ($codes as $code) {
        $change->execute([$id, $permissionIds[$code]]);
        if ($change->rowCount() !== 1) {
            throw new RuntimeException('Не изменилось разрешение для роли стенда: ' . $code);
        }
    }
    $pdo->commit();
    $current = $read->permissionsForUser($userId);
    foreach ($codes as $code) {
        if (in_array($code, $current, true) !== $grant || $read->hasPermission($userId, $code) !== $grant) {
            throw new RuntimeException('Серверный RBAC не подтвердил разрешение для роли стенда: ' . $code);
        }
    }
    echo json_encode(['role' => 's08_menu_ci', 'boards' => $grant, 'auto' => $grant], JSON_THROW_ON_ERROR);

};
$pairPath = workspaceCiMobileLicensePairPath($config);
$refreshLicense = static function (bool $enabled) use ($pdo, $root, $pairPath): void {
    // Оба токена подписаны заранее одним ключом. Меняется только лицензионное
    // значение той же установки, без правок trust registry и обхода проверки.
    if (!is_file($pairPath) || is_link($pairPath) || (fileperms($pairPath) & 0777) !== 0600) {
        throw new RuntimeException('Нет закрытой пары временных лицензий CI');
    }
    require_once $root . '/app/services/LicenseVerifier.php';
    $tokens = json_decode((string) file_get_contents($pairPath), true, 8, JSON_THROW_ON_ERROR);
    $token = $tokens[$enabled ? 'full' : 'restricted'] ?? null;
    if (!is_string($token)) {
        throw new RuntimeException('Нет выбранной временной лицензии CI');
    }
    $installationId = (string) $pdo->query("SELECT setting_value FROM system_settings
        WHERE setting_key='installation_id'")->fetchColumn();
    $verifier = new \App\Services\LicenseVerifier();
    $result = $verifier->verify($token, $installationId);
    $features = $result['payload']['features'] ?? [];
    if (empty($result['valid']) || array_diff(['workspace.notes', 'workspace.tasks'], $features)) {
        throw new RuntimeException('Тестовая лицензия недействительна или скрывает несвязанные модули');
    }
    foreach (['workspace.boards', 'workspace.auto'] as $feature) {
        if (in_array($feature, $features, true) !== $enabled) {
            throw new RuntimeException('Неверный набор возможностей тестовой лицензии');
        }
    }
    $pdo->prepare("UPDATE system_settings SET setting_value=? WHERE setting_key='workspace_license_token'")
        ->execute([$token]);
    $saved = (string) $pdo->query("SELECT setting_value FROM system_settings
        WHERE setting_key='workspace_license_token'")->fetchColumn();
    if ($saved !== $token) {
        throw new RuntimeException('Тестовая лицензия не сохранена в ожидаемом пространстве БД');
    }
    echo json_encode(['licenseValid' => true, 'notes' => true, 'tasks' => true,
                      'boards' => $enabled, 'auto' => $enabled], JSON_THROW_ON_ERROR);
};

if ($command === 'setup') {
    $original = $states();
    if (count($original) !== 2 || $roleId() > 0) {
        throw new RuntimeException('Не готова изолированная конфигурация Досок и Авто');
    }
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO roles(code,name,is_system) VALUES (?, 'Проверка меню С08', 0)")->execute([$role]);
    $id = (int) $pdo->lastInsertId();
    $seed = $pdo->prepare(
        "INSERT INTO users(uid,username,email,password_hash,firstname,lastname,role,is_active,created_at,updated_at)
         SELECT ?, ?, ?, password_hash, 'Тест', 'С08', 888, 1, NOW(), NOW()
         FROM users WHERE username='admin-lifecycle-user'"
    );
    $seed->execute([workspaceCiLicenseUuid(), $user, $user . '@example.test']);
    if ($seed->rowCount() !== 1) {
        throw new RuntimeException('Нет тестовой учётной записи');
    }
    $userId = (int) $pdo->lastInsertId();
    // AFTER INSERT users_after_insert_rbac_bridge назначает базовую роль user.
    // Убираем только её связь с нашей одноразовой учётной записью, не саму роль
    // и не её разрешения. Иначе базовые grants продолжают разрешать оба модуля.
    $removeDefault = $pdo->prepare(
        "DELETE FROM user_roles WHERE user_id=? AND role_id=(SELECT id FROM roles WHERE code='user')"
    );
    $removeDefault->execute([$userId]);
    if ($removeDefault->rowCount() !== 1) {
        throw new RuntimeException('Стенд не назначил ожидаемую базовую роль проверочному пользователю');
    }
    $pdo->prepare('INSERT INTO user_roles(user_id,role_id) VALUES (?,?)')->execute([$userId, $id]);
    $assigned = $pdo->prepare('SELECT role_id FROM user_roles WHERE user_id=? ORDER BY role_id');
    $assigned->execute([$userId]);
    if (array_map('intval', $assigned->fetchAll(PDO::FETCH_COLUMN)) !== [$id]) {
        throw new RuntimeException('Проверочному пользователю должна принадлежать только изолированная роль');
    }
    $grant = $pdo->prepare(
        "INSERT INTO role_permissions(role_id,permission_id)
         SELECT ?, id FROM permissions WHERE code IN ('notes.use','tasks.use','boards.use','auto.use')"
    );
    $grant->execute([$id]);
    if ($grant->rowCount() !== 4) {
        throw new RuntimeException('В стенде не зарегистрированы четыре штатных разрешения');
    }
    $activate(array_fill_keys($modules, 'enabled'));
    $pdo->commit();
    echo json_encode($original, JSON_THROW_ON_ERROR);
    exit;
}

match ($command) {
    'license-revoke' => $refreshLicense(false),
    'license-restore' => $refreshLicense(true),
    'modules-disable' => $activate(array_fill_keys($modules, 'disabled')),
    'modules-enable' => $activate(array_fill_keys($modules, 'enabled')),
    'acl-revoke' => $setGrants(false),
    'acl-restore' => $setGrants(true),
    'cleanup' => (static function () use ($pdo, $user, $role, $roleId, $modules, $activate, $pairPath): void {
        $original = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($original) || array_diff(array_keys($original), $modules)
            || count($original) !== 2 || array_diff($original, ['enabled', 'disabled'])) {
            throw new RuntimeException('Некорректный снимок состояния тестовых модулей');
        }
        $pdo->beginTransaction();
        $activate($original);
        $pdo->prepare("DELETE FROM user_roles WHERE role_id=?")->execute([$roleId()]);
        $pdo->prepare("DELETE FROM role_permissions WHERE role_id=?")->execute([$roleId()]);
        $pdo->prepare("DELETE FROM users WHERE username=?")->execute([$user]);
        $pdo->prepare("DELETE FROM roles WHERE code=?")->execute([$role]);
        $pdo->commit();
        if (is_file($pairPath) && !unlink($pairPath)) {
            throw new RuntimeException('Не удалось удалить временные лицензии CI');
        }
    })(),
    default => throw new RuntimeException('Неизвестный шаг проверки меню'),
};
