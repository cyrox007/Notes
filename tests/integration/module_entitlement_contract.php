<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);

function moduleEntitlementAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$message}\n");
        exit(1);
    }
}

require_once $root . '/core/ModuleManifest.php';

foreach (['admin', 'auto', 'boards', 'calendar', 'defects', 'files', 'messenger', 'notes', 'profile', 'tasks'] as $moduleId) {
    $manifest = \Core\ModuleManifest::fromFile(
        $root . '/modules/' . $moduleId . '/module.json',
        $moduleId
    );
    moduleEntitlementAssert(
        $manifest->licenseFeature() === 'workspace.' . $moduleId,
        "{$moduleId} использует неожиданный идентификатор лицензионной возможности"
    );
}

$admin = \Core\ModuleManifest::fromFile($root . '/modules/admin/module.json', 'admin');
moduleEntitlementAssert($admin->required(), 'Admin должен быть обязательным системным модулем');

$entitlement = (string) file_get_contents($root . '/app/services/LicenseModuleEntitlementService.php');
moduleEntitlementAssert(
    str_contains($entitlement, "empty(\$status['valid'])"),
    'разрешение модуля не требует действующей лицензии'
);
moduleEntitlementAssert(
    str_contains($entitlement, "in_array(\$feature, \$features, true)"),
    'разрешение модуля не требует явного feature в лицензии'
);
moduleEntitlementAssert(
    !str_contains($entitlement, '$features === [] ? true'),
    'пустой список features не должен означать полный доступ'
);

$core = (string) file_get_contents($root . '/core.php');
moduleEntitlementAssert(
    str_contains($core, 'new \\App\\Services\\LicenseModuleEntitlementService()'),
    'production runtime не подключает лицензионный фильтр модулей'
);

$lifecycle = (string) file_get_contents($root . '/core/ModuleLifecycleStore.php');
moduleEntitlementAssert(
    str_contains($lifecycle, "'unlicensed'"),
    'lifecycle не имеет отдельного состояния отсутствия разрешения лицензии'
);
moduleEntitlementAssert(
    str_contains($lifecycle, '$manifest->required() && in_array($targetState, [\'disabled\', \'uninstalled\'], true)'),
    'lifecycle не защищает обязательный системный модуль от отключения'
);

$router = (string) file_get_contents($root . '/core/routerConfig.php');
moduleEntitlementAssert(
    str_contains($router, "'/license'") && str_contains($router, "'system_license'"),
    'core-маршрут восстановления лицензии должен работать независимо от Admin'
);

$adminProvider = (string) file_get_contents($root . '/modules/admin/AdminRuntimeProvider.php');
moduleEntitlementAssert(
    str_contains($adminProvider, "->add('GET', '/modules'"),
    'Admin не предоставляет страницу управления модулями'
);
moduleEntitlementAssert(
    str_contains($adminProvider, "->add('POST', '/modules/state'"),
    'Admin не предоставляет защищённое действие изменения состояния модуля'
);

fwrite(STDOUT, "[OK] лицензионные разрешения и управление модулями\n");


// Проверка целой цепочки меню на изолированной БД. Резолвер моделирует
// только решение лицензионной границы; реальный runtime и RBAC не подменены.
require_once $root . '/core/RuntimeAutoloader.php';
\Core\RuntimeAutoloader::register($root);

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('DATABASE', static fn (): string => 'main', 0);
$pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
$pdo->exec("CREATE TABLE information_schema.COLUMNS
    (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT, COLUMN_TYPE TEXT)");
$pdo->exec("INSERT INTO information_schema.COLUMNS
    VALUES ('main', 'module_lifecycle', 'effective_state', '''unlicensed''')");
$pdo->exec('CREATE TABLE module_lifecycle (
    module_id TEXT PRIMARY KEY, installed_version TEXT, manifest_hash TEXT,
    configured_state TEXT NOT NULL, effective_state TEXT NOT NULL,
    last_error TEXT, discovered_at TEXT DEFAULT CURRENT_TIMESTAMP,
    state_changed_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER, account_status TEXT)');
$pdo->exec('CREATE TABLE permissions (id INTEGER PRIMARY KEY, code TEXT)');
$pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, code TEXT)');
$pdo->exec('CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER)');
$pdo->exec('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER)');
$pdo->exec("INSERT INTO users VALUES (1, 1, 'active'), (2, 0, 'disabled')");
$pdo->exec("INSERT INTO permissions VALUES (1, 'boards.use'), (2, 'auto.use')");
$pdo->exec("INSERT INTO roles VALUES (1, 'fixture_user')");
$pdo->exec('INSERT INTO user_roles VALUES (1, 1), (2, 1)');
$database = \Core\DatabaseManager::forConnection($pdo);
$databaseInstance = new ReflectionProperty(\Core\DatabaseManager::class, 'instance');
$databaseInstance->setValue(null, $database);
$routerInstance = new ReflectionProperty(\Core\Router::class, 'instance');
$accessMethod = new ReflectionMethod(\Core\Controller::class, 'resolveWorkspaceAccess');
$controller = new class extends \Core\Controller {
    // Здесь проверяем общий серверный расчёт меню, без HTTP-буфера и сессии PHP.
    public function __construct() {}
    public function __destruct() {}
};
$context = new \Core\ViewContext((new ReflectionClass(\Core\Request::class))->newInstanceWithoutConstructor());
$view = new \Core\NativeViewRenderer($root . '/app/views', $context);

$licenseBoundary = new class implements \Core\ModuleEntitlementResolver {
    /** @var list<string> */
    public array $features = [];

    public function decision(\Core\ModuleManifest $manifest): array
    {
        $feature = $manifest->licenseFeature();
        $entitled = in_array($feature, $this->features, true);
        return ['entitled' => $entitled, 'feature' => $feature, 'reason' => $entitled ? null : 'fixture missing feature'];
    }
};
$runMenu = static function (
    string $case,
    array $features,
    ?array $enabled,
    array $granted,
    array $expected,
    int $actor = 1,
) use ($root, $pdo, $database, $licenseBoundary, $routerInstance, $controller, $accessMethod, $view): void {
    $licenseBoundary->features = array_map(static fn (string $module): string => 'workspace.' . $module, $features);
    if ($enabled !== null) {
        $configure = $pdo->prepare('UPDATE module_lifecycle SET configured_state = ? WHERE module_id = ?');
        foreach (['boards', 'auto'] as $module) {
            $configure->execute([in_array($module, $enabled, true) ? 'enabled' : 'disabled', $module]);
        }
    }
    $pdo->exec('DELETE FROM role_permissions');
    $grant = $pdo->prepare('INSERT INTO role_permissions VALUES (1, ?)');
    foreach ($granted as $module) {
        $grant->execute([$module === 'boards' ? 1 : 2]);
    }

    $registry = \Core\ModuleRegistry::boot(
        $root . '/modules',
        \Core\Version::VERSION,
        new \Core\ModuleLifecycleStore($database, $licenseBoundary)
    );
    $runtime = \Core\ModuleRuntimeLoader::boot($registry, $registry->enabledComposition());
    $routerInstance->setValue(null, null);
    $router = \Core\Router::getInstance();
    $runtime->registerRoutes($router);
    $access = $accessMethod->invoke($controller, $actor);
    $sidebar = $view->partial('^shared/sidebar/index', ['workspaceAccess' => $access]);

    foreach (['boards' => 'boards', 'auto' => 'auto_vehicles_page'] as $key => $routeName) {
        $manifest = $registry->get($key);
        moduleEntitlementAssert($manifest->bundled() && !$manifest->defaultEnabled(), "{$key}: неверный состав установки");
        $licensed = in_array($key, $features, true);
        $configured = in_array($key, $enabled ?? [], true);
        $active = $licensed && $configured;
        $visible = in_array($key, $expected, true);
        moduleEntitlementAssert(
            $registry->effectiveState($key) === (!$licensed ? 'unlicensed' : ($configured ? 'enabled' : 'disabled')),
            "{$case}: неверное состояние {$key}"
        );
        moduleEntitlementAssert(
            $runtime->capabilities()->has('workspace.' . $key) === $active
            && ($router->getRoute($routeName) !== '') === $active,
            "{$case}: возможность и маршрут {$key} должны следовать состоянию runtime"
        );
        moduleEntitlementAssert(
            $access[$key] === $visible && substr_count($sidebar, 'data-nav-key="' . $key . '"') === (int) $visible,
            "{$case}: неверная видимость {$key} в общем меню"
        );
        if ($visible) {
            moduleEntitlementAssert(str_contains($sidebar, 'href="' . $router->getRoute($routeName) . '"'),
                "{$case}: включённый пункт {$key} не ведёт на зарегистрированный маршрут");
        }
    }
};

$both = ['boards', 'auto'];
$runMenu('установка: полный пакет, лицензия и права есть, модули ещё не включены', $both, null, $both, []);
$runMenu('оба модуля явно включены', $both, $both, $both, $both);
$runMenu('нет права на Авто', $both, $both, ['boards'], ['boards']);
$runMenu('нет права на Доски', $both, $both, ['auto'], ['auto']);
$runMenu('нет обоих прав', $both, $both, [], []);
$runMenu('право на оба модуля выдано, но аккаунт отключён', $both, $both, $both, [], 2);
$runMenu('Доски отключены настройкой', $both, ['auto'], $both, ['auto']);
$runMenu('Авто отключено настройкой', $both, ['boards'], $both, ['boards']);
$runMenu('Доски исключены из лицензии', ['auto'], $both, $both, ['auto']);
$runMenu('Авто исключено из лицензии', ['boards'], $both, $both, ['boards']);
$runMenu('пустой список возможностей не даёт доступ', [], $both, $both, []);
$runMenu('новый запрос после восстановления лицензии', $both, $both, $both, $both);

$databaseInstance->setValue(null, null);
$routerInstance->setValue(null, null);
fwrite(STDOUT, "[OK] 12 комбинаций Досок/Авто: пакет, лицензия, состояние, маршрут, RBAC и общее меню\n");
