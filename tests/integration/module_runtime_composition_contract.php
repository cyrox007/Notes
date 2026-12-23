<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
if (!defined('SITEPATH')) {
    define('SITEPATH', $root);
}
putenv('BASE_PATH=/');

require_once $root . '/core/RuntimeAutoloader.php';
\Core\RuntimeAutoloader::register($root);
require_once $root . '/core/Version.php';
require_once $root . '/core/ModuleManifest.php';
require_once $root . '/core/ModuleRegistry.php';
require_once $root . '/core/ModuleRuntimeProvider.php';
require_once $root . '/core/ModuleCapabilityRegistry.php';
require_once $root . '/core/ModuleRuntimeLoader.php';
require_once $root . '/core/Router.php';
require_once $root . '/core/ORM.php';
require_once $root . '/core/Request.php';
require_once $root . '/core/ViewRenderer.php';
require_once $root . '/core/ViewContext.php';
require_once $root . '/core/Controller.php';

use Core\AccountDeactivationGuard;
use Core\ModuleRegistry;
use Core\ModuleRuntimeLoader;
use Core\ProfileContentProvider;
use Core\Router;
use Core\RuntimeAutoloader;
use Core\ScopedApiTokenProvider;
use Core\Version;
use Modules\Tasks\TaskApiTokenService;

function runtimeCompositionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] module runtime composition: {$message}\n");
        exit(1);
    }
}

$expected = ['admin', 'auto', 'boards', 'calendar', 'defects', 'files', 'messenger', 'notes', 'profile', 'tasks', 'work-permits', 'workspaces'];
$providerClasses = [
    'auto' => 'Modules\\Auto\\AutoRuntimeProvider',
    'boards' => 'Modules\\Boards\\BoardsRuntimeProvider',
    'workspaces' => 'Modules\\Workspaces\\WorkspaceRuntimeProvider',
    'calendar' => 'Modules\\Calendar\\CalendarRuntimeProvider',
    'defects' => 'Modules\\Defects\\DefectsRuntimeProvider',
    'admin' => 'Modules\\Admin\\AdminRuntimeProvider',
    'files' => 'Modules\\Files\\FilesRuntimeProvider',
    'messenger' => 'Modules\\Messenger\\MessengerRuntimeProvider',
    'notes' => 'Modules\\Notes\\NotesRuntimeProvider',
    'profile' => 'Modules\\Profile\\ProfileRuntimeProvider',
    'tasks' => 'Modules\\Tasks\\TasksRuntimeProvider',
    'work-permits' => 'Modules\\WorkPermits\\WorkPermitsRuntimeProvider',
];
$routeControllerClasses = [
    'auto' => 'Modules\\Auto\\Controllers\\VehicleController',
    'boards' => 'Modules\\Boards\\Controllers\\BoardPageController',
    'workspaces' => 'Modules\\Workspaces\\WorkspacePageController',
    'calendar' => 'Modules\\Calendar\\Controllers\\CalendarController',
    'defects' => 'Modules\\Defects\\Controllers\\DefectsPageController',
    'admin' => 'App\\Controllers\\Admin\\AdminController',
    'files' => 'App\\Controllers\\FileController',
    'messenger' => 'App\\Controllers\\MessagerController',
    'notes' => 'App\\Controllers\\NoteController',
    'profile' => 'App\\Controllers\\ProfileController',
    'tasks' => 'App\\Controllers\\TaskController',
    'work-permits' => 'Modules\\WorkPermits\\Controllers\\WorkPermitController',
];

$coreSource = (string) file_get_contents($root . '/core.php');
runtimeCompositionAssert(!str_contains($coreSource, 'loadDirectoryFiles'), 'recursive app loader function returned');
runtimeCompositionAssert(!str_contains($coreSource, 'RecursiveDirectoryIterator'), 'recursive app directory scan returned');
runtimeCompositionAssert(str_contains($coreSource, 'RuntimeAutoloader::register'), 'deterministic runtime autoloader is not registered');
runtimeCompositionAssert(!str_contains($coreSource, '/app/handlers/UUID.php'), 'глобальный UUID снова подключён в bootstrap');

foreach ([
    'Core\\Version' => '/core/Version.php',
    'App\\Controllers\\AuthController' => '/app/controllers/AuthController.php',
    'App\\Helpers\\CryptMethods' => '/app/handlers/CryptMethods.php',
    'App\\Helpers\\CryptographicFailure' => '/app/handlers/CryptMethods.php',
    'App\\Middlewares\\LoginRequared' => '/app/middlewares/LoginRequared.php',
    'App\\Models\\UserModel' => '/app/models/UserModel.php',
    'App\\Services\\PermissionService' => '/app/services/PermissionService.php',
] as $class => $suffix) {
    $resolved = RuntimeAutoloader::resolve($root, $class);
    runtimeCompositionAssert(is_string($resolved) && str_ends_with(str_replace('\\', '/', $resolved), $suffix), "shared class {$class} resolves outside its owner");
}

foreach (array_values($routeControllerClasses) as $moduleClass) {
    runtimeCompositionAssert(RuntimeAutoloader::resolve($root, $moduleClass) === null, "module class {$moduleClass} leaked into shared autoload");
}
runtimeCompositionAssert(RuntimeAutoloader::resolve($root, 'App\\Sockets\\NativeMessengerServer') === null, 'Messenger socket runtime leaked into shared autoload');

$registry = ModuleRegistry::discover($root . '/modules', Version::VERSION);
runtimeCompositionAssert(array_keys($registry->all()) === $expected, 'bundled module set drifted');
runtimeCompositionAssert($registry->resolveComposition([]) === [], 'core-only composition must remain empty');
runtimeCompositionAssert($registry->resolveComposition($expected) === $expected, 'full composition drifted');
$boards = $registry->get('boards');
runtimeCompositionAssert($boards->runtimeMode() === 'isolated' && $boards->bundled()
    && !$boards->defaultEnabled() && $boards->licenseFeature() === 'workspace.boards',
    'boards must remain an isolated, opt-in module with its own entitlement');

$auto = $registry->get('auto');
runtimeCompositionAssert($auto->runtimeMode() === 'isolated' && $auto->bundled()
    && !$auto->defaultEnabled() && $auto->licenseFeature() === 'workspace.auto',
    'auto must remain isolated and opt-in');

$exclude = trim((string) (getenv('MODULE_EXCLUDE') ?: ''));
if ($exclude === 'core-only') {
    $composition = [];
} elseif ($exclude === 'boards-only') {
    $composition = $registry->resolveComposition(['boards']);
    runtimeCompositionAssert($composition === ['boards'], 'boards pulled in an optional neighboring module');
} elseif ($exclude === '') {
    $composition = $expected;
} else {
    runtimeCompositionAssert(in_array($exclude, $expected, true), 'unknown MODULE_EXCLUDE value');
    $requested = array_values(array_filter($expected, static fn (string $id): bool => $id !== $exclude));
    $composition = $registry->resolveComposition($requested);
    runtimeCompositionAssert(!in_array($exclude, $composition, true), "excluded module {$exclude} was restored by composition resolution");
}

$runtime = ModuleRuntimeLoader::boot($registry, $composition);
runtimeCompositionAssert(array_keys($runtime->providers()) === $composition, 'loaded provider set does not equal requested composition');

$capabilities = $runtime->capabilities();
$capabilityOwners = array_values(array_unique($capabilities->providers()));
sort($capabilityOwners, SORT_STRING);
$sortedComposition = $composition;
sort($sortedComposition, SORT_STRING);
runtimeCompositionAssert($capabilityOwners === $sortedComposition, 'capability ownership does not equal active composition');

foreach ([
    'notes' => 'workspace.notes',
    'tasks' => 'workspace.tasks',
    'files' => 'workspace.files',
] as $moduleId => $capability) {
    $active = in_array($moduleId, $composition, true);
    runtimeCompositionAssert($capabilities->has($capability) === $active, "Profile capability availability drifted for {$moduleId}");
    if ($active) {
        runtimeCompositionAssert(
            $capabilities->require($capability, ProfileContentProvider::class) instanceof ProfileContentProvider,
            "{$moduleId} does not implement ProfileContentProvider"
        );
    }
}

$filesActive = in_array('files', $composition, true);
if ($filesActive) {
    require_once $root . '/core/WorkspaceFileProvider.php';
    runtimeCompositionAssert(
        $capabilities->require('workspace.files', \Core\WorkspaceFileProvider::class) instanceof \Core\WorkspaceFileProvider,
        'Files runtime capability does not implement WorkspaceFileProvider'
    );
}

$messengerActive = in_array('messenger', $composition, true);
runtimeCompositionAssert($capabilities->has('workspace.messenger') === $messengerActive, 'Messenger capability availability drifted');
if ($messengerActive) {
    runtimeCompositionAssert(
        $capabilities->require('workspace.messenger', AccountDeactivationGuard::class) instanceof AccountDeactivationGuard,
        'Messenger does not implement AccountDeactivationGuard'
    );
}

$viewRoots = $runtime->viewRoots();
$assetRoots = $runtime->assetRoots();
foreach ($expected as $moduleId) {
    $active = in_array($moduleId, $composition, true);
    runtimeCompositionAssert(class_exists($providerClasses[$moduleId], false) === $active, "entrypoint load state drifted for {$moduleId}");

    $hasViews = is_dir($root . '/modules/' . $moduleId . '/views');
    runtimeCompositionAssert(isset($viewRoots[$moduleId]) === ($active && $hasViews), "view ownership drifted for {$moduleId}");

    $hasAssets = is_dir($root . '/modules/' . $moduleId . '/assets');
    runtimeCompositionAssert(isset($assetRoots[$moduleId]) === ($active && $hasAssets), "asset ownership drifted for {$moduleId}");
}

// Резервные копии принадлежат модулю администрирования, а не общему загрузчику.
$adminActive = in_array('admin', $composition, true);
foreach ([
    'App\\Controllers\\Admin\\AdminBackupController',
    'App\\Services\\AdminBackupService',
    'App\\Services\\AdminBackupFiles',
] as $backupClass) {
    runtimeCompositionAssert(RuntimeAutoloader::resolve($root, $backupClass) === null, "Класс {$backupClass} вышел за границы модуля");
    runtimeCompositionAssert(class_exists($backupClass, false) === $adminActive, "Нарушена загрузка класса {$backupClass}");
}

$router = Router::getInstance();
$runtime->registerRoutes($router);
$reflection = new ReflectionProperty($router, 'routes');
$routes = $reflection->getValue($router);
runtimeCompositionAssert(is_array($routes), 'router route table is unavailable');
if ($composition === []) {
    runtimeCompositionAssert($routes === [], 'core-only runtime registered module routes');
} else {
    runtimeCompositionAssert($routes !== [], 'active module composition registered no routes');
}

// The public contract covers the full bundled composition, not an individual installation.
if ($composition === $expected) {
    // Ожидаемые области публичных операций. Это контракт, а не источник
    // разрешений: фактическую аутентификацию проверяют HTTP-тесты модулей.
    $expectedScopes = [
        'api_v1_task_boards_index' => TaskApiTokenService::SCOPE_READ,
        'api_v1_task_boards_tasks' => TaskApiTokenService::SCOPE_READ,
        'api_v1_task_boards_create' => TaskApiTokenService::SCOPE_WRITE,
        'api_v1_task_board_member_change' => TaskApiTokenService::SCOPE_WRITE,
        'api_v1_task_board_items_update' => TaskApiTokenService::SCOPE_WRITE,
        'api_v1_task_board_items_accept' => TaskApiTokenService::SCOPE_WRITE,
        'api_v1_tasks_index' => TaskApiTokenService::SCOPE_READ,
        'api_v1_tasks_create' => TaskApiTokenService::SCOPE_WRITE,
        'api_v1_tasks_update' => TaskApiTokenService::SCOPE_WRITE,
        'api_v1_workspace_read' => ScopedApiTokenProvider::SCOPE_WORKSPACES_READ,
        'api_v1_workspace_archive' => ScopedApiTokenProvider::SCOPE_WORKSPACES_ARCHIVE,
        'api_v1_workspace_restore_archive' => ScopedApiTokenProvider::SCOPE_WORKSPACES_RESTORE_ARCHIVE,
        'api_v1_workspace_create' => ScopedApiTokenProvider::SCOPE_WORKSPACES_CREATE,
        'api_v1_workspace_member_change' => ScopedApiTokenProvider::SCOPE_WORKSPACES_MEMBERS_WRITE,
        'api_v1_note_metadata' => ScopedApiTokenProvider::SCOPE_NOTES_METADATA_READ,
        'boards_external_metadata' => ScopedApiTokenProvider::SCOPE_BOARDS_METADATA_READ,
        'calendar_external_metadata' => ScopedApiTokenProvider::SCOPE_CALENDAR_METADATA_READ,
        'auto_external_metadata' => ScopedApiTokenProvider::SCOPE_AUTO_METADATA_READ,
        'files_external_metadata' => ScopedApiTokenProvider::SCOPE_FILES_METADATA_READ,
    ];
    $registeredApi = [];
    foreach ($routes as $route) {
        if (!str_starts_with($route['path'], '/api/v1/')) {
            continue;
        }
        $path = preg_replace('/\{(?:int|str):([A-Za-z_][A-Za-z0-9_]*)\}/', '{$1}', rtrim($route['path'], '/'));
        $operation = $route['method'] . ' ' . $path;
        runtimeCompositionAssert(!isset($registeredApi[$operation]), "duplicate API operation: {$operation}");
        $name = $route['name'] ?? '';
        runtimeCompositionAssert(isset($expectedScopes[$name]), "API operation has no expected token scope: {$operation}");
        $registeredApi[$operation] = $expectedScopes[$name];
        unset($expectedScopes[$name]);
    }

    $schema = json_decode((string) file_get_contents($root . '/docs/api/openapi-v1.json'), true, 512, JSON_THROW_ON_ERROR);
    runtimeCompositionAssert(is_array($schema['paths'] ?? null), 'OpenAPI paths are missing');
    $bearer = $schema['components']['securitySchemes']['BearerKey'] ?? null;
    $bearerRequired = [['BearerKey' => []]];
    runtimeCompositionAssert(is_array($bearer) && ($bearer['type'] ?? null) === 'http'
        && ($bearer['scheme'] ?? null) === 'bearer' && ($schema['security'] ?? null) === $bearerRequired,
        'OpenAPI must require BearerKey for external API');
    $documentedApi = [];
    foreach ($schema['paths'] as $path => $item) {
        foreach (['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'] as $method) {
            if (isset($item[$method])) {
                $operation = strtoupper($method) . ' ' . rtrim($path, '/');
                $definition = $item[$method];
                runtimeCompositionAssert(is_array($definition)
                    && (!array_key_exists('security', $definition) || $definition['security'] === $bearerRequired),
                    "OpenAPI operation must require BearerKey: {$operation}");
                $documentedApi[$operation] = $definition['x-token-scope'] ?? null;
                if ($method !== 'get' && str_starts_with($path, '/api/v1/workspaces')) {
                    $responses = $definition['responses'] ?? [];
                    foreach (['400' => 'BadRequest', '422' => 'InvalidCommand', '429' => 'WorkspaceRateLimit',
                        '503' => 'WorkspaceCommandUnavailable'] as $status => $response) {
                        runtimeCompositionAssert(($responses[$status]['$ref'] ?? null) === '#/components/responses/' . $response
                            && isset($schema['components']['responses'][$response]),
                            "Не описан ответ {$status} команды Workspaces: {$operation}");
                    }
                }
            }
        }
    }

    $workspaceRate = $schema['components']['responses']['WorkspaceRateLimit'] ?? [];
    $rateExamples = $workspaceRate['content']['application/json']['examples'] ?? [];
    runtimeCompositionAssert(($rateExamples['credentialBudget']['value'] ?? null) === ['error' => 'rate_limited']
        && ($rateExamples['keyQuota']['value'] ?? null) === ['error' => 'rate_limited', 'message' => 'Превышен лимит обращений']
        && ($workspaceRate['headers']['Retry-After']['schema'] ?? null) === ['type' => 'integer', 'minimum' => 1, 'maximum' => 60],
        'Не совпадает контракт общего и персонального ограничения Workspaces');
    $unavailable = $schema['components']['responses']['WorkspaceCommandUnavailable']['content']['application/json']['example'] ?? null;
    runtimeCompositionAssert($unavailable === ['error' => 'service_unavailable'],
        'Ответ 503 команды Workspaces не должен раскрывать внутренние данные');

    $missing = array_diff_key($registeredApi, $documentedApi);
    $extra = array_diff_key($documentedApi, $registeredApi);
    runtimeCompositionAssert($missing === [] && $extra === [],
        'OpenAPI route mismatch; missing: [' . implode(', ', array_keys($missing))
        . ']; not registered: [' . implode(', ', array_keys($extra)) . ']');
    runtimeCompositionAssert($expectedScopes === [], 'Named public operations not registered: ' . implode(', ', array_keys($expectedScopes)));
    foreach ($registeredApi as $operation => $scope) {
        runtimeCompositionAssert($documentedApi[$operation] === $scope,
            "OpenAPI token scope mismatch for {$operation}; expected {$scope}");
    }
}

if ($messengerActive) {
    $assets = array_column($routes, null, 'name');
    $sdk = 'sdk/' . \App\Services\MessengerE2eeSdkPolicy::VERSION . '/';
    foreach ([
        'client/matrix-device-bootstrap.mjs' => 'messenger_e2ee_client_asset',
        $sdk . 'index.mjs' => 'messenger_e2ee_sdk_asset',
        $sdk . 'pkg/matrix_sdk_crypto_wasm_bg.js' => 'messenger_e2ee_sdk_package_asset',
        $sdk . 'pkg/matrix_sdk_crypto_wasm_bg.wasm' => 'messenger_e2ee_sdk_package_asset',
    ] as $asset => $name) {
        $route = $assets[$name] ?? null;
        runtimeCompositionAssert($route !== null && $route['method'] === 'GET'
            && preg_match(\Core\RouteTemplate::compile($route['path']), "/messenger/e2ee/{$asset}/") === 1,
            "browser asset does not match the real router: {$asset}");
        runtimeCompositionAssert(in_array(\App\Middlewares\LoginRequared::class, $route['middlewares'], true)
            && in_array(\App\Middlewares\RequireMessengerUse::class, $route['middlewares'], true),
            "browser asset lost Messenger ACL: {$asset}");
    }
    foreach (['sdk/index.mjs', 'sdk/18.9.0/index.mjs', 'sdk/pkg/matrix_sdk_crypto_wasm_bg.wasm',
              'sdk/18.9.0/pkg/matrix_sdk_crypto_wasm_bg.wasm'] as $oldAsset) {
        foreach ($assets as $route) {
            if ($route['method'] === 'GET' && str_starts_with((string) ($route['name'] ?? ''), 'messenger_e2ee_sdk_')) {
                runtimeCompositionAssert(preg_match(\Core\RouteTemplate::compile($route['path']), "/messenger/e2ee/{$oldAsset}/") !== 1,
                    "obsolete E2EE asset unexpectedly routable: {$oldAsset}");
            }
        }
    }
}

$routeControllers = [];
foreach ($routes as $route) {
    $controller = $route['controller'][0] ?? null;
    if (is_string($controller)) {
        runtimeCompositionAssert(class_exists($controller), "registered route controller {$controller} was not loaded by its module");
        $action = $route['controller'][1] ?? '';
        runtimeCompositionAssert(is_string($action) && method_exists($controller, $action), "registered route action {$controller}::{$action} does not exist");
        runtimeCompositionAssert((new ReflectionMethod($controller, $action))->isPublic(), "registered route action {$controller}::{$action} is not public");
        $routeControllers[$controller] = true;
    }
}
foreach ($routeControllerClasses as $moduleId => $controllerClass) {
    $active = in_array($moduleId, $composition, true);
    runtimeCompositionAssert(
        isset($routeControllers[$controllerClass]) === $active,
        "route registration state drifted for {$moduleId}"
    );
}

$boardsActive = in_array('boards', $composition, true);
runtimeCompositionAssert(($router->getRoute('boards') !== '') === $boardsActive
    && $capabilities->has('workspace.boards') === $boardsActive
    && $capabilities->has('workspace.boards.resource-links') === $boardsActive, 'boards runtime must follow module lifecycle');
if ($boardsActive) {
    runtimeCompositionAssert(
        $capabilities->require('workspace.boards.resource-links', \Core\WorkspaceCalendarLinkTargetProvider::class)
            === $capabilities->require('workspace.boards'),
        'board links must reuse the isolated Boards service'
    );
    runtimeCompositionAssert(isset($routeControllers['Modules\\Boards\\Controllers\\BoardApiController']),
        'boards API routes were not registered');
    $mutations = array_values(array_filter($routes, static fn (array $route): bool => ($route['name'] ?? '') === 'boards_command'));
    runtimeCompositionAssert(count($mutations) === 1 && $mutations[0]['method'] === 'POST'
        && in_array(\App\Middlewares\ApiLoginRequired::class, $mutations[0]['middlewares'], true)
        && in_array(\App\Middlewares\CSRFMiddleware::class, $mutations[0]['middlewares'], true),
        'boards commands must require session and CSRF');
    runtimeCompositionAssert(is_file($viewRoots['boards'] . '/index.php')
        && is_file($assetRoots['boards'] . '/boards.js'), 'boards assets/views must be owned by boards');
} else {
    runtimeCompositionAssert(!isset($routeControllers['Modules\\Boards\\Controllers\\BoardApiController']),
        'disabled boards exposed API routes');
}

$workspacesActive = in_array('workspaces', $composition, true);
runtimeCompositionAssert(($router->getRoute('workspaces') !== '') === $workspacesActive, 'workspace page must follow module lifecycle');
if ($workspacesActive) {
    $pages = array_values(array_filter($routes, static fn (array $route): bool => ($route['name'] ?? '') === 'workspaces'));
    runtimeCompositionAssert(count($pages) === 1
        && $pages[0]['method'] === 'GET'
        && in_array(\App\Middlewares\LoginRequared::class, $pages[0]['middlewares'], true),
        'workspace page is not protected behind login');
    runtimeCompositionAssert(is_file($viewRoots['workspaces'] . '/index.php')
        && is_file($assetRoots['workspaces'] . '/workspaces.js'), 'workspace page assets are not owned by the module');
}

fwrite(STDOUT, '[OK] module runtime composition ' . ($exclude === '' ? 'full' : $exclude) . "\n");
