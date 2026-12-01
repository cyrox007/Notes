<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/SecurityEventLog.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/core/UserActionLog.php';

use Core\SecurityEventLog;

function observabilityAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] security observability: {$message}\n");
        exit(1);
    }
}

function observabilityRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $candidate = $path . DIRECTORY_SEPARATOR . $item;
        if (is_dir($candidate) && !is_link($candidate)) {
            observabilityRemoveTree($candidate);
        } else {
            @unlink($candidate);
        }
    }
    @rmdir($path);
}

$temp = sys_get_temp_dir() . '/notes-security-observability-' . bin2hex(random_bytes(6));
observabilityAssert(mkdir($temp, 0700, true), 'cannot create external test directory');
$logPath = $temp . '/security-events.jsonl';

try {
    $log = new SecurityEventLog($logPath, $root);
    $now = time();

    $log->record(
        'auth.login_success',
        'info',
        'auth',
        'user',
        7,
        [
            'client_ip' => '203.0.113.5',
            'license_token' => 'LICENSE-TOKEN-MUST-NOT-LEAK',
            'password' => 'PASSWORD-MUST-NOT-LEAK',
            'nested' => ['cookie' => 'COOKIE-MUST-NOT-LEAK', 'safe' => 'visible',
                'accessToken' => 'CAMEL-MUST-NOT-LEAK', 'message' => 'MESSAGE-MUST-NOT-LEAK'],
            'note-content' => 'CONTENT-MUST-NOT-LEAK',
            'sql.params' => ['SQL-MUST-NOT-LEAK'],
            'diagnostic' => 'Bearer BEARER-MUST-NOT-LEAK',
        ]
    );
    $log->record('auth.login_failed', 'warning', 'auth', 'anonymous', null, ['client_ip' => '203.0.113.6']);
    $log->record('auth.login_blocked', 'warning', 'auth', 'user', 8);
    $log->record('auth.rate_limited', 'warning', 'auth_rate_limit', 'anonymous', null, ['retry_after' => 30]);
    $log->record('update.apply_failed', 'critical', 'updater', 'cli', null, ['error_code' => 'fixture']);

    observabilityAssert(is_file($logPath), 'JSONL log was not created');
    $raw = (string) file_get_contents($logPath);
    foreach ([
        'LICENSE-TOKEN-MUST-NOT-LEAK',
        'PASSWORD-MUST-NOT-LEAK',
        'COOKIE-MUST-NOT-LEAK',
        'CAMEL-MUST-NOT-LEAK', 'MESSAGE-MUST-NOT-LEAK', 'CONTENT-MUST-NOT-LEAK',
        'SQL-MUST-NOT-LEAK', 'BEARER-MUST-NOT-LEAK',
    ] as $secret) {
        observabilityAssert(!str_contains($raw, $secret), 'sensitive context leaked into JSONL');
    }
    observabilityAssert(substr_count($raw, '[redacted]') >= 3, 'sensitive values were not redacted');

    $service = new \Core\ServiceLog($temp . '/service-events.jsonl', $root);
    $service->record('database.fixture', 'error', 'database', [
        'message' => 'EXCEPTION-MUST-NOT-LEAK', 'error_code' => '23000',
        'query_type' => 'SELECT', 'query_count' => 3,
        'nested' => ['apiKey' => 'KEY-MUST-NOT-LEAK', 'APIKey' => 'ACRONYM-MUST-NOT-LEAK',
            'DBPASS' => 'DBPASS-MUST-NOT-LEAK', 'safe' => 'visible'],
        'url' => '/files?ticket=URL-MUST-NOT-LEAK',
    ]);
    $serviceBytes = (string) file_get_contents($service->path());
    foreach (['EXCEPTION-MUST-NOT-LEAK','KEY-MUST-NOT-LEAK','URL-MUST-NOT-LEAK','ACRONYM-MUST-NOT-LEAK','DBPASS-MUST-NOT-LEAK'] as $secret) {
        observabilityAssert(!str_contains($serviceBytes, $secret), 'сервисный журнал раскрыл секрет');
    }
    observabilityAssert(str_contains($serviceBytes, '23000') && str_contains($serviceBytes, 'visible')
        && ($service->tail()[0]['context']['query_type'] ?? '') === 'SELECT'
        && ($service->tail()[0]['context']['query_count'] ?? null) === 3,
        'сервисный журнал потерял структурированную диагностику');
    file_put_contents($service->path(), json_encode(['schema'=>1,'event'=>'legacy.fixture','context'=>[
        'message'=>'LEGACY-MUST-NOT-LEAK','error_code'=>'fixture']]) . PHP_EOL, FILE_APPEND);
    observabilityAssert(!str_contains(json_encode($service->tail()), 'LEGACY-MUST-NOT-LEAK'),
        'старое событие раскрыто при экспорте');

    // Реальные SQLite-операции через DatabaseManager и UserActionLog, без внешнего сервера.
    $pdo = PDO::connect('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_BOTH]);
    $pdo->createFunction('NOW', static fn (int $precision): string => '2026-12-01 00:00:00', 1);
    $previousErrorLog = ini_get('error_log');
    ini_set('error_log', $temp . '/database-runtime.log');
    // SQL-диагностика после #601 включается только на уровне DEBUG.
    $previousLogLevel = getenv('LOG_LEVEL');
    putenv('LOG_LEVEL=DEBUG');
    $db = \Core\DatabaseManager::forConnection($pdo, true);
    putenv($previousLogLevel === false ? 'LOG_LEVEL' : 'LOG_LEVEL=' . $previousLogLevel);
    $db->execute('CREATE TABLE users(id INTEGER,uid TEXT,username TEXT)');
    $db->execute("INSERT INTO users VALUES(7,'fixture-user','fixture')");
    $db->execute('CREATE TABLE user_action_log(id INTEGER PRIMARY KEY, actor_id INTEGER,actor_uid TEXT,actor_username TEXT,
        module_id TEXT,action TEXT,transport TEXT,outcome TEXT,status_code INTEGER,details TEXT,occurred_at TEXT)');
    $db->execute("SELECT 'LITERAL-MUST-NOT-LEAK', :text", [':text'=>'BOUND-MUST-NOT-LEAK']);
    $statement = $db->prepare('SELECT ?');
    $statement->execute(['POSITIONAL-MUST-NOT-LEAK']);
    $audit = new \Core\UserActionLog($db);
    $audit->record(7,'http.note_update','notes','http','success',200,[
        'method'=>'POST','route'=>'/notes/{str:uid}','password'=>'AUDIT-PASSWORD-MUST-NOT-LEAK',
        'nested'=>['accessToken'=>'AUDIT-TOKEN-MUST-NOT-LEAK','safe'=>'visible'],
        'content'=>'AUDIT-CONTENT-MUST-NOT-LEAK',
        'diagnostic'=>'Authorization: Bearer AUDIT-BEARER-MUST-NOT-LEAK',
    ]);
    $stored = (string) $db->fetchValue('SELECT details FROM user_action_log LIMIT 1');
    observabilityAssert(!str_contains($stored,'MUST-NOT-LEAK') && str_contains($stored,'visible'),
        'небезопасный контекст попал в журнал действий');
    $db->execute('UPDATE user_action_log SET details=:details', [':details'=>json_encode(['content'=>'OLD-AUDIT-MUST-NOT-LEAK','method'=>'POST'])]);
    foreach ([PDO::FETCH_BOTH, PDO::FETCH_ASSOC] as $fetchMode) {
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, $fetchMode);
        $history = $audit->search([],10,0);
        $item = $history['items'][0] ?? [];
        observabilityAssert($history['total'] === 1 && count($history['items']) === 1
            && !str_contains(json_encode($history, JSON_THROW_ON_ERROR),'OLD-AUDIT-MUST-NOT-LEAK')
            && ($item['details']['content'] ?? null) === '[redacted]'
            && ($item['details']['method'] ?? null) === 'POST'
            && array_filter(array_keys($item), 'is_int') === [],
            'старый контекст раскрыт при чтении журнала или потеряны метаданные');
    }
    $queries = json_encode($db->getQueryLog(), JSON_THROW_ON_ERROR);
    observabilityAssert(!str_contains($queries, 'MUST-NOT-LEAK') && str_contains($queries,'SELECT'),
        'диагностика БД раскрыла значения или потеряла тип операции');
    observabilityAssert(!str_contains(\Core\DatabaseSqlInspector::diagnosticQuery('UNRECOGNIZEDSECRETVALUE',[]),'UNRECOGNIZEDSECRETVALUE'),
        'неизвестный SQL-токен попал в диагностику');
    $runtimeBytes = (string) file_get_contents($temp . '/database-runtime.log');
    ini_set('error_log', (string) $previousErrorLog);
    observabilityAssert(!str_contains($runtimeBytes, 'MUST-NOT-LEAK') && str_contains($runtimeBytes,'SELECT'),
        'штатный вывод PHP раскрыл SQL-параметры');
    unset($audit,$db,$pdo);

    $lines = array_values(array_filter(explode("\n", trim($raw))));
    observabilityAssert(count($lines) === 5, 'unexpected event line count');
    foreach ($lines as $line) {
        $event = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        observabilityAssert(($event['schema'] ?? null) === SecurityEventLog::SCHEMA, 'event schema drifted');
        observabilityAssert(is_int($event['ts'] ?? null), 'event timestamp missing');
        observabilityAssert(is_string($event['event'] ?? null), 'event name missing');
        observabilityAssert(is_array($event['context'] ?? null), 'event context missing');
    }

    if (PHP_OS_FAMILY !== 'Windows') {
        $permissions = fileperms($logPath);
        observabilityAssert(is_int($permissions) && (($permissions & 0777) === 0600), 'event log mode must be 0600');
    }

    $summary = $log->summarize(
        3600,
        ['critical' => 1, 'auth_failures' => 2, 'rate_limited' => 1],
        $now + 1
    );
    observabilityAssert(($summary['status'] ?? '') === 'alert', 'threshold crossings did not produce alert state');
    observabilityAssert((int) ($summary['events'] ?? 0) === 5, 'summary event count is incorrect');
    observabilityAssert((int) ($summary['severity']['critical'] ?? 0) === 1, 'critical count is incorrect');

    $alertCodes = array_map(
        static fn (array $alert): string => (string) ($alert['code'] ?? ''),
        $summary['alerts'] ?? []
    );
    foreach ([
        'critical_security_events',
        'authentication_failures',
        'authentication_rate_limited',
    ] as $code) {
        observabilityAssert(in_array($code, $alertCodes, true), "missing alert code {$code}");
    }

    $insideRejected = false;
    try {
        new SecurityEventLog($root . '/cache/security-events.jsonl', $root);
    } catch (Throwable $e) {
        $insideRejected = str_contains($e->getMessage(), 'outside the application tree');
    }
    observabilityAssert($insideRejected, 'logger accepted storage inside the application tree');

    $sources = [
        'app/controllers/AuthController.php' => ['auth.login_failed', 'auth.login_success', 'auth.logout'],
        'app/middlewares/AuthRateLimit.php' => ['auth.rate_limited', 'auth.rate_limiter_failed'],
        'app/services/LicenseService.php' => ['license.activated', 'license.cleared'],
        'core/ModuleLifecycleStore.php' => ['module.lifecycle_changed'],
        'bin/update_apply.php' => ['update.apply_succeeded', 'update.apply_failed'],
        'bin/healthcheck.php' => ['security_event_log'],
        'bin/observability.php' => ['OBSERVABILITY_AUTH_FAILURE_ALERT'],
    ];
    foreach ($sources as $relative => $markers) {
        $source = (string) file_get_contents($root . '/' . $relative);
        foreach ($markers as $marker) {
            observabilityAssert(str_contains($source, $marker), "{$relative} missing marker {$marker}");
        }
    }

    $docs = (string) file_get_contents($root . '/docs/OPERATIONS.md');
    observabilityAssert(str_contains($docs, '## Security observability'), 'operations runbook lacks observability section');

    fwrite(STDOUT, "[OK] structured security events, redaction, metrics and alert thresholds\n");
} finally {
    observabilityRemoveTree($temp);
}
