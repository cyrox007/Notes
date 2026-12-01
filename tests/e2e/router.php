<?php

declare(strict_types=1);

$defaultRoot = dirname(__DIR__, 2);
$configuredRoot = trim((string) getenv('E2E_APP_ROOT'));
$root = $configuredRoot !== '' ? (realpath($configuredRoot) ?: '') : $defaultRoot;
if ($root === '' || !is_dir($root)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Некорректный E2E_APP_ROOT';
    return true;
}
$path = rawurldecode((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));

$configuredBasePath = getenv('BASE_PATH');
if (!is_string($configuredBasePath) || trim($configuredBasePath) === '') {
    $envFile = $root . '/.env';
    if (is_file($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_starts_with($line, 'BASE_PATH=')) {
                continue;
            }

            $configuredBasePath = trim(substr($line, strlen('BASE_PATH=')));
            $configuredBasePath = trim($configuredBasePath, " \t\n\r\0\x0B\"'");
            break;
        }
    }
}

$baseSegment = trim((string) $configuredBasePath, '/');
$basePath = $baseSegment !== '' ? '/' . $baseSegment : '';
$publicPath = $path;

if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
    $publicPath = substr($path, strlen($basePath)) ?: '/';
}

// Mirror the production source/package boundary from .htaccess. Browser E2E must
// never pass merely because the PHP development server exposes repository files
// that Apache/Nginx production is expected to keep private.
$trimmedPublicPath = ltrim($publicPath, '/');
// Только одноразовый стенд: различаем потерю multipart-части и ошибку PHP.
// Не журналируем имя, путь, содержимое файла, заголовки целиком или параметры.
if (getenv('CI') === 'true'
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && rtrim($trimmedPublicPath, '/') === 'files/upload') {
    $part = $_FILES['file'] ?? null;
    error_log('[E2E upload] ' . json_encode([
        'multipart' => str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data'),
        'has_file_part' => is_array($part),
        'upload_error' => is_array($part) ? (int) ($part['error'] ?? UPLOAD_ERR_NO_FILE) : null,
        'has_file_bytes' => is_array($part) && (int) ($part['size'] ?? 0) > 0,
    ], JSON_THROW_ON_ERROR));
}
// Только изолированный CI: моделируем запрос, уже получивший общий барьер
// до захвата PHP-сессии. Параллельная операторская операция должна дождаться
// его завершения без взаимной блокировки. В рабочем роутере такого маршрута нет.
if (getenv('CI') === 'true' && getenv('E2E_BACKUP_SESSION_PROBE') === '1'
    && $trimmedPublicPath === '__e2e/backup-session-probe') {
    require_once $root . '/core/Environment.php';
    \Core\Environment::load($root . '/.env');
    if (getenv('DBHOST') !== '127.0.0.1' || getenv('DBNAME') !== 'ajax_browser_lifecycle'
        || getenv('PRIVATE_STORAGE_PATH') !== '/tmp/workspace-ajax-browser') {
        http_response_code(404);
        return true;
    }
    require_once $root . '/app/services/MaintenanceModeService.php';
    require_once $root . '/core/OperatorRequestBarrier.php';
    $maintenance = new \App\Services\MaintenanceModeService(null, $root);
    $ready = '/tmp/workspace-ajax-browser/updates/.backup-session-probe-ready';
    $ok = false;
    try {
        if (!\Core\OperatorRequestBarrier::admit($maintenance)) {
            throw new RuntimeException('Общий барьер недоступен до начала операции');
        }
        if (file_put_contents($ready, 'ready', LOCK_EX) === false) {
            throw new RuntimeException('Не удалось опубликовать готовность запроса');
        }
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            clearstatcache();
            $state = $maintenance->state();
            if ($state['active'] && $state['valid']) break;
            usleep(20000);
        } while (hrtime(true) < $deadline);
        if (!$state['active'] || !$state['valid']) {
            throw new RuntimeException('Операторская операция не вошла в обслуживание');
        }
        // Прочитать именно действующую сессию, не меняя её содержимое.
        $ok = session_start(['use_strict_mode' => 1, 'read_and_close' => true])
            && (int) ($_SESSION['user_id'] ?? 0) > 0;
    } catch (Throwable $error) {
        error_log('[E2E backup session probe] ' . get_debug_type($error));
    } finally {
        if (is_file($ready)) unlink($ready);
    }
    http_response_code($ok ? 200 : 500);
    header('Content-Type: application/json');
    echo json_encode(['sessionRead' => $ok]);
    return true;
}
$firstSegment = explode('/', $trimmedPublicPath, 2)[0] ?? '';
$privateSegments = [
    'app', 'bin', 'core', 'database', 'development', 'docs', 'modules', 'vendor', 'ws_server',
    '.github', '.git', '.logs',
];
$privateRootFiles = [
    '.env', 'default.env', 'composer.json', 'composer.lock', '.gitignore',
    'README.md', 'CHANGELOG.md', 'TASKS_MODULE_README.md',
];

if (
    in_array($firstSegment, $privateSegments, true)
    || in_array($trimmedPublicPath, $privateRootFiles, true)
    || str_starts_with($trimmedPublicPath, '.env.')
) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo '404 Page Not Found';
    return true;
}

// Let the PHP development server return existing root-install assets directly.
// For subdirectory installs the physical file does not live under /workspace,
// so the router streams the validated repository file itself. Never resolve
// dot-segments or paths outside the repository root.
if ($publicPath !== '/' && !str_contains($publicPath, "\0") && !str_contains($publicPath, '..')) {
    $candidate = realpath($root . $publicPath);
    $realRoot = realpath($root);
    if (
        $candidate !== false
        && $realRoot !== false
        && str_starts_with($candidate, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        && is_file($candidate)
    ) {
        if ($publicPath === $path) {
            return false;
        }

        // Apache/FPM исполняет опубликованный PHP-вход продолжения. В стенде
        // с BASE_PATH его нельзя отдавать как статический исходный текст.
        if (preg_match('~^/update-continuations/[a-f0-9]{32}\.php$~D', $publicPath) === 1
            || ($publicPath === '/prepare-1.1.php' && getenv('E2E_ADMIN_PREPARATION') === '1')) {
            require $candidate;
            return true;
        }

        // Do not rely on mime_content_type() for browser executable assets: on
        // many Linux runners .js is reported as text/plain, which modern Chromium
        // refuses to execute under strict MIME checking.
        $extension = strtolower((string) pathinfo($candidate, PATHINFO_EXTENSION));
        $mimeTypes = [
            'js' => 'application/javascript; charset=utf-8',
            'mjs' => 'application/javascript; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            'html' => 'text/html; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'ico' => 'image/x-icon',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
        ];
        $mime = $mimeTypes[$extension] ?? null;
        if ($mime === null && function_exists('mime_content_type')) {
            $detected = mime_content_type($candidate);
            if (is_string($detected) && $detected !== '') {
                $mime = $detected;
            }
        }
        header('Content-Type: ' . ($mime ?? 'application/octet-stream'));

        $size = filesize($candidate);
        if ($size !== false) {
            header('Content-Length: ' . $size);
        }
        readfile($candidate);
        return true;
    }
}

$configuredSupportRoot = trim((string) getenv('E2E_SUPPORT_ROOT'));
$supportRoot = $configuredSupportRoot !== '' ? (realpath($configuredSupportRoot) ?: '') : $root;
$licenseFixture = $supportRoot !== '' ? $supportRoot . '/tests/support/ci_license_fixture.php' : '';

if ($licenseFixture !== '' && is_file($licenseFixture)) {
    require_once $licenseFixture;
    workspaceEnsureCiLicense();
}

require $root . '/index.php';
