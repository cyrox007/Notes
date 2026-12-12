<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/RuntimeAutoloader.php';
\Core\RuntimeAutoloader::register($root);
require_once $root . '/core/DatabaseManager.php';
use Core\ApiTokenTrafficProvider;
use Core\ModuleCapabilityRegistry;
use Core\ScopedApiTokenProvider;
require_once $root . '/modules/tasks/services/TaskApiTokenService.php';

use Core\DatabaseManager;
use Modules\Tasks\TaskApiTokenService;

function apiTokenCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('Ключи Tasks: ' . $message);
    }
}

$connection = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$connection->exec('CREATE TABLE task_api_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    scope TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    revoked_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at TEXT
)');
$runtime = (static fn (string $path) => require $path)($root . '/modules/tasks/runtime.php');
$manifest = json_decode(file_get_contents($root . '/modules/tasks/module.json'), true, 512, JSON_THROW_ON_ERROR);
$capability = ScopedApiTokenProvider::CAPABILITY;
$registry = new ModuleCapabilityRegistry();
apiTokenCheck(!$registry->has($capability), 'без Tasks способ проверки ключа недоступен');
apiTokenCheck(in_array($capability,$manifest['capabilities'],true), 'возможность не объявлена');
$registry->register($runtime->moduleId(),$capability,$runtime->capabilities()[$capability]);
$trafficCapability = ApiTokenTrafficProvider::CAPABILITY;
apiTokenCheck(in_array($trafficCapability, $manifest['capabilities'], true), 'квота и аудит не объявлены');
$registry->register($runtime->moduleId(), $trafficCapability, $runtime->capabilities()[$trafficCapability]);
$registry->seal();
apiTokenCheck($registry->require($trafficCapability, ApiTokenTrafficProvider::class) instanceof ApiTokenTrafficProvider,
    'квота и аудит недоступны через реестр');
$provider = $registry->require($capability,ScopedApiTokenProvider::class);
apiTokenCheck($provider->authenticate('','workspaces.read') === null,
    'провайдер без подключения к БД не должен открывать незаявленные области');

$db = DatabaseManager::forConnection($connection);
$fixture = new ModuleCapabilityRegistry();
$fixture->register('tasks',$capability,new TaskApiTokenService($db));
$fixture->seal();
$service = $fixture->require($capability,ScopedApiTokenProvider::class);

$created = $service->issue(11, 'Мобильный клиент', 30);
apiTokenCheck(preg_match('/^ntk1_[0-9a-f]{64}$/D', $created['token']) === 1,
    'секрет слишком короткий или неслучайный');
apiTokenCheck($created['scope'] === 'tasks.read', 'выдана лишняя область доступа');
$row = $db->fetchOne('SELECT * FROM task_api_tokens WHERE id=:id', [':id' => $created['id']]);
apiTokenCheck(is_array($row) && $row['token_hash'] === hash('sha256', $created['token']),
    'в БД не сохранён отпечаток');
apiTokenCheck(!str_contains(json_encode($row, JSON_THROW_ON_ERROR), $created['token']),
    'секрет присутствует в таблице');

$auth = 'Bearer ' . $created['token'];
apiTokenCheck($service->authenticate($auth) === ['user_id' => 11, 'scope' => 'tasks.read', 'token_id' => $created['id']],
    'не удалось проверить действительный ключ');
apiTokenCheck($service->authenticate($auth, 'tasks.write') === null,
    'ключ чтения получил право изменять задачи');
apiTokenCheck($service->authenticate('Bearer ntk1_' . str_repeat('0', 64)) === null,
    'принят посторонний секрет');
apiTokenCheck($service->authenticate('Basic ' . $created['token']) === null,
    'принята неправильная схема авторизации');

apiTokenCheck($service->revoke(12, $created['id']) === false,
    'чужой пользователь отозвал ключ');
apiTokenCheck($service->listOwned(12) === [], 'чужой ключ появился в списке');
apiTokenCheck($service->revoke(11, $created['id']) === true,
    'владелец не может отозвать ключ');
apiTokenCheck($service->authenticate($auth) === null,
    'отозванный ключ продолжает работать');

$write = $service->issue(11, 'Интеграция', 1, TaskApiTokenService::SCOPE_WRITE);
apiTokenCheck($service->authenticate('Bearer ' . $write['token'], TaskApiTokenService::SCOPE_WRITE) !== null,
    'ключ записи не работает');
apiTokenCheck($service->authenticate('Bearer ' . $write['token']) !== null,
    'ключ записи не может читать');
apiTokenCheck($service->authenticate('Bearer ' . $write['token'], 'workspaces.read') === null
    && $service->authenticate('Bearer ' . $write['token'], 'tasks.*') === null,
    'существующий ключ не расширяет область по имени модуля или шаблону');
apiTokenCheck($service->authenticate($auth, TaskApiTokenService::SCOPE_WRITE) === null,
    'отозванный ключ чтения получил запись');
$readAgain = $service->issue(11, 'Только чтение', 1);
apiTokenCheck($service->authenticate('Bearer ' . $readAgain['token'], TaskApiTokenService::SCOPE_WRITE) === null,
    'ключ чтения позволяет запись');
$expired = $service->issue(11, 'Просроченный', 1);
$db->execute('UPDATE task_api_tokens SET expires_at=:at WHERE id=:id', [
    ':at' => '2020-01-01 00:00:00',
    ':id' => $expired['id'],
]);
apiTokenCheck($service->authenticate('Bearer ' . $expired['token']) === null,
    'просроченный ключ работает');
apiTokenCheck(count($service->listOwned(11)) === 4, 'неполная история личных ключей');
$workspaceScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_READ;
$workspace = $service->issue(11, 'Только пространства', 1, $workspaceScope);
$workspaceAuth = 'Bearer ' . $workspace['token'];
apiTokenCheck($service->authenticate($workspaceAuth, $workspaceScope)['token_id'] === $workspace['id'],
    'не принят отдельный ключ Workspaces');
apiTokenCheck($service->authenticate($workspaceAuth, TaskApiTokenService::SCOPE_READ) === null
    && $service->authenticate($workspaceAuth, TaskApiTokenService::SCOPE_WRITE) === null,
    'ключ Workspaces не должен открывать Tasks');
apiTokenCheck($service->revoke(11, $workspace['id'])
    && $service->authenticate($workspaceAuth, $workspaceScope) === null,
    'отзыв ключа Workspaces не применился');

$noteScope = ScopedApiTokenProvider::SCOPE_NOTES_METADATA_READ;
$noteKey = $service->issue(11, 'Личные заметки', 1, $noteScope);
$noteAuth = 'Bearer ' . $noteKey['token'];
apiTokenCheck($service->authenticate($noteAuth, $noteScope)['token_id'] === $noteKey['id']
    && $service->authenticate($noteAuth, $workspaceScope) === null
    && $service->authenticate($noteAuth, TaskApiTokenService::SCOPE_READ) === null,
    'область чтения названия заметки изолирована от Workspaces и Tasks');

$boardScope = ScopedApiTokenProvider::SCOPE_BOARDS_METADATA_READ;
$boardKey = $service->issue(11, 'Названия досок', 1, $boardScope);
$boardAuth = 'Bearer ' . $boardKey['token'];
apiTokenCheck($service->authenticate($boardAuth, $boardScope)['token_id'] === $boardKey['id']
    && $service->authenticate($noteAuth, $boardScope) === null
    && $service->authenticate($boardAuth, $noteScope) === null
    && $service->authenticate($boardAuth, $workspaceScope) === null
    && $service->authenticate($boardAuth, TaskApiTokenService::SCOPE_READ) === null,
    'область визуальных досок изолирована от других ключей');
apiTokenCheck($service->revoke(11, $boardKey['id'])
    && $service->authenticate($boardAuth, $boardScope) === null,
    'отзыв ключа визуальных досок не применился');

$calendarScope = ScopedApiTokenProvider::SCOPE_CALENDAR_METADATA_READ;
$calendarKey = $service->issue(11, 'Названия событий календаря', 1, $calendarScope);
$calendarAuth = 'Bearer ' . $calendarKey['token'];
apiTokenCheck($service->authenticate($calendarAuth, $calendarScope)['token_id'] === $calendarKey['id']
    && $service->authenticate($noteAuth, $calendarScope) === null
    && $service->authenticate($calendarAuth, $noteScope) === null
    && $service->authenticate($calendarAuth, $workspaceScope) === null
    && $service->authenticate($calendarAuth, TaskApiTokenService::SCOPE_WRITE) === null,
    'область метаданных событий календаря изолирована от других ключей');
apiTokenCheck($service->revoke(11, $calendarKey['id'])
    && $service->authenticate($calendarAuth, $calendarScope) === null,
    'отзыв ключа календаря не применился');

$autoScope = ScopedApiTokenProvider::SCOPE_AUTO_METADATA_READ;
$autoKey = $service->issue(11, 'Названия машин', 1, $autoScope);
$autoAuth = 'Bearer ' . $autoKey['token'];
apiTokenCheck($service->authenticate($autoAuth, $autoScope)['token_id'] === $autoKey['id']
    && $service->authenticate($autoAuth, $calendarScope) === null
    && $service->authenticate('Bearer ' . $write['token'], $autoScope) === null,
    'Область названий машин не выдаёт права других ключей');
apiTokenCheck($service->revoke(11, $autoKey['id'])
    && $service->authenticate($autoAuth, $autoScope) === null, 'Отозванный ключ машин больше не действует');

$filesScope = ScopedApiTokenProvider::SCOPE_FILES_METADATA_READ;
$filesKey = $service->issue(11, 'Названия файлов', 1, $filesScope);
$filesAuth = 'Bearer ' . $filesKey['token'];
apiTokenCheck($service->authenticate($filesAuth, $filesScope)['token_id'] === $filesKey['id']
    && $service->authenticate($filesAuth, $autoScope) === null
    && $service->authenticate($filesAuth, TaskApiTokenService::SCOPE_WRITE) === null
    && $service->authenticate('Bearer ' . $write['token'], $filesScope) === null,
    'Область названий файлов изолирована от других ключей');
apiTokenCheck($service->revoke(11, $filesKey['id'])
    && $service->authenticate($filesAuth, $filesScope) === null, 'Отозванный ключ файлов больше не действует');

$archiveScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_ARCHIVE;
$archiveKey = $service->issue(11, 'Архивирование пространств', 1, $archiveScope);
$archiveAuth = 'Bearer ' . $archiveKey['token'];
apiTokenCheck($service->authenticate($archiveAuth, $archiveScope)['token_id'] === $archiveKey['id']
    && $service->authenticate($archiveAuth, $workspaceScope) === null
    && $service->authenticate($archiveAuth, TaskApiTokenService::SCOPE_WRITE) === null
    && $service->authenticate('Bearer ' . $write['token'], $archiveScope) === null,
    'Ключ архивирования не расширяет права других областей');
$workspaceReadKey = $service->issue(11, 'Чтение без архивирования', 1, $workspaceScope);
apiTokenCheck($service->authenticate('Bearer ' . $workspaceReadKey['token'], $archiveScope) === null,
    'Ключ чтения не разрешает архивирование');
apiTokenCheck($service->revoke(11, $archiveKey['id'])
    && $service->authenticate($archiveAuth, $archiveScope) === null, 'Отзыв ключа архивирования не применился');

$restoreScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_RESTORE_ARCHIVE;
$restoreKey = $service->issue(11, 'Восстановление пространства', 1, $restoreScope);
$restoreAuth = 'Bearer ' . $restoreKey['token'];
$archiveOnly = $service->issue(11, 'Только архивирование', 1, $archiveScope);
apiTokenCheck($service->authenticate($restoreAuth, $restoreScope)['token_id'] === $restoreKey['id']
    && $service->authenticate($restoreAuth, $archiveScope) === null
    && $service->authenticate($restoreAuth, $workspaceScope) === null
    && $service->authenticate('Bearer ' . $archiveOnly['token'], $restoreScope) === null
    && $service->authenticate('Bearer ' . $workspaceReadKey['token'], $restoreScope) === null
    && $service->authenticate('Bearer ' . $write['token'], $restoreScope) === null,
    'Ключ восстановления не расширяет другие области');
apiTokenCheck($service->revoke(11, $restoreKey['id'])
    && $service->authenticate($restoreAuth, $restoreScope) === null, 'Отзыв ключа восстановления не применился');

$createScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_CREATE;
$createKey = $service->issue(11, 'Создание пространства', 1, $createScope);
$createAuth = 'Bearer ' . $createKey['token'];
apiTokenCheck($service->authenticate($createAuth, $createScope)['token_id'] === $createKey['id'],
    'Ключ создания не аутентифицируется');
foreach ([$workspaceScope, $archiveScope, $restoreScope, TaskApiTokenService::SCOPE_WRITE] as $otherScope) {
    apiTokenCheck($service->authenticate($createAuth, $otherScope) === null,
        'Ключ создания расширяет другую область');
    $otherKey = $service->issue(11, 'Проверка изоляции', 1, $otherScope);
    apiTokenCheck($service->authenticate('Bearer ' . $otherKey['token'], $createScope) === null,
        'Другой ключ разрешает создание пространства');
}
apiTokenCheck($service->revoke(11, $createKey['id'])
    && $service->authenticate($createAuth, $createScope) === null, 'Отзыв ключа создания не применился');

$memberScope = ScopedApiTokenProvider::SCOPE_WORKSPACES_MEMBERS_WRITE;
$memberKey = $service->issue(11, 'Управление участниками', 1, $memberScope);
$memberAuth = 'Bearer ' . $memberKey['token'];
apiTokenCheck($service->authenticate($memberAuth, $memberScope)['token_id'] === $memberKey['id'],
    'Ключ членства не аутентифицируется');
foreach ([$workspaceScope, $archiveScope, $restoreScope, $createScope, TaskApiTokenService::SCOPE_WRITE] as $otherScope) {
    apiTokenCheck($service->authenticate($memberAuth, $otherScope) === null,
        'Ключ членства расширяет другую область');
    $otherKey = $service->issue(11, 'Изоляция членства', 1, $otherScope);
    apiTokenCheck($service->authenticate('Bearer ' . $otherKey['token'], $memberScope) === null,
        'Другой ключ разрешает управление участниками');
}
apiTokenCheck($service->revoke(11, $memberKey['id'])
    && $service->authenticate($memberAuth, $memberScope) === null, 'Отзыв ключа членства не применился');

$rejected = 0;
foreach ([0, 91] as $days) {
    try {
        $service->issue(11, 'Проверка', $days);
    } catch (InvalidArgumentException) {
        ++$rejected;
    }
}
apiTokenCheck($rejected === 2, 'не ограничен срок существования ключа');

// Проверяем диагностику с включёнными аргументами даже при отказе хранилища.
$diagnosticDb = DatabaseManager::forConnection(new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]));
$diagnosticService = new TaskApiTokenService($diagnosticDb);
$ignoreArgs = ini_set('zend.exception_ignore_args', '0');
try {
    $diagnosticService->authenticate('Bearer ' . $write['token'], TaskApiTokenService::SCOPE_WRITE);
    throw new RuntimeException('Ожидалось исключение при недоступном хранилище');
} catch (PDOException $error) {
    $authenticateFrame = null;
    foreach ($error->getTrace() as $frame) {
        if (($frame['class'] ?? null) === TaskApiTokenService::class && $frame['function'] === 'authenticate') {
            $authenticateFrame = $frame;
            break;
        }
    }
    apiTokenCheck(($authenticateFrame['args'][0] ?? null) instanceof SensitiveParameterValue,
        'Authorization присутствует в диагностической трассировке без маскировки');
} finally {
    if ($ignoreArgs !== false) ini_set('zend.exception_ignore_args', $ignoreArgs);
}

// HTTP-вход проверяется до провайдера ключей и не использует путь или секрет.
$rateRoot = sys_get_temp_dir() . '/notes-api-rate-test-' . bin2hex(random_bytes(8));
$rateEnvironment = [];
foreach ([
    'RATE_LIMIT_STORAGE_PATH' => $rateRoot,
    'PRIVATE_STORAGE_PATH' => $rateRoot,
    'SERVICE_LOG_PATH' => $rateRoot . '/logs/service-events.jsonl',
    'API_V1_CREDENTIAL_ATTEMPTS_PER_MINUTE' => '2',
    'TRUSTED_PROXY_IPS' => '192.0.2.20',
] as $name => $value) {
    $rateEnvironment[$name] = getenv($name);
    putenv($name . '=' . $value);
}
$savedServer = $_SERVER;
$rateMiddleware = new \App\Middlewares\ApiCredentialRateLimit();
$checkRate = static function (array $server) use ($rateMiddleware): array {
    $_SERVER = $server;
    http_response_code(200);
    ob_start();
    $allowed = $rateMiddleware->handle(new \Core\Request());
    return [$allowed, http_response_code(), ob_get_clean()];
};
try {
    $client = ['REMOTE_ADDR' => '192.0.2.21', 'HTTP_AUTHORIZATION' => 'Bearer synthetic-test-value'];
    apiTokenCheck($checkRate($client + ['REQUEST_URI' => '/api/v1/tasks']) === [true, 200, ''],
        'первый запрос не прошёл');
    apiTokenCheck($checkRate($client + ['REQUEST_URI' => '/api/v1/workspaces/demo',
        'HTTP_X_REAL_IP' => '192.0.2.50']) === [true, 200, ''], 'второй запрос не прошёл');
    apiTokenCheck($checkRate(array_replace($client, ['REQUEST_URI' => '/api/v1/notes/demo',
        'HTTP_AUTHORIZATION' => 'Bearer another-synthetic-value', 'HTTP_X_FORWARDED_FOR' => '192.0.2.51']))
        === [false, 429, '{"error":"rate_limited"}'], 'путь, значение ключа или неподтверждённый прокси меняют бюджет');
    apiTokenCheck($checkRate(['REMOTE_ADDR' => '192.0.2.21']) === [true, 200, ''],
        'без ключа изменился прежний путь');
    apiTokenCheck($checkRate(array_replace($client, ['REMOTE_ADDR' => '192.0.2.20',
        'HTTP_X_REAL_IP' => '192.0.2.21'])) === [false, 429, '{"error":"rate_limited"}'],
        'доверенный прокси получил другой бюджет для того же клиента');
    apiTokenCheck($checkRate(array_replace($client, ['REMOTE_ADDR' => '192.0.2.20',
        'HTTP_X_REAL_IP' => '192.0.2.22'])) === [true, 200, ''],
        'чужой клиент получил исчерпанный бюджет');

    $filePath = $rateRoot . '/not-a-directory';
    file_put_contents($filePath, '');
    putenv('RATE_LIMIT_STORAGE_PATH=' . $filePath);
    apiTokenCheck($checkRate($client) === [false, 503, '{"error":"service_unavailable"}'],
        'сбой хранилища не останавливает проверку ключа безопасным ответом');
    $rateLog = file_get_contents($rateRoot . '/logs/service-events.jsonl');
    apiTokenCheck(is_string($rateLog) && str_contains($rateLog, 'api.credential_rate_limiter_unavailable')
        && !str_contains($rateLog, 'synthetic-test-value') && !str_contains($rateLog, $filePath),
        'сервисный журнал отсутствует или содержит ключ/путь');

    $routes = 0;
    foreach ([
        '/modules/tasks/TasksRuntimeProvider.php',
        '/modules/notes/NotesRuntimeProvider.php',
        '/modules/workspaces/WorkspaceRuntimeProvider.php',
    ] as $provider) {
        foreach (file($root . $provider) ?: [] as $line) {
            if (preg_match("/'api_v1_[a-z_]+\\'/", $line) !== 1) {
                continue;
            }
            $routes++;
            apiTokenCheck(str_contains($line, '[ApiCredentialRateLimit::class]'),
                'маршрут внешнего API отсутствует в общем лимитере');
        }
    }
    apiTokenCheck($routes === 15, 'не все внешние операции Tasks, Notes и Workspaces учтены');
} finally {
    $_SERVER = $savedServer;
    foreach ($rateEnvironment as $name => $value) {
        putenv($value === false ? $name : $name . '=' . $value);
    }
    if (is_dir($rateRoot)) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $rateRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($rateRoot);
    }
}

echo "Ключи API Tasks: выпуск, секрет, область, изоляция, отзыв, срок действия и предварительный лимит проверены\n";
