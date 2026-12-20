<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/RuntimeAutoloader.php';
\Core\RuntimeAutoloader::register($root);

// Тестовый HTTP-вход поднимается только на loopback процессом этого сценария.
if (PHP_SAPI === 'cli-server') {
    if (getenv('WORKSPACE_HTTP_TEST') !== '1' || !str_contains((string) getenv('DBNAME'), 'test')
        || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
        http_response_code(404);
        exit;
    }
    require_once $root . '/core/Config.php';
    $router = \Core\Router::getInstance();
    if (!defined('SITEPATH')) define('SITEPATH', $root);
    $registry = \Core\ModuleRegistry::discover($root . '/modules', \Core\Version::VERSION);
    \Core\ModuleRuntimeLoader::boot($registry, getenv('WORKSPACE_HTTP_WORK_ROLES') === '1' ? ['tasks', 'files', 'notes', 'calendar', 'boards', 'workspaces'] : ['profile', 'workspaces'])->registerRoutes($router);
    $router->add('GET', '/auth/login', [\App\Controllers\ProfileController::class, 'index'], [], 'authpage');
    $router->add('GET', '/module-assets', [\Core\ModuleAssetController::class, 'serve'], [], 'module_asset');
    $router->dispatch();
    return;
}

require_once $root . '/core/PrefixPDO.php';
require_once $root . '/core/WorkspaceAccessProvider.php';
require_once $root . '/modules/workspaces/WorkspaceService.php';
require_once $root . '/core/WorkspaceCalendarLinkTargetProvider.php';
require_once $root . '/modules/tasks/TasksCalendarLinkProvider.php';
require_once $root . '/modules/admin/services/AdminUserService.php';

use Core\DatabaseManager;
use Core\PrefixPDO;
use Modules\Workspaces\WorkspaceService;
use Modules\Tasks\TaskApiTokenService;
use Core\ScopedApiTokenProvider;

function wsAssert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function wsDenied(callable $operation): void {
    try { $operation(); } catch (DomainException $e) {
        wsAssert(in_array($e->getCode(), [403,404], true), 'Неверный отказ'); return;
    }
    throw new RuntimeException('Ожидался отказ доступа');
}

function wsHttp(string $name, string $user, string $pass, string $prefix, PrefixPDO $pdo, bool $workRoles = false): void
{
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    wsAssert(is_resource($listener), 'Не удалось зарезервировать HTTP-порт');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $dir = sys_get_temp_dir() . '/notes-ws-http-' . bin2hex(random_bytes(8));
    wsAssert(mkdir($dir, 0700), 'Не удалось создать каталог тестовой сессии');
    $process = null;
    $sessions = [];
    $token = bin2hex(random_bytes(32));
    try {
        foreach ([1, 2, 4, 5] as $actor) {
            $sessions[$actor] = bin2hex(random_bytes(16));
            file_put_contents($dir . '/sess_' . $sessions[$actor],
                'auth|b:1;user_id|' . serialize($actor) . '_csrf_token|' . serialize($token));
        }
        $log = $dir . '/server.log';
        $serviceLog = $dir . '/service-events.jsonl';
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'session.save_path=' . $dir, '-d', 'session.name=PHPSESSID',
            '-d', 'session.serialize_handler=php', '-S', $address, __FILE__],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes, dirname(__DIR__, 2), array_replace(getenv(), [
                'WORKSPACE_HTTP_TEST' => '1', 'WORKSPACE_HTTP_WORK_ROLES' => $workRoles ? '1' : '0', 'BASE_PATH' => '/notes-test/', 'DBDRIVER' => 'mysql',
                'DBNAME' => $name, 'DBUSER' => $user, 'DBPASS' => $pass, 'DBPREFIX' => $prefix,
                'SERVICE_LOG_PATH' => $serviceLog,
                'RATE_LIMIT_STORAGE_PATH' => $dir, 'API_V1_CREDENTIAL_ATTEMPTS_PER_MINUTE' => '600',
                'TRUSTED_PROXY_IPS' => '',
                'DBHOST' => getenv('TEST_DB_HOST') ?: '127.0.0.1', 'DBPORT' => getenv('TEST_DB_PORT') ?: '3306',
            ]));
        wsAssert(is_resource($process), 'Не удалось запустить HTTP-сервер');
        $socket = false;
        for ($i = 0; $i < 100; ++$i) {
            $socket = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
            if ($socket !== false) break;
            usleep(20000);
        }
        wsAssert(is_resource($socket), 'Тестовый HTTP-сервер не отвечает');
        fclose($socket);

        $call = static function (int $status, string $method, string $path, ?int $actor = null,
            ?array $payload = null, bool $csrf = true, ?string $bearer = null, string $base = '/api/workspaces', bool $form = false) use ($address, $sessions, $token): array {
            $headers = ['Accept: application/json'];
            if ($actor !== null) $headers[] = 'Cookie: PHPSESSID=' . $sessions[$actor];
            if ($bearer !== null) $headers[] = 'Authorization: Bearer ' . $bearer;
            if ($payload !== null) $headers[] = $form ? 'Content-Type: application/x-www-form-urlencoded' : 'Content-Type: application/json';
            if ($csrf) $headers[] = 'X-CSRF-Token: ' . $token;
            $context = stream_context_create(['http' => [
                'method' => $method, 'header' => $headers, 'timeout' => 5, 'ignore_errors' => true,
                'follow_location' => 0, 'content' => $payload === null ? '' : ($form ? http_build_query($payload) : json_encode($payload, JSON_THROW_ON_ERROR)),
            ]]);
            $body = file_get_contents('http://' . $address . '/notes-test' . $base . $path, false, $context);
            $responseHeaders = http_get_last_response_headers() ?? [];
            wsAssert(is_string($body) && preg_match('~^HTTP/\S+ ' . $status . '\b~', $responseHeaders[0] ?? '') === 1,
                "$method $path: ожидался $status, получен " . ($responseHeaders[0] ?? 'нет ответа'));
            wsAssert(in_array('Content-Type: application/json; charset=utf-8', $responseHeaders, true), 'Ожидался JSON');
            if (in_array($base, ['/api/v1/workspaces', '/api/v1/notes'], true)) {
                wsAssert(in_array('Cache-Control: no-store, private', $responseHeaders, true), 'Внешний ответ не кешируется');
            }
            if ($status === 429) {
                $retryHeaders = array_values(preg_grep('/^Retry-After: [0-9]+$/iD', $responseHeaders));
                wsAssert(count($retryHeaders) === 1 && (int) substr($retryHeaders[0], strlen('Retry-After: ')) >= 1
                    && (int) substr($retryHeaders[0], strlen('Retry-After: ')) <= 60, 'Неверный Retry-After');
            }
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        };

        $fixturePath = '/' . str_repeat('ab', 16);
        $external = '/api/v1/workspaces';
        require_once dirname(__DIR__, 2) . '/modules/tasks/services/TaskApiTokenService.php';
        $keys = new TaskApiTokenService(DatabaseManager::forConnection($pdo));
        $call(401, 'GET', $fixturePath, actor: 1, base: $external);
        if (!$workRoles) {
            $reader = $keys->issue(1, 'Изолированный ключ', 1, ScopedApiTokenProvider::SCOPE_WORKSPACES_READ);
            $call(503, 'GET', $fixturePath, bearer: $reader['token'], base: $external);
            $keys->revoke(1, $reader['id']);
        }

        if ($workRoles) {
            $roleWorkspace = $fixturePath;
            $keyBase = '/tasks/api-tokens';
            $keyForm = ['name' => 'Внешнее чтение', 'days' => '7', 'scope' => ScopedApiTokenProvider::SCOPE_WORKSPACES_READ];
            $call(403, 'POST', '/', 1, $keyForm, false, base: $keyBase, form: true);
            $pdo->exec("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id
                WHERE rp.role_id=1 AND p.code='workspaces.use'");
            try {
                $call(403, 'POST', '/', 1, $keyForm, base: $keyBase, form: true);
            } finally {
                $pdo->exec("INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='workspaces.use'");
            }
            $reader = $call(201, 'POST', '/', 1, $keyForm, base: $keyBase, form: true)['created'];
            wsAssert($reader['scope'] === ScopedApiTokenProvider::SCOPE_WORKSPACES_READ,
                'Форма выпустила ключ не той области');
            $taskKey = $keys->issue(1, 'Штатный ключ Tasks', 1, TaskApiTokenService::SCOPE_WRITE);
            $call(401, 'GET', $roleWorkspace, bearer: $taskKey['token'], base: $external);
            $call(401, 'GET', '/', bearer: $reader['token'], base: '/api/v1/tasks');
            $call(401, 'GET', $roleWorkspace, bearer: $reader['token']);
            $metadata = $call(200, 'GET', $roleWorkspace, bearer: $reader['token'], base: $external);
            wsAssert(array_keys($metadata) === ['api_version', 'uid', 'name', 'version', 'role', 'state']
                && $metadata['uid'] === substr($roleWorkspace, 1) && $metadata['role'] === 'owner',
                'Внешний маршрут выдаёт только согласованные метаданные');
            $outsider = $keys->issue(4, 'Ключ пользователя вне пространства', 1, ScopedApiTokenProvider::SCOPE_WORKSPACES_READ);
            $call(404, 'GET', $roleWorkspace, bearer: $outsider['token'], base: $external);
            $pdo->exec("UPDATE users SET account_status='blocked' WHERE id=1");
            try {
                $call(403, 'GET', $roleWorkspace, bearer: $reader['token'], base: $external);
            } finally {
                $pdo->exec("UPDATE users SET account_status='active' WHERE id=1");
            }
            // Право на предметный объект не расширяется даже специальным ключом записи.
            $archiveScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_ARCHIVE;
            $archiveOwner = $keys->issue(1, 'Архивирование владельцем', 1, $archiveScope);
            $archiveOutsider = $keys->issue(4, 'Архивирование чужого пространства', 1, $archiveScope);
            $archivePath = $roleWorkspace . '/archive';
            $archiveInput = ['expected_version' => $metadata['version'], 'command_id' => 'http-archive-acl'];
            $call(404, 'POST', $archivePath, payload: $archiveInput, bearer: $archiveOutsider['token'], base: $external);
            $pdo->exec("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id
                WHERE rp.role_id=1 AND p.code='workspaces.use'");
            try {
                $call(403, 'POST', $archivePath, payload: $archiveInput, bearer: $archiveOwner['token'], base: $external);
            } finally {
                $pdo->exec("INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='workspaces.use'");
            }

            // Создание через Bearer использует ту же предметную команду и квитанцию, что и сессия.
            $createScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_CREATE;
            $createForm = ['name' => 'Создание пространства', 'days' => '1', 'scope' => $createScope];
            $createOwner = $call(201, 'POST', '/', 1, $createForm, base: $keyBase, form: true)['created'];
            wsAssert($createOwner['scope'] === $createScope, 'Неверная область ключа создания');
            $createOther = $keys->issue(4, 'Создание другим владельцем', 1, $createScope);
            $externalUid = bin2hex(random_bytes(16));
            $externalCreate = ['uid' => $externalUid, 'name' => 'Создание через API', 'command_id' => 'http-external-create'];
            $call(401, 'POST', '/', 1, $externalCreate, base: $external);
            foreach ([$reader, $archiveOwner, $taskKey] as $wrongKey) {
                $call(401, 'POST', '/', payload: $externalCreate, bearer: $wrongKey['token'], base: $external);
            }
            $call(422, 'POST', '/', payload: $externalCreate + ['owner_user_id' => 4],
                bearer: $createOwner['token'], base: $external);
            $call(422, 'POST', '/', payload: array_replace($externalCreate, ['uid' => 'invalid']),
                bearer: $createOwner['token'], base: $external);
            $call(422, 'POST', '/', payload: array_replace($externalCreate, ['name' => ' ']),
                bearer: $createOwner['token'], base: $external);
            $pdo->exec("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id
                WHERE rp.role_id=1 AND p.code='workspaces.use'");
            try {
                $call(403, 'POST', '/', payload: $externalCreate, bearer: $createOwner['token'], base: $external);
            } finally {
                $pdo->exec("INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='workspaces.use'");
            }
            $createReceipt = ['api_version' => 'v1', 'success' => true, 'uid' => $externalUid, 'version' => 1];
            wsAssert($call(201, 'POST', '/', payload: $externalCreate, bearer: $createOwner['token'], base: $external)
                === $createReceipt, 'Внешнее создание не вернуло квитанцию 201');
            wsAssert($call(200, 'POST', '/', payload: $externalCreate, bearer: $createOwner['token'], base: $external)
                === $createReceipt + ['replayed' => true], 'Повтор создания должен возвращать 200');
            $sessionReplay = $call(200, 'POST', '/', 1, $externalCreate);
            wsAssert($sessionReplay === ['success' => true, 'uid' => $externalUid, 'version' => 1, 'replayed' => true],
                'Сессионный и внешний маршруты не используют одну квитанцию');
            $call(422, 'POST', '/', payload: array_replace($externalCreate, ['name' => 'Другое имя']),
                bearer: $createOwner['token'], base: $external);
            $call(409, 'POST', '/', payload: array_replace($externalCreate, ['command_id' => 'http-external-duplicate']),
                bearer: $createOwner['token'], base: $external);
            $call(404, 'POST', '/', payload: $externalCreate, bearer: $createOther['token'], base: $external);
            $currentCreate = $call(200, 'GET', '/' . $externalUid, 1);
            wsAssert($currentCreate['role'] === 'owner' && $currentCreate['version'] === 1
                && $currentCreate['name'] === $externalCreate['name'], 'Создание изменило владельца, имя или версию');
            $call(401, 'GET', '/' . $externalUid, bearer: $createOwner['token'], base: $external);
            $pdo->exec("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id
                WHERE rp.role_id=1 AND p.code='workspaces.use'");
            try {
                $call(403, 'POST', '/', payload: $externalCreate, bearer: $createOwner['token'], base: $external);
            } finally {
                $pdo->exec("INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='workspaces.use'");
            }
            $createAudit = $pdo->prepare("SELECT status_code FROM task_api_access_log WHERE token_id=? AND action=? ORDER BY id");
            $createAudit->execute([$createOwner['id'], $createScope]);
            wsAssert(array_map('intval', $createAudit->fetchAll(PDO::FETCH_COLUMN)) === [422,422,422,403,201,200,422,409,403],
                'Аудит создания');
            $keys->revoke(1, $createOwner['id']);
            $keys->revoke(4, $createOther['id']);
            $call(401, 'POST', '/', payload: $externalCreate, bearer: $createOwner['token'], base: $external);

            // Членство: сессионная и внешняя команды используют один предметный контракт.
            $memberScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_MEMBERS_WRITE;
            $memberForm = ['name' => 'Управление участниками', 'days' => '1', 'scope' => $memberScope];
            $memberOwner = $call(201, 'POST', '/', 1, $memberForm, base: $keyBase, form: true)['created'];
            wsAssert($memberOwner['scope'] === $memberScope, 'Неверная область ключа членства');
            $memberManager = $keys->issue(2, 'Руководитель', 1, $memberScope);
            $memberViewer = $keys->issue(3, 'Наблюдатель', 1, $memberScope);
            $memberOther = $keys->issue(4, 'Посторонний', 1, $memberScope);
            $memberPath = '/' . $externalUid . '/members/2';
            $memberInput = ['role' => 'manager', 'expected_version' => 1, 'command_id' => 'http-external-member'];
            $call(401, 'PATCH', $memberPath, 1, $memberInput, base: $external);
            foreach ([$reader, $archiveOwner, $taskKey] as $wrongKey) {
                $call(401, 'PATCH', $memberPath, payload: $memberInput, bearer: $wrongKey['token'], base: $external);
            }
            $call(404, 'PATCH', $memberPath, payload: $memberInput, bearer: $memberOther['token'], base: $external);
            $call(422, 'PATCH', $memberPath, payload: $memberInput + ['actor_id' => 2], bearer: $memberOwner['token'], base: $external);
            $call(422, 'PATCH', $memberPath, payload: array_replace($memberInput, ['role' => 'owner']),
                bearer: $memberOwner['token'], base: $external);
            $call(422, 'PATCH', '/' . $externalUid . '/members/0', payload: $memberInput,
                bearer: $memberOwner['token'], base: $external);
            $call(403, 'PATCH', '/' . $externalUid . '/members/1', payload: $memberInput,
                bearer: $memberOwner['token'], base: $external);
            $pdo->exec("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id
                WHERE rp.role_id=1 AND p.code='workspaces.use'");
            try {
                $call(403, 'PATCH', $memberPath, payload: $memberInput, bearer: $memberOwner['token'], base: $external);
            } finally {
                $pdo->exec("INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='workspaces.use'");
            }
            $memberStale = array_replace($memberInput, ['expected_version' => 2, 'command_id' => 'http-member-stale']);
            $memberConflict = ['api_version' => 'v1', 'success' => false, 'error' => 'version_conflict', 'current_version' => 1];
            wsAssert($call(409, 'PATCH', $memberPath, payload: $memberStale, bearer: $memberOwner['token'], base: $external)
                === $memberConflict, 'Конфликт членства');
            wsAssert($call(409, 'PATCH', $memberPath, payload: $memberStale, bearer: $memberOwner['token'], base: $external)
                === $memberConflict + ['replayed' => true], 'Повтор конфликта членства');
            $memberReceipt = ['api_version' => 'v1', 'success' => true, 'uid' => $externalUid, 'version' => 2];
            wsAssert($call(200, 'PATCH', $memberPath, payload: $memberInput, csrf: false,
                bearer: $memberOwner['token'], base: $external) === $memberReceipt, 'Внешняя команда членства');
            wsAssert($call(200, 'PATCH', $memberPath, payload: $memberInput, bearer: $memberOwner['token'], base: $external)
                === $memberReceipt + ['replayed' => true], 'Повтор членства');
            wsAssert($call(200, 'PATCH', $memberPath, 1, $memberInput)
                === ['success' => true, 'uid' => $externalUid, 'version' => 2, 'replayed' => true],
                'Сессионный и внешний маршруты не используют одну квитанцию членства');
            $call(422, 'PATCH', $memberPath, payload: array_replace($memberInput, ['role' => 'viewer']),
                bearer: $memberOwner['token'], base: $external);
            $viewerPath = '/' . $externalUid . '/members/3';
            $viewerInput = ['role' => 'viewer', 'expected_version' => 2, 'command_id' => 'http-member-viewer'];
            $call(403, 'PATCH', $viewerPath, payload: array_replace($viewerInput, ['role' => 'manager']),
                bearer: $memberManager['token'], base: $external);
            $call(200, 'PATCH', $viewerPath, payload: $viewerInput, bearer: $memberManager['token'], base: $external);
            $call(403, 'PATCH', $viewerPath, payload: ['role' => 'manager', 'expected_version' => 3, 'command_id' => 'http-member-promote'],
                bearer: $memberViewer['token'], base: $external);
            $call(200, 'PATCH', $viewerPath, payload: ['role' => null, 'expected_version' => 3, 'command_id' => 'http-member-remove'],
                bearer: $memberOwner['token'], base: $external);
            $call(404, 'PATCH', $viewerPath, payload: $viewerInput, bearer: $memberViewer['token'], base: $external);
            $memberCurrent = $call(200, 'GET', '/' . $externalUid, 1);
            wsAssert($memberCurrent['version'] === 4, 'Версия членства изменена повтором или отказом');
            $call(401, 'GET', '/' . $externalUid, bearer: $memberOwner['token'], base: $external);
            $memberAudit = $pdo->prepare("SELECT status_code FROM task_api_access_log WHERE token_id=? AND action=? ORDER BY id");
            $memberAudit->execute([$memberOwner['id'], $memberScope]);
            wsAssert(array_map('intval', $memberAudit->fetchAll(PDO::FETCH_COLUMN)) === [422,422,422,403,403,409,409,200,200,422,200],
                'Аудит членства');
            foreach ([[1, $memberOwner], [2, $memberManager], [3, $memberViewer], [4, $memberOther]] as [$ownerId, $memberKey]) {
                $keys->revoke($ownerId, $memberKey['id']);
            }
            $call(401, 'PATCH', $memberPath, payload: $memberInput, bearer: $memberOwner['token'], base: $external);

            // Отдельное пространство: полный HTTP-цикл с обеими независимыми областями.
            $cycleUid = bin2hex(random_bytes(16));
            $cyclePath = '/' . $cycleUid;
            $cycleArchive = $cyclePath . '/archive';
            $cycleRestore = $cyclePath . '/restore-archive';
            $restoreScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_RESTORE_ARCHIVE;
            $restoreForm = ['name' => 'Восстановление пространства', 'days' => '1', 'scope' => $restoreScope];
            $restoreOwner = $call(201, 'POST', '/', 1, $restoreForm, base: $keyBase, form: true)['created'];
            wsAssert($restoreOwner['scope'] === $restoreScope, 'Неверная область ключа восстановления');
            $restoreOther = $keys->issue(4, 'Чужое восстановление', 1, $restoreScope);
            $call(201, 'POST', '/', 1, ['uid' => $cycleUid, 'name' => 'Внешний архив и восстановление',
                'command_id' => 'http-cycle-create-' . $cycleUid]);
            $archiveCommand = ['expected_version' => 1, 'command_id' => 'http-cycle-archive'];
            $restoreCommand = ['expected_version' => 2, 'command_id' => 'http-cycle-restore'];
            $call(401, 'POST', $cycleArchive, 1, $archiveCommand, base: $external);
            $call(401, 'POST', $cycleArchive, payload: $archiveCommand, bearer: $reader['token'], base: $external);
            $call(401, 'POST', $cycleArchive, payload: $archiveCommand, bearer: $restoreOwner['token'], base: $external);
            $call(422, 'POST', $cycleArchive, payload: $archiveCommand + ['extra' => true], bearer: $archiveOwner['token'], base: $external);
            $archiveStale = ['expected_version' => 2, 'command_id' => 'http-cycle-archive-stale'];
            $conflict = ['api_version' => 'v1', 'success' => false, 'error' => 'version_conflict', 'current_version' => 1];
            wsAssert($call(409, 'POST', $cycleArchive, payload: $archiveStale, bearer: $archiveOwner['token'], base: $external)
                === $conflict, 'Конфликт архивирования');
            wsAssert($call(409, 'POST', $cycleArchive, payload: $archiveStale, bearer: $archiveOwner['token'], base: $external)
                === $conflict + ['replayed' => true], 'Повтор конфликта архивирования');
            $receipt = ['api_version' => 'v1', 'success' => true, 'uid' => $cycleUid, 'state' => 'archived', 'version' => 2];
            wsAssert($call(200, 'POST', $cycleArchive, payload: $archiveCommand, bearer: $archiveOwner['token'], base: $external)
                === $receipt, 'Архивирование через внешний API');
            wsAssert($call(200, 'POST', $cycleArchive, payload: $archiveCommand, bearer: $archiveOwner['token'], base: $external)
                === $receipt + ['replayed' => true], 'Повтор архивирования');
            $call(422, 'POST', $cycleArchive, payload: array_replace($archiveCommand, ['expected_version' => 2]),
                bearer: $archiveOwner['token'], base: $external);
            wsAssert($call(409, 'POST', $cycleArchive, payload: ['expected_version' => 2, 'command_id' => 'http-cycle-archive-again'],
                bearer: $archiveOwner['token'], base: $external) === ['error' => 'state_conflict'], 'Повтор перехода в архив');
            $call(401, 'GET', $cyclePath, bearer: $archiveOwner['token'], base: $external);

            $call(401, 'POST', $cycleRestore, 1, $restoreCommand, base: $external);
            foreach ([$reader, $archiveOwner, $taskKey] as $wrongKey) {
                $call(401, 'POST', $cycleRestore, payload: $restoreCommand, bearer: $wrongKey['token'], base: $external);
            }
            $call(404, 'POST', $cycleRestore, payload: $restoreCommand, bearer: $restoreOther['token'], base: $external);
            $call(422, 'POST', $cycleRestore, payload: $restoreCommand + ['extra' => true], bearer: $restoreOwner['token'], base: $external);
            $pdo->exec("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id
                WHERE rp.role_id=1 AND p.code='workspaces.use'");
            try {
                $call(403, 'POST', $cycleRestore, payload: $restoreCommand, bearer: $restoreOwner['token'], base: $external);
            } finally {
                $pdo->exec("INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='workspaces.use'");
            }
            $staleRestore = ['expected_version' => 1, 'command_id' => 'http-cycle-restore-stale'];
            $restoreConflict = array_replace($conflict, ['current_version' => 2]);
            wsAssert($call(409, 'POST', $cycleRestore, payload: $staleRestore, bearer: $restoreOwner['token'], base: $external)
                === $restoreConflict, 'Конфликт версии восстановления');
            wsAssert($call(409, 'POST', $cycleRestore, payload: $staleRestore, bearer: $restoreOwner['token'], base: $external)
                === $restoreConflict + ['replayed' => true], 'Повтор конфликта восстановления');
            $restored = array_replace($receipt, ['state' => 'active', 'version' => 3]);
            wsAssert($call(200, 'POST', $cycleRestore, payload: $restoreCommand, bearer: $restoreOwner['token'], base: $external)
                === $restored, 'Восстановление через внешний API');
            wsAssert($call(200, 'POST', $cycleRestore, payload: $restoreCommand, bearer: $restoreOwner['token'], base: $external)
                === $restored + ['replayed' => true], 'Повтор восстановления');
            $call(422, 'POST', $cycleRestore, payload: array_replace($restoreCommand, ['expected_version' => 3]),
                bearer: $restoreOwner['token'], base: $external);
            wsAssert($call(409, 'POST', $cycleRestore, payload: ['expected_version' => 3, 'command_id' => 'http-cycle-restore-again'],
                bearer: $restoreOwner['token'], base: $external) === ['error' => 'state_conflict'], 'Активный объект нельзя восстановить повторно');
            $current = $call(200, 'GET', $cyclePath, 1);
            wsAssert($current['state'] === 'active' && $current['version'] === 3, 'Изменение версии должно быть однократным');
            $call(401, 'GET', $cyclePath, bearer: $restoreOwner['token'], base: $external);
            $auditCycle = $pdo->prepare("SELECT status_code FROM task_api_access_log WHERE token_id=? AND action=? ORDER BY id");
            $auditCycle->execute([$archiveOwner['id'], $archiveScope]);
            wsAssert(array_map('intval', $auditCycle->fetchAll(PDO::FETCH_COLUMN)) === [403,422,409,409,200,200,422,409],
                'Аудит архивирования');
            $auditCycle->execute([$restoreOwner['id'], $restoreScope]);
            wsAssert(array_map('intval', $auditCycle->fetchAll(PDO::FETCH_COLUMN)) === [422,403,409,409,200,200,422,409],
                'Аудит восстановления');
            $keys->revoke(1, $restoreOwner['id']);
            $keys->revoke(4, $restoreOther['id']);
            $call(401, 'POST', $cycleRestore, payload: $restoreCommand, bearer: $restoreOwner['token'], base: $external);
            $keys->revoke(4, $archiveOutsider['id']);
            $keys->revoke(1, $archiveOwner['id']);
            $call(401, 'POST', $cycleArchive, payload: $archiveCommand, bearer: $archiveOwner['token'], base: $external);

            $minute = (int) (floor(time() / 60) * 60);
            $bucket = $pdo->prepare("UPDATE task_api_rate_buckets SET requests=120 WHERE token_id=?");
            $bucket->execute([$reader['id']]);
            $next = $pdo->prepare("INSERT IGNORE INTO task_api_rate_buckets(token_id,window_start,requests) VALUES (?,?,120)");
            foreach ([$minute, $minute + 60] as $window) $next->execute([$reader['id'], gmdate('Y-m-d H:i:s', $window)]);
            $call(429, 'GET', $roleWorkspace, bearer: $reader['token'], base: $external);
            $audit = $pdo->prepare("SELECT status_code FROM task_api_access_log WHERE token_id=? AND action='workspaces.read' ORDER BY id");
            $audit->execute([$reader['id']]);
            wsAssert(array_map('intval', $audit->fetchAll(PDO::FETCH_COLUMN)) === [200, 403, 429],
                'В журнале только обращения ключа с отдельным действием Workspaces');
            // Предел записи проверяется на каждом внешнем маршруте без ожидания смены минуты.
            $quotaUid = bin2hex(random_bytes(16));
            $quotaPath = '/' . $quotaUid;
            $quotaCases = [
                [$createScope, 'POST', '/', ['uid' => $quotaUid, 'name' => 'Проверка квоты',
                    'command_id' => 'http-quota-create'], 201, ['version' => 1]],
                [$archiveScope, 'POST', $quotaPath . '/archive', ['expected_version' => 1,
                    'command_id' => 'http-quota-archive'], 200, ['state' => 'archived', 'version' => 2]],
                [$restoreScope, 'POST', $quotaPath . '/restore-archive', ['expected_version' => 2,
                    'command_id' => 'http-quota-restore'], 200, ['state' => 'active', 'version' => 3]],
                [$memberScope, 'PATCH', $quotaPath . '/members/2', ['role' => 'viewer', 'expected_version' => 3,
                    'command_id' => 'http-quota-member'], 200, ['version' => 4]],
            ];
            $seedQuota = $pdo->prepare('INSERT INTO task_api_rate_buckets(token_id,window_start,requests) VALUES (?,?,?)');
            $quotaCounts = $pdo->prepare('SELECT requests FROM task_api_rate_buckets WHERE token_id=? ORDER BY requests');
            $quotaAudit = $pdo->prepare('SELECT status_code FROM task_api_access_log WHERE token_id=? AND action=? ORDER BY id');
            foreach ($quotaCases as [$scope, $method, $path, $payload, $status, $receiptFields]) {
                $exhausted = $keys->issue(1, 'Исчерпанная квота ' . $scope, 1, $scope);
                $independent = $keys->issue(1, 'Независимая квота ' . $scope, 1, $scope);
                $window = intdiv(time(), 60) * 60;
                // Два соседних окна исключают случайный переход минуты между HTTP-запросами.
                foreach ([$window, $window + 60] as $start) {
                    $date = gmdate('Y-m-d H:i:s', $start);
                    $seedQuota->execute([$exhausted['id'], $date, 30]);
                    $seedQuota->execute([$independent['id'], $date, 29]);
                }
                $denied = $call(429, $method, $path, payload: $payload, bearer: $exhausted['token'], base: $external);
                wsAssert($denied === ['error' => 'rate_limited', 'message' => 'Превышен лимит обращений'],
                    'Неверный ответ квоты записи: ' . $scope);
                $accepted = $call($status, $method, $path, payload: $payload, bearer: $independent['token'], base: $external);
                wsAssert($accepted === ['api_version' => 'v1', 'success' => true, 'uid' => $quotaUid] + $receiptFields,
                    'Исчерпанный ключ изменил объект или независимый ключ не выполнил команду: ' . $scope);
                foreach ([[$exhausted, [30, 30], 429], [$independent, [29, 30], $status]] as [$key, $counts, $code]) {
                    $quotaCounts->execute([$key['id']]);
                    wsAssert(array_map('intval', $quotaCounts->fetchAll(PDO::FETCH_COLUMN)) === $counts,
                        'Неверный счётчик квоты: ' . $scope);
                    $quotaAudit->execute([$key['id'], $scope]);
                    wsAssert(array_map('intval', $quotaAudit->fetchAll(PDO::FETCH_COLUMN)) === [$code],
                        'Неверный аудит квоты: ' . $scope);
                    $keys->revoke(1, $key['id']);
                }
            }
            $quotaCurrent = $call(200, 'GET', $quotaPath, 1);
            wsAssert($quotaCurrent['version'] === 4 && $quotaCurrent['state'] === 'active',
                'Отказы квоты изменили версию или состояние пространства');
            echo "[OK] Квоты записи четырёх внешних команд Workspaces; DBPREFIX=$prefix\n";

            // Изолированная БД стенда: проверяем отказ каждого звена API и восстановление.
            $withoutTable = static function (string $table, callable $operation) use ($pdo, $prefix): void {
                $active = $prefix . $table;
                $offline = $active . '_offline';
                $pdo->exec("RENAME TABLE `$active` TO `$offline`");
                try {
                    wsAssert($operation() === ['error' => 'service_unavailable'],
                        'При отказе БД не возвращаются данные или подробности исключения: ' . $table);
                } finally {
                    $pdo->exec("RENAME TABLE `$offline` TO `$active`");
                }
            };
            $diagnosticKey = $keys->issue(1, 'Ключ для проверки отказа БД', 1, ScopedApiTokenProvider::SCOPE_WORKSPACES_READ);
            foreach (['task_api_tokens', 'task_api_rate_buckets', 'task_api_access_log'] as $table) {
                $withoutTable($table, fn () => $call(503, 'GET', $roleWorkspace,
                    bearer: $diagnosticKey['token'], base: $external));
            }
            $faultLog = (string) file_get_contents($serviceLog);
            $faults = array_filter(array_map(
                static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
                explode("\n", trim($faultLog))
            ), static fn (array $entry): bool => $entry['event'] === 'api.scoped_read.database_unavailable');
            wsAssert(count($faults) === 3 && !str_contains($faultLog, $diagnosticKey['token'])
                && !str_contains($faultLog, 'SQLSTATE'), 'Журнал отказов должен быть доступен без ключей и SQL-деталей');
            $call(200, 'GET', $roleWorkspace, bearer: $diagnosticKey['token'], base: $external);
            $keys->revoke(1, $diagnosticKey['id']);

            // Запись: отказ ключа/квоты до команды, отказ аудита после фиксации квитанции.
            $faultUid = bin2hex(random_bytes(16));
            $faultWorkspace = $pdo->prepare('SELECT owner_user_id,version,lifecycle_state FROM project_workspaces WHERE uid=?');
            $faultMembers = $pdo->prepare('SELECT user_id,role FROM project_workspace_members WHERE workspace_uid=? ORDER BY user_id');
            $faultReceipt = $pdo->prepare("SELECT status,result_version,response_json FROM mutation_commands
                WHERE actor_key='user:1' AND command_id=?");
            $snapshot = static function () use ($faultUid, $faultWorkspace, $faultMembers): array {
                $faultWorkspace->execute([$faultUid]);
                $faultMembers->execute([$faultUid]);
                return [$faultWorkspace->fetch(PDO::FETCH_ASSOC), $faultMembers->fetchAll(PDO::FETCH_ASSOC)];
            };
            $faultTokens = [];
            $faultScopes = [];
            foreach ($quotaCases as [$scope, $method, $path, $payload, $status, $receiptFields]) {
                $path = str_replace($quotaUid, $faultUid, $path);
                $payload['command_id'] = str_replace('http-quota-', 'http-fault-', $payload['command_id']);
                if (isset($payload['uid'])) {
                    $payload['uid'] = $faultUid;
                    $payload['name'] = 'Проверка отказа БД';
                }
                $key = $keys->issue(1, 'Диагностика записи ' . $scope, 1, $scope);
                $faultTokens[] = $key['token'];
                // Сервисный журнал скрывает и технические строки, содержащие пароль окружения.
                $loggedScope = $pass !== '' && str_contains($scope, $pass) ? '[redacted]' : $scope;
                $faultScopes[$loggedScope] = ($faultScopes[$loggedScope] ?? 0) + 3;
                $fail = fn () => $call(503, $method, $path, payload: $payload,
                    bearer: $key['token'], base: $external);
                $before = $snapshot();
                foreach (['task_api_tokens', 'task_api_rate_buckets'] as $table) {
                    $withoutTable($table, $fail);
                    $faultReceipt->execute([$payload['command_id']]);
                    wsAssert($faultReceipt->fetch(PDO::FETCH_ASSOC) === false && $snapshot() === $before,
                        'Отказ до команды создал квитанцию или изменил объект: ' . $scope);
                }
                $withoutTable('task_api_access_log', $fail);
                $expected = ['success' => true, 'uid' => $faultUid] + $receiptFields;
                $faultReceipt->execute([$payload['command_id']]);
                $saved = $faultReceipt->fetch(PDO::FETCH_ASSOC);
                wsAssert(is_array($saved) && $saved['status'] === \Core\MutationCommandStore::STATUS_APPLIED
                    && (int) $saved['result_version'] === $receiptFields['version']
                    && json_decode($saved['response_json'], true, 512, JSON_THROW_ON_ERROR) == $expected,
                    'При отказе аудита потеряна совершённая команда: ' . $scope);
                $committed = $snapshot();
                wsAssert(is_array($committed[0]) && (int) $committed[0]['owner_user_id'] === 1
                    && (int) $committed[0]['version'] === $receiptFields['version']
                    && $committed[0]['lifecycle_state'] === ($receiptFields['state'] ?? 'active'),
                    'Неверное состояние после отказа аудита: ' . $scope);
                if ($scope === $memberScope) {
                    wsAssert(count($committed[1]) === 1 && (int) $committed[1][0]['user_id'] === 2
                        && $committed[1][0]['role'] === 'viewer', 'Членство не зафиксировано при отказе аудита');
                }
                $retry = $call(200, $method, $path, payload: $payload, bearer: $key['token'], base: $external);
                wsAssert($retry == (['api_version' => 'v1'] + $expected + ['replayed' => true])
                    && $snapshot() === $committed, 'Повтор после 503 изменил уже совершённую команду: ' . $scope);
                $faultReceipt->execute([$payload['command_id']]);
                wsAssert($faultReceipt->fetch(PDO::FETCH_ASSOC) === $saved, 'Повтор изменил сохранённую квитанцию: ' . $scope);
                $quotaAudit->execute([$key['id'], $scope]);
                wsAssert(array_map('intval', $quotaAudit->fetchAll(PDO::FETCH_COLUMN)) === [200],
                    'После восстановления аудит должен содержать один успешный повтор: ' . $scope);
                $keys->revoke(1, $key['id']);
            }
            $faultLog = (string) file_get_contents($serviceLog);
            $commandFaults = array_filter(array_map(
                static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
                explode("\n", trim($faultLog))
            ), static fn (array $entry): bool => $entry['event'] === 'api.scoped_command.database_unavailable');
            $actualScopes = [];
            foreach ($commandFaults as $entry) {
                $scope = $entry['context']['scope'] ?? '';
                $actualScopes[$scope] = ($actualScopes[$scope] ?? 0) + 1;
                wsAssert($entry['component'] === 'scoped-api-command', 'Неверный компонент диагностики записи');
            }
            wsAssert($actualScopes == $faultScopes,
                'Неверное распределение диагностических событий по областям с учётом маскировки');
            wsAssert(!str_contains($faultLog, 'SQLSTATE'), 'SQL-детали попали в журнал диагностики');
            foreach ($faultTokens as $secret) {
                wsAssert(!str_contains($faultLog, $secret), 'Секрет ключа попал в журнал диагностики');
            }
            echo "[OK] Отказ БД и безопасный повтор четырёх внешних команд Workspaces; DBPREFIX=$prefix\n";

            // Общий бюджет предъявления ключей действует до проверки токена и не зависит от маршрута.
            $credentialFiles = glob($dir . '/rate-limit/api-v1-credential-*.json') ?: [];
            wsAssert(count($credentialFiles) === 1, 'Маршруты должны использовать единый счётчик клиента');
            $credentialFile = $credentialFiles[0];
            // Оставляем четыре обращения из 600; штатный HTTP-ограничитель расходует остаток.
            wsAssert(file_put_contents($credentialFile, json_encode(['started_at' => time(), 'count' => 596],
                JSON_THROW_ON_ERROR), LOCK_EX) !== false, 'Не удалось подготовить границу общего бюджета');
            $probeUid = bin2hex(random_bytes(16));
            $probeSnapshot = $snapshot();
            $probeQuota = $pdo->prepare('SELECT COUNT(*) FROM task_api_rate_buckets WHERE token_id=?');
            $probeKeys = [];
            try {
                foreach ($quotaCases as [$scope, $method, $path, $payload]) {
                    $path = str_replace($quotaUid, $faultUid, $path);
                    $payload['command_id'] = str_replace('http-quota-', 'http-credential-', $payload['command_id']);
                    if (isset($payload['uid'])) {
                        $payload['uid'] = $probeUid;
                    } else {
                        $payload['expected_version'] = 4;
                    }
                    $key = $keys->issue(1, 'Контроль общего бюджета ' . $scope, 1, $scope);
                    $probeKeys[] = [$key, $scope, $method, $path, $payload];
                    $invalid = $call(401, $method, $path, payload: $payload,
                        bearer: 'ntk1_' . bin2hex(random_bytes(32)), base: $external);
                    wsAssert($invalid === ['error' => 'invalid_token'], 'Неверный ответ до исчерпания общего бюджета: ' . $scope);
                }
                // Даже недоступность таблицы ключей не меняет 429: отказ происходит до авторизации.
                $active = $prefix . 'task_api_tokens';
                $offline = $active . '_offline';
                $pdo->exec("RENAME TABLE `$active` TO `$offline`");
                try {
                    foreach ($probeKeys as [$key, $scope, $method, $path, $payload]) {
                        $blocked = $call(429, $method, $path, payload: $payload, bearer: $key['token'], base: $external);
                        wsAssert($blocked === ['error' => 'rate_limited'], 'Общий бюджет обходится сменой маршрута: ' . $scope);
                    }
                } finally {
                    $pdo->exec("RENAME TABLE `$offline` TO `$active`");
                }
                foreach ($probeKeys as [$key, $scope, $method, $path, $payload]) {
                    $probeQuota->execute([$key['id']]);
                    wsAssert((int) $probeQuota->fetchColumn() === 0, 'Общий отказ расходует личную квоту: ' . $scope);
                    $quotaAudit->execute([$key['id'], $scope]);
                    wsAssert($quotaAudit->fetchAll(PDO::FETCH_COLUMN) === [], 'Отклонение до авторизации попало в аудит ключа');
                    $faultReceipt->execute([$payload['command_id']]);
                    wsAssert($faultReceipt->fetch(PDO::FETCH_ASSOC) === false, 'Отклонение создало квитанцию: ' . $scope);
                }
                $probeState = json_decode((string) file_get_contents($credentialFile), true, 512, JSON_THROW_ON_ERROR);
                wsAssert($probeState['count'] === 604
                    && count(glob($dir . '/rate-limit/api-v1-credential-*.json') ?: []) === 1,
                    'Обращения четырёх маршрутов не расходуют единый бюджет');
                $faultWorkspace->execute([$probeUid]);
                wsAssert($faultWorkspace->fetch(PDO::FETCH_ASSOC) === false && $snapshot() === $probeSnapshot,
                    'Отклонение до авторизации изменило рабочие пространства');
            } finally {
                foreach ($probeKeys as [$key]) {
                    $keys->revoke(1, $key['id']);
                }
                // Другие сценарии не должны наследовать искусственно исчерпанный бюджет.
                unlink($credentialFile);
            }
            echo "[OK] Общий бюджет предъявления ключей четырёх внешних команд Workspaces; DBPREFIX=$prefix\n";

            $keys->revoke(1, $reader['id']);
            $call(401, 'GET', $roleWorkspace, bearer: $reader['token'], base: $external);
            $keys->revoke(4, $outsider['id']);
            $keys->revoke(1, $taskKey['id']);
            echo "[OK] Внешний API Workspaces: область ключа, право, членство, квота и отзыв; DBPREFIX=$prefix
";

            $noteBase = '/api/v1/notes';
            $noteUidExternal = 'ea' . str_repeat('2', 30);
            $notePath = '/' . $noteUidExternal;
            $noteForm = ['name' => 'Интеграция заметок', 'days' => '7',
                'scope' => ScopedApiTokenProvider::SCOPE_NOTES_METADATA_READ];
            $noteKey = $call(201, 'POST', '/', 1, $noteForm, base: $keyBase, form: true)['created'];
            $call(401, 'GET', $notePath, actor: 1, base: $noteBase);
            $call(401, 'GET', $roleWorkspace, bearer: $noteKey['token'], base: $external);
            $note = $call(200, 'GET', $notePath, bearer: $noteKey['token'], base: $noteBase);
            wsAssert($note === ['api_version' => 'v1', 'uid' => $noteUidExternal, 'title' => 'Личная заметка'],
                'Выдача заметки должна содержать только UID и заголовок');
            $otherNoteKey = $keys->issue(4, 'Ключ другого пользователя', 1, ScopedApiTokenProvider::SCOPE_NOTES_METADATA_READ);
            $call(404, 'GET', $notePath, bearer: $otherNoteKey['token'], base: $noteBase);
            $keys->revoke(4, $otherNoteKey['id']);
            $toggleNote = $pdo->prepare('UPDATE notes SET is_deleted=? WHERE uid=?');
            $toggleNote->execute([1, $noteUidExternal]);
            try {
                $call(404, 'GET', $notePath, bearer: $noteKey['token'], base: $noteBase);
            } finally {
                $toggleNote->execute([0, $noteUidExternal]);
            }
            $auditNotes = $pdo->prepare("SELECT status_code FROM task_api_access_log WHERE token_id=? AND action='notes.metadata.read' ORDER BY id");
            $auditNotes->execute([$noteKey['id']]);
            wsAssert(array_map('intval', $auditNotes->fetchAll(PDO::FETCH_COLUMN)) === [200, 404],
                'Проверки заголовка заметки отражены в журнале с отдельным действием');
            $keys->revoke(1, $noteKey['id']);
            $call(401, 'GET', $notePath, bearer: $noteKey['token'], base: $noteBase);
            echo "[OK] Внешний API личных заметок: только метаданные, ACL, аудит и отзыв; DBPREFIX=$prefix
";

            $apiBoards = '/api/v1/task-boards';
            $boardPath = '/' . str_repeat('7', 32) . '/tasks';
            $archiveUid = 'f1' . str_repeat('d', 30);
            $removedUid = 'f2' . str_repeat('d', 30);
            $addTask = $pdo->prepare("INSERT INTO task_board_items
                (uid, board_id, creator_user_id, title, description, archived_at, is_deleted)
                VALUES (?, 2, 1, 'Страница тестовой доски', '', UTC_TIMESTAMP(), ?)");
            $addTask->execute([$archiveUid, 0]);
            $addTask->execute([$removedUid, 1]);
            $boardReader = $keys->issue(1, 'Владелец закрытой доски', 1);
            $boardOutsider = $keys->issue(4, 'Без членства закрытой доски', 1);
            try {
                $page = $call(200, 'GET', $boardPath . '?limit=1', bearer: $boardReader['token'], base: $apiBoards);
                wsAssert($page['board_uid'] === str_repeat('7', 32) && $page['access_role'] === 'owner'
                    && $page['items'][0]['uid'] === str_repeat('b', 32) && count($page['items']) === 1
                    && array_keys($page['items'][0]) === ['uid','title','description','status','priority',
                        'due_date','completed_at','accepted_by_user_id','accepted_at','archived_at','version','updated_at']
                    && $page['has_more'] === true && is_int($page['next_after_id']) && is_int($page['items'][0]['version']),
                    'Внешняя выдача сохраняет порядок, поля и целочисленный курсор');
                $tail = $call(200, 'GET', $boardPath . '?limit=1&after_id=' . $page['next_after_id'],
                    bearer: $boardReader['token'], base: $apiBoards);
                wsAssert(count($tail['items']) === 1 && $tail['items'][0]['uid'] === $archiveUid
                    && $tail['items'][0]['archived_at'] !== null && !$tail['has_more'] && $tail['next_after_id'] === null,
                    'Архивная задача доступна, удалённая не влияет на признак следующей страницы');
                $call(404, 'GET', $boardPath . '?limit=1', bearer: $boardOutsider['token'], base: $apiBoards);
            } finally {
                $keys->revoke(1, $boardReader['id']);
                $keys->revoke(4, $boardOutsider['id']);
                $dropTasks = $pdo->prepare('DELETE FROM task_board_items WHERE uid IN (?, ?)');
                $dropTasks->execute([$archiveUid, $removedUid]);
            }
            echo "[OK] Выдача задач доски через ORM: поля, курсор, архив, исключение удалённых и права; DBPREFIX=$prefix\n";

            $roleTask = $roleWorkspace . '/shared-tasks/' . str_repeat('c', 32);
            $call(401, 'GET', $roleTask . '/roles');
            $call(404, 'GET', $roleTask . '/roles', 4);
            wsAssert($call(200, 'GET', $roleTask . '/roles', 1)['creator_id'] === 1, 'HTTP показывает постановщика из Tasks');
            $call(200, 'PATCH', $roleWorkspace . '/members/4', 1,
                ['role'=>'viewer','expected_version'=>2,'command_id'=>'http-roles-member']);
            $memberKey = $keys->issue(4, 'Ключ наблюдателя', 1, ScopedApiTokenProvider::SCOPE_WORKSPACES_READ);
            wsAssert($call(200, 'GET', $roleWorkspace, bearer: $memberKey['token'], base: $external)['role'] === 'viewer',
                'Наблюдатель может читать только при штатном членстве');
            $keys->revoke(4, $memberKey['id']);
            $watch = ['user_id'=>4,'watch'=>true,'expected_version'=>3,'command_id'=>'http-roles-watch'];
            $call(403, 'PATCH', $roleTask . '/watcher', 1, $watch, false);
            $call(422, 'PATCH', $roleTask . '/watcher', 1, array_replace($watch, ['watch'=>'true']));
            $call(403, 'PATCH', $roleTask . '/watcher', 4, $watch);
            wsAssert($call(200, 'PATCH', $roleTask . '/watcher', 1, $watch)['version'] === 4
                && $call(200, 'PATCH', $roleTask . '/watcher', 1, $watch)['replayed'] === true,
                'Подтверждённое назначение наблюдателя и повтор через HTTP');
            wsAssert($call(200, 'GET', $roleTask . '/roles', 4)['watcher_ids'] === [4],
                'Привязанная задача показывает назначение наблюдателя без повышения прав');
            $call(200, 'PATCH', $roleTask . '/watcher', 1,
                array_replace($watch, ['watch'=>false,'expected_version'=>4,'command_id'=>'http-roles-unwatch']));
            wsAssert($call(200, 'GET', $roleTask . '/roles', 4)['watcher_ids'] === [], 'HTTP удаляет назначение наблюдателя');
            echo "[OK] HTTP: роли и назначение наблюдателя, CSRF, отказ и повтор; DBPREFIX=$prefix\n";
            $links = $roleWorkspace . '/links';
            $fileUid = 'ea' . str_repeat('1', 30);
            $noteUid = 'ea' . str_repeat('2', 30);
            $eventUid = 'a1111111-1111-4111-8111-111111111111';
            $boardUid = str_repeat('8', 32);
            $visualBoard = str_repeat('9', 32);
            $call(401, 'GET', $links);
            $call(404, 'GET', $links, 5);
            $call(422, 'GET', $links . '?page=-1', 1);
            $linksBody = $call(200, 'GET', $links, 1);
            $version = $linksBody['version'];
            wsAssert(count($linksBody['items']) === 1 && !$linksBody['has_more'], 'Только уже связанная задача');
            $file = ['type'=>'file','resource_uid'=>$fileUid,'attach'=>true,
                'expected_version'=>$version,'command_id'=>'http-links-file'];
            $call(403, 'PATCH', $links, 1, $file, false);
            $call(403, 'PATCH', $links, 4, $file);
            $call(422, 'PATCH', $links, 1, array_replace($file, ['resource_uid'=>'https://example.test/']));
            $call(422, 'PATCH', $links, 1, array_replace($file, ['resource_uid'=>strtoupper($fileUid)]));
            $call(404, 'PATCH', $links, 1, array_replace($file, ['type'=>'task_board','resource_uid'=>str_repeat('7',32),
                'command_id'=>'http-links-private-board']));
            wsAssert($call(200, 'PATCH', $links, 1, $file)['version'] === ++$version
                && $call(200, 'PATCH', $links, 1, $file)['replayed'] === true, 'Повтор привязки файла безопасен');
            $call(409, 'PATCH', $links, 1, array_replace($file, ['expected_version'=>1,'command_id'=>'http-links-stale']));
            $boardLink = ['type'=>'visual_board','resource_uid'=>$visualBoard,'attach'=>true,
                'expected_version'=>$version,'command_id'=>'http-links-visual-board'];
            $call(422,'PATCH',$links,1,array_replace($boardLink,['resource_uid'=>str_repeat('A',32)]));
            $call(404,'PATCH',$links,1,array_replace($boardLink,['resource_uid'=>str_repeat('7',32)]));
            $call(403,'PATCH',$links,4,$boardLink);
            wsAssert($call(200,'PATCH',$links,1,$boardLink)['version']===++$version
                && $call(200,'PATCH',$links,1,$boardLink)['replayed']===true,'Повтор ссылки на визуальную доску изменил состояние');
            foreach (['note'=>$noteUid,'event'=>$eventUid,'task'=>str_repeat('b',32),'task_board'=>$boardUid] as $type => $target) {
                $call(200, 'PATCH', $links, 1, ['type'=>$type,'resource_uid'=>$target,'attach'=>true,
                    'expected_version'=>$version++,'command_id'=>'http-links-' . $type]);
            }
            $addFixtureLink = $pdo->prepare("INSERT INTO project_workspace_links(workspace_uid,resource_type,resource_uid)
                VALUES (?,?,?)");
            for ($n=1; $n<=1055; ++$n) $addFixtureLink->execute([substr($roleWorkspace,1),'file','missing-resource-' . $n]);
            $ownerPage = $call(200, 'GET', $links, 1);
            wsAssert(count($ownerPage['items']) === 7 && !$ownerPage['has_more'],
                'Более 1000 скрытых записей не обрывают страницу и не дают ложного продолжения');
            $ownerLinks = array_column($ownerPage['items'], 'href', 'type');
            wsAssert($ownerLinks['file'] === '/files/get/2/' && $ownerLinks['note'] === '/notes/' . $noteUid . '/edit'
                && $ownerLinks['event'] === '/calendar/?event=' . $eventUid
                && $ownerLinks['task'] === '/tasks/?task=' . str_repeat('b', 32)
                && $ownerLinks['task_board'] === '/tasks/boards/?board=' . $boardUid
                && $ownerLinks['visual_board'] === '/boards/?board=' . $visualBoard,
                'Точные внутренние пути не включают BASE_PATH или идентификаторы вне href');
            $visible = array_column($call(200, 'GET', $links, 4)['items'], 'type');
            wsAssert($visible === ['shared_task','task_board'], 'Привязка не выдаёт права на чужие личные ресурсы');
            $grant=$pdo->prepare("INSERT INTO visual_board_members(board_uid,user_id,role,invite_uid) VALUES(?,4,'viewer',REPEAT('b',32))");
            $revoke=$pdo->prepare("DELETE FROM visual_board_members WHERE board_uid=? AND user_id=4");
            $grant->execute([$visualBoard]);
            wsAssert(array_column($call(200,'GET',$links,4)['items'],'type')===['shared_task','task_board','visual_board'],
                'Существующее членство Boards не открыло ссылку пространства');
            $revoke->execute([$visualBoard]);
            wsAssert(array_column($call(200,'GET',$links,4)['items'],'type')===$visible,
                'Отзыв права Boards не скрыл название и UID источника');
            $grant->execute([$visualBoard]);
            wsAssert(in_array('visual_board',array_column($call(200,'GET',$links,4)['items'],'type'),true),
                'Возврат права источника не показал сохранённую связь');
            $addFixtureNote = $pdo->prepare("INSERT INTO notes VALUES (?, ?, 1, 'Заметка страницы', NOW(), 0)");
            for ($n=2; $n<=52; ++$n) {
                $fixtureUid = 'extra-notes-' . $n;
                $addFixtureNote->execute([$n,$fixtureUid]);
                $addFixtureLink->execute([substr($roleWorkspace,1),'note',$fixtureUid]);
            }
            $pageOne = $call(200, 'GET', $links, 1);
            $pageTwo = $call(200, 'GET', $links . '?page=2', 1);
            wsAssert(count($pageOne['items']) === 50 && $pageOne['has_more']
                && count($pageTwo['items']) === 8 && !$pageTwo['has_more']
                && !array_intersect(array_column($pageOne['items'],'uid'),array_column($pageTwo['items'],'uid')),
                'Вторая страница содержит только оставшиеся видимые ссылки');
            $pdo->exec("DELETE FROM project_workspace_links WHERE resource_uid LIKE 'extra-notes-%'");
            $pdo->exec('UPDATE user_files SET is_deleted=1 WHERE id=1; UPDATE task_boards SET is_archived=1 WHERE id=3;');
            $hidden = array_column($call(200, 'GET', $links, 1)['items'], 'type');
            wsAssert(!in_array('file', $hidden, true) && !in_array('task_board', $hidden, true)
                && !in_array('shared_task', $hidden, true), 'Архив доски и удаление родителя скрывают источники');
            $call(404, 'PATCH', $links, 1, $file);
            $call(200, 'PATCH', $links, 1, array_replace($file, ['attach'=>false,'expected_version'=>$version++,
                'command_id'=>'http-links-revoked-file']));
            $pdo->exec('UPDATE user_files SET is_deleted=0 WHERE id=1; UPDATE task_boards SET is_archived=0 WHERE id=3;');
            wsAssert(!in_array('file', array_column($call(200, 'GET', $links, 1)['items'], 'type'), true)
                && (int) $pdo->query('SELECT COUNT(*) FROM user_files WHERE id=2')->fetchColumn() === 1,
                'Снятие связи не удалило исходный файл и не восстановило связь');
            $state=$pdo->prepare('UPDATE visual_boards SET lifecycle_state=? WHERE uid=?');
            $state->execute(['deleted',$visualBoard]);
            wsAssert(!in_array('visual_board',array_column($call(200,'GET',$links,1)['items'],'type'),true),
                'Корзина Boards не скрыла цель даже от владельца');
            $state->execute(['active',$visualBoard]);
            wsAssert(in_array('visual_board',array_column($call(200,'GET',$links,1)['items'],'type'),true),
                'Возврат из корзины не показал сохранённую связь');
            $state->execute(['deleted',$visualBoard]);
            $call(200,'PATCH',$links,1,array_replace($boardLink,['attach'=>false,'expected_version'=>$version,
                'command_id'=>'http-links-visual-board-detach']));
            $state->execute(['active',$visualBoard]);
            wsAssert(!in_array('visual_board',array_column($call(200,'GET',$links,1)['items'],'type'),true)
                && (int)$pdo->query("SELECT COUNT(*) FROM visual_boards WHERE uid=REPEAT('9',32)")->fetchColumn()===1,
                'Снятие недоступной ссылки не должно изменять исходную доску или возвращать связь');
            echo "[OK] HTTP: реальные связи Files/Tasks/Notes/Calendar/Boards, отзыв и возврат, CSRF и повтор; DBPREFIX=$prefix\n";
            return;
        }

        $uid = str_repeat('c', 32);
        $path = '/' . $uid;
        $create = ['uid' => $uid, 'name' => 'Рабочее пространство HTTP', 'command_id' => 'http-create-001'];
        $member = ['role' => 'manager', 'expected_version' => 1, 'command_id' => 'http-member-002'];
        $call(401, 'POST', '/', null, $create);
        $call(403, 'POST', '/', 1, $create, false);
        $call(422, 'POST', '/', 1, $create + ['owner_user_id' => 4]);
        $call(422, 'POST', '/', 1, ['uid' => $uid, 'name' => ['x'], 'command_id' => 'http-create-001']);
        wsAssert($call(201, 'POST', '/', 1, $create)['version'] === 1, 'Создание через HTTP');
        wsAssert($call(200, 'POST', '/', 1, $create)['replayed'] === true, 'Повтор создания через HTTP');
        $call(409, 'POST', '/', 1, array_replace($create, ['command_id' => 'http-create-002']));
        $call(404, 'POST', '/', 4, $create);
        $call(401, 'GET', $path);
        $call(404, 'GET', $path, 4);
        $call(422, 'GET', '/bad-uid', 1);
        wsAssert($call(200, 'GET', $path, 1)['role'] === 'owner', 'Чтение владельцем через HTTP');
        $call(403, 'PATCH', $path . '/members/2', 1, $member, false);
        $call(422, 'PATCH', $path . '/members/2', 1, array_replace($member, ['expected_version' => '1']));
        $call(422, 'PATCH', $path . '/members/2', 1, array_diff_key($member, ['role' => true]));
        $call(422, 'PATCH', $path . '/members/999999999999999999999', 1, $member);
        wsAssert($call(200, 'PATCH', $path . '/members/2', 1, $member)['version'] === 2, 'Назначение через HTTP');
        wsAssert($call(200, 'PATCH', $path . '/members/2', 1, $member)['replayed'] === true, 'Повтор состава через HTTP');
        wsAssert($call(200, 'GET', $path, 2)['role'] === 'manager', 'Чтение участником через HTTP');
        $call(403, 'PATCH', $path . '/members/1', 2,
            ['role' => null, 'expected_version' => 2, 'command_id' => 'http-owner-denied']);
        $call(422, 'PATCH', $path . '/members/2', 1, array_replace($member, ['role' => 'viewer']));
        $stale = ['role' => 'viewer', 'expected_version' => 1, 'command_id' => 'http-stale-004'];
        wsAssert($call(409, 'PATCH', $path . '/members/4', 1, $stale)['current_version'] === 2, 'Версионный конфликт');
        wsAssert($call(409, 'PATCH', $path . '/members/4', 1, $stale)['replayed'] === true, 'Повтор версионного конфликта');
        $grant = ['role' => 'viewer', 'expected_version' => 2, 'command_id' => 'http-grant-004'];
        $call(200, 'PATCH', $path . '/members/4', 2, $grant);
        $call(200, 'PATCH', $path . '/members/2', 1,
            ['role' => null, 'expected_version' => 3, 'command_id' => 'http-revoke-002']);
        $call(404, 'GET', $path, 2);
        $call(404, 'PATCH', $path . '/members/4', 2, $grant);
        wsAssert($call(200, 'GET', $path, 1)['version'] === 4, 'Отказы и повторы не меняют версию');
        echo '[OK] 28 HTTP-запросов: сессия, CSRF, состав, повторы, права и версия; DBPREFIX=' . $prefix . PHP_EOL;
        wsInvitations($call, $pdo);
        wsOwnership($call, $pdo);
        wsArchive($call, $pdo);
        wsSoftDelete($call, $pdo);
        echo '[OK] HTTP: мягкое удаление, минимальный обзор, защищённый владелец, отзыв и возврат прежнего состояния; DBPREFIX=' . $prefix . PHP_EOL;
        echo '[OK] HTTP: архив, восстановление, права, отзыв приглашений и квитанции; DBPREFIX=' . $prefix . PHP_EOL;
        $profileCall = static function (int $status, string $method, string $path, int $actor, bool $csrf = true) use ($address, $sessions, $token): string {
            $context = stream_context_create(['http' => [
                'method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
                'header' => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded', 'Cookie: PHPSESSID=' . $sessions[$actor]],
                'content' => $method === 'POST' ? http_build_query([
                    'confirm_delete' => 'yes', 'current_password' => 'workspaces-test-profile-password',
                    'csrf_token' => $csrf ? $token : 'invalid-test-csrf-token',
                ]) : '',
            ]]);
            $body = file_get_contents('http://' . $address . '/notes-test/profile/' . $path, false, $context);
            $headers = http_get_last_response_headers() ?? [];
            wsAssert(is_string($body) && preg_match('~^HTTP/\S+ ' . $status . '\b~', $headers[0] ?? '') === 1,
                "Profile $method $path: ожидался $status, получен " . ($headers[0] ?? 'нет ответа') . ' ' . substr((string) $body, 0, 1000));
            return $body;
        };
        $profileCall(403, 'POST', 'delete-user', 1, false);
        $ownerProfile = $profileCall(409, 'POST', 'delete-user', 1);
        wsAssert(str_contains($ownerProfile, 'Перед изменением состояния аккаунта передайте все принадлежащие ему рабочие пространства'),
            'Настоящий HTML Profile сообщает о блокирующем владении');
        $profileCall(200, 'GET', '', 1);
        wsAssert((int) $pdo->query('SELECT is_active FROM users WHERE id=1')->fetchColumn() === 1,
            'Сессия и аккаунт владельца сохраняются при отказе');
        $profileCall(302, 'POST', 'delete-user', 4);
        wsAssert((int) $pdo->query('SELECT is_active FROM users WHERE id=4')->fetchColumn() === 0,
            'Обычный пользователь может отключить аккаунт');
        $profileCall(302, 'GET', '', 4);
        echo '[OK] Profile: сессия, CSRF, native 409 владельца и обычная деактивация; DBPREFIX=' . $prefix . PHP_EOL;
        echo '[OK] HTTP: атомарная передача владения и отзыв приглашений; DBPREFIX=' . $prefix . PHP_EOL;
        echo '[OK] HTTP: дополнительно приглашения и неизменность ACL; DBPREFIX=' . $prefix . PHP_EOL;
    } catch (Throwable $e) {
        if (is_file($dir . '/server.log')) fwrite(STDERR, (string) file_get_contents($dir . '/server.log'));
        throw $e;
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        if (is_dir($dir . '/rate-limit')) {
            foreach (glob($dir . '/rate-limit/*') ?: [] as $file) unlink($file);
            rmdir($dir . '/rate-limit');
        }
        foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
        rmdir($dir);
    }
}

function wsSoftDelete(callable $call, PrefixPDO $pdo): void
{
    $owner = 5;
    foreach (['active', 'archived'] as $index => $before) {
        $uid = str_repeat((string) ($index + 1), 32);
        $invite = str_repeat('f', 32);
        $path = '/' . $uid;
        $inbox = $path . '/invitations';
        $id = 'soft-delete-' . $index . '-';
        $creation = ['uid' => $uid, 'name' => 'Приватное название', 'command_id' => $id . 'create'];
        $call(201, 'POST', '/', $owner, $creation);
        $call(200, 'PATCH', $path . '/members/2', $owner,
            ['role' => 'manager', 'expected_version' => 1, 'command_id' => $id . 'manager']);
        $call(200, 'PATCH', $path . '/members/4', $owner,
            ['role' => 'viewer', 'expected_version' => 2, 'command_id' => $id . 'viewer']);
        $offer = ['uid' => $invite, 'recipient_id' => 1, 'role' => 'member',
            'expires_in_seconds' => 3600, 'expected_version' => 3, 'command_id' => $id . 'invite'];
        $call(201, 'POST', $inbox, $owner, $offer);
        $version = 4;
        if ($before === 'archived') {
            $call(200, 'POST', $path . '/archive', $owner,
                ['expected_version' => $version, 'command_id' => $id . 'archive']);
            ++$version;
        }

        $delete = ['expected_version' => $version, 'command_id' => $id . 'delete'];
        $call(401, 'POST', $path . '/soft-delete', null, $delete);
        $call(403, 'POST', $path . '/soft-delete', $owner, $delete, false);
        $call(403, 'POST', $path . '/soft-delete', 2, $delete);
        $call(404, 'POST', $path . '/soft-delete', 1, $delete);
        $stale = ['expected_version' => $version - 1, 'command_id' => $id . 'stale'];
        wsAssert($call(409, 'POST', $path . '/soft-delete', $owner, $stale)['current_version'] === $version, 'Конфликт версии удаления');
        $deleted = $call(200, 'POST', $path . '/soft-delete', $owner, $delete);
        ++$version;
        wsAssert($deleted['state'] === 'deleted' && $deleted['version'] === $version, 'Версия мягкого удаления');
        wsAssert($call(200, 'POST', $path . '/soft-delete', $owner, $delete)['replayed'] === true, 'Повтор удаления');
        $call(422, 'POST', $path . '/soft-delete', $owner, array_replace($delete, ['expected_version' => $version]));
        $call(409, 'POST', $path . '/soft-delete', $owner,
            ['expected_version' => $version, 'command_id' => $id . 'again']);
        $minimal = $call(200, 'GET', $path, $owner);
        wsAssert($minimal === ['uid' => $uid, 'version' => $version, 'role' => 'owner', 'state' => 'deleted'],
            'Владелец получает только сведения для восстановления');
        foreach ([1, 2, 4] as $actor) $call(404, 'GET', $path, $actor);
        $call(404, 'POST', '/', $owner, $creation);
        $call(404, 'GET', $inbox . '/' . $invite, $owner);
        $call(404, 'GET', $inbox . '/' . $invite, 1);
        $call(404, 'POST', $inbox, $owner, $offer);
        $denied = ['expected_version' => $version, 'command_id' => $id . 'hidden'];
        $call(404, 'POST', $inbox . '/' . $invite . '/accept', 1, $denied);
        $call(404, 'POST', $path . '/archive', $owner, $denied);
        $call(404, 'POST', $path . '/restore-archive', $owner, $denied);
        $call(404, 'POST', $path . '/ownership', $owner, $denied + ['recipient_id' => 2]);
        $call(404, 'PATCH', $path . '/members/2', 2, $denied + ['role' => null]);
        $call(404, 'POST', $path . '/restore-deleted', 2, $denied);
        $call(409, 'PATCH', $path . '/members/2', $owner, $denied + ['role' => 'viewer']);
        $call(200, 'PATCH', $path . '/members/4', $owner,
            ['role' => null, 'expected_version' => $version, 'command_id' => $id . 'revoke']);
        ++$version;

        $db = DatabaseManager::forConnection($pdo);
        $state = $db->fetchOne('SELECT owner_user_id,name,pre_delete_state FROM project_workspaces WHERE uid=:uid', [':uid'=>$uid]);
        wsAssert((int) $state['owner_user_id'] === $owner && $state['name'] === 'Приватное название' && $state['pre_delete_state'] === $before,
            'Сохранены владелец, содержимое и исходное состояние');
        if ($index === 0) {
            wsAssert((int) $db->fetchValue('SELECT COUNT(*) FROM project_workspaces WHERE owner_user_id=5') === 1,
                'Учётная запись владеет только удалённым пространством');
            $tx = new \App\Services\AccountStateTransaction($db);
            wsAssert($tx->run([5], fn() => $tx->workspaceDeactivationBlocker(5))['code'] === 'owned_project_workspace',
                'Удалённое пространство сохраняет защиту от деактивации владельца');
        }

        $restore = ['expected_version' => $version, 'command_id' => $id . 'restore'];
        wsAssert($call(200, 'POST', $path . '/restore-deleted', $owner, $restore)['state'] === $before, 'Возвращено прежнее состояние');
        wsAssert($call(200, 'POST', $path . '/restore-deleted', $owner, $restore)['replayed'] === true, 'Повтор восстановления');
        ++$version;
        $call(409, 'POST', $path . '/restore-deleted', $owner,
            ['expected_version' => $version, 'command_id' => $id . 'restore-again']);
        wsAssert($call(200, 'GET', $path, 2)['name'] === 'Приватное название', 'Текущий участник снова видит обзор');
        $call(404, 'GET', $path, 4);
        wsAssert($call(200, 'GET', $inbox . '/' . $invite, 1)['state'] === 'revoked', 'Приглашение не оживает');
        $call(409, 'POST', $inbox . '/' . $invite . '/accept', 1,
            ['expected_version' => $version, 'command_id' => $id . 'accept']);
        wsAssert($db->fetchValue('SELECT pre_delete_state FROM project_workspaces WHERE uid=:uid', [':uid'=>$uid]) === null,
            'Сохранённое состояние очищено после успешного восстановления');
    }
}

function wsArchive(callable $call, PrefixPDO $pdo): void
{
    $uid = str_repeat('5', 32);
    $invite = str_repeat('4', 32);
    $path = '/' . $uid;
    $members = $path . '/members/';
    $inbox = $path . '/invitations';
    $call(201, 'POST', '/', 1, ['uid' => $uid, 'name' => 'Архив', 'command_id' => 'archive-space-create']);
    $member = static fn (?string $role, int $version, string $id): array =>
        ['role' => $role, 'expected_version' => $version, 'command_id' => 'archive-' . $id];
    $call(200, 'PATCH', $members . '2', 1, $member('manager', 1, 'grant-manager'));
    $call(200, 'PATCH', $members . '4', 1, $member('member', 2, 'grant-member'));
    $offer = ['uid' => $invite, 'recipient_id' => 5, 'role' => 'viewer',
        'expires_in_seconds' => 3600, 'expected_version' => 3, 'command_id' => 'archive-first-invite'];
    $call(201, 'POST', $inbox, 1, $offer);
    $archive = ['expected_version' => 4, 'command_id' => 'archive-do-archive'];
    $call(401, 'POST', $path . '/archive', null, $archive);
    $call(403, 'POST', $path . '/archive', 1, $archive, false);
    $call(403, 'POST', $path . '/archive', 2, $archive);
    $call(404, 'POST', $path . '/archive', 5, $archive);
    $call(422, 'POST', $path . '/archive', 1, array_replace($archive, ['expected_version' => '4']));
    $stale = ['expected_version' => 3, 'command_id' => 'archive-stale-archive'];
    wsAssert($call(409, 'POST', $path . '/archive', 1, $stale)['current_version'] === 4, 'Конфликт версии архива');
    wsAssert($call(409, 'POST', $path . '/archive', 1, $stale)['replayed'] === true, 'Повтор конфликта не меняет версию');
    wsAssert($call(200, 'POST', $path . '/archive', 1, $archive)['version'] === 5, 'Версия архива');
    wsAssert($call(200, 'POST', $path . '/archive', 1, $archive)['replayed'] === true, 'Повтор архива');
    $call(422, 'POST', $path . '/archive', 1, array_replace($archive, ['expected_version' => 5]));
    $call(409, 'POST', $path . '/archive', 1, ['expected_version' => 5, 'command_id' => 'archive-again-unique']);
    wsAssert($call(200, 'GET', $path, 4)['state'] === 'archived', 'Архив виден текущему участнику');
    $call(404, 'GET', $path, 5);
    $call(409, 'POST', $inbox, 1, array_replace($offer, ['uid' => str_repeat('3', 32),
        'expected_version' => 5, 'command_id' => 'archive-new-invite']));
    $call(409, 'POST', $inbox . '/' . $invite . '/accept', 5,
        ['expected_version' => 5, 'command_id' => 'archive-accept-invite']);
    $call(409, 'PATCH', $members . '5', 1, $member('viewer', 5, 'new-grant'));
    $call(409, 'PATCH', $members . '4', 1, $member('manager', 5, 'new-promotion'));
    $call(409, 'PATCH', $members . '4', 2, $member('member', 5, 'same-role'));
    $call(409, 'PATCH', $members . '4', 1, $member('member', 2, 'grant-member'));
    wsAssert($call(200, 'PATCH', $members . '4', 2, $member('viewer', 5, 'demote-member'))['version'] === 6,
        'В архиве разрешено понижение фактической роли');
    wsAssert($call(200, 'PATCH', $members . '4', 2, $member('viewer', 5, 'demote-member'))['replayed'] === true,
        'Подтверждённое понижение в архиве можно повторить');
    $call(409, 'PATCH', $members . '4', 2, $member('viewer', 6, 'same-viewer-role'));
    wsAssert($call(200, 'PATCH', $members . '4', 4, $member(null, 6, 'leave'))['version'] === 7,
        'В архиве разрешён самостоятельный выход');
    $call(404, 'GET', $path, 4);
    $call(200, 'POST', $path . '/ownership', 1, ['recipient_id' => 2, 'expected_version' => 7,
        'command_id' => 'archive-transfer']);
    $restore = ['expected_version' => 8, 'command_id' => 'archive-restore'];
    $call(403, 'POST', $path . '/archive', 1, $archive);
    $call(403, 'POST', $path . '/restore-archive', 1, $restore);
    wsAssert($call(200, 'POST', $path . '/restore-archive', 2, $restore)['version'] === 9, 'Новый владелец возвращает архив');
    wsAssert($call(200, 'POST', $path . '/restore-archive', 2, $restore)['replayed'] === true, 'Повтор восстановления');
    $call(409, 'POST', $path . '/restore-archive', 2, ['expected_version' => 9, 'command_id' => 'archive-restore-again']);
    wsAssert($call(200, 'GET', $path, 2)['state'] === 'active', 'Архив возвращён в работу');
    $call(404, 'GET', $path, 4);
    $result = $call(200, 'GET', $inbox . '/' . $invite, 5);
    wsAssert($result['state'] === 'revoked' && !isset($result['version']), 'Архивное приглашение не оживает');
    $call(409, 'POST', $inbox . '/' . $invite . '/accept', 5,
        ['expected_version' => 9, 'command_id' => 'archive-accept-after-restore']);
    wsAssert($call(200, 'PATCH', $members . '5', 2, $member('viewer', 9, 'grant-after-restore'))['version'] === 10,
        'После восстановления разрешены явные новые выдачи');
}

function wsOwnership(callable $call, PrefixPDO $pdo): void
{
    $uid = str_repeat('9', 32);
    $invite = str_repeat('8', 32);
    $path = '/' . $uid;
    $transfer = $path . '/ownership';
    $call(201, 'POST', '/', 1, ['uid' => $uid, 'name' => 'Передача владения', 'command_id' => 'transfer-space']);
    $call(200, 'PATCH', $path . '/members/2', 1,
        ['role' => 'viewer', 'expected_version' => 1, 'command_id' => 'transfer-member']);
    $call(201, 'POST', $path . '/invitations', 1, ['uid' => $invite, 'recipient_id' => 4,
        'role' => 'member', 'expires_in_seconds' => 3600, 'expected_version' => 2, 'command_id' => 'transfer-offer']);
    $command = ['recipient_id' => 2, 'expected_version' => 3, 'command_id' => 'transfer-command'];
    $call(401, 'POST', $transfer, null, $command);
    $call(403, 'POST', $transfer, 1, $command, false);
    $call(403, 'POST', $transfer, 2, array_replace($command, ['recipient_id' => 1]));
    $call(422, 'POST', $transfer, 1, array_replace($command, ['recipient_id' => 1]));
    $call(403, 'POST', $transfer, 1, array_replace($command, ['recipient_id' => 4]));
    $call(409, 'POST', $transfer, 1, array_replace($command,
        ['expected_version' => 2, 'command_id' => 'transfer-stale']));
    $pdo->exec('UPDATE users SET is_active=0 WHERE id=2');
    $call(403, 'POST', $transfer, 1, $command);
    $pdo->exec('UPDATE users SET is_active=1 WHERE id=2');
    $pdo->exec('DELETE FROM user_roles WHERE user_id=2');
    $call(403, 'POST', $transfer, 1, $command);
    $pdo->exec('INSERT INTO user_roles VALUES(2,1)');

    wsAssert($call(200, 'GET', $path, 1)['version'] === 3, 'Ошибки не меняют версию или владельца');
    wsAssert($call(200, 'POST', $transfer, 1, $command)['version'] === 4, 'Передача через HTTP');
    wsAssert($call(200, 'GET', $path, 1)['role'] === 'manager', 'Прежний владелец стал руководителем');
    wsAssert($call(200, 'GET', $path, 2)['role'] === 'owner', 'Получатель стал владельцем');
    $call(403, 'POST', $transfer, 1, $command);
    $call(403, 'POST', $transfer, 1, array_replace($command,
        ['recipient_id' => 4, 'command_id' => 'transfer-competing']));
    wsAssert($call(200, 'GET', $path . '/invitations/' . $invite, 4)['state'] === 'revoked',
        'Действующее приглашение отзывается при смене владельца');
    $members = $pdo->prepare('SELECT user_id,role FROM project_workspace_members WHERE workspace_uid=?');
    $members->execute([$uid]);
    $rows = $members->fetchAll();
    wsAssert(count($rows) === 1 && (int) $rows[0]['user_id'] === 1 && $rows[0]['role'] === 'manager',
        'Владелец не дублируется в членстве');
    $guard = (static function ($database) {
        return require dirname(__DIR__, 2) . '/modules/workspaces/background/account-purge.php';
    })(DatabaseManager::forConnection($pdo));
    wsAssert($guard->blockingReason(2) === 'owned_project_workspace', 'Фоновая очистка защищает нового владельца');
}

function wsInvitations(callable $call, PrefixPDO $pdo): void
{
    $uid = str_repeat('d', 32);
    $path = '/' . $uid;
    $inbox = $path . '/invitations';
    $call(201, 'POST', '/', 1, ['uid' => $uid, 'name' => 'Приглашения', 'command_id' => 'invite-space-001']);
    $offer = static fn (string $id, int $recipient, string $role, int $version): array =>
        ['uid' => str_repeat($id, 32), 'recipient_id' => $recipient, 'role' => $role,
         'expires_in_seconds' => 600, 'expected_version' => $version, 'command_id' => 'invite-create-' . $id];
    $response = static fn (int $version, string $command): array =>
        ['expected_version' => $version, 'command_id' => $command];
    $first = $offer('1', 2, 'manager', 1);
    $firstUrl = $inbox . '/' . $first['uid'];
    $call(403, 'POST', $inbox, 1, $first, false);
    $call(422, 'POST', $inbox, 1, array_replace($first, ['role' => 'owner']));
    $call(422, 'POST', $inbox, 1, array_replace($first, ['expires_in_seconds' => 604801]));
    wsAssert($call(201, 'POST', $inbox, 1, $first)['version'] === 2, 'Приглашение повышает версию');
    wsAssert($call(200, 'POST', $inbox, 1, $first)['replayed'] === true, 'Повтор выдачи');
    $call(409, 'POST', $inbox, 1, $offer('2', 2, 'viewer', 2));
    $call(404, 'GET', $firstUrl, 4);
    $call(404, 'GET', $path, 2);
    $offerView = $call(200, 'GET', $firstUrl, 2);
    wsAssert($offerView['role'] === 'manager' && $offerView['state'] === 'pending' && $offerView['version'] === 2
        && $offerView['can_accept'] === true && $offerView['can_revoke'] === false
        && !array_key_exists('recipient_id', $offerView) && !array_key_exists('inviter_id', $offerView),
        'Адресат видит только своё предложение и разрешённое действие');
    $ownerView = $call(200, 'GET', $firstUrl, 1);
    wsAssert($ownerView['can_accept'] === false && $ownerView['can_revoke'] === true,
        'Владелец может отозвать, но не принять приглашение за адресата');
    $call(404, 'POST', $firstUrl . '/accept', 4, $response(2, 'invite-foreign-004'));
    $call(403, 'POST', $firstUrl . '/accept', 2, $response(2, 'invite-accept-002'), false);
    wsAssert($call(409, 'POST', $firstUrl . '/accept', 2, $response(1, 'invite-stale-002'))['current_version'] === 2,
        'Конфликт версии не создаёт членство');
    wsAssert($call(200, 'POST', $firstUrl . '/accept', 2, $response(2, 'invite-accept-002'))['version'] === 3,
        'Принятие создаёт членство');
    wsAssert($call(200, 'POST', $firstUrl . '/accept', 2, $response(2, 'invite-accept-002'))['replayed'] === true,
        'Принятие повторяется идемпотентно');
    $call(409, 'POST', $firstUrl . '/accept', 2, $response(3, 'invite-again-002'));
    wsAssert($call(200, 'GET', $path, 2)['role'] === 'manager', 'Руководитель получил предложенную роль');
    $call(403, 'POST', $inbox, 2, $offer('2', 4, 'manager', 3));
    $delegated = $offer('2', 4, 'member', 3);
    $delegatedUrl = $inbox . '/' . $delegated['uid'];
    $call(201, 'POST', $inbox, 2, $delegated);
    $pdo->exec("UPDATE users SET account_status='blocked' WHERE id=2");
    $call(404, 'GET', $delegatedUrl, 4);
    $call(404, 'POST', $delegatedUrl . '/accept', 4, $response(4, 'invite-issuer-blocked'));
    $pdo->exec("UPDATE users SET account_status='active' WHERE id=2");
    $call(200, 'PATCH', $path . '/members/2', 1,
        $response(4, 'invite-issuer-downgrade') + ['role' => 'viewer']);
    $terminal = $call(200, 'GET', $delegatedUrl, 4);
    wsAssert($terminal['state'] === 'revoked' && !array_key_exists('version', $terminal), 'Понижение отзывает предложение');
    $call(404, 'POST', $delegatedUrl . '/accept', 4, $response(5, 'invite-after-downgrade'));
    $call(404, 'GET', $path, 4);
    $call(403, 'POST', $inbox, 2, $offer('3', 4, 'viewer', 5));

    $toRevoke = $offer('3', 4, 'viewer', 5);
    $revokedUrl = $inbox . '/' . $toRevoke['uid'];
    $call(201, 'POST', $inbox, 1, $toRevoke);
    $call(404, 'POST', $revokedUrl . '/revoke', 4, $response(6, 'invite-revoke-unauthorized'));
    $call(200, 'POST', $revokedUrl . '/revoke', 1, $response(6, 'invite-revoke-001'));
    wsAssert($call(200, 'POST', $revokedUrl . '/revoke', 1, $response(6, 'invite-revoke-001'))['replayed'] === true,
        'Отзыв повторяется идемпотентно');
    $call(409, 'POST', $revokedUrl . '/accept', 4, $response(7, 'invite-accept-revoked'));
    $call(409, 'POST', $inbox, 1, $toRevoke);

    $expire = $offer('4', 4, 'viewer', 7);
    $expireUrl = $inbox . '/' . $expire['uid'];
    $call(201, 'POST', $inbox, 1, $expire);
    $stmt = $pdo->prepare('UPDATE project_workspace_invitations SET expires_at=UTC_TIMESTAMP() WHERE workspace_uid=? AND uid=?');
    $stmt->execute([$uid, $expire['uid']]);
    $view = $call(200, 'GET', $expireUrl, 4);
    wsAssert($view['state'] === 'expired' && !array_key_exists('version', $view)
        && !array_key_exists('can_accept', $view) && !array_key_exists('can_revoke', $view),
        'Истекшее приглашение не раскрывает версию и не предлагает действий');
    $expired = $call(409, 'POST', $expireUrl . '/accept', 4, $response(1, 'invite-expired-004'));
    wsAssert(!array_key_exists('current_version', $expired), 'Просроченная команда не раскрывает версию даже при конфликте');

    // Прямое изменение состава не превращает старое приглашение в повышение роли.
    $direct = $offer('5', 4, 'member', 8);
    $directUrl = $inbox . '/' . $direct['uid'];
    $call(201, 'POST', $inbox, 1, $direct);
    $call(200, 'PATCH', $path . '/members/4', 1, $response(9, 'invite-direct-viewer') + ['role' => 'viewer']);
    $call(409, 'POST', $directUrl . '/accept', 4, $response(10, 'invite-existing-member'));
    wsAssert($call(200, 'GET', $path, 4)['role'] === 'viewer', 'Приглашение не повышает действующую роль');
    $call(200, 'PATCH', $path . '/members/4', 1, $response(10, 'invite-direct-revoke') + ['role' => null]);
    wsAssert($call(200, 'GET', $directUrl, 4)['state'] === 'revoked', 'Отзыв членства отменяет предложение');
    $call(409, 'POST', $directUrl . '/accept', 4, $response(11, 'invite-after-member-revoke'));

    // Старое подтверждение принятия недоступно после отзыва членства.
    $call(200, 'PATCH', $path . '/members/2', 1, $response(11, 'invite-accept-revoke') + ['role' => null]);
    $call(404, 'POST', $firstUrl . '/accept', 2, $response(2, 'invite-accept-002'));
    wsAssert($call(200, 'GET', $path, 1)['version'] === 12, 'Отказы, повторы и истечение не меняют версию');

    $limited = $offer('6', 4, 'member', 12);
    $limitedUrl = $inbox . '/' . $limited['uid'];
    $call(201, 'POST', $inbox, 1, $limited);
    $call(200, 'PATCH', $path . '/members/2', 1, $response(13, 'invite-capacity-filler') + ['role' => 'viewer']);
    $pdo->exec("INSERT INTO role_module_policies VALUES(1,'workspaces','max_members','int','2')");
    $capacity = $response(14, 'invite-capacity-accept');
    $call(403, 'POST', $limitedUrl . '/accept', 4, $capacity);
    wsAssert($call(200, 'GET', $limitedUrl, 4)['state'] === 'pending', 'Отказ по лимиту не потребляет приглашение');
    $pdo->exec("DELETE FROM role_module_policies WHERE module_id='workspaces' AND policy_key='max_members'");
    wsAssert($call(200, 'POST', $limitedUrl . '/accept', 4, $capacity)['version'] === 15,
        'При отказе откатывается и квитанция команды');
}

$name = getenv('TEST_DB_NAME') ?: '';
wsAssert(str_contains($name, 'test'), 'Нужна выделенная тестовая БД');
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('TEST_DB_HOST') ?: '127.0.0.1',
    (int) (getenv('TEST_DB_PORT') ?: 3306), $name);
$user = getenv('TEST_DB_USER') ?: 'workspace';
$pass = getenv('TEST_DB_PASS') === false ? 'workspace' : getenv('TEST_DB_PASS');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

function wsSharedTaskLinks(PrefixPDO $pdo, DatabaseManager $db, string $root): void
{
    $schema = (string) file_get_contents($root . '/database/tasks_schema.sql');
    foreach (['task_boards', 'task_board_members', 'task_board_items', 'task_board_assignees'] as $table) {
        wsAssert(preg_match('/CREATE TABLE IF NOT EXISTS \x60'. $table .'\x60[\s\S]+?;/', $schema, $match) === 1,
            'Схема исходной доски отсутствует');
        $pdo->exec($match[0]);
    }

    $board = str_repeat('6', 32);
    $privateBoard = str_repeat('7', 32);
    $publicBoard = str_repeat('8', 32);
    $task = str_repeat('a', 32);
    $privateTask = str_repeat('b', 32);
    $publicTask = str_repeat('c', 32);
    $personalTask = str_repeat('b', 32); // Одинаковый UID разных типов не смешивает источники.
    $personalOnly = str_repeat('e', 32);
    $pdo->exec("INSERT INTO tasks VALUES (2,'$personalOnly',1,'Только личная задача','pending','low',NULL,0,NOW())");
    $pdo->exec("INSERT INTO task_boards(id,uid,owner_user_id,name,audience) VALUES
        (1,'$board',1,'member audience','members'),(2,'$privateBoard',1,'private','members'),
        (3,'$publicBoard',1,'all authorized','all_active')");
    $pdo->exec("INSERT INTO task_board_members(board_id,user_id) VALUES (1,2),(1,3),(2,1)");
    $pdo->exec("INSERT INTO task_board_items(uid,board_id,creator_user_id,title,description) VALUES
        ('$task',1,1,'Общая задача','Скрытое описание'),('$privateTask',2,1,'Частная доска','Частное описание'),
        ('$publicTask',3,1,'Задача открытой доски','Скрытое описание')");

    $runtime = (static fn (string $file) => require $file)($root . '/modules/tasks/runtime.php');

    $source = new \App\Services\TaskBoardService($db);
    $queries = $db->getQueryStats()['total_queries'];
    $row = $source->taskForUser(2, $task, sharedAudienceOnly: true);
    wsAssert($row['uid'] === $task && $row['title'] === 'Общая задача'
        && $row['description'] === 'Скрытое описание' && $row['board_uid'] === $board && !isset($row['b__uid']),
        'Вложенный ORM не изменил ассоциативный результат');
    wsAssert($db->getQueryStats()['total_queries'] === $queries + 1, 'Нужен один SELECT на переданном DatabaseManager');

    $queries = $db->getQueryStats()['total_queries'];
    try {
        $source->taskForUser(4, $task);
        throw new RuntimeException('Группа OR обошла исходный ACL');
    } catch (DomainException $error) {
        wsAssert($error->getCode() === 404 && $db->getQueryStats()['total_queries'] === $queries + 1,
            'Отказ исходного ACL тоже делает ровно один SELECT');
    }
    try {
        $source->taskForUser(1, "' OR 1=1 --");
        throw new RuntimeException('Значение UID стало частью текста SQL');
    } catch (DomainException $error) { wsAssert($error->getCode() === 404, 'UID остаётся связанным параметром'); }

    $queries = $db->getQueryStats()['total_queries'];
    foreach ([
        fn () => \Core\ORM::fromTable($db, 'task_board_items; SELECT 1', 'i'),
        fn () => \Core\ORM::fromTable($db, 'task_board_items', 'i WHERE 1=1', 'i.*'),
        fn () => \Core\ORM::fromTable($db, 'task_board_items', 'i', 'i.uid AS uid --'),
        fn () => \Core\ORM::fromTable($db, 'task_board_items', 'i')->where('i.uid OR 1=1', '=', 'x'),
        fn () => \Core\ORM::fromTable($db, 'task_board_items', 'i')->where('i.uid', '= 1 OR', 'x'),
        fn () => \Core\ORM::fromTable($db, 'task_board_items', 'i')->joinTable('users', 'u', 'u.id', 'i.creator_user_id OR 1=1'),
        fn () => \Core\ORM::fromTable($db, 'task_board_items', 'i')->whereExists('users', 'u', fn (\Core\ORM $q) =>
            $q->whereColumn('u.id', '=', 'i.creator_user_id --')),
    ] as $invalid) {
        try {
            $invalid();
            throw new RuntimeException('ORM принял некорректный SQL-идентификатор');
        } catch (InvalidArgumentException) {}
    }
    wsAssert($db->getQueryStats()['total_queries'] === $queries, 'Некорректные идентификаторы отклонены до БД');

    $selectOnly = \Core\ORM::fromTable($db, 'task_board_items', 'i', 'i.*')->where('i.uid', '=', $task);
    foreach (['insert', 'update', 'delete', 'save', 'remove'] as $method) {
        try {
            $selectOnly->$method();
            throw new RuntimeException('SELECT-конструктор разрешил изменение: ' . $method);
        } catch (LogicException $error) {
            wsAssert(str_contains($error->getMessage(), 'SELECT only'), 'Структурированная выборка закрывает запись');
        }
    }
    wsAssert($db->getQueryStats()['total_queries'] === $queries, 'Отклонённая запись не обращается к БД');
    wsAssert($selectOnly->firstRow()['title'] === 'Общая задача', 'Неизменённая выборка по-прежнему читается');

    $db->beginTransaction();
    try {
        $db->execute('UPDATE task_board_items SET title=:title WHERE uid=:uid', [':title' => 'Незафиксированное имя', ':uid' => $task]);
        wsAssert($source->taskForUser(1, $task)['title'] === 'Незафиксированное имя',
            'ORM не вышел из переданной транзакции или префикса');
        $db->execute('UPDATE users SET is_active=0 WHERE id=2');
        try {
            $source->taskForUser(2, $task, sharedAudienceOnly: true);
            throw new RuntimeException('Вложенный ACL пропустил неактивного участника');
        } catch (DomainException $error) { wsAssert($error->getCode() === 404, 'Неактивный участник закрыт'); }
    } finally { $db->endTransaction(false); }
    wsAssert($source->taskForUser(2, $task)['title'] === 'Общая задача',
        'После отката ORM видит прежнее имя и активное членство');

    $sourceCaps = $runtime->capabilities();
    wsAssert($sourceCaps['workspace.tasks.shared-task-links'] instanceof \Core\WorkspaceCalendarLinkTargetProvider
        && $sourceCaps['workspace.tasks.shared-task-roles'] instanceof \Core\WorkspaceCalendarLinkTargetProvider
        && $sourceCaps['workspace.tasks.calendar-links'] instanceof \Modules\Tasks\TasksCalendarLinkProvider,
        'Отдельный optional-поставщик в реальном Tasks runtime');
    $registry = new \Core\ModuleCapabilityRegistry();
    $registry->register('tasks', 'workspace.tasks.shared-task-links', new \Modules\Tasks\SharedTaskLinkProvider($db));
    $registry->register('tasks', 'workspace.tasks.shared-task-roles', new \Modules\Tasks\SharedTaskLinkProvider($db, includeWorkRoles: true));
    $registry->register('tasks', 'workspace.tasks.calendar-links', new \Modules\Tasks\TasksCalendarLinkProvider($db));
    $registry->seal();
    $queries = $db->getQueryStats()['total_queries'];
    (new \App\Services\PermissionService($db))->requirePermission(2, 'tasks.use');
    $source->taskForUser(2, $task, sharedAudienceOnly: true);
    $priorBudget = $db->getQueryStats()['total_queries'] - $queries;
    $queries = $db->getQueryStats()['total_queries'];
    $basic = $registry->require('workspace.tasks.shared-task-links')->resolveCalendarLinkTarget(2, $task);
    wsAssert(array_keys($basic) === ['uid','title','subtitle','href']
        && $db->getQueryStats()['total_queries'] - $queries === $priorBudget,
        'Обычная ссылка не читает данные ролей и сохраняет исходный бюджет запросов');
    $service = new WorkspaceService($db, $registry);
    $withoutTasks = new WorkspaceService($db, new \Core\ModuleCapabilityRegistry());
    $other = str_repeat('ab', 16);
    $project = str_repeat('f', 32);
    $reject = static function (int $code, callable $call): void {
        try {
            $call();
            throw new RuntimeException('Источник или связь открылись без права');
        } catch (DomainException $error) {
            wsAssert($error->getCode() === $code, 'Неожиданный код закрытия связи: ' . $error->getCode());
        }
    };
    $base = getenv('BASE_PATH');
    try {
        putenv('BASE_PATH=/nested/team/');
        $service->create(1,$project,'Первое пространство','shared-link-project-a');
        $service->create(1,$other,'Другое пространство','shared-link-project-b');
        $service->changeMember(1,$project,2,'member',1,'shared-link-grant-2');
        $service->changeMember(1,$project,4,'member',2,'shared-link-grant-4');
        $reject(404, fn() => $service->changeResourceLink(3,$project,'shared_task',$task,true,3,'shared-link-no-project'));
        $reject(404, fn() => $service->changeResourceLink(4,$project,'shared_task',$task,true,3,'shared-link-no-source'));
        $reject(404, fn() => $service->changeResourceLink(1,$project,'shared_task',$privateTask,true,3,'shared-link-private'));
        $reject(404, fn() => $service->changeResourceLink(1,$project,'shared_task',$personalOnly,true,3,'shared-link-personal-only'));
        wsAssert((new \App\Services\TaskBoardService($db))->taskForUser(1,$privateTask)['title'] === 'Частная доска',
            'Исходный Tasks сохраняет доступ владельца к своей закрытой доске');
        wsAssert($registry->require('workspace.tasks.calendar-links')->resolveCalendarLinkTarget(1,$personalTask)['title'] === 'Личная задача',
            'Старый тип работает только с личной задачей, даже при совпадающем UID');
        $reject(404, fn() => $withoutTasks->changeResourceLink(1,$project,'shared_task',$task,true,3,'shared-link-disabled'));

        $attach = fn() => $service->changeResourceLink(2,$project,'shared_task',$task,true,3,'shared-link-attach');
        wsAssert($attach()['version'] === 4 && $attach()['replayed'] === true, 'Разрешённое добавление и повтор без второй записи');
        $expected = [['type'=>'shared_task','uid'=>$task,'title'=>'Общая задача','subtitle'=>'',
            'href'=>'/tasks/boards/?board='.$board.'&task='.$task]];
        wsAssert($service->resourceLinks(1,$project) === $expected && $service->resourceLinks(2,$project) === $expected,
            'Пересечение двух ACL и минимальная карточка');
        $roleProject = str_repeat('ac', 16);
        $service->create(1,$roleProject,'Роли задач','roles-project-create');
        $service->changeMember(1,$roleProject,2,'member',1,'roles-member-join');
        $service->changeMember(1,$roleProject,4,'viewer',2,'roles-viewer-join');
        $service->changeResourceLink(1,$roleProject,'shared_task',$task,true,3,'roles-attach-task');
        $pdo->exec("INSERT INTO task_board_assignees(task_id,user_id)
            SELECT id,2 FROM task_board_items WHERE uid='$task'");
        $roles = $service->sharedTaskRoles(2,$roleProject,$task);
        wsAssert($roles === ['task_uid'=>$task,'creator_id'=>1,'assignee_ids'=>[2],'watcher_ids'=>[],
            'version'=>4,'can_edit_watchers'=>true], 'Роли получены из исходной задачи, а не из членства');
        $reject(404, fn() => $service->sharedTaskRoles(1,$other,$task));
        $reject(404, fn() => $service->sharedTaskRoles(3,$roleProject,$task));
        $reject(404, fn() => $service->sharedTaskRoles(4,$roleProject,$task));
        $reject(404, fn() => $service->changeSharedTaskWatcher(1,$roleProject,$task,4,true,4,'roles-foreign-task'));
        $reject(404, fn() => $service->changeSharedTaskWatcher(1,$roleProject,$task,3,true,4,'roles-foreign-workspace'));
        $pdo->exec("UPDATE task_board_members SET role='viewer' WHERE board_id=1 AND user_id=2");
        $reject(403, fn() => $service->changeSharedTaskWatcher(2,$roleProject,$task,2,true,4,'roles-deny-board-viewer'));
        $addWatch = fn() => $service->changeSharedTaskWatcher(1,$roleProject,$task,2,true,4,'roles-add-watcher');
        wsAssert($addWatch()['version'] === 5 && $addWatch()['replayed'] === true
            && $service->sharedTaskRoles(2,$roleProject,$task)['watcher_ids'] === [2],
            'Наблюдателем может стать существующий читатель, но это не даёт ему запись');
        $conflict = $service->changeSharedTaskWatcher(1,$roleProject,$task,2,false,4,'roles-stale-version');
        wsAssert($conflict['error'] === 'version_conflict' && $conflict['current_version'] === 5, 'Устаревшая версия отклоняется');
        $reject(403, fn() => $service->changeSharedTaskWatcher(2,$roleProject,$task,2,false,5,'roles-still-viewer'));
        $pdo->exec('DELETE FROM task_board_members WHERE board_id=1 AND user_id=2');
        wsAssert($service->sharedTaskRoles(1,$roleProject,$task)['watcher_ids'] === [], 'Отзыв ACL источника скрывает наблюдателя');
        $reject(404, $addWatch);
        wsAssert($service->changeSharedTaskWatcher(1,$roleProject,$task,2,false,5,'roles-remove-withdrawn')['version'] === 6,
            'Редактор может снять назначение, даже когда наблюдатель утратил доступ');
        $pdo->exec('INSERT INTO task_board_members(board_id,user_id) VALUES (1,2)');
        $service->changeSharedTaskWatcher(1,$roleProject,$task,2,true,6,'roles-watch-for-detach');
        $service->changeResourceLink(1,$roleProject,'shared_task',$task,false,7,'roles-detach-task');
        $service->changeResourceLink(1,$roleProject,'shared_task',$task,true,8,'roles-reattach-task');
        wsAssert($service->sharedTaskRoles(1,$roleProject,$task)['watcher_ids'] === [], 'Снятие связи удалило наблюдателей');
        $service->changeSharedTaskWatcher(1,$roleProject,$task,2,true,9,'roles-watch-for-archive');
        $service->changeArchiveState(1,$roleProject,true,10,'roles-archive');
        $reject(409, fn() => $service->changeSharedTaskWatcher(1,$roleProject,$task,2,false,11,'roles-deny-archived'));
        wsAssert($service->sharedTaskRoles(1,$roleProject,$task)['watcher_ids'] === [2]
            && !$service->sharedTaskRoles(1,$roleProject,$task)['can_edit_watchers'], 'Архив только для чтения');
        $service->changeDeletionState(1,$roleProject,true,11,'roles-delete');
        $reject(404, fn() => $service->sharedTaskRoles(1,$roleProject,$task));
        $service->changeDeletionState(1,$roleProject,false,12,'roles-restore');
        wsAssert($service->sharedTaskRoles(1,$roleProject,$task)['watcher_ids'] === [], 'Восстановление не возрождает наблюдателей');
        $pdo->exec("DELETE FROM task_board_assignees WHERE task_id=(SELECT id FROM task_board_items WHERE uid='$task')");
        wsAssert($service->sharedTaskRoles(1,$roleProject,$task)['assignee_ids'] === [], 'Смена исполнителя читается из Tasks');
        echo "[OK] Роли привязанной задачи, пересечение ACL, квитанции, архив и отзыв; DBPREFIX=" . getenv('DBPREFIX') . "\n";
        $router = \Core\Router::getInstance();
        if ($router->getRoute('task_boards') === '') $runtime->registerRoutes($router);
        wsAssert('/nested/team' . parse_url($expected[0]['href'], PHP_URL_PATH) === $router->getRoute('task_boards'),
            'BASE_PATH применяется один раз и совпадает с реальным маршрутом Tasks');
        putenv('BASE_PATH=/');
        wsAssert($service->resourceLinks(1,$project) === $expected, 'Поставщик не добавляет префикс установки');
        putenv('BASE_PATH=/nested/team/');
        require_once $root . '/modules/calendar/services/CalendarLinkService.php';
        $calendarLinks = new \Modules\Calendar\Services\CalendarLinkService($db,$registry);
        $personalChoices = $calendarLinks->targetOptions(1,'task');
        $personalTitles = array_column($personalChoices['targets'],'title');
        sort($personalTitles);
        wsAssert($personalTitles === ['Личная задача','Только личная задача'],
            'Поиск Calendar не раскрывает общую задачу');
        try {
            $calendarLinks->targetOptions(1,'shared_task');
            throw new RuntimeException('Calendar не должен принимать новый тип');
        } catch (InvalidArgumentException) {}
        $reject(404, fn() => $service->resourceLinks(3,$project));
        wsAssert($service->resourceLinks(4,$project) === [] && $withoutTasks->resourceLinks(1,$project) === [],
            'Нет названия, UID и счётчика без исходного ACL или состава модуля');

        $service->changeResourceLink(1,$other,'shared_task',$publicTask,true,1,'shared-link-alt-project');
        wsAssert($service->resourceLinks(1,$project) === $expected && $service->resourceLinks(1,$other)[0]['uid'] === $publicTask,
            'Не выдавать ссылки другого пространства');
        $pdo->exec("INSERT INTO roles VALUES(8,'workspace_only');
            INSERT INTO role_permissions SELECT 8,id FROM permissions WHERE code='workspaces.use';
            UPDATE user_roles SET role_id=8 WHERE user_id=2");
        wsAssert($service->showWorkspace(2,$project)['role'] === 'member' && $service->resourceLinks(2,$project) === [],
            'Отзыв tasks.use закрывает цель при действующих членствах обоих модулей');
        $reject(403, $attach);
        $pdo->exec('UPDATE user_roles SET role_id=1 WHERE user_id=2');
        $pdo->exec('DELETE FROM task_board_members WHERE board_id=1 AND user_id=2');
        wsAssert($service->resourceLinks(2,$project) === [], 'Отзыв исходных прав скрывает цель');
        $reject(404, $attach);
        $pdo->exec('INSERT INTO task_board_members(board_id,user_id) VALUES (1,2)');
        $service->changeMember(1,$project,2,null,4,'shared-link-revoke-project');
        $reject(404, $attach);
        $reject(404, fn() => $service->resourceLinks(2,$project));

        $pdo->exec("UPDATE task_board_items SET is_deleted=1 WHERE uid='$task'");
        wsAssert($service->resourceLinks(1,$project) === [], 'Удалённая исходная задача не раскрывается');
        $pdo->exec("UPDATE task_board_items SET is_deleted=0 WHERE uid='$task'");
        $pdo->exec('UPDATE task_boards SET is_archived=1 WHERE id=1');
        wsAssert($service->resourceLinks(1,$project) === [], 'Закрытая исходная доска не раскрывается');
        $pdo->exec('UPDATE task_boards SET is_archived=0 WHERE id=1');
        $pdo->exec('DELETE FROM task_board_members WHERE board_id=1');
        wsAssert($service->resourceLinks(1,$project) === [], 'Перевод доски в режим только владельца скрывает ранее связанную цель');
        $detach = fn() => $withoutTasks->changeResourceLink(1,$project,'shared_task',$task,false,5,'shared-link-detach');
        wsAssert($detach()['version'] === 6 && $detach()['replayed'] === true,
            'Владелец снимает известную ссылку даже при выключенном источнике');
        wsAssert((int) $db->fetchValue('SELECT COUNT(*) FROM task_board_items') === 3
            && (int) $db->fetchValue('SELECT COUNT(*) FROM project_workspace_links WHERE workspace_uid=:id', [':id'=>$project]) === 0,
            'Снятие не изменило ни одной исходной задачи');
        $pdo->exec("DELETE FROM tasks WHERE uid='$personalOnly'");
    } finally {
        putenv($base === false ? 'BASE_PATH' : 'BASE_PATH='.$base);
    }
}

function wsAccountAdmin(DatabaseManager $db): \App\Services\AdminUserService
{
    $registry = new \Core\ModuleCapabilityRegistry();
    $noOwnership = new class implements \Core\AccountDeactivationGuard {
        public function accountDeactivationBlocker(int $userId): ?array { return null; }
    };
    $registry->register('messenger', 'workspace.messenger', $noOwnership);
    $registry->register('tasks', 'workspace.tasks', $noOwnership);
    $registry->seal();
    return new \App\Services\AdminUserService($db, null, $registry);
}

function wsAccountWorker(string $action, string $uid, string $prefix): array
{
    $env = array_replace(getenv(), ['DBPREFIX' => $prefix]);
    $worker = proc_open([PHP_BINARY, __FILE__, 'account-worker', $action, $uid],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe','w'], 2 => ['file','/dev/null','w']], $pipes, null, $env);
    wsAssert(is_resource($worker), 'Не удалось запустить конкурирующий запрос');
    stream_set_timeout($pipes[1], 12);
    wsAssert(trim((string) fgets($pipes[1])) === 'ready', 'Дочерний запрос не начал работу');
    return [$worker, $pipes[1]];
}

function wsAccountResult(array $worker, string $expected): void
{
    wsAssert(wsWorkerOutcome($worker) === $expected, 'Неожиданный результат конкурентной команды: ' . $expected);
}

function wsWorkerOutcome(array $worker): string
{
    [$process, $out] = $worker;
    $result = stream_get_contents($out);
    fclose($out);
    $status = proc_close($process);
    wsAssert($status === 0, 'Ошибка конкурирующего запроса: ' . $result);
    return trim((string) $result);
}

function wsAccountRaces(PrefixPDO $pdo, DatabaseManager $db, string $dsn, string $user, string $pass, array $options, string $prefix): void
{
    // В standalone AdminUserService использует штатный автозагрузчик общих сервисов.
    $admin = wsAccountAdmin($db);
    $tx = new \App\Services\AccountStateTransaction($db);
    $service = new WorkspaceService($db);
    $first = str_repeat('6', 32);
    $second = str_repeat('7', 32);
    foreach ([$first, $second] as $i => $uid) {
        $service->create(1, $uid, 'Состояние аккаунта', 'state-space-' . $i);
        $service->changeMember(1, $uid, 2, 'viewer', 1, 'state-member-' . $i);
    }
    foreach (['disabled', 'enabled'] as $state) {
        $pdo->exec("UPDATE module_lifecycle SET configured_state='$state',effective_state='$state'");
        foreach (['deactivate', 'requestDeletion'] as $method) {
            try {
                $admin->$method(6, 1);
                throw new RuntimeException('Администратор отключил владельца');
            } catch (DomainException $error) {
                wsAssert($error->getCode() === 409 && str_contains($error->getMessage(), 'рабочие пространства'),
                    'Нужен предметный отказ владения, а не ошибка другого модуля');
            }
        }
        wsAssert($tx->run([1], fn() => $tx->workspaceDeactivationBlocker(1))['code'] === 'owned_project_workspace'
            && $tx->run([4], fn() => $tx->workspaceDeactivationBlocker(4)) === null, 'Индивидуальный guard для профиля');
    }
    $pdo->exec("UPDATE module_lifecycle SET configured_state='disabled',effective_state='disabled'");
    $admin->deactivate(6, 4);
    wsAssert((int) $db->fetchValue('SELECT is_active FROM users WHERE id=4') === 0, 'Обычный аккаунт можно отключить');
    $pdo->exec("UPDATE users SET is_active=1,account_status='active' WHERE id=4");

    // Деактивация начала первой и держит общий барьер до фиксации.
    $transfer = $tx->run([2], function () use ($tx, $db, $first, $prefix): array {
        wsAssert($tx->workspaceDeactivationBlocker(2) === null, 'Участник ещё не владелец');
        $worker = wsAccountWorker('transfer', $first, $prefix);
        usleep(100000);
        wsAssert(proc_get_status($worker[0])['running'], 'Передача обошла заблокированный аккаунт');
        (new \App\Services\UserLifecycleService($db))->schedule(2, 1);
        return $worker;
    });
    wsAccountResult($transfer, 'denied:403');
    wsAssert((int) $db->fetchValue('SELECT owner_user_id FROM project_workspaces WHERE uid=:uid', [':uid'=>$first]) === 1,
        'Передача не назначает отключённый аккаунт');
    $pdo->exec("UPDATE users SET is_active=1,account_status='active',deletion_requested_at=NULL,purge_after=NULL WHERE id=2");

    // Передача первой получила shared-блокировки аккаунтов и ожидает строку пространства.
    $probe = new PrefixPDO($dsn, $user, $pass, $options);
    $probe->exec('SET innodb_lock_wait_timeout=1');
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT uid FROM project_workspaces WHERE uid=? FOR UPDATE');
        $lock->execute([$second]);
        $transfer = wsAccountWorker('transfer', $second, $prefix);
        $seen = false;
        for ($i = 0; !$seen && $i < 3; ++$i) {
            $probe->beginTransaction();
            try {
                $probe->query('SELECT id FROM users WHERE id=2 FOR UPDATE')->fetchColumn();
            } catch (PDOException $error) {
                wsAssert((int) ($error->errorInfo[1] ?? 0) === 1205, 'Ожидался конфликт с shared-блокировкой');
                $seen = true;
            } finally { $probe->rollBack(); }
            if (!$seen) usleep(50000);
        }
        wsAssert($seen, 'Не удалось подтвердить, что передача первой взяла барьер аккаунта');
        $delete = wsAccountWorker('delete', $second, $prefix);
    } finally { $pdo->rollBack(); }
    wsAccountResult($transfer, 'ok');
    wsAccountResult($delete, 'denied:409');
    wsAssert((int) $db->fetchValue('SELECT owner_user_id FROM project_workspaces WHERE uid=:uid', [':uid'=>$second]) === 2
        && (int) $db->fetchValue('SELECT is_active FROM users WHERE id=2') === 1,
        'Зафиксированный владелец остаётся активным');
}

if (($argv[1] ?? '') === 'account-worker') {
    $db = DatabaseManager::forConnection(new PrefixPDO($dsn, $user, $pass, $options));
    echo "ready\n";
    try {
        if ($argv[2] === 'transfer') {
            (new WorkspaceService($db))->transferOwnership(1, $argv[3], 2, 2, 'state-race-transfer');
        } elseif ($argv[2] === 'delete') {
            wsAccountAdmin($db)->requestDeletion(6, 2, 1);
        } elseif (in_array($argv[2], ['lifecycle-archive', 'lifecycle-delete'], true)) {
            $service = new WorkspaceService($db);
            $result = $argv[2] === 'lifecycle-delete'
                ? $service->changeDeletionState(1, $argv[3], true, 1, 'lifecycle-delete-race')
                : $service->changeArchiveState(1, $argv[3], true, 1, 'lifecycle-archive-race');
            echo ($result['error'] ?? null) === 'version_conflict' ? "conflict\n" : "ok\n";
            exit;
        } else {
            throw new RuntimeException('Неизвестный сценарий');
        }
        echo "ok\n";
    } catch (DomainException $error) {
        echo 'denied:' . $error->getCode() . "\n";
    }
    exit;
}

foreach (['', 'test_'] as $prefix) {
    putenv('DBPREFIX=' . $prefix);
    $pdo = new PrefixPDO($dsn, $user, $pass, $options);
    $db = DatabaseManager::forConnection($pdo);
    $pdo->exec("CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT DEFAULT 1,account_status VARCHAR(20) DEFAULT 'active',
            deletion_requested_at DATETIME NULL,anonymized_at DATETIME NULL);
        CREATE TABLE roles(id INT PRIMARY KEY,code VARCHAR(32));
        CREATE TABLE permissions(id INT AUTO_INCREMENT PRIMARY KEY,code VARCHAR(96) UNIQUE,module_id VARCHAR(64),description TEXT);
        CREATE TABLE user_roles(user_id INT,role_id INT);
        CREATE TABLE role_permissions(role_id INT,permission_id INT,UNIQUE KEY(role_id,permission_id));
        CREATE TABLE role_module_policies(role_id INT,module_id VARCHAR(64),policy_key VARCHAR(64),value_type VARCHAR(32),value_json TEXT);
        INSERT INTO roles VALUES(1,'user'); INSERT INTO users(id) VALUES(1),(2),(3),(4),(5);
        INSERT INTO user_roles VALUES(1,1),(2,1),(3,1),(4,1),(5,1)");
    try {
        $schema = (string) file_get_contents($root . '/database/workspaces_schema.sql');
        $migration = (string) file_get_contents($root . '/database/migrations/20261203_workspaces_foundation.sql');
        $linksMigration = (string)file_get_contents($root . '/database/migrations/20261203_workspace_links.sql');
        $invitationsMigration = (string) file_get_contents($root . '/database/migrations/20261203_workspaces_invitations.sql');
        $archiveMigration = (string) file_get_contents($root . '/database/migrations/20261203_workspaces_archive.sql');
        $deleteMigration = (string) file_get_contents($root . '/database/migrations/20261203_workspaces_soft_delete.sql');
        $watchersMigration = (string) file_get_contents($root . '/database/migrations/20261203_workspace_task_watchers.sql');
        $fresh = str_replace('    `version` BIGINT UNSIGNED NOT NULL DEFAULT 1,',
            "    `version` BIGINT UNSIGNED NOT NULL DEFAULT 1,\n    `lifecycle_state` ENUM('active','archived','deleted') NOT NULL DEFAULT 'active',\n    `pre_delete_state` ENUM('active','archived') DEFAULT NULL,",
            str_replace("\r\n", "\n", $migration));
        wsAssert(str_replace("\r\n","\n",$schema) === $fresh . str_replace("\r\n", "\n", $linksMigration . $invitationsMigration . $watchersMigration),
            'Схема новой установки расходится с ожидаемым результатом миграций');
        $pdo->exec($migration . $linksMigration);
        $old = str_repeat('0', 32);
        $pdo->exec("INSERT INTO project_workspaces(uid,owner_user_id,name,version) VALUES ('$old',1,'До обновления',5)");
        $pdo->exec("INSERT INTO project_workspace_members(workspace_uid,user_id,role) VALUES ('$old',2,'viewer')");
        $pdo->exec($invitationsMigration);
        $pdo->exec($invitationsMigration);
        // Динамическая DDL в SQL-строке должна пройти тот же schema-aware
        // prefix rewrite, что и пакетный мигратор (не PrefixPDO runtime).
        $schemaDb = new \Core\PrefixMysqli(getenv('TEST_DB_HOST') ?: '127.0.0.1', $user, $pass, $name,
            (int) (getenv('TEST_DB_PORT') ?: 3306));
        try {
            for ($run = 0; $run < 2; ++$run) {
                wsAssert($schemaDb->multi_query($archiveMigration), 'Не удалось применить миграцию архива');
                do {
                    $result = $schemaDb->store_result();
                    if ($result instanceof mysqli_result) $result->free();
                } while ($schemaDb->more_results() && $schemaDb->next_result());
                wsAssert($schemaDb->errno === 0, 'Ошибка SQL миграции архива');
            }
            for ($run = 0; $run < 2; ++$run) {
                wsAssert($schemaDb->multi_query($deleteMigration), 'Не удалось применить миграцию мягкого удаления');
                do {
                    $result = $schemaDb->store_result();
                    if ($result instanceof mysqli_result) $result->free();
                } while ($schemaDb->more_results() && $schemaDb->next_result());
                wsAssert($schemaDb->errno === 0, 'Ошибка SQL миграции мягкого удаления');
            }
        } finally { $schemaDb->close(); }
        $pdo->exec($watchersMigration);
        $pdo->exec($watchersMigration);
        wsAssert($pdo->query("SELECT lifecycle_state FROM project_workspaces WHERE uid='$old'")->fetchColumn() === 'active',
            'Существующее пространство мигрирует в active');
        wsAssert((int) $db->fetchValue('SELECT version FROM project_workspaces WHERE uid=:uid', [':uid' => $old]) === 5
            && $db->fetchValue('SELECT role FROM project_workspace_members WHERE workspace_uid=:uid', [':uid' => $old]) === 'viewer',
            'Миграция приглашений не меняет существующие пространства или членство');
        $pdo->exec((string) file_get_contents($root . '/database/migrations/20261017_mutation_commands.sql'));
        $pdo->exec((string) file_get_contents($root . '/database/notifications_schema.sql'));
        $service = new WorkspaceService($db);
        $uid = str_repeat('a',32);
        wsAssert($service->create(1,$uid,'Проект','create-project-001')['version'] === 1,'Создание');
        wsAssert($service->create(1,$uid,'Проект','create-project-001')['replayed'] === true,'Повтор создания');
        $eventSpace = md5('workspace-archive-events-test');
        $service->create(1,$eventSpace,'Приватное название стенда','event-space-create');
        $service->changeMember(1,$eventSpace,2,'viewer',1,'event-user-two');
        $service->changeMember(1,$eventSpace,3,'viewer',2,'event-user-three');
        $pdo->exec("INSERT INTO notification_channel_configs(channel,owner_scope,label,enabled,config_json)
            VALUES('email',0,'Test only',1,'{}')");
        $pdo->exec("INSERT INTO notification_subscriptions(user_id,category,enabled,in_app_enabled,email_enabled)
            VALUES(2,'workspaces.lifecycle',1,1,1),(3,'workspaces.lifecycle',1,1,1)");
        $service->changeArchiveState(1,$eventSpace,true,3,'event-archive');
        wsAssert($service->changeArchiveState(1,$eventSpace,true,3,'event-archive')['replayed'] === true,
            'Повтор архива не создаёт второе уведомление');
        $service->changeMember(1,$eventSpace,2,null,4,'event-member-revoke');
        wsDenied(fn() => $service->showWorkspace(2,$eventSpace));
        $service->changeArchiveState(1,$eventSpace,false,5,'event-restore');
        $rows = $db->fetchAll("SELECT e.event_name,n.recipient_user_id,n.title,n.body,n.target_path
            FROM notification_events e JOIN notifications n ON n.event_id=e.id
            WHERE e.source_name='workspaces' ORDER BY e.id,n.recipient_user_id");
        wsAssert(array_map(static fn(array $r): array => [$r['event_name'],(int)$r['recipient_user_id']],$rows)
            === [['workspaces.archived',2],['workspaces.archived',3],['workspaces.restored',3]],
            'Новое событие получает только оставшийся участник; автор, посторонний и исключённый его не получают');
        foreach ($rows as $row) {
            wsAssert(!str_contains($row['title'] . $row['body'], 'Приватное название стенда')
                && $row['target_path'] === '/workspaces/?workspace=' . $eventSpace,
                'Сообщение без содержимого пространства и с безопасной ссылкой');
        }
        wsAssert((int) $db->fetchValue('SELECT COUNT(*) FROM notification_delivery_jobs') === 0,
            'Уведомления жизненного цикла не ставятся во внешнюю очередь');
        echo '[OK] Workspaces: события архива и возврата, исключённый новых уведомлений не получил' . PHP_EOL;
        $searchProjects = [
            md5('ws-search-active-owned') => [1, 'Поиск %_ свой', 'active'],
            md5('ws-search-active-member') => [2, 'Поиск %_ участник', 'active'],
            md5('ws-search-active-foreign') => [3, 'Поиск %_ чужой', 'active'],
            md5('ws-search-archived') => [1, 'Поиск %_ архив', 'archived'],
            md5('ws-search-deleted') => [1, 'Поиск %_ удалён', 'deleted'],
            md5('ws-search-nonliteral') => [1, 'Поиск XX другой', 'active'],
        ];
        [$searchOwned,$searchMember,$searchForeign,$searchArchived,$searchDeleted] = array_keys($searchProjects);
        $insertSearch = $pdo->prepare('INSERT INTO project_workspaces(uid,owner_user_id,name,lifecycle_state) VALUES(?,?,?,?)');
        foreach ($searchProjects as $projectUid => $fixture) $insertSearch->execute([$projectUid, ...$fixture]);
        $service->changeMember(2,$searchMember,1,'viewer',1,'search-member-grant');
        $searchExpected = [$searchOwned,$searchMember];
        rsort($searchExpected);
        wsAssert($service->searchCandidateIds(1,'Поиск %_',50) === $searchExpected
            && $service->searchCandidateIds(1,'Поиск %_',1) === [$searchExpected[0]], 'Буквальный ограниченный поиск пространств');
        $foundSpaces = $service->resolveSearchResults(1,[$searchOwned,$searchMember,$searchForeign,$searchArchived,$searchDeleted]);
        ksort($foundSpaces);
        $visibleSpaces = [
            $searchOwned => ['uid'=>$searchOwned,'title'=>'Поиск %_ свой','href'=>'/workspaces/?workspace='.$searchOwned],
            $searchMember => ['uid'=>$searchMember,'title'=>'Поиск %_ участник','href'=>'/workspaces/?workspace='.$searchMember],
        ];
        ksort($visibleSpaces);
        wsAssert($foundSpaces === $visibleSpaces, 'Выдача не включает чужие, архив и корзину');
        $pdo->prepare('UPDATE project_workspaces SET name=? WHERE uid=?')->execute(['Новое название',$searchOwned]);
        wsAssert($service->resolveSearchResults(1,[$searchOwned]) === [
            $searchOwned => ['uid'=>$searchOwned,'title'=>'Новое название','href'=>'/workspaces/?workspace='.$searchOwned],
        ], 'Берётся текущее название');
        $service->changeMember(2,$searchMember,1,null,2,'search-member-revoke');
        wsAssert($service->resolveSearchResults(1,[$searchOwned],'Поиск %_') === []
            && isset($service->resolveSearchResults(1,[$searchOwned],'новое название')[$searchOwned]),
            'Старый запрос исключает уже переименованное пространство');
        wsAssert($service->resolveSearchResults(1,[$searchMember]) === []
            && $service->searchCandidateIds(1,'Поиск %_',50) === [], 'Повторная проверка не выдаёт отозванное членство');
        $pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
        wsDenied(fn() => $service->searchCandidateIds(1,'Новое',50));
        wsDenied(fn() => $service->resolveSearchResults(1,[$searchOwned]));
        $pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
        $deleteSearch = $pdo->prepare('DELETE FROM project_workspaces WHERE uid=?');
        foreach (array_keys($searchProjects) as $projectUid) $deleteSearch->execute([$projectUid]);
        echo "[OK] Поиск рабочих пространств: имена, ACL, отзыв; DBPREFIX=" . $prefix . PHP_EOL;

        wsDenied(fn() => $service->requireWorkspaceAccess(2,$uid));
        $service->changeMember(1,$uid,2,'manager',1,'member-add-002');
        $service->changeMember(1,$uid,3,'manager',2,'member-add-003');
        wsDenied(fn() => $service->changeMember(2,$uid,3,'viewer',3,'manager-denied-003'));
        wsDenied(fn() => $service->changeMember(2,$uid,2,'manager',3,'self-promote-002'));
        wsDenied(fn() => $service->changeMember(2,$uid,1,null,3,'owner-denied-001'));
        $changed = $service->changeMember(2,$uid,4,'viewer',3,'viewer-add-004');
        wsAssert($changed['version'] === 4,'Версия состава');
        wsAssert($service->changeMember(2,$uid,4,'viewer',3,'viewer-add-004')['replayed'] === true,'Повтор состава');
        wsDenied(fn() => $service->requireWorkspaceAccess(4,$uid,true));
        wsAssert($service->requireWorkspaceAccess(4,$uid)['role'] === 'viewer','Чтение наблюдателем');
        wsAssert($service->changeMember(1,$uid,5,'member',3,'stale-member-005')['error'] === 'version_conflict','Конфликт версии');
        $service->changeMember(1,$uid,2,null,4,'revoke-manager-002');
        wsDenied(fn() => $service->changeMember(2,$uid,4,'viewer',3,'viewer-add-004'));
        wsDenied(fn() => $service->requireWorkspaceAccess(2,$uid));
        $pdo->exec('DELETE FROM role_permissions');
        wsDenied(fn() => $service->requireWorkspaceAccess(1,$uid));
        $pdo->exec("INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='workspaces.use'");
        $pdo->exec("UPDATE users SET account_status='blocked' WHERE id=1");
        wsDenied(fn() => $service->create(1,$uid,'Проект','create-project-001'));
        $pdo->exec("UPDATE users SET account_status='active' WHERE id=1");

        // Отдельное соединение не может обойти блокировку пространства при отзыве/изменении состава.
        $other = new PrefixPDO($dsn,$user,$pass,$options);
        $other->exec('SET SESSION innodb_lock_wait_timeout=1');
        $pdo->beginTransaction();
        $pdo->query("SELECT uid FROM project_workspaces WHERE uid='" . $uid . "' FOR UPDATE")->fetch();
        try {
            try {
                (new WorkspaceService(DatabaseManager::forConnection($other)))
                    ->changeMember(1,$uid,5,'member',5,'concurrent-member-005');
                throw new RuntimeException('Вторая транзакция обошла блокировку');
            } catch (PDOException $e) { wsAssert((int) ($e->errorInfo[1] ?? 0) === 1205,'Ожидался timeout блокировки'); }
        } finally { $pdo->rollBack(); }
        wsAssert($service->changeMember(1,$uid,5,'member',5,'concurrent-member-005')['version'] === 6,'Повтор после отката');
        $pdo->exec("INSERT INTO role_module_policies VALUES(1,'workspaces','max_members','int','4')");
        // Владелец и три участника уже занимают весь лимит. Отказ не оставляет квитанции.
        wsDenied(fn() => $service->changeMember(1,$uid,2,'member',6,'limited-member-002'));
        wsAssert((int)$db->fetchValue("SELECT COUNT(*) FROM mutation_commands WHERE command_id='limited-member-002'") === 0,'Квитанция не откатилась');
        $pdo->exec('DELETE FROM role_module_policies');
        $service->changeMember(1,$uid,2,'member',6,'limited-member-002');
        $pdo->exec('CREATE TABLE tasks(id INT PRIMARY KEY,uid CHAR(32),user_id INT,title VARCHAR(100),status VARCHAR(32),priority VARCHAR(32),due_date DATETIME,is_deleted INT,updated_at DATETIME)');
        $pdo->exec("INSERT INTO permissions(code,module_id,description) VALUES('tasks.use','tasks','Задачи'); INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='tasks.use'");
        $taskUid = str_repeat('b',32);
        $pdo->exec("INSERT INTO tasks VALUES(1,'$taskUid',1,'Личная задача','pending','low',NULL,0,NOW())");
        $registry = new \Core\ModuleCapabilityRegistry();
        $registry->register('tasks','workspace.tasks.calendar-links',new \Modules\Tasks\TasksCalendarLinkProvider($db));
        $linked = new WorkspaceService($db,$registry);
        wsAssert($linked->changeResourceLink(1,$uid,'task',$taskUid,true,7,'attach-task-001')['version'] === 8,'Добавление связи');
        wsAssert(count($linked->resourceLinks(1,$uid)) === 1,'Владелец видит свою задачу');
        wsAssert($linked->resourceLinks(2,$uid) === [],'Участник получил чужую задачу');
        wsDenied(fn() => $linked->changeResourceLink(4,$uid,'task',$taskUid,true,8,'viewer-attach-001'));
        $pdo->exec('UPDATE tasks SET is_deleted=1');
        wsAssert($linked->resourceLinks(1,$uid) === [],'Удалённый ресурс раскрывается');
        $linked->changeResourceLink(1,$uid,'task',$taskUid,false,8,'detach-task-001');
        wsAssert((int)$db->fetchValue('SELECT COUNT(*) FROM tasks') === 1,'Снятие связи удалило исходную задачу');
        $pdo->exec('UPDATE tasks SET is_deleted=0');
        $linked->changeResourceLink(1,$uid,'task',$taskUid,true,9,'archive-link-attach');
        wsDenied(fn() => $linked->changeArchiveState(2,$uid,true,10,'archive-denied-member'));
        wsDenied(fn() => $linked->changeArchiveState(4,$uid,true,10,'archive-denied-viewer'));
        $linked->changeArchiveState(1,$uid,true,10,'archive-linked-space');
        wsAssert(count($linked->resourceLinks(1,$uid)) === 1 && $linked->resourceLinks(2,$uid) === [],
            'Архив не скрывает разрешённую связь и не расширяет права исходной задачи');
        try {
            $linked->changeResourceLink(1,$uid,'task',$taskUid,false,11,'archive-link-denied');
            throw new RuntimeException('Архив позволил изменить связь');
        } catch (DomainException $error) { wsAssert($error->getCode() === 409,'Изменение связи в архиве закрыто'); }
        wsDenied(fn() => $linked->changeArchiveState(2,$uid,false,11,'restore-denied-member'));
        wsDenied(fn() => $linked->changeArchiveState(4,$uid,false,11,'restore-denied-viewer'));
        $linked->changeArchiveState(1,$uid,false,11,'archive-linked-restore');
        $pdo->exec('UPDATE tasks SET is_deleted=1');
        wsAssert($linked->resourceLinks(1,$uid) === [],'После восстановления исходное право проверено заново');
        $pdo->exec('UPDATE tasks SET is_deleted=0');
        $linked->changeDeletionState(1,$uid,true,12,'soft-delete-linked-space');
        foreach ([1,2,4] as $actor) {
            try {
                $linked->resourceLinks($actor,$uid);
                throw new RuntimeException('Источник раскрыт после удаления пространства');
            } catch (DomainException $error) { wsAssert($error->getCode() === 404,'Даже владелец не получает связанные материалы'); }
        }
        try {
            $linked->changeResourceLink(1,$uid,'task',$taskUid,false,13,'delete-link-denied');
            throw new RuntimeException('Удалённое пространство позволило изменить связь');
        } catch (DomainException $error) { wsAssert($error->getCode() === 404,'Изменение связи после удаления закрыто'); }
        wsAssert((int)$db->fetchValue('SELECT COUNT(*) FROM tasks') === 1,'Мягкое удаление затронуло исходную задачу');
        $pdo->exec('UPDATE tasks SET is_deleted=1');
        $linked->changeDeletionState(1,$uid,false,13,'soft-delete-linked-restore');
        wsAssert($linked->resourceLinks(1,$uid) === [],'Восстановление не присваивает отозванное исходное право');
        $pdo->exec('UPDATE tasks SET is_deleted=0');
        wsAssert(count($linked->resourceLinks(1,$uid)) === 1,'Исходная связь сохранена');
        wsAssert((int)$db->fetchValue('SELECT COUNT(*) FROM project_workspace_members WHERE user_id=1') === 0,'Владелец продублирован');
        $pdo->exec("ALTER TABLE users ADD uid CHAR(32), ADD username VARCHAR(80), ADD email VARCHAR(80),
            ADD firstname VARCHAR(80), ADD lastname VARCHAR(80), ADD patronymic VARCHAR(80), ADD phone VARCHAR(50),
            ADD role INT, ADD avatar VARCHAR(80), ADD purge_after DATETIME,
            ADD updated_at DATETIME, ADD auth_session_epoch INT NOT NULL DEFAULT 1,
            ADD password_hash VARCHAR(255), ADD property TEXT, ADD totp_enabled INT NOT NULL DEFAULT 0,
            ADD totp_confirmed_at DATETIME, ADD created_at DATETIME;
            CREATE TABLE system_settings(setting_key VARCHAR(64) PRIMARY KEY,setting_value TEXT);
            CREATE TABLE user_fields(id INT PRIMARY KEY, field_name VARCHAR(50),field_type VARCHAR(50),field_label VARCHAR(50),is_required INT);
            INSERT INTO permissions(code,module_id,description) VALUES('profile.use','profile','Проверка');
            INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code='profile.use';
            CREATE TABLE module_lifecycle(module_id VARCHAR(50),configured_state VARCHAR(50),effective_state VARCHAR(50));
            INSERT INTO module_lifecycle VALUES('workspaces','disabled','disabled');
            INSERT INTO roles VALUES(2,'admin'); INSERT INTO users(id) VALUES(6); INSERT INTO user_roles VALUES(6,2);
            INSERT INTO permissions(code,module_id,description) VALUES('admin.users.manage','admin','Проверка');
            INSERT INTO role_permissions SELECT 2,id FROM permissions WHERE code='admin.users.manage'");
        wsSharedTaskLinks($pdo, $db, $root);
        echo '[OK] Связь общей задачи: два ACL, отдельный источник, отзыв, повторы и BASE_PATH; DBPREFIX=' . $prefix . PHP_EOL;
        $passwordHash = password_hash('workspaces-test-profile-password', PASSWORD_BCRYPT);
        $prepareProfile = $pdo->prepare("UPDATE users SET password_hash=?,username=CONCAT('profile-',id), role=999 WHERE id IN (1,4)");
        $prepareProfile->execute([$passwordHash]);
        wsAccountRaces($pdo, $db, $dsn, $user, $pass, $options, $prefix);
        $raceUid = str_repeat('e', 32);
        $service->create(1, $raceUid, 'Архив и удаление одновременно', 'lifecycle-race-create');
        $pdo->beginTransaction();
        try {
            $hold = $pdo->prepare('SELECT uid FROM project_workspaces WHERE uid=? FOR UPDATE');
            $hold->execute([$raceUid]);
            $archiveWorker = wsAccountWorker('lifecycle-archive', $raceUid, $prefix);
            $deleteWorker = wsAccountWorker('lifecycle-delete', $raceUid, $prefix);
            usleep(100000);
            wsAssert(proc_get_status($archiveWorker[0])['running'] && proc_get_status($deleteWorker[0])['running'],
                'Конкурирующие переходы ожидают один барьер пространства');
        } finally { $pdo->rollBack(); }
        $archivedResult = wsWorkerOutcome($archiveWorker);
        $deletedResult = wsWorkerOutcome($deleteWorker);
        $race = $service->showWorkspace(1, $raceUid);
        wsAssert($race['version'] === 2 && (
            ($archivedResult === 'ok' && $deletedResult === 'conflict' && $race['state'] === 'archived')
            || ($archivedResult === 'denied:404' && $deletedResult === 'ok' && $race['state'] === 'deleted')
        ), 'При конкуренции архив/удаление проходит ровно один переход');
        echo '[OK] Конкурентный архив/удаление одной версии; DBPREFIX=' . $prefix . PHP_EOL;
        echo '[OK] Учётные записи, владение и два порядка конкурентных операций; DBPREFIX=' . $prefix . PHP_EOL;
        $pdo->exec("CREATE TABLE user_files (id INT PRIMARY KEY, uid VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
            user_id INT, name VARCHAR(100), extension VARCHAR(12), size INT, is_deleted TINYINT, type VARCHAR(20), parent_id INT, path VARCHAR(255));
            CREATE TABLE notes (id INT PRIMARY KEY, uid VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
                user_id INT, notename VARCHAR(100), updated_note DATETIME, is_deleted TINYINT);
            CREATE TABLE calendar_events (id INT PRIMARY KEY, uid CHAR(36), owner_user_id INT, title VARCHAR(100),
                description TEXT, location VARCHAR(100), is_all_day TINYINT, timezone VARCHAR(30), starts_at_utc DATETIME,
                ends_at_utc DATETIME, recurrence_rule TEXT, status VARCHAR(16));
            CREATE TABLE calendar_event_reminder_offsets (event_id INT, offset_seconds INT);
            INSERT INTO user_files VALUES (1,'folder-fixture',1,'Родитель','',0,0,'folder',NULL,NULL),
                (2,CONCAT('ea',REPEAT('1',30)),1,'Личный файл','txt',13,0,'text',1,'fixture.txt');
            INSERT INTO notes VALUES (1,CONCAT('ea',REPEAT('2',30)),1,'Личная заметка',NOW(),0);
            INSERT INTO calendar_events VALUES (1,'a1111111-1111-4111-8111-111111111111',1,'Личное событие',
                '', '',0,'UTC','2026-07-14 08:00:00',NULL,NULL,'active');
            INSERT INTO permissions(code,module_id,description) VALUES
                ('files.use','files','Проверка'),('notes.use','notes','Проверка'),('calendar.use','calendar','Проверка');
            INSERT INTO role_permissions SELECT 1,id FROM permissions WHERE code IN ('files.use','notes.use','calendar.use')");
        require_once $root . '/modules/notes/NotesCalendarLinkProvider.php';
        $noteSearch = new \Modules\Notes\NotesCalendarLinkProvider(DatabaseManager::forConnection($pdo));
        $literal = str_repeat('b', 32);
        $foreign = str_repeat('c', 32);
        $deleted = str_repeat('d', 32);
        $wildcard = str_repeat('e', 32);
        $pdo->exec("INSERT INTO notes VALUES
            (92,'{$literal}',1,'Поиск %_ личное',NOW(),0),
            (93,'{$foreign}',2,'Поиск %_ чужое',NOW(),0),
            (94,'{$deleted}',1,'Поиск %_ удалено',NOW(),1),
            (95,'{$wildcard}',1,'Поиск XX похожее',NOW(),0)");
        wsAssert($noteSearch->searchCandidateIds(1, '%_', 50) === [$literal],
            'Буквальный поиск заметок не должен видеть чужие, удалённые или шаблонные совпадения');
        wsAssert($noteSearch->resolveSearchResults(1, [$literal, $foreign, $deleted]) === [
            $literal => ['uid' => $literal, 'title' => 'Поиск %_ личное', 'href' => '/notes/' . $literal . '/edit'],
        ], 'Свежая проекция должна содержать только разрешённый заголовок и ссылку');
        $pdo->exec("UPDATE notes SET notename='Обновлено' WHERE uid='{$literal}'");
        wsAssert($noteSearch->resolveSearchResults(1, [$literal], '%_') === []
            && isset($noteSearch->resolveSearchResults(1, [$literal], 'обновлено')[$literal]),
            'Старый запрос исключает уже переименованную заметку');
        $pdo->exec("UPDATE notes SET is_deleted=1 WHERE uid='{$literal}'");
        wsAssert($noteSearch->resolveSearchResults(1, [$literal]) === [], 'Удалённый кандидат не возвращается');
        $pdo->exec("DELETE FROM notes WHERE id BETWEEN 92 AND 95");
        echo "[OK] Поиск личных заголовков и повторная проверка; DBPREFIX=" . $prefix . PHP_EOL;
        $pdo->exec("ALTER TABLE tasks ADD archived_at DATETIME NULL");
        $taskSearch = new \Modules\Tasks\TasksCalendarLinkProvider(DatabaseManager::forConnection($pdo));
        $pdo->exec("INSERT INTO tasks (id,uid,user_id,title,status,priority,due_date,is_deleted,updated_at,archived_at) VALUES
            (92,'{$literal}',1,'Задача %_ моя','pending','low',NULL,0,NOW(),NULL),
            (93,'{$foreign}',2,'Задача %_ чужая','pending','low',NULL,0,NOW(),NULL),
            (94,'{$deleted}',1,'Задача %_ удалена','pending','low',NULL,1,NOW(),NULL),
            (95,'{$wildcard}',1,'Задача %_ архив','pending','low',NULL,0,NOW(),NOW()),
            (96,REPEAT('f',32),1,'Задача XX похожая','pending','low',NULL,0,NOW(),NULL)");
        wsAssert($taskSearch->searchCandidateIds(1, '%_', 50) === [$literal],
            'Буквальный поиск личного не видит чужие, удалённые, архивные или шаблонные совпадения');
        wsAssert($taskSearch->resolveSearchResults(1, [$literal, $foreign, $deleted, $wildcard]) === [
            $literal => ['uid' => $literal, 'title' => 'Задача %_ моя', 'href' => '/tasks/?task=' . $literal],
        ], 'Свежая проекция личной задачи должна содержать только заголовок и прямой переход');
        $pdo->exec("UPDATE tasks SET title='Обновлена' WHERE uid='{$literal}'");
        wsAssert($taskSearch->resolveSearchResults(1, [$literal], '%_') === []
            && isset($taskSearch->resolveSearchResults(1, [$literal], 'обновлена')[$literal]),
            'Старый запрос исключает уже переименованную задачу');
        $pdo->exec("UPDATE tasks SET archived_at=NOW() WHERE uid='{$literal}'");
        wsAssert($taskSearch->resolveSearchResults(1, [$literal]) === [], 'Архивированный кандидат не выдаётся');
        $pdo->exec("DELETE FROM tasks WHERE id BETWEEN 92 AND 96");
        echo "[OK] Поиск личных задач и повторная проверка; DBPREFIX=" . $prefix . PHP_EOL;
        $pdo->exec((string)file_get_contents($root.'/database/boards_schema.sql'));
        $pdo->exec("INSERT INTO visual_boards(uid,owner_user_id,title) VALUES(REPEAT('9',32),1,'Исходная визуальная доска')");
        foreach (['20261022_tasks_api_tokens.sql', '20261022_tasks_api_rate_audit.sql'] as $migration) {
            $pdo->exec((string) file_get_contents($root . '/database/migrations/' . $migration));
        }
        wsHttp($name, $user, $pass, $prefix, $pdo, true);
        wsHttp($name, $user, $pass, $prefix, $pdo);
        echo '[OK] Основа пространства, повторы, отзыв, конфликт и два соединения; DBPREFIX=' . $prefix . PHP_EOL;
    } finally {
        foreach (['notification_sms_quota','notification_action_tokens','notification_receipt_attestations','notification_push_subscriptions','notification_runtime_state','notification_delivery_attempts','notification_delivery_jobs','notification_channel_configs','notification_subscriptions','notifications','notification_events','calendar_event_reminder_offsets','calendar_events','notes','user_files','visual_board_checkpoints','visual_board_events','visual_board_replies','visual_board_threads','visual_board_presence','visual_board_objects','visual_board_invitations','visual_board_members','visual_boards','project_workspace_task_watchers','project_workspace_invitations','project_workspace_links','project_workspace_members','project_workspaces','task_board_assignees','task_board_items','task_board_members','task_boards','tasks','task_api_access_log','task_api_rate_buckets','task_api_tokens','module_lifecycle','user_fields','system_settings','mutation_commands','role_module_policies','role_permissions','user_roles','permissions','roles','users'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
