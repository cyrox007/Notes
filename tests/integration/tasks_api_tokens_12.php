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

echo "Ключи API Tasks: выпуск, секрет, область, изоляция, отзыв и срок действия проверены\n";
