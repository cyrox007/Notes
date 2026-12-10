<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);

function nativeAdminAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$message}\n");
        exit(1);
    }
}

$views = [
    'modules/admin/views/index.php',
    'modules/admin/views/registration.php',
    'modules/admin/views/modules.php',
    'modules/admin/views/settings.php',
    'modules/admin/views/roles.php',
    'modules/admin/views/updates.php',
    'modules/admin/views/license.php',
    'modules/admin/views/audit.php',
    'modules/admin/views/backups.php',
];
foreach ($views as $relative) {
    $path = $root . '/' . $relative;
    nativeAdminAssert(is_file($path), "missing native admin view: {$relative}");
    $source = file_get_contents($path);
    nativeAdminAssert(is_string($source), "cannot read native admin view: {$relative}");
    nativeAdminAssert(!str_contains($source, '{extends'), "{$relative} still contains Smarty extends syntax");
    nativeAdminAssert(!str_contains($source, '{foreach'), "{$relative} still contains Smarty foreach syntax");
    nativeAdminAssert(!str_contains($source, '{if'), "{$relative} still contains Smarty conditional syntax");
    nativeAdminAssert(!str_contains($source, '$smarty'), "{$relative} still depends on Smarty runtime state");
    nativeAdminAssert(str_contains($source, '$view->layout(\'core/base\''), "{$relative} does not use native application shell");
    nativeAdminAssert(str_contains($source, "moduleAsset('admin', 'style.css')"), "{$relative} does not load module-owned Admin styles");
    nativeAdminAssert(str_contains($source, "moduleAsset('admin', 'admin-settings-nav.js')"), "{$relative} does not load module-owned navigation behavior");
}

$index = (string) file_get_contents($root . '/modules/admin/views/index.php');
nativeAdminAssert(str_contains($index, "route('admin_create_user')"), 'admin user provisioning route is missing');
nativeAdminAssert(str_contains($index, "route('admin_toggle_user')"), 'admin status route is missing');
nativeAdminAssert(str_contains($index, "route('admin_delete_user')"), 'admin deactivation route is missing');
nativeAdminAssert(str_contains($index, "route('admin_update_user')"), 'admin user edit route is missing');
nativeAdminAssert(str_contains($index, "route('admin_request_user_deletion')"), 'admin scheduled deletion route is missing');
nativeAdminAssert(str_contains($index, "route('admin_cancel_user_deletion')"), 'admin deletion cancellation route is missing');
nativeAdminAssert(str_contains($index, "route('admin_purge_due_users')"), 'admin manual due-user cleanup route is missing');
nativeAdminAssert(str_contains($index, 'Блокирован'), 'admin UI does not explain blocked account semantics');
nativeAdminAssert(str_contains($index, 'Деактивирован'), 'admin UI does not explain deactivated account semantics');
nativeAdminAssert(str_contains($index, 'Удаление запланировано'), 'admin UI does not expose scheduled deletion state');
nativeAdminAssert(str_contains($index, "route('save_custom_fields')"), 'custom field route is missing');
nativeAdminAssert(str_contains($index, '$view->csrfInput()'), 'admin forms lost CSRF inputs');
nativeAdminAssert(str_contains($index, 'id="custom-fields-container"'), 'custom field JS container hook is missing');
nativeAdminAssert(str_contains($index, 'id="add-field-btn"'), 'custom field add-button hook is missing');
$deactivateForm = substr($index, strpos($index, "route('admin_delete_user')"), 540);
nativeAdminAssert(
    str_contains($deactivateForm, 'data-confirm-title="Деактивация пользователя"')
        && str_contains($deactivateForm, 'data-confirm-message="Деактивировать @')
        && !str_contains($index, 'data-confirm-deactivate'),
    'safe deactivation must use the shared confirmation dialog'
);
nativeAdminAssert(str_contains($index, "moduleAsset('admin', 'admin-page.js')"), 'module-owned admin behavior bundle is missing');
nativeAdminAssert(str_contains($index, '$canManageRoles'), 'role manager navigation guard is missing');
nativeAdminAssert(str_contains($index, 'class="admin-toolbar"'), 'Admin user list does not own its server-rendered toolbar');
nativeAdminAssert(str_contains($index, 'id="admin-search"'), 'Admin user search input is missing');
nativeAdminAssert(str_contains($index, 'id="admin-sort"'), 'Admin user sort control is missing');
nativeAdminAssert(str_contains($index, 'class="admin-pagination"'), 'Admin user list does not own server-rendered pagination');
nativeAdminAssert(!str_contains($index, 'data-findability-slot'), 'Admin user list still delegates controls to generic findability JS');

$adminNav = (string) file_get_contents($root . '/modules/admin/assets/admin-settings-nav.js');
nativeAdminAssert(str_contains($adminNav, "['/admin/modules', 'fa-cubes', 'Модули']"), 'Admin section navigation does not expose module management');
nativeAdminAssert(str_contains($adminNav, "['/admin/updates', 'fa-refresh', 'Обновления']"), 'Admin section navigation does not expose signed updates');
nativeAdminAssert(str_contains($adminNav, "['/admin/audit', 'fa-history', 'Журнал действий']"), 'Admin section navigation does not expose the user action journal');
nativeAdminAssert(str_contains($adminNav, 'window.wspaceRuntime?.adminAudit'), 'Admin audit navigation is not permission-aware');
nativeAdminAssert(str_contains($adminNav, "window.wspaceRuntime?.adminBackups"), 'Меню резервных копий не проверяет право доступа');
nativeAdminAssert(str_contains((string) file_get_contents($root . '/app/views/core/base.php'), "'adminBackups' => !empty(\$access['admin_backups'])"), 'Навигация не получила серверное разрешение');
nativeAdminAssert(!str_contains($index, '<div class="admin-user-actions">\n            <a class="admin-action admin-action--secondary" href="<?= $view->e($view->route(\'admin_registration\')) ?>">'), 'Admin hero still duplicates the section navigation');

$backupView = (string) file_get_contents($root . '/modules/admin/views/backups.php');
foreach (['admin_backups_create', 'admin_backups_verify', 'admin_backups_restore'] as $backupRoute) {
    nativeAdminAssert(str_contains($backupView, "route('{$backupRoute}')"), 'В админке отсутствует действие резервирования: ' . $backupRoute);
}
nativeAdminAssert(substr_count($backupView, '$view->csrfInput()') >= 3, 'Формы резервирования потеряли CSRF');
nativeAdminAssert(str_contains($backupView, 'current_password'), 'Восстановление не требует пароль');
nativeAdminAssert(str_contains($backupView, 'ВОССТАНОВИТЬ'), 'Восстановление не требует явную фразу');
nativeAdminAssert(!str_contains($backupView, 'type="file"'), 'Опасная загрузка произвольного SQL в интерфейсе резервирования');
$backupController = (string) file_get_contents($root . '/modules/admin/controllers/AdminBackupController.php');
nativeAdminAssert(str_contains($backupController, "hasRole(\$actor, 'superadmin')"), 'Создание копии доступно без роли суперпользователя');
nativeAdminAssert(str_contains($backupController, 'verifyPassword('), 'Создание/восстановление не перепроверяет пароль');
$maintenanceMiddleware = (string) file_get_contents($root . '/app/middlewares/EnforceMaintenanceMode.php');
nativeAdminAssert(
    strpos($maintenanceMiddleware, "str_starts_with(\$transactionId, 'restore-')") < strpos($maintenanceMiddleware, 'automaticRecovery->attempt'),
    'Восстановление копии может ошибочно запускать откат обновлятора'
);

$audit = (string) file_get_contents($root . '/modules/admin/views/audit.php');
nativeAdminAssert(str_contains($audit, 'class="admin-toolbar admin-audit-toolbar"'), 'audit journal does not use the responsive Admin audit toolbar');
nativeAdminAssert(str_contains($audit, "moduleAsset('admin', 'admin-settings-nav.js')"), 'audit journal is disconnected from Admin section navigation');

$licenseView = (string) file_get_contents($root . '/modules/admin/views/license.php');
$licenseStyle = (string) file_get_contents($root . '/modules/admin/assets/license.css');
nativeAdminAssert(str_contains($licenseView, 'class="admin-license-features"'), 'license features row does not use owned spacing');
nativeAdminAssert(str_contains($licenseStyle, '.admin-license-grid>div:last-child:nth-child(3n+1){grid-column:1/-1}'), 'license grid still leaves an empty grey remainder row');
nativeAdminAssert(str_contains($licenseStyle, '.admin-license-features{'), 'license feature copy is not styled inside the status card');
nativeAdminAssert(str_contains($licenseView, 'id="installation-id-value"'), 'Installation ID lost its stable copy source');
nativeAdminAssert(str_contains($licenseView, 'data-copy-installation-id'), 'Installation ID copy button is missing');
nativeAdminAssert(str_contains($licenseView, "moduleAsset('admin', 'license.js')"), 'license copy behavior is not loaded by the license page');
nativeAdminAssert(str_contains($licenseStyle, '.admin-license-id__actions{'), 'Installation ID copy action is not styled');

$licenseScriptPath = $root . '/modules/admin/assets/license.js';
nativeAdminAssert(is_file($licenseScriptPath), 'license.js is missing');
$licenseScript = (string) file_get_contents($licenseScriptPath);
nativeAdminAssert(str_contains($licenseScript, 'navigator.clipboard?.writeText'), 'Installation ID copy does not use Clipboard API when available');
nativeAdminAssert(str_contains($licenseScript, "document.execCommand('copy')"), 'Installation ID copy lacks the local HTTP/browser fallback');
nativeAdminAssert(str_contains($licenseScript, 'Скопировано'), 'Installation ID copy does not provide success feedback');

$licenseController = (string) file_get_contents($root . '/modules/admin/controllers/LicenseController.php');
nativeAdminAssert(str_contains($licenseController, "in_array('workspace.admin', \$features, true)"), 'смена лицензии не проверяет сохранение доступа к Admin');
nativeAdminAssert(str_contains($licenseController, "'system_license_flash'"), 'удаление/смена лицензии не использует безопасный core recovery flash');
nativeAdminAssert(str_contains($licenseController, "'system_license'"), 'контроллер лицензии не умеет перейти на core recovery после отключения Admin');

$registration = (string) file_get_contents($root . '/modules/admin/views/registration.php');
nativeAdminAssert(str_contains($registration, "route('admin_registration_mode')"), 'registration mode route is missing');
nativeAdminAssert(str_contains($registration, "route('admin_registration_invite_create')"), 'invite create route is missing');
nativeAdminAssert(str_contains($registration, "route('admin_registration_invite_revoke')"), 'invite revoke route is missing');
nativeAdminAssert(str_contains($registration, '$view->e($flash[\'invite_code\'])'), 'one-time invite code is not escaped');
nativeAdminAssert(str_contains($registration, '$view->csrfInput()'), 'registration admin forms lost CSRF inputs');

$settings = (string) file_get_contents($root . '/modules/admin/views/settings.php');
nativeAdminAssert(str_contains($settings, "route('admin_settings_default_quota')"), 'default quota route is missing');
nativeAdminAssert(str_contains($settings, "route('admin_settings_user_quota')"), 'per-user quota route is missing');
nativeAdminAssert(str_contains($settings, "route('admin_settings_upload_limit')"), 'upload limit settings route is missing');
nativeAdminAssert(str_contains($settings, 'upload_max_filesize'), 'admin settings do not show PHP upload_max_filesize diagnostics');
nativeAdminAssert(str_contains($settings, 'post_max_size'), 'admin settings do not show PHP post_max_size diagnostics');
nativeAdminAssert(str_contains($settings, 'LimitRequestBody'), 'admin settings do not provide Apache upload-limit guidance');
nativeAdminAssert(str_contains($settings, 'client_max_body_size'), 'admin settings do not provide Nginx upload-limit guidance');
nativeAdminAssert(str_contains($settings, '1048576'), 'quota byte/MB conversion contract is missing');
nativeAdminAssert(str_contains($settings, '$view->csrfInput()'), 'settings forms lost CSRF inputs');
nativeAdminAssert(str_contains($settings, '$filesEnabled'), 'системные настройки не скрывают параметры отключённого File Manager');

$roles = (string) file_get_contents($root . '/modules/admin/views/roles.php');
foreach (['admin_roles_create', 'admin_roles_update', 'admin_roles_policies', 'admin_roles_assign', 'admin_roles_delete'] as $route) {
    nativeAdminAssert(str_contains($roles, "route('{$route}')"), "role management route {$route} is missing");
}
nativeAdminAssert(str_contains($roles, '$roleCode === \'superadmin\''), 'superadmin edit lock was dropped');
nativeAdminAssert(str_contains($roles, "permission_codes[]"), 'permission assignment controls are missing');
nativeAdminAssert(str_contains($roles, "policies["), 'role policy controls are missing');
nativeAdminAssert(str_contains($roles, '__inherit__'), 'policy inheritance control is missing');
nativeAdminAssert(str_contains($roles, '$view->csrfInput()'), 'role management forms lost CSRF inputs');
nativeAdminAssert(str_contains($roles, '$view->e($permission[\'code\'] ?? \'\')'), 'permission codes are not escaped');

$moduleView = (string) file_get_contents($root . '/modules/admin/views/modules.php');
nativeAdminAssert(str_contains($moduleView, "route('admin_modules_state')"), 'страница модулей не содержит действие включения/отключения');
nativeAdminAssert(str_contains($moduleView, 'Отключение запрещено'), 'страница модулей не защищает обязательный системный модуль');
nativeAdminAssert(str_contains($moduleView, 'license_feature'), 'страница модулей не показывает лицензионное разрешение');

$moduleService = (string) file_get_contents($root . '/modules/admin/services/ModuleManagementService.php');
nativeAdminAssert(str_contains($moduleService, 'if (!$decision[\'entitled\'])'), 'Admin не запрещает изменение состояния без разрешения лицензии');
nativeAdminAssert(str_contains($moduleService, '$manifest->required() && !$enabled'), 'Admin не запрещает отключение обязательного модуля');
nativeAdminAssert(str_contains($moduleService, '$this->permissions->hasRole($actorId, \'superadmin\')'), 'управление модулями не ограничено суперадминистратором');

$roleService = (string) file_get_contents($root . '/modules/admin/services/RoleManagementService.php');
nativeAdminAssert(str_contains($roleService, 'inactivePermissionCodesForRole'), 'RBAC не сохраняет разрешения отключённых модулей');
nativeAdminAssert(str_contains($roleService, 'enabledComposition()'), 'RBAC показывает настройки модулей вне активной композиции');

$rolePolicyService = (string) file_get_contents($root . '/app/services/RolePolicyService.php');
nativeAdminAssert(str_contains($rolePolicyService, 'activePolicyModuleIds'), 'политики ролей не фильтруются по активным модулям');


nativeAdminAssert(str_contains($roles, 'admin-roles-unavailable-title'), 'страница ролей не показывает диагностическое состояние при ошибке загрузки');

$roleController = (string) file_get_contents($root . '/modules/admin/controllers/RoleManagementController.php');
nativeAdminAssert(str_contains($roleController, "'admin_roles_load_error' => "), 'контроллер ролей не передаёт диагностическое состояние в представление');
nativeAdminAssert(str_contains($roleController, "http_response_code(503)"), 'ошибка загрузки ролей не переводится в диагностируемый 503');

$updates = (string) file_get_contents($root . '/modules/admin/views/updates.php');
nativeAdminAssert(str_contains($updates, "route('admin_updates_check')"), 'signed updater check route is missing');
nativeAdminAssert(str_contains($updates, "route('admin_updates_stage')"), 'signed updater stage route is missing');
nativeAdminAssert(str_contains($updates, "route('admin_updates_offline_upload')"), 'offline update upload route is missing');
nativeAdminAssert(str_contains($updates, 'Установить обновление из архива'), 'offline update UI is missing');
nativeAdminAssert(str_contains($updates, 'manifest.json') && str_contains($updates, 'manifest.sig'), 'offline update UI does not explain signed bundle contents');
nativeAdminAssert(str_contains($updates, '$view->csrfInput()'), 'signed updater forms lost CSRF input');
nativeAdminAssert(str_contains($updates, 'Рабочие файлы не менялись'), 'интерфейс обновлений потерял указание о неизменности рабочих файлов на staging');
nativeAdminAssert(str_contains($updates, "route('admin_updates_apply')"), 'Admin UI не показывает защищённую установку обновления');
nativeAdminAssert(str_contains($updates, 'Установить обновление'), 'Admin UI потерял действие установки обновления');
nativeAdminAssert(!str_contains($updates, 'stage_dir'), 'signed updater UI exposes absolute stage path');
nativeAdminAssert(str_contains($updates, 'class="admin-status-grid"'), 'signed updater local/result state is not using Admin status cards');
nativeAdminAssert(str_contains($updates, 'class="admin-status-card"'), 'signed updater status card contract is missing');

$updateController = (string) file_get_contents($root . '/modules/admin/controllers/UpdateController.php');
nativeAdminAssert(str_contains($updateController, "render_template('@admin/updates'"), 'admin controller does not render the module view directly');
$safeStageMethod = '';
if (preg_match(
    '/private function safeStageResult\(array \$result\): array\s*\{(?<body>.*?)\n    \}/s',
    $updateController,
    $safeStageMatch
) === 1) {
    $safeStageMethod = (string) ($safeStageMatch['body'] ?? '');
}
nativeAdminAssert(
    $safeStageMethod !== '' && !str_contains($safeStageMethod, "'stage_dir'"),
    'signed updater exposes absolute stage path in renderable Admin state'
);
nativeAdminAssert(
    str_contains($updateController, "'stage_dir' => (string) (\$result['stage_dir'] ?? '')"),
    'offline updater lost server-side one-shot stage binding'
);

$runtime = (string) file_get_contents($root . '/modules/admin/runtime.php');
nativeAdminAssert(str_contains($runtime, "'/middlewares/RequireAdminAuditView.php'"), 'Admin runtime does not load audit permission middleware');
nativeAdminAssert(str_contains($runtime, "'/controllers/AuditController.php'"), 'Admin runtime does not load the audit controller');
nativeAdminAssert(str_contains($runtime, "'/services/ModuleManagementService.php'"), 'Admin runtime не загружает сервис управления модулями');
$adminUserService = (string) file_get_contents($root . '/modules/admin/services/AdminUserService.php');
nativeAdminAssert(str_contains($adminUserService, 'public function updateUser'), 'AdminUserService не умеет редактировать пользователя');
nativeAdminAssert(str_contains($adminUserService, 'public function requestDeletion'), 'AdminUserService не умеет планировать удаление пользователя');
nativeAdminAssert(str_contains($adminUserService, 'RETENTION_ACCOUNT_DELETE_DAYS'), 'срок удаления пользователя не настраивается');
nativeAdminAssert(str_contains($adminUserService, 'UserLifecycleService'), 'AdminUserService не использует общий lifecycle пользователей');
nativeAdminAssert(str_contains($runtime, "'/controllers/ModuleManagementController.php'"), 'Admin runtime не загружает контроллер управления модулями');

$router = (string) file_get_contents($root . '/modules/admin/AdminRuntimeProvider.php');
nativeAdminAssert(str_contains($router, "->add('GET', '/updates'"), 'signed updater page route missing');
nativeAdminAssert(str_contains($router, "->add('GET', '/updates/check'"), 'signed updater read-only check route missing');
nativeAdminAssert(str_contains($router, "->add('POST', '/updates/stage'"), 'signed updater stage route missing');
nativeAdminAssert(str_contains($router, "->add('POST', '/updates/offline-upload'"), 'offline updater route missing');
nativeAdminAssert(str_contains($router, "RequireAdminSettingsManage::class, CSRFMiddleware::class], 'admin_updates_offline_upload'"), 'offline updater route lost settings/CSRF protection');
nativeAdminAssert(str_contains($router, "->add('POST', '/users/update'"), 'admin user edit route missing');
nativeAdminAssert(str_contains($router, "->add('POST', '/users/request-deletion'"), 'admin user deletion schedule route missing');
nativeAdminAssert(str_contains($router, "->add('POST', '/users/cancel-deletion'"), 'admin user deletion cancellation route missing');
nativeAdminAssert(str_contains($router, "->add('POST', '/users/purge-due'"), 'admin user cleanup route missing');
nativeAdminAssert(str_contains($router, "RequireAdminSettingsManage::class, CSRFMiddleware::class], 'admin_updates_stage'"), 'signed updater stage middleware contract missing');
nativeAdminAssert(str_contains($router, "->add('GET', '/modules'"), 'module management page route missing');
nativeAdminAssert(str_contains($router, "->add('POST', '/modules/state'"), 'module management state route missing');
nativeAdminAssert(str_contains($router, "RequireAdminSettingsManage::class, CSRFMiddleware::class], 'admin_modules_state'"), 'module state route lost admin/CSRF protection');
nativeAdminAssert(
    str_contains($router, "capabilities()->has('workspace.files')"),
    'Admin регистрирует файловые настройки без проверки активного File Manager'
);
nativeAdminAssert(str_contains($router, "->add('POST', '/settings/upload-limit'"), 'upload limit settings route missing');
nativeAdminAssert(str_contains($router, "RequireAdminSettingsManage::class, CSRFMiddleware::class], 'admin_settings_upload_limit'"), 'upload limit settings route lost CSRF/admin protection');
nativeAdminAssert(str_contains($router, "->add('POST', '/updates/apply'"), 'signed updater apply route missing');
foreach (['create', 'verify', 'restore'] as $backupAction) {
    nativeAdminAssert(str_contains($router, "->add('POST', '/backups/{$backupAction}'"), 'Отсутствует маршрут резервирования ' . $backupAction);
    nativeAdminAssert(str_contains($router, "RequireAdminSettingsManage::class, CSRFMiddleware::class], 'admin_backups_{$backupAction}'"), 'Маршрут резервирования потерял защиту CSRF');
}
nativeAdminAssert(str_contains($router, "->add('GET', '/backups'"), 'Отсутствует страница резервных копий');
nativeAdminAssert(str_contains($router, "RequireAdminSettingsManage::class, CSRFMiddleware::class], 'admin_updates_apply'"), 'signed updater apply middleware contract missing');

foreach ([
    'app/controllers/Admin',
    'app/services/AdminUserService.php',
    'app/services/AdminUpdateService.php',
    'app/services/RoleManagementService.php',
    'app/views/admin-page',
    'assets/js/admin-page.js',
    'assets/js/admin-settings-nav.js',
] as $legacyPath) {
    nativeAdminAssert(!file_exists($root . '/' . $legacyPath), "legacy Admin ownership remains: {$legacyPath}");
}

$findability = (string) file_get_contents($root . '/assets/js/findability.js');
nativeAdminAssert(!str_contains($findability, "relative.startsWith('/admin')"), 'generic findability JS still owns Admin list controls');
nativeAdminAssert(!str_contains($findability, "kind === 'admin'"), 'generic findability JS still contains Admin-specific UI branches');

$manifest = json_decode((string) file_get_contents($root . '/modules/admin/module.json'), true, 32, JSON_THROW_ON_ERROR);
nativeAdminAssert(($manifest['runtime']['mode'] ?? null) === 'isolated', 'Admin manifest is not isolated');
nativeAdminAssert(($manifest['runtime']['entrypoint'] ?? null) === 'runtime.php', 'Admin runtime entrypoint drifted');
nativeAdminAssert(($manifest['package']['required'] ?? null) === true, 'Admin must remain a required system module');

echo "[OK] isolated native admin contract\n";
