<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80400) {
    http_response_code(500);
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Несовместимый PHP</title>'
        . '<body><h1>Требуется PHP 8.4 или новее</h1><p>Сейчас сервер использует PHP '
        . htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8')
        . '. Выберите PHP 8.4+ в панели хостинга и повторите установку.</p></body></html>';
    exit(2);
}

if (function_exists('ini_set')) {
    @ini_set('display_errors', '0');
}
error_reporting(E_ALL);

require_once __DIR__ . '/core/SecurityHeaders.php';
require_once __DIR__ . '/core/PrivateStorageResolver.php';
require_once __DIR__ . '/core/HostingCompatibility.php';
require_once __DIR__ . '/core/InstallerDatabaseService.php';
require_once __DIR__ . '/core/InstallerEnvironmentService.php';
\Core\SecurityHeaders::apply();

function installerIsHttps(): bool
{
    $forwarded = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0] ?? ''));
    if (in_array($forwarded, ['http', 'https'], true)) {
        return $forwarded === 'https';
    }

    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    return in_array($https, ['on', '1', 'true'], true) || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

if (!function_exists('session_set_cookie_params') || !function_exists('session_start')) {
    http_response_code(500);
    exit('PHP session-функции недоступны. Этот тариф хостинга несовместим с установщиком.');
}

session_set_cookie_params([
    'httponly' => true,
    'secure' => installerIsHttps(),
    'samesite' => 'Lax',
]);
if (!session_start()) {
    http_response_code(500);
    exit('Хранилище PHP-сессий недоступно. Проверьте session.save_path и права хостинга.');
}

$basePath = __DIR__;
$envFile = $basePath . '/.env';
require_once $basePath . '/core/ModuleManifest.php';
require_once $basePath . '/core/DatabaseOwnership.php';

try {
    $databaseOwnership = \Core\DatabaseOwnership::fromPackageRoot($basePath);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Некорректное описание владения БД модулей в пакете: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}

$packagedModules = $databaseOwnership->moduleIds();
$requiredTables = $databaseOwnership->tables();
$schemaFiles = array_map(
    static fn (string $path): string => $basePath . '/' . $path,
    $databaseOwnership->schemaFiles()
);
$hasMessenger = in_array('messenger', $packagedModules, true);
$needsPrivateStorage = array_intersect($packagedModules, ['notes', 'files', 'messenger']) !== [];

if (is_file($envFile) && empty($_SESSION['notes_install_in_progress'])) {
    http_response_code(404);
    exit('Установщик заблокирован.');
}

$_SESSION['notes_install_in_progress'] = true;
$_SESSION['notes_install_csrf'] ??= bin2hex(random_bytes(32));

$step = isset($_GET['step']) ? max(1, min(4, (int) $_GET['step'])) : 1;
$errors = [];
$warnings = [];
$successMessage = '';
$installationCompleted = false;
$installedAppUrl = '';
$installerDatabase = new \Core\InstallerDatabaseService();
$installerEnvironment = new \Core\InstallerEnvironmentService();

function verifyInstallerCsrf(): void
{
    $expected = (string) ($_SESSION['notes_install_csrf'] ?? '');
    $provided = (string) ($_POST['csrf_token'] ?? '');
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        http_response_code(419);
        exit('Недействительный CSRF-токен установщика.');
    }
}

function requestHost(): string
{
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost'));
    return preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])(?::[0-9]{1,5})?$/', $host) === 1
        ? $host
        : 'localhost';
}

function detectedSiteUrl(): string
{
    return (installerIsHttps() ? 'https' : 'http') . '://' . requestHost();
}

function detectedBasePath(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'));
    $directory = trim(str_replace('\\', '/', dirname($script)), '/.');
    return $directory === '' ? '/' : '/' . $directory . '/';
}

function normalizeBasePath(string $path): string
{
    $path = '/' . trim($path, '/') . '/';
    if ($path === '//') {
        return '/';
    }
    if (preg_match('#^/(?:[A-Za-z0-9._~-]+/)*$#', $path) !== 1) {
        throw new InvalidArgumentException('Некорректный BASE_PATH.');
    }
    return $path;
}

function normalizeSiteUrl(string $url): string
{
    $url = rtrim(trim($url), '/');
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    $host = (string) parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT);
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || ($path !== '' && $path !== '/')) {
        throw new InvalidArgumentException('SITEURL должен быть origin вида https://example.com без пути.');
    }
    return $scheme . '://' . $host . ($port !== null ? ':' . (int) $port : '');
}

function normalizeWebSocketUrl(string $url, string $siteUrl): string
{
    $url = rtrim(trim($url), '/');
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    $host = (string) parse_url($url, PHP_URL_HOST);
    if (!in_array($scheme, ['ws', 'wss'], true) || $host === '') {
        throw new InvalidArgumentException('WS_PUBLIC_URL должен начинаться с ws:// или wss://.');
    }
    if (str_starts_with($siteUrl, 'https://') && $scheme !== 'wss') {
        throw new InvalidArgumentException('Для HTTPS сайта WebSocket URL должен использовать wss://.');
    }
    return $url;
}

function appUrl(string $siteUrl, string $basePath): string
{
    return rtrim($siteUrl, '/') . ($basePath === '/' ? '/' : $basePath);
}

function defaultWebSocketUrl(string $siteUrl, string $basePath): string
{
    $scheme = str_starts_with($siteUrl, 'https://') ? 'wss://' : 'ws://';
    $authority = preg_replace('#^https?://#', '', $siteUrl) ?: 'localhost';
    $prefix = $basePath === '/' ? '' : rtrim($basePath, '/');
    return $scheme . $authority . $prefix . '/ws';
}

function isOpenServerLayout(string $basePath): bool
{
    return PHP_OS_FAMILY === 'Windows'
        && preg_match('#(?:^|[\\\\/])domains[\\\\/]#i', $basePath) === 1;
}

function openServerLocalWebSocketUrl(string $siteUrl, string $basePath): string
{
    $scheme = strtolower((string) parse_url($siteUrl, PHP_URL_SCHEME));
    $host = (string) parse_url($siteUrl, PHP_URL_HOST);
    if ($scheme === 'http' && $host !== '') {
        return 'ws://' . $host . ':27800';
    }

    // Нативный listener не завершает TLS. Для локальной HTTPS-установки WSS
    // должен завершаться веб-сервером на same-origin пути /ws.
    return defaultWebSocketUrl($siteUrl, $basePath);
}

$detectedSiteUrl = detectedSiteUrl();
$detectedBasePath = detectedBasePath();
$detectedOpenServer = isOpenServerLayout($basePath);
$detectedInstallMode = $detectedOpenServer && !installerIsHttps() ? 'openserver_local' : 'hosting';
$detectedWsUrl = $detectedInstallMode === 'openserver_local'
    ? openServerLocalWebSocketUrl($detectedSiteUrl, $detectedBasePath)
    : defaultWebSocketUrl($detectedSiteUrl, $detectedBasePath);
$detectedPrivateStorage = $installerEnvironment->privateStorageCandidate($basePath);
$selectedInstallMode = (string) ($_POST['install_mode'] ?? $detectedInstallMode);
if (!in_array($selectedInstallMode, ['hosting', 'openserver_local'], true)) {
    $selectedInstallMode = $detectedInstallMode;
}
$selectedWsEnabled = ((string) ($_POST['ws_enabled'] ?? '')) === '1';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verifyInstallerCsrf();
    $postedStep = (int) ($_POST['step'] ?? 0);

    if ($postedStep === 2) {
        $host = trim((string) ($_POST['db_host'] ?? 'localhost'));
        $port = (int) ($_POST['db_port'] ?? 3306);
        $database = trim((string) ($_POST['db_name'] ?? ''));
        $username = trim((string) ($_POST['db_user'] ?? ''));
        $password = (string) ($_POST['db_pass'] ?? '');
        $privateStorage = trim((string) ($_POST['private_storage_path'] ?? $detectedPrivateStorage));
        $installMode = (string) ($_POST['install_mode'] ?? $detectedInstallMode);
        if (!in_array($installMode, ['hosting', 'openserver_local'], true)) {
            $installMode = $detectedInstallMode;
        }
        $selectedInstallMode = $installMode;
        $wsEnabled = $hasMessenger && ((string) ($_POST['ws_enabled'] ?? '')) === '1';
        $selectedWsEnabled = $wsEnabled;

        try {
            $prefix = \Core\DatabasePrefix::validate((string) ($_POST['db_prefix'] ?? ''));
            putenv('DBPREFIX=' . $prefix);
            $siteUrl = normalizeSiteUrl((string) ($_POST['site_url'] ?? $detectedSiteUrl));
            $baseUrlPath = normalizeBasePath((string) ($_POST['base_path'] ?? $detectedBasePath));
            if ($hasMessenger && $wsEnabled) {
                $wsPublicUrl = $installMode === 'openserver_local'
                    ? openServerLocalWebSocketUrl($siteUrl, $baseUrlPath)
                    : normalizeWebSocketUrl(
                        (string) ($_POST['ws_public_url'] ?? defaultWebSocketUrl($siteUrl, $baseUrlPath)),
                        $siteUrl
                    );
            } else {
                $wsPublicUrl = '';
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
            $siteUrl = $detectedSiteUrl;
            $baseUrlPath = $detectedBasePath;
            $wsPublicUrl = $detectedWsUrl;
        }

        if ($host === '' || $database === '' || $username === '' || $port < 1 || $port > 65535) {
            $errors[] = 'Некорректные параметры базы данных.';
        }

        if ($errors === []) {
            try {
                $storageReal = $installerEnvironment->preparePrivateStorage($privateStorage, $basePath);
                $pdo = $installerDatabase->connectOrCreate($host, $port, $database, $username, $password);
                $installerDatabase->assertServerCompatibility($pdo);
                $existing = $installerDatabase->existingTables($pdo);
                if ($existing === []) {
                    $installerDatabase->assertSchemaPrivileges($pdo);
                    $existing = $installerDatabase->existingTables($pdo);
                }

                $appTables = array_values(array_intersect($requiredTables, $existing));
                $missing = array_values(array_diff($requiredTables, $existing));
                if ($existing === []) {
                    $installerDatabase->importSchemas($host, $port, $database, $username, $password, $schemaFiles);
                } elseif ($appTables === []) {
                    throw new RuntimeException('Для Workspace Organizer нужна отдельная пустая база данных. В указанной базе уже есть чужие таблицы.');
                } elseif ($missing !== []) {
                    throw new RuntimeException(
                        'Обнаружена существующая база старой/неполной версии. Web-установщик не изменяет существующие данные. '
                        . 'Для обновления используйте версионные миграции. Отсутствуют таблицы: ' . implode(', ', $missing)
                    );
                }

                $remaining = array_values(array_diff($requiredTables, $installerDatabase->existingTables($pdo)));
                if ($remaining !== []) {
                    throw new RuntimeException('После импорта отсутствуют таблицы: ' . implode(', ', $remaining));
                }

                $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
                if ($userCount > 0) {
                    throw new RuntimeException('В базе уже есть пользователи. Восстановите существующую установку и используйте миграции.');
                }

                $_SESSION['notes_install_db'] = [
                    'db_host' => $host,
                    'db_port' => $port,
                    'db_name' => $database,
                    'db_prefix' => $prefix,
                    'db_user' => $username,
                    'db_pass' => $password,
                    'private_storage' => $storageReal,
                    'site_url' => $siteUrl,
                    'base_path' => $baseUrlPath,
                    'install_mode' => $installMode,
                    'ws_enabled' => $wsEnabled,
                    'ws_public_url' => $wsPublicUrl,
                    'unique_key' => $installerEnvironment->randomSecret(),
                    'message_key' => $installerEnvironment->randomSecret(),
                    'ws_ticket_secret' => $installerEnvironment->randomSecret(),
                    'install_date' => date('YmdHis'),
                ];
                header('Location: install.php?step=3');
                exit;
            } catch (Throwable $e) {
                error_log('Ошибка шага БД/конфигурации установщика: ' . $e->getMessage());
                $errors[] = 'Не удалось подготовить установку: ' . $e->getMessage();
            }
        }
        $step = 2;
    } elseif ($postedStep === 3) {
        $username = strtolower(trim((string) ($_POST['admin_username'] ?? '')));
        $email = strtolower(trim((string) ($_POST['admin_email'] ?? '')));
        $password = (string) ($_POST['admin_password'] ?? '');
        $confirmation = (string) ($_POST['admin_password_confirm'] ?? '');
        $firstname = trim((string) ($_POST['admin_firstname'] ?? 'Admin'));
        $lastname = trim((string) ($_POST['admin_lastname'] ?? 'User'));

        if (preg_match('/^[a-z0-9_.-]{3,50}$/', $username) !== 1) {
            $errors[] = 'Логин: 3–50 символов, латиница, цифры, точка, _ или -.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            $errors[] = 'Укажите корректный email.';
        }
        if ($firstname === '' || mb_strlen($firstname) > 80 || $lastname === '' || mb_strlen($lastname) > 80) {
            $errors[] = 'Имя и фамилия обязательны и не должны превышать 80 символов.';
        }
        if (strlen($password) < 10) {
            $errors[] = 'Пароль должен содержать не менее 10 символов.';
        }
        if ($password !== $confirmation) {
            $errors[] = 'Пароли не совпадают.';
        }

        $db = $_SESSION['notes_install_db'] ?? null;
        if (!is_array($db)) {
            $errors[] = 'Сессия установки потеряна. Вернитесь к настройке базы данных.';
        }

        if ($errors === []) {
            try {
                putenv('DBPREFIX=' . \Core\DatabasePrefix::validate((string) ($db['db_prefix'] ?? '')));
                $pdo = $installerDatabase->connect(
                    (string) $db['db_host'],
                    (int) $db['db_port'],
                    (string) $db['db_name'],
                    (string) $db['db_user'],
                    (string) $db['db_pass']
                );
                $exists = $pdo->prepare('SELECT id FROM users WHERE username = :username OR email = :email LIMIT 1');
                $exists->execute([':username' => $username, ':email' => $email]);
                if ($exists->fetch()) {
                    throw new RuntimeException('Пользователь с таким логином или email уже существует.');
                }

                $pdo->beginTransaction();
                try {
                    $installerDatabase->createAdminUser($pdo, $username, $email, $password, $firstname, $lastname);
                    $installerEnvironment->writeEnvironmentFile($envFile, $db);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if (is_file($envFile)) {
                        @unlink($envFile);
                    }
                    throw $e;
                }

                $step = 4;
                $installationCompleted = true;
                $installedAppUrl = appUrl((string) $db['site_url'], (string) $db['base_path']);
                $successMessage = 'Установка завершена: база, private storage, секреты и первый администратор готовы.';
            } catch (Throwable $e) {
                error_log('Ошибка шага администратора/завершения установщика: ' . $e->getMessage());
                $errors[] = 'Не удалось завершить установку: ' . $e->getMessage();
                $step = 3;
            }
        } else {
            $step = 3;
        }
    }
}

$requirements = $installerEnvironment->requirements($basePath, $schemaFiles, $packagedModules);
$optionalCapabilities = $installerEnvironment->optionalCapabilities($basePath, $packagedModules);
if ($step === 1) {
    foreach ($requirements as $label => $ok) {
        if (!$ok) {
            $errors[] = 'Не выполнено требование: ' . $label;
        }
    }
    if ($needsPrivateStorage && $detectedPrivateStorage === '') {
        $warnings[] = 'Автоматически подобрать private storage вне web-root не удалось. На следующем шаге укажите абсолютный writable путь из панели хостинга.';
    }

    $maxExecution = (int) ini_get('max_execution_time');
    if ($hasMessenger && $maxExecution > 0 && $maxExecution < 7) {
        $warnings[] = 'max_execution_time меньше 7 секунд. Для устойчивого Long Poll нужен лимит хотя бы 7 секунд.';
    }

    $productUploadLimit = 10 * 1024 * 1024;
    $uploadLimit = $installerEnvironment->iniBytes('upload_max_filesize');
    $postLimit = $installerEnvironment->iniBytes('post_max_size');
    if ($uploadLimit > 0 && $uploadLimit < $productUploadLimit) {
        $warnings[] = 'upload_max_filesize ограничен значением ' . \Core\HostingCompatibility::iniValue('upload_max_filesize')
            . ': фактический максимальный размер вложения будет ниже продуктового лимита 10 МБ.';
    }
    if ($postLimit > 0 && $postLimit < $productUploadLimit) {
        $warnings[] = 'post_max_size ограничен значением ' . \Core\HostingCompatibility::iniValue('post_max_size')
            . ': большие вложения не дойдут до приложения.';
    }

    $maxFileUploads = (int) \Core\HostingCompatibility::iniValue('max_file_uploads');
    if ($maxFileUploads > 0 && $maxFileUploads < 10) {
        $warnings[] = 'max_file_uploads=' . $maxFileUploads
            . ': за один запрос можно будет загрузить меньше 10 вложений.';
    }

    $memoryLimit = \Core\HostingCompatibility::memoryLimitBytes();
    if ($memoryLimit !== null && $memoryLimit < \Core\HostingCompatibility::RECOMMENDED_MEMORY_BYTES) {
        $warnings[] = 'memory_limit=' . \Core\HostingCompatibility::iniValue('memory_limit')
            . ': система запустится, но обработка крупных изображений и обновление могут упираться в память. '
            . 'Рекомендуется не менее 128 МБ на PHP-процесс.';
    }
    if ($detectedOpenServer) {
        $warnings[] = 'OpenServer обнаружен: Messenger сразу работает через HTTP Long Poll. '
            . 'WebSocket можно включить на следующем шаге как необязательное ускорение.';
    }
}

$csrf = htmlspecialchars((string) $_SESSION['notes_install_csrf'], ENT_QUOTES, 'UTF-8');
$cspNonce = htmlspecialchars(\Core\SecurityHeaders::nonce(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Установка Workspace Organizer</title>
    <style nonce="<?= $cspNonce ?>">
        :root{color-scheme:light;font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;--primary:#2563eb;--border:#d9e0e8;--muted:#657284}*{box-sizing:border-box}body{margin:0;padding:24px;color:#1f2937;background:#f4f6f9}.card{width:min(760px,100%);margin:24px auto;padding:30px;background:#fff;border:1px solid var(--border);border-radius:18px;box-shadow:0 16px 45px rgba(31,41,55,.08)}h1{margin:0 0 8px;font-size:clamp(24px,4vw,32px)}h2{margin:26px 0 14px;font-size:20px}p{color:var(--muted);line-height:1.55}.steps{display:flex;gap:8px;margin:22px 0}.steps span{flex:1;height:6px;background:#e7ebf0;border-radius:99px}.steps span.active{background:var(--primary)}.notice{margin:14px 0;padding:12px 14px;border-radius:10px;line-height:1.45}.error{color:#8b2525;background:#fff1f1;border:1px solid #efcaca}.warning{color:#79520c;background:#fff8e7;border:1px solid #f1dfac}.success{color:#1f683e;background:#edf9f2;border:1px solid #c9e8d5}label{display:block;margin:14px 0;font-size:13px;font-weight:650}input{width:100%;margin-top:6px;padding:11px 12px;font:inherit;border:1px solid #cbd3dd;border-radius:9px;background:#fff}fieldset{margin:18px 0;padding:16px;border:1px solid var(--border);border-radius:12px}legend{padding:0 8px;font-weight:700}small{display:block;margin-top:5px;color:var(--muted);font-weight:400;line-height:1.4}button,.button{display:inline-flex;justify-content:center;align-items:center;min-height:44px;padding:10px 16px;color:#fff;background:var(--primary);border:0;border-radius:9px;text-decoration:none;cursor:pointer;font:inherit;font-weight:650}button{width:100%;margin-top:10px}ul{padding-left:22px}li{margin:8px 0}.ok{color:#237046}.fail{color:#a43434}code{padding:2px 5px;background:#f2f4f7;border-radius:5px}.summary{padding:14px;background:#f8fafc;border:1px solid var(--border);border-radius:12px}.mode-grid{display:grid;gap:10px}.mode-option{display:flex;align-items:flex-start;gap:10px;margin:0;padding:12px;border:1px solid var(--border);border-radius:10px;background:#f8fafc;cursor:pointer}.mode-option input{width:auto;margin:3px 0 0;flex:0 0 auto}.mode-option span{min-width:0}.mode-option strong{display:block}.mode-option small{margin-top:3px}.inline-note{margin:10px 0 0;padding:10px 12px;border-radius:9px;background:#eef6ff;color:#365b84;font-size:12px;line-height:1.45}@media(max-width:600px){body{padding:10px}.card{margin:8px auto;padding:20px;border-radius:14px}}
    </style>
</head>
<body>
<main class="card">
    <h1>Workspace Organizer — установка</h1>
    <p>Новая установка рассчитана на обычный PHP/MySQL-хостинг: мастер сам создаёт схему, private storage, секреты, конфигурацию домена и первого администратора. Composer и каталог <code>vendor/</code> для runtime не нужны.</p>
    <div class="steps" aria-label="Шаг <?= $step ?> из 4"><?php for ($i=1;$i<=4;$i++): ?><span class="<?= $i <= $step ? 'active' : '' ?>"></span><?php endfor; ?></div>
    <?php foreach ($errors as $error): ?><div class="notice error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endforeach; ?>
    <?php foreach ($warnings as $warning): ?><div class="notice warning"><?= htmlspecialchars($warning, ENT_QUOTES, 'UTF-8') ?></div><?php endforeach; ?>
    <?php if ($successMessage !== ''): ?><div class="notice success"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <?php if ($step === 1): ?>
        <h2>1. Проверка хостинга</h2>
        <p><strong>Обязательные требования</strong></p>
        <ul><?php foreach ($requirements as $label => $ok): ?><li class="<?= $ok ? 'ok' : 'fail' ?>"><?= $ok ? '✓' : '✕' ?> <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?></ul>
        <p><strong>Необязательные ускорения</strong></p>
        <ul><?php foreach ($optionalCapabilities as $label => $capability): ?><li class="<?= $capability['available'] ? 'ok' : '' ?>"><?= $capability['available'] ? '✓' : '—' ?> <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?><small><?= htmlspecialchars($capability['message'], ENT_QUOTES, 'UTF-8') ?></small></li><?php endforeach; ?></ul>
        <div class="summary"><strong>Автоопределение</strong><p>Профиль: <code><?= $detectedInstallMode === 'openserver_local' ? 'OpenServer local' : 'Обычный хостинг / production' ?></code><br>Сайт: <code><?= htmlspecialchars(appUrl($detectedSiteUrl,$detectedBasePath), ENT_QUOTES, 'UTF-8') ?></code><br>Messenger: <code>HTTP Long Poll</code> — основной transport<br>WebSocket: <code>необязательный ускоритель</code><br>Long Poll timeout: <code><?= $installerEnvironment->longPollTimeoutSeconds() ?> с</code><br>Private storage: <code><?= htmlspecialchars($detectedPrivateStorage !== '' ? $detectedPrivateStorage : 'нужно указать', ENT_QUOTES, 'UTF-8') ?></code></p></div>
        <?php if ($errors === []): ?><a class="button" href="?step=2">Продолжить</a><?php endif; ?>
    <?php elseif ($step === 2): ?>
        <h2>2. База и окружение</h2>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="step" value="2">
            <fieldset><legend>Профиль установки</legend>
                <div class="mode-grid">
                    <label class="mode-option">
                        <input type="radio" name="install_mode" value="openserver_local" <?= $selectedInstallMode === 'openserver_local' ? 'checked' : '' ?>>
                        <span><strong>OpenServer / локальная Windows-установка</strong><small>Messenger сразу работает через Long Poll. WebSocket можно включить ниже как локальное ускорение.</small></span>
                    </label>
                    <label class="mode-option">
                        <input type="radio" name="install_mode" value="hosting" <?= $selectedInstallMode === 'hosting' ? 'checked' : '' ?>>
                        <span><strong>Хостинг / production</strong><small>Long Poll не требует фоновых процессов или WebSocket proxy. WebSocket можно включить только если хостинг это поддерживает.</small></span>
                    </label>
                </div>
                <?php if ($detectedOpenServer): ?><p class="inline-note">Обнаружена структура OpenServer/OSPanel <code>domains\...</code>. Дополнительная настройка для Messenger не требуется: Long Poll работает через обычный HTTP. WebSocket можно включить ниже для уменьшения задержки.</p><?php endif; ?>
            </fieldset>
            <fieldset><legend>MySQL</legend>
                <label>Хост<input name="db_host" value="<?= htmlspecialchars((string)($_POST['db_host'] ?? 'localhost'),ENT_QUOTES,'UTF-8') ?>" required></label>
                <label>Порт<input name="db_port" type="number" value="<?= (int)($_POST['db_port'] ?? 3306) ?>" min="1" max="65535" required></label>
                <label>Имя базы<input name="db_name" value="<?= htmlspecialchars((string)($_POST['db_name'] ?? ''),ENT_QUOTES,'UTF-8') ?>" pattern="[A-Za-z0-9_]{1,64}" required></label>
                <label>Префикс таблиц<input name="db_prefix" value="<?= htmlspecialchars((string)($_POST['db_prefix'] ?? ''),ENT_QUOTES,'UTF-8') ?>" pattern="[a-z][a-z0-9_]{0,14}_" maxlength="16" placeholder="test_"><small>Для общей БД задайте отдельный префикс каждой установки. Пустое значение — существующие таблицы без префикса.</small></label>
                <label>Пользователь<input name="db_user" value="<?= htmlspecialchars((string)($_POST['db_user'] ?? ''),ENT_QUOTES,'UTF-8') ?>" required></label>
                <label>Пароль<input name="db_pass" type="password" autocomplete="new-password"></label>
            </fieldset>
            <fieldset><legend>Автонастройка приложения</legend>
                <label>Private storage<input name="private_storage_path" value="<?= htmlspecialchars((string)($_POST['private_storage_path'] ?? $detectedPrivateStorage),ENT_QUOTES,'UTF-8') ?>" required><small>Абсолютный путь вне document root.</small></label>
                <label>SITEURL<input name="site_url" value="<?= htmlspecialchars((string)($_POST['site_url'] ?? $detectedSiteUrl),ENT_QUOTES,'UTF-8') ?>" required></label>
                <label>BASE_PATH<input name="base_path" value="<?= htmlspecialchars((string)($_POST['base_path'] ?? $detectedBasePath),ENT_QUOTES,'UTF-8') ?>" required></label>
                <?php if ($hasMessenger): ?>
                    <label class="mode-option">
                        <input id="ws-enabled" type="checkbox" name="ws_enabled" value="1" <?= $selectedWsEnabled ? 'checked' : '' ?>>
                        <span><strong>Использовать WebSocket-ускорение</strong><small>Необязательно. Без него весь Messenger работает через Long Poll. Включайте только если можете запустить отдельный процесс и, для HTTPS, настроить reverse proxy.</small></span>
                    </label>
                    <label id="ws-public-url-field">WS_PUBLIC_URL<input id="ws-public-url" name="ws_public_url" value="<?= htmlspecialchars((string)($_POST['ws_public_url'] ?? $detectedWsUrl),ENT_QUOTES,'UTF-8') ?>" data-hosting-default="<?= htmlspecialchars(defaultWebSocketUrl($detectedSiteUrl, $detectedBasePath), ENT_QUOTES, 'UTF-8') ?>"><small>Используется только при включённом WebSocket. OpenServer + HTTP: <code>ws://&lt;SITEURL host&gt;:27800</code>; HTTPS/production: <code>wss://.../ws</code>.</small></label>
                <?php endif; ?>
            </fieldset><button type="submit">Подготовить проект</button>
        </form>
    <?php elseif ($step === 3): ?>
        <h2>3. Первый администратор</h2>
        <p><code>.env</code> будет создан только после успешного создания администратора.</p>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="step" value="3">
            <label>Имя<input name="admin_firstname" value="Admin" maxlength="80" required></label>
            <label>Фамилия<input name="admin_lastname" value="User" maxlength="80" required></label>
            <label>Логин<input name="admin_username" minlength="3" maxlength="50" pattern="[a-z0-9_.-]{3,50}" required autocomplete="username"></label>
            <label>Email<input name="admin_email" type="email" maxlength="190" required autocomplete="email"></label>
            <label>Пароль<input name="admin_password" type="password" minlength="10" required autocomplete="new-password"></label>
            <label>Повтор пароля<input name="admin_password_confirm" type="password" minlength="10" required autocomplete="new-password"></label>
            <button type="submit">Завершить установку</button>
        </form>
    <?php else: ?>
        <h2>4. Готово</h2>
        <p>Схема БД, private storage, секреты, <code>.env</code> и первый администратор созданы. Повторный запуск установщика автоматически закрыт.</p>
        <?php if ($hasMessenger && empty($db['ws_enabled'])): ?>
            <div class="notice success"><strong>Messenger готов:</strong> основной Long Poll transport уже работает через обычный HTTP. WebSocket не включён и для работы Messenger не требуется.</div>
        <?php elseif ($hasMessenger && (($db['install_mode'] ?? 'hosting') === 'openserver_local')): ?>
            <div class="notice success"><strong>Messenger готов:</strong> Long Poll уже работает. Дополнительно включено WebSocket-ускорение <code><?= htmlspecialchars((string)($db['ws_public_url'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code>. Для него в отдельном терминале запустите <code>php ws_server/server.php start</code>. Проверка: <code>php ws_server/server.php status</code> и <code>php bin/ws_doctor.php</code>.</div>
        <?php elseif ($hasMessenger): ?>
            <p>Messenger уже работает через Long Poll. Для включённого WebSocket-ускорения запустите <code>php ws_server/server.php start</code> через systemd/Supervisor/панель и при HTTPS проксируйте публичный <code>/ws</code> на локальный <code>WS_PORT</code>.</p>
        <?php endif; ?>
        <a class="button" href="<?= htmlspecialchars($installedAppUrl !== '' ? $installedAppUrl : '/', ENT_QUOTES, 'UTF-8') ?>">Открыть Workspace Organizer</a>
    <?php endif; ?>
</main>

<script nonce="<?= $cspNonce ?>">
(() => {
    const wsInput = document.getElementById('ws-public-url');
    const wsEnabled = document.getElementById('ws-enabled');
    const wsField = document.getElementById('ws-public-url-field');
    const radios = Array.from(document.querySelectorAll('input[name="install_mode"]'));
    if (!wsInput || !wsEnabled || !wsField || radios.length === 0) return;

    const siteInput = document.querySelector('input[name="site_url"]');
    const basePathInput = document.querySelector('input[name="base_path"]');
    let hostingValue = wsInput.value;

    const openServerSocketUrl = () => {
        try {
            const site = new URL(String(siteInput?.value || window.location.origin).trim());
            if (site.protocol === 'http:') {
                return 'ws://' + site.hostname + ':27800';
            }
            const basePath = '/' + String(basePathInput?.value || '/').replace(/^\/+|\/+$/g, '');
            const normalizedBase = basePath === '/' ? '' : basePath;
            return 'wss://' + site.host + normalizedBase + '/ws';
        } catch (error) {
            return wsInput.dataset.hostingDefault || '';
        }
    };

    const applyMode = () => {
        const enabled = wsEnabled.checked;
        const mode = radios.find((radio) => radio.checked)?.value || 'hosting';

        wsField.hidden = !enabled;
        wsInput.disabled = !enabled;
        wsInput.required = enabled;

        if (!enabled) {
            wsInput.readOnly = false;
            return;
        }

        if (mode === 'openserver_local') {
            if (!wsInput.readOnly) hostingValue = wsInput.value;
            wsInput.value = openServerSocketUrl();
            wsInput.readOnly = true;
        } else {
            wsInput.readOnly = false;
            wsInput.value = hostingValue || wsInput.dataset.hostingDefault || openServerSocketUrl();
        }
    };

    radios.forEach((radio) => radio.addEventListener('change', applyMode));
    wsEnabled.addEventListener('change', applyMode);
    siteInput?.addEventListener('input', () => {
        if (radios.find((radio) => radio.checked)?.value === 'openserver_local') applyMode();
    });
    basePathInput?.addEventListener('input', () => {
        if (radios.find((radio) => radio.checked)?.value === 'openserver_local') applyMode();
    });
    applyMode();
})();
</script>
</body>
</html>
<?php
if ($installationCompleted) {
    unset($_SESSION['notes_install_in_progress'], $_SESSION['notes_install_db'], $_SESSION['notes_install_csrf']);
}
