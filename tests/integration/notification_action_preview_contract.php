<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$routes = (string) file_get_contents($root . '/modules/tasks/TasksRuntimeProvider.php');
$controller = (string) file_get_contents($root . '/modules/tasks/controllers/TaskMutationController.php');
$view = (string) file_get_contents($root . '/modules/tasks/views/notification-confirm.php');
$javascript = (string) file_get_contents($root . '/modules/tasks/assets/notification-action-preview.js');
$actions = (string) file_get_contents($root . '/modules/tasks/services/TaskNotificationActionService.php');
$personal = (string) file_get_contents($root . '/modules/tasks/controllers/TaskController.php');
$boards = (string) file_get_contents($root . '/modules/tasks/controllers/TaskBoardController.php');
$boardService = (string) file_get_contents($root . '/modules/tasks/services/TaskBoardService.php');

function previewContract(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

previewContract(str_contains($routes, "'previewExternalNotification'")
    && str_contains($routes, "'inspectExternalNotification'")
    && str_contains($routes, 'RequireTasksUse::class, CSRFMiddleware::class'),
    'Предпросмотр и проверка должны работать только в авторизованной сессии');
previewContract(str_contains($controller, 'previewExternalNotification')
    && str_contains($actions, 'recipient_user_id = :user')
    && str_contains($controller, "header('Cache-Control: no-store')")
    && str_contains($controller, "header('Referrer-Policy: no-referrer')"),
    'Страница должна проверять принадлежность и не кэшироваться');
previewContract(str_contains($controller, '->inspect(')
    && str_contains($controller, '$match !== $notificationId')
    && str_contains($view, 'data-inspect-url')
    && str_contains($view, 'data-confirm-url'),
    'Проверка подтверждения должна быть привязана к уведомлению');
previewContract(str_contains($javascript, 'window.location.hash.slice(1)')
    && str_contains($javascript, 'history.replaceState')
    && str_contains($javascript, "method: 'POST'")
    && str_contains($javascript, 'root.dataset.inspectUrl')
    && str_contains($javascript, 'root.dataset.confirmUrl'),
    'Токен не должен передаваться в GET или храниться в строке браузера');
previewContract(!str_contains($javascript, 'localStorage')
    && !str_contains($javascript, 'sessionStorage'),
    'Одноразовый токен не сохраняется в браузерном хранилище');

previewContract(str_contains($view, 'data-notification-action-select')
    && str_contains($view, 'type="datetime-local"')
    && str_contains($javascript, "allowedActions.includes('postpone_task')")
    && str_contains($javascript, "body.set('due_date', dueDate.value)")
    && str_contains($javascript, 'dueDate.reportValidity()')
    && str_contains($javascript, 'if (submitted || button.disabled) return'),
    'Перенос требует явного выбора срока, повторная отправка запрещена');
previewContract(str_contains($javascript, "allowedActions.includes('accept_board_task')")
    && str_contains($javascript, 'Взять задачу в работу')
    && str_contains($javascript, 'Задача принята в работу')
    && str_contains($javascript, 'const action = selectedAction()'),
    'Командный токен показывает только принятие без переноса или завершения');
$preview = substr($controller, strpos($controller, 'public function previewExternalNotification'),
    strpos($controller, 'public function inspectExternalNotification') - strpos($controller, 'public function previewExternalNotification'));
previewContract(str_contains($preview, '->openTarget(') && str_contains($preview, "get('open', '') === '1'")
    && str_contains($preview, 'getRoute(') && !str_contains($preview, '->consume(')
    && str_contains($view, '?open=1') && str_contains($view, 'Открыть задачу')
    && str_contains($actions, '->taskForUser($userId, $uid)')
    && str_contains($personal, 't.uid = :focused_uid') && str_contains($personal, 't.user_id = :user_id')
    && str_contains($boards, '->listTasks($userId, $boardUid,')
    && str_contains($boardService, 'AND i.uid = :focused_uid'),
    'Открытие использует защищённые маршруты, точный UID и не расходует токен');
echo "Безопасный предпросмотр и открытие задачи проверены\n";
