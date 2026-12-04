<?php
declare(strict_types=1);

/**
 * Контракт маршрутов API досок.
 * Реальные проверки доступа и версий находятся в платформенных интеграционных тестах сервиса досок.
 */
$root = dirname(__DIR__, 2);
$api = file_get_contents($root . '/modules/tasks/controllers/TaskBoardApiController.php');
$routes = file_get_contents($root . '/modules/tasks/TasksRuntimeProvider.php');
$runtime = file_get_contents($root . '/modules/tasks/runtime.php');
$service = file_get_contents($root . '/modules/tasks/services/TaskBoardVersionMutationService.php');
$readService = file_get_contents($root . '/modules/tasks/services/TaskBoardService.php');

function boardApiAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('Контракт API общих досок: ' . $message);
    }
}

foreach (['api', 'routes', 'runtime', 'service', 'readService'] as $name) {
    boardApiAssert(is_string($$name), 'не удалось прочитать ' . $name);
}
foreach ([
    "'GET', '/', [TaskBoardApiController::class, 'boards']",
    "'GET', '/{str:boardUid}/tasks', [TaskBoardApiController::class, 'tasks']",
    "'PATCH', '/{str:taskUid}', [TaskBoardApiController::class, 'update']",
] as $route) {
    boardApiAssert(str_contains($routes, $route), 'отсутствует маршрут ' . $route);
}
boardApiAssert(str_contains($runtime, '/controllers/TaskBoardApiController.php'),
    'контроллер не включён в модуль');
boardApiAssert(str_contains($api, "TaskApiTokenService::SCOPE_WRITE"),
    'для изменений не требуется право записи');
boardApiAssert(str_contains($api, 'TaskBoardVersionMutationService(DatabaseManager::getInstance())'),
    'изменение не использует штатные версионные команды');
boardApiAssert(str_contains($api, '->apiTaskPage($owner, $boardUid,')
    && !str_contains($api, 'FROM task_board_items'), 'чтение обходит сервис досок');
boardApiAssert(preg_match('/public function apiTaskPage[\s\S]*?(?=\n    \/\*\*)/', $readService, $page) === 1,
    'контракт постраничного чтения не найден');
boardApiAssert(str_contains($page[0], '->boardForUser($userId, $boardUid)')
    && str_contains($page[0], 'ORM::fromTable'), 'чтение не использует исходный ACL и ORM');
boardApiAssert(str_contains($page[0], "->where('i.is_deleted', '=', 0)"),
    'удалённые элементы попадают в список');
boardApiAssert(str_contains($page[0], "'next_after_id'"),
    'отсутствует продолжение списка');
boardApiAssert(str_contains($api, "TaskApiTrafficService"),
    'новые маршруты обходят квоты и журнал');
boardApiAssert(str_contains($service, 'assertCanWrite($actorId, $task)'),
    'штатная команда больше не проверяет роль');
boardApiAssert(str_contains($service, "'version_conflict'"),
    'штатная команда утратила проверку версии');

echo "Контракт API досок: маршруты, ACL, ключи, постраничная выдача и версии проверены\n";
