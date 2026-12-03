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
    (require $root . '/modules/workspaces/runtime.php')->registerRoutes($router);
    $router->dispatch();
    return;
}

require_once $root . '/core/PrefixPDO.php';
require_once $root . '/core/WorkspaceAccessProvider.php';
require_once $root . '/modules/workspaces/WorkspaceService.php';
require_once $root . '/core/WorkspaceCalendarLinkTargetProvider.php';
require_once $root . '/modules/tasks/TasksCalendarLinkProvider.php';

use Core\DatabaseManager;
use Core\PrefixPDO;
use Modules\Workspaces\WorkspaceService;

function wsAssert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function wsDenied(callable $operation): void {
    try { $operation(); } catch (DomainException $e) {
        wsAssert(in_array($e->getCode(), [403,404], true), 'Неверный отказ'); return;
    }
    throw new RuntimeException('Ожидался отказ доступа');
}

function wsHttp(string $name, string $user, string $pass, string $prefix, PrefixPDO $pdo): void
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
        foreach ([1, 2, 4] as $actor) {
            $sessions[$actor] = bin2hex(random_bytes(16));
            file_put_contents($dir . '/sess_' . $sessions[$actor],
                'auth|b:1;user_id|' . serialize($actor) . '_csrf_token|' . serialize($token));
        }
        $log = $dir . '/server.log';
        $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $dir, '-d', 'session.name=PHPSESSID',
            '-d', 'session.serialize_handler=php', '-S', $address, __FILE__],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes, dirname(__DIR__, 2), array_replace(getenv(), [
                'WORKSPACE_HTTP_TEST' => '1', 'BASE_PATH' => '/notes-test/', 'DBDRIVER' => 'mysql',
                'DBNAME' => $name, 'DBUSER' => $user, 'DBPASS' => $pass, 'DBPREFIX' => $prefix,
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
            ?array $payload = null, bool $csrf = true) use ($address, $sessions, $token): array {
            $headers = ['Accept: application/json'];
            if ($actor !== null) $headers[] = 'Cookie: PHPSESSID=' . $sessions[$actor];
            if ($payload !== null) $headers[] = 'Content-Type: application/json';
            if ($csrf) $headers[] = 'X-CSRF-Token: ' . $token;
            $context = stream_context_create(['http' => [
                'method' => $method, 'header' => $headers, 'timeout' => 5, 'ignore_errors' => true,
                'follow_location' => 0, 'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
            ]]);
            $body = file_get_contents('http://' . $address . '/notes-test/api/workspaces' . $path, false, $context);
            $responseHeaders = http_get_last_response_headers() ?? [];
            wsAssert(is_string($body) && preg_match('~^HTTP/\S+ ' . $status . '\b~', $responseHeaders[0] ?? '') === 1,
                "$method $path: ожидался $status, получен " . ($responseHeaders[0] ?? 'нет ответа'));
            wsAssert(in_array('Content-Type: application/json; charset=utf-8', $responseHeaders, true), 'Ожидался JSON');
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        };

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
        foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
        rmdir($dir);
    }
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

foreach (['', 'test_'] as $prefix) {
    putenv('DBPREFIX=' . $prefix);
    $pdo = new PrefixPDO($dsn, $user, $pass, $options);
    $db = DatabaseManager::forConnection($pdo);
    $pdo->exec("CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT DEFAULT 1,account_status VARCHAR(20) DEFAULT 'active');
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
        wsAssert(str_replace("\r\n","\n",$schema) === str_replace("\r\n","\n",$migration . $linksMigration . $invitationsMigration), 'Миграции расходятся со схемой');
        $pdo->exec($migration . $linksMigration);
        $old = str_repeat('0', 32);
        $pdo->exec("INSERT INTO project_workspaces(uid,owner_user_id,name,version) VALUES ('$old',1,'До обновления',5)");
        $pdo->exec("INSERT INTO project_workspace_members(workspace_uid,user_id,role) VALUES ('$old',2,'viewer')");
        $pdo->exec($invitationsMigration);
        $pdo->exec($invitationsMigration);
        wsAssert((int) $db->fetchValue('SELECT version FROM project_workspaces WHERE uid=:uid', [':uid' => $old]) === 5
            && $db->fetchValue('SELECT role FROM project_workspace_members WHERE workspace_uid=:uid', [':uid' => $old]) === 'viewer',
            'Миграция приглашений не меняет существующие пространства или членство');
        $pdo->exec((string) file_get_contents($root . '/database/migrations/20261017_mutation_commands.sql'));
        $service = new WorkspaceService($db);
        $uid = str_repeat('a',32);
        wsAssert($service->create(1,$uid,'Проект','create-project-001')['version'] === 1,'Создание');
        wsAssert($service->create(1,$uid,'Проект','create-project-001')['replayed'] === true,'Повтор создания');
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
        wsAssert((int)$db->fetchValue('SELECT COUNT(*) FROM project_workspace_members WHERE user_id=1') === 0,'Владелец продублирован');
        wsHttp($name, $user, $pass, $prefix, $pdo);
        echo '[OK] Основа пространства, повторы, отзыв, конфликт и два соединения; DBPREFIX=' . $prefix . PHP_EOL;
    } finally {
        foreach (['project_workspace_invitations','project_workspace_links','project_workspace_members','project_workspaces','tasks','mutation_commands','role_module_policies','role_permissions','user_roles','permissions','roles','users'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
