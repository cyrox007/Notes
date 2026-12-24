<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
$siteName = isset($sitename) ? (string) $sitename : 'Workspace Organizer';
$workspaceVersion = isset($version) ? (string) $version : '';
$pageTitle = isset($title) ? (string) $title : '';
$baseUrl = isset($base_url) ? rtrim((string) $base_url, '/') : '';
$basePath = isset($base_path) ? (string) $base_path : '';
$currentUser = isset($user) && is_array($user) ? $user : [];
$access = isset($workspaceAccess) && is_array($workspaceAccess) ? $workspaceAccess : [];
$licenseState = isset($licenseRuntime) && is_array($licenseRuntime) ? $licenseRuntime : [];
$licenseReadOnly = !empty($licenseState['enforced']) && empty($licenseState['writable']);
$canManageLicense = !empty($licenseState['can_manage']);
$paginationData = isset($pagination) && is_array($pagination) ? $pagination : null;
$socketTicket = isset($socket_ticket) ? (string) $socket_ticket : '';
$socketUrl = isset($socket_url) ? (string) $socket_url : '';
$bodyClass = isset($body_class) ? trim((string) $body_class) : '';
$bodyClass = preg_replace('/[^a-zA-Z0-9_\- ]+/', '', $bodyClass) ?? '';
$moduleStyles = isset($module_styles) && is_array($module_styles)
    ? array_values(array_filter($module_styles, static fn ($value): bool => is_string($value) && $value !== ''))
    : [];
$moduleScripts = isset($module_scripts) && is_array($module_scripts)
    ? array_values(array_filter($module_scripts, static fn ($value): bool => is_string($value) && $value !== ''))
    : [];
$cspNonce = \Core\SecurityHeaders::nonce();
$workspaceSection = 'home';
$workspaceRouteName = '';
$currentPath = rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/') ?: '/';
$bestSectionLength = -1;
foreach (['main' => 'home', 'workspace_search' => 'search', 'notes' => 'notes', 'tasks' => 'tasks', 'calendar' => 'calendar', 'workspaces' => 'workspaces', 'boards' => 'boards', 'auto_vehicles_page' => 'auto', 'defects' => 'defects', 'work_permits' => 'work_permits', 'files' => 'files', 'messenger' => 'messenger', 'profile' => 'profile', 'adminpanel' => 'admin', 'admin_settings' => 'admin', 'system_license' => 'license'] as $routeName => $sectionName) {
    $routeUrl = $view->route($routeName);
    if ($routeUrl === '') {
        continue;
    }
    $routePath = rtrim((string) parse_url($routeUrl, PHP_URL_PATH), '/') ?: '/';
    if (($currentPath === $routePath || ($routePath !== '/' && str_starts_with($currentPath, $routePath . '/'))) && strlen($routePath) > $bestSectionLength) {
        $workspaceSection = $sectionName;
        $workspaceRouteName = $routeName;
        $bestSectionLength = strlen($routePath);
    }
}

$styleFiles = [
    'core/common.css',
    'core/accessibility.css',
    'core/license-readonly.css',
    '^shared/sidebar/style.css',
    '^shared/header/style.css',
    '^shared/footer/style.css',
];
$viewRoot = dirname(__DIR__);
$projectRoot = dirname($viewRoot, 2);
$assetUrl = static function (string $url) use ($projectRoot, $baseUrl): string {
    $path = (string) parse_url($url, PHP_URL_PATH);
    if ($baseUrl !== '' && str_starts_with($path, $baseUrl . '/')) {
        $path = substr($path, strlen($baseUrl));
    }
    $localPath = $projectRoot . '/' . ltrim($path, '/');
    if (!is_file($localPath) || !is_readable($localPath)) {
        return $url;
    }

    $hash = hash_file('sha256', $localPath);
    if (!is_string($hash) || $hash === '') {
        return $url;
    }

    return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . rawurlencode(substr($hash, 0, 12));
};
$runtimeConfig = json_encode([
    'socketTicket' => $socketTicket,
    'socketUrl' => $socketUrl,
    'basePath' => $basePath,
    'licenseReadOnly' => $licenseReadOnly,
    'licenseCode' => isset($licenseState['code']) ? (string) $licenseState['code'] : '',
    'adminAudit' => !empty($access['admin_audit']),
    'adminBackups' => !empty($access['admin_backups']),
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$partialData = [
    'sitename' => $siteName,
    'version' => $workspaceVersion,
    'base_url' => $baseUrl,
    'user' => $currentUser,
    'workspaceAccess' => $access,
    'workspace_route_name' => $workspaceRouteName,
];
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="Workspace Organizer — единое рабочее пространство с подключаемыми модулями">
    <meta name="robots" content="noindex,nofollow,noarchive,nosnippet,noimageindex">
    <meta name="theme-color" content="#f4f8ff">
    <meta name="color-scheme" content="light dark">
    <link rel="manifest" href="<?= $view->e($baseUrl . '/manifest.webmanifest') ?>">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Notes">
    <script nonce="<?= $view->e($cspNonce) ?>">
    (() => {
        try {
            const preference = localStorage.getItem('workspace.theme') || 'light';
            const resolved = preference === 'system'
                ? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
                : (preference === 'dark' ? 'dark' : 'light');
            document.documentElement.dataset.themePreference = preference;
            document.documentElement.dataset.theme = resolved;
            document.querySelector('meta[name="theme-color"]').setAttribute('content', resolved === 'dark' ? '#121314' : '#f4f8ff');
        } catch (error) {
            document.documentElement.dataset.themePreference = 'light';
            document.documentElement.dataset.theme = 'light';
        }
    })();
    </script>
    <title><?= $view->e(trim($siteName . ' ' . $workspaceVersion)) ?> | <?= $view->e($pageTitle) ?></title>

    <style nonce="<?= $view->e($cspNonce) ?>">
<?php foreach ($styleFiles as $styleFile): ?>
<?php
    $stylePath = $viewRoot . '/' . $styleFile;
    if (is_file($stylePath) && is_readable($stylePath)) {
        $css = file_get_contents($stylePath);
        if (is_string($css)) {
            echo $css . "\n";
        }
    }
?>
<?php endforeach; ?>
    </style>
    <link rel="stylesheet" href="<?= $view->e($assetUrl($baseUrl . '/assets/font-awesome/css/font-awesome.min.css')) ?>">
    <link rel="stylesheet" href="<?= $view->e($assetUrl($baseUrl . '/assets/css/findability.css')) ?>">
    <link rel="stylesheet" href="<?= $view->e($assetUrl($baseUrl . '/assets/css/feedback.css')) ?>">
<?php if ($view->session('auth')): ?>
    <link rel="stylesheet" href="<?= $view->e($assetUrl($baseUrl . '/assets/css/notification-center.css')) ?>">
<?php endif; ?>
<?php if (!empty($access['messenger'])): ?>
    <link rel="stylesheet" href="<?= $view->e($assetUrl($baseUrl . '/assets/css/messenger-connection-ux.css')) ?>">
<?php endif; ?>
<?php foreach ($moduleStyles as $moduleStyle): ?>
    <link rel="stylesheet" data-workspace-module-style href="<?= $view->e($assetUrl($moduleStyle)) ?>">
<?php endforeach; ?>
    <style nonce="<?= $view->e($cspNonce) ?>">
<?php
$controlsPath = $viewRoot . '/core/controls.css';
if (is_file($controlsPath) && is_readable($controlsPath)) {
    $controlsCss = file_get_contents($controlsPath);
    if (is_string($controlsCss)) {
        echo $controlsCss . "\n";
    }
}
?>
    </style>
    <link rel="stylesheet" href="<?= $view->e($assetUrl($baseUrl . '/assets/css/workspace.css')) ?>">
    <link rel="stylesheet" href="<?= $view->e($assetUrl($baseUrl . '/assets/css/local-transcription.css')) ?>">
    <link rel="icon" href="<?= $view->e($assetUrl($baseUrl . '/assets/img/workspace-brand-mark.svg')) ?>" type="image/svg+xml">
    <link rel="alternate icon" href="<?= $view->e($baseUrl) ?>/favicon.ico" type="image/x-icon">
    <template id="csrf-token-template"><?= $view->csrfInput() ?></template>
    <script data-workspace-runtime nonce="<?= $view->e($cspNonce) ?>">window.wspaceRuntime = <?= $runtimeConfig ?>; window.wspace = window.wspace || {};</script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/page-runtime.js')) ?>"></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/common.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/offline-vault.js')) ?>" data-offline-base="<?= $view->e($basePath) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/modal-motion.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/theme-mode.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/local-transcription.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/findability.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/feedback.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/offline-ui.js')) ?>" defer></script>
<?php if ($view->session('auth')): ?>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/notification-center.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/pwa-push.js')) ?>" defer></script>
<?php endif; ?>
<?php if (!empty($access['admin'])): ?>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/update-web-runner.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/update-notifications.js')) ?>" defer></script>
<?php endif; ?>
<?php if (!empty($access['messenger'])): ?>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/messenger-tab-coordinator.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/messenger-global-notifications.js')) ?>" defer></script>
<?php endif; ?>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/usability-actions.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/release-polish.js')) ?>" defer></script>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/navigation.js')) ?>" defer></script>
<?php if (!empty($access['messenger'])): ?>
    <script src="<?= $view->e($assetUrl($baseUrl . '/assets/js/messenger-connection-ux.js')) ?>" defer></script>
<?php endif; ?>
<?php foreach ($moduleScripts as $moduleScript): ?>
    <script data-workspace-module-script src="<?= $view->e($assetUrl($moduleScript)) ?>" defer></script>
<?php endforeach; ?>
</head>
<body data-workspace-section="<?= $view->e($workspaceSection) ?>"<?= $bodyClass !== '' ? ' class="' . $view->e($bodyClass) . '"' : '' ?><?php if ($paginationData !== null):
    $attributes = [
        'data-list-q' => $paginationData['q'] ?? '',
        'data-list-page' => $paginationData['page'] ?? 1,
        'data-list-limit' => $paginationData['limit'] ?? 20,
        'data-list-total' => $paginationData['total'] ?? 0,
        'data-list-total-pages' => $paginationData['total_pages'] ?? 1,
        'data-list-sort' => $paginationData['sort'] ?? '',
        'data-list-direction' => $paginationData['direction'] ?? 'desc',
        'data-list-filter' => $paginationData['filter'] ?? '',
    ];
    foreach ($attributes as $attribute => $value) {
        echo ' ' . $attribute . '="' . $view->e($value) . '"';
    }
endif; ?>>
    <a href="<?= $view->e($baseUrl . '/.well-known/workspace-crawl-trap') ?>" hidden aria-hidden="true" tabindex="-1" rel="nofollow">.</a>
    <a class="skip-link" href="#main-content">Перейти к содержимому</a>
    <div class="wrapper">
        <?= $view->partial('^shared/sidebar/index', $partialData) ?>
        <div class="wrapper__content">
            <?= $view->partial('^shared/header/index', $partialData) ?>
            <?php if ($licenseReadOnly): ?>
                <aside class="license-readonly-banner" role="status" aria-live="polite">
                    <div class="license-readonly-banner__inner">
                        <div class="license-readonly-banner__copy">
                            <span class="license-readonly-banner__icon" aria-hidden="true"><i class="fa fa-lock"></i></span>
                            <div class="license-readonly-banner__text">
                                <strong class="license-readonly-banner__title">Режим только для чтения</strong>
                                <p class="license-readonly-banner__message">Просмотр существующих данных доступен, но изменения временно заблокированы до подтверждения лицензии установки.</p>
                                <?php if (!$canManageLicense): ?>
                                    <p class="license-readonly-banner__hint">Обратитесь к администратору Workspace.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($canManageLicense): ?>
                            <a class="license-readonly-banner__action" href="<?= $view->e($view->route('system_license')) ?>">Проверить лицензию</a>
                        <?php endif; ?>
                    </div>
                </aside>
            <?php endif; ?>
            <main id="main-content" class="content-wrapper" tabindex="-1">
                <?= $content ?>
            </main>
            <?= $view->partial('^shared/footer/index', $partialData) ?>
        </div>
    </div>
    <dialog id="workspaceOffline" class="workspace-offline" aria-labelledby="workspaceOfflineTitle">
        <header class="workspace-offline__header">
            <h2 id="workspaceOfflineTitle">Автономная работа</h2>
            <button type="button" class="btn-secondary" data-offline-close aria-label="Закрыть">Закрыть</button>
        </header>
        <p data-offline-status role="status" aria-live="polite"></p>
        <p data-offline-message role="status" aria-live="polite"></p>
        <form method="dialog" data-offline-key-form hidden>
            <p data-offline-key-hint></p>
            <label>Локальная парольная фраза
                <input type="password" name="passphrase" minlength="12" maxlength="1024" autocomplete="off" required>
            </label>
            <button type="submit" class="btn-primary" data-offline-key-submit>Разблокировать</button>
        </form>
        <div class="workspace-offline__actions" data-offline-actions hidden>
            <button type="button" class="btn-primary" data-offline-sync>Синхронизировать</button>
            <button type="button" class="btn-secondary" data-offline-lock>Заблокировать</button>
            <button type="button" class="btn-secondary" data-offline-rotate>Сменить фразу</button>
        </div>
        <button type="button" class="btn-secondary" data-offline-clear hidden>Очистить это устройство</button>
        <div data-offline-records hidden></div>
        <section data-offline-editor hidden aria-label="Локальный редактор"></section>
    </dialog>
</body>
</html>
