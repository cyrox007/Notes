<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);

function versionedTasksAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Контракт версионных мутаций Tasks нарушен: {$message}\n");
        exit(1);
    }
}

$read = static function (string $path) use ($root): string {
    $content = file_get_contents($root . '/' . $path);
    if (!is_string($content)) {
        throw new RuntimeException('Не удалось прочитать ' . $path);
    }
    return str_replace("\r\n", "\n", $content);
};

$provider = $read('modules/tasks/TasksRuntimeProvider.php');
$runtime = $read('modules/tasks/runtime.php');
$controller = $read('modules/tasks/controllers/TaskMutationController.php');
$view = $read('modules/tasks/views/elements/task_item/index.php');
$page = $read('modules/tasks/views/index.php');
$client = $read('modules/tasks/assets/tasks-versioned-mutations.js');

versionedTasksAssert(
    str_contains($provider, "[TaskMutationController::class, 'update']")
    && str_contains($provider, "[TaskMutationController::class, 'delete']"),
    'маршруты изменения и удаления должны идти через TaskMutationController'
);
versionedTasksAssert(
    str_contains($runtime, "'/services/TaskVersionMutationService.php'")
    && str_contains($runtime, "'/controllers/TaskMutationController.php'"),
    'runtime Tasks должен явно загружать сервис и контроллер мутаций'
);
versionedTasksAssert(
    str_contains($controller, 'TaskVersionMutationService')
    && str_contains($controller, "post('expected_version'")
    && str_contains($controller, "post('command_id'")
    && str_contains($controller, "'version_conflict'")
    && str_contains($controller, '$this->json($result, 409)'),
    'HTTP-контроллер должен требовать version/command_id и возвращать 409 при конфликте'
);
versionedTasksAssert(
    str_contains($view, 'data-version="<?= $version ?>"')
    && substr_count($view, 'name="expected_version"') >= 3
    && substr_count($view, 'name="command_id"') >= 3,
    'карточка и fallback-формы должны нести текущую версию и идентификаторы команд'
);
versionedTasksAssert(
    str_contains($view, 'class="task-delete-form"'),
    'форма удаления должна иметь отдельный AJAX-маркер'
);
versionedTasksAssert(
    str_contains($page, "moduleAsset('tasks', 'tasks-versioned-mutations.js')"),
    'страница Tasks должна подключать версионный AJAX-клиент'
);
versionedTasksAssert(
    str_contains($client, 'expected_version')
    && str_contains($client, 'command_id')
    && str_contains($client, "error?.status === 409")
    && str_contains($client, "error?.payload?.error === 'version_conflict'")
    && str_contains($client, 'task.dataset.version = String(normalized)'),
    'AJAX-клиент должен передавать версию/command_id, распознавать 409 и обновлять версию DOM'
);
versionedTasksAssert(
    str_contains($client, "root.addEventListener('submit'")
    && str_contains($client, "form.closest('.task-edit-form')")
    && str_contains($client, "form.closest('.task-archive-form')")
    && str_contains($client, "form.closest('.task-delete-form')"),
    'редактирование, архив и удаление должны выполняться без полной навигации при доступном JS'
);
versionedTasksAssert(
    !str_contains($client, 'window.location.reload()'),
    'конфликт версии не должен маскироваться полной перезагрузкой страницы'
);

// Сверка оставшихся путей записи поискового источника личных задач.
versionedTasksAssert(
    str_contains($provider, "[TaskController::class, 'create']")
    && !str_contains($provider, "[TaskController::class, 'update']")
    && !str_contains($provider, "[TaskController::class, 'delete']"),
    'старые прямые методы TaskController не должны возвращаться в HTTP-маршруты'
);

$apiWriter = $read('modules/tasks/controllers/TaskWriteApiController.php');
versionedTasksAssert(
    str_contains($provider, "[TaskWriteApiController::class, 'create']")
    && str_contains($provider, "[TaskWriteApiController::class, 'update']")
    && str_contains($apiWriter, 'TaskApiCreateService')
    && str_contains($apiWriter, 'TaskVersionMutationService'),
    'API создания и изменения должен использовать штатные сервисы записи'
);

$capability = $read('modules/tasks/TasksCapability.php');
$messenger = $read('modules/messenger/controllers/MessengerWorkspaceController.php');
$automation = $read('app/services/AutomationOperationQueue.php');
$notifications = $read('modules/tasks/services/TaskNotificationActionService.php');
versionedTasksAssert(
    str_contains($messenger, 'WorkspaceTaskCreator')
    && str_contains($messenger, 'createWorkspaceTask')
    && str_contains($automation, 'PersonalTaskAutomationProvider')
    && str_contains($automation, 'createAutomationTask')
    && str_contains($capability, 'new TaskApiCreateService($db)')
    && str_contains($notifications, 'TaskVersionMutationService'),
    'межмодульное создание, автоматизация и уведомления должны делегировать запись штатным сервисам'
);

foreach ([
    'modules/tasks/controllers/TaskController.php',
    'modules/tasks/services/TaskApiCreateService.php',
    'modules/tasks/TasksCapability.php',
    'modules/tasks/services/TaskVersionMutationService.php',
] as $writerPath) {
    $writer = $read($writerPath);
    $barrier = strpos($writer, 'WorkspaceSearchDraftStorage::lockState(');
    $revision = strpos($writer, 'WorkspaceSearchDraftStorage::advanceRevision(');
    versionedTasksAssert(
        $barrier !== false && $revision !== false && $barrier < $revision,
        'писатель Tasks потерял барьер или ревизию: ' . $writerPath
    );
}

$mutationService = $read('modules/tasks/services/TaskVersionMutationService.php');
$ownedMutationStart = strpos($mutationService, 'private function mutateOwnedAttempt(');
$ownedMutation = $ownedMutationStart === false ? '' : substr($mutationService, $ownedMutationStart);
$searchBarrier = strpos($ownedMutation, 'WorkspaceSearchDraftStorage::lockState($this->db, $userId, \'tasks\');');
$commandAcquire = strpos($ownedMutation, '$this->commands->acquire(');
$taskLock = strpos($ownedMutation, '$task = $this->lockTask($userId, $taskUid);');
$revisionGuard = strpos($ownedMutation,
    'if ($touchesSearch && self::searchSourceTitle($task) !== self::searchSourceTitle($current))');
$advanceRevision = strpos($ownedMutation,
    'WorkspaceSearchDraftStorage::advanceRevision($this->db, $userId, \'tasks\');');
versionedTasksAssert(
    $searchBarrier !== false && $commandAcquire !== false && $taskLock !== false
    && $revisionGuard !== false && $advanceRevision !== false
    && $searchBarrier < $commandAcquire && $commandAcquire < $taskLock
    && $taskLock < $revisionGuard && $revisionGuard < $advanceRevision
    && str_contains($mutationService, "array_key_exists('title', \$changes)")
    && str_contains($mutationService, "array_key_exists('archived_at', \$changes)")
    && str_contains($mutationService, "array_key_exists('is_deleted', \$changes)")
    && str_contains($mutationService, "(int) \$task['is_deleted'] === 0 && \$task['archived_at'] === null"),
    'версионная мутация должна блокировать владельца до чтения задачи и менять ревизию только при изменении видимого источника'
);
versionedTasksAssert(
    str_contains($controller, "'task.archive'") && str_contains($controller, "'task.restore'")
    && str_contains($controller, "'task.delete'")
    && str_contains($controller, "['is_deleted' => 1, 'deleted_at' => \$now]"),
    'архивирование, восстановление и мягкое удаление должны идти через версионный сервис'
);

$relations = $read('modules/tasks/services/TaskRelationMutationService.php');
versionedTasksAssert(
    str_contains($relations, 'UPDATE tasks SET version=version+1,updated_at=NOW()')
    && substr_count($relations, 'UPDATE tasks SET') === 1,
    'операции связей и подзадач не должны менять поисковые поля личной задачи'
);

$dayOrder = $read('modules/tasks/services/TaskDayOrderService.php');
versionedTasksAssert(
    !str_contains($dayOrder, 'UPDATE tasks SET')
    && str_contains($dayOrder, 'task_personal_day_positions')
    && str_contains($dayOrder, 'task_personal_day_queues'),
    'перестановка дневной очереди должна менять только отдельные таблицы порядка'
);

$taskModel = $read('modules/tasks/models/TaskModel.php');
versionedTasksAssert(
    str_contains($taskModel, "'status' => \$this->status")
    && str_contains($taskModel, "'completed_at' => \$this->completed_at")
    && !str_contains($taskModel, "'title' =>")
    && !str_contains($taskModel, "'archived_at' =>")
    && !str_contains($taskModel, "'is_deleted' =>"),
    'TaskModel::complete не должен изменять поисковый источник'
);

$source = $read('modules/tasks/TasksCalendarLinkProvider.php');
versionedTasksAssert(
    str_contains($capability, 'UPDATE tasks SET is_profile_public = :is_public')
    && str_contains($source, "->where('t.is_deleted', '=', 0)")
    && str_contains($source, "->where('t.archived_at', 'IS', null)")
    && !str_contains($source, "is_profile_public"),
    'изменение видимости профиля не должно менять состав поискового источника'
);

$boardService = $read('modules/tasks/services/TaskBoardService.php');
$boardMutations = $read('modules/tasks/services/TaskBoardVersionMutationService.php');
versionedTasksAssert(
    str_contains($boardService, "'INSERT INTO task_board_items (")
    && str_contains($boardService, "'UPDATE task_board_items SET")
    && str_contains($boardMutations, "'UPDATE task_board_items SET")
    && !str_contains($boardService, 'UPDATE tasks SET')
    && !str_contains($boardMutations, 'UPDATE tasks SET'),
    'общие доски должны менять task_board_items, а не личные tasks'
);

$accountGuard = $read('modules/tasks/background/account-purge.php');
$accountOwnership = $read('modules/tasks/services/TasksAccountOwnership.php');
$accountRetention = $read('app/services/RetentionService.php');
versionedTasksAssert(
    str_contains($accountGuard, 'ownedSharedBoardName')
    && str_contains($accountOwnership, 'task_boards')
    && str_contains($accountOwnership, 'task_board_members')
    && str_contains($accountRetention, 'LIMIT 1 FOR UPDATE')
    && str_contains($accountRetention, "['workspace_search_generation_state', 'workspace_search_metadata']"),
    'обезличивание должно учитывать владение досками и очищать поисковые данные под блокировкой владельца'
);

$operationalWrites = implode("\n", array_map($read, [
    'bin/tasks_board_overdue_reminders.php',
    'bin/tasks_morning_digest.php',
    'bin/tasks_overdue_reminders.php',
    'bin/tasks_reminder_cycle.php',
    'modules/tasks/services/TaskBoardOverdueReminderPublisher.php',
    'modules/tasks/services/TaskMorningDigestPublisher.php',
    'modules/tasks/services/TaskOverdueReminderPublisher.php',
    'modules/tasks/services/TaskReminderCycle.php',
]));
versionedTasksAssert(
    !str_contains($operationalWrites, 'INSERT INTO tasks')
    && !str_contains($operationalWrites, 'UPDATE tasks')
    && !str_contains($operationalWrites, 'DELETE FROM tasks'),
    'операторские напоминания и сводки не должны обходить ревизию прямой записью в tasks'
);

$backup = $read('modules/admin/services/AdminBackupService.php');
$tasksPublicationMigration = $read('database/migrations/20261217_workspace_search_tasks_publication.sql');
$tasksRuntimeProvider = $read('modules/tasks/TasksRuntimeProvider.php');
versionedTasksAssert(
    str_contains($backup, "module_id IN ('calendar','notes','tasks')")
    && str_contains($tasksPublicationMigration, 'ck_workspace_search_state_module_v5')
    && str_contains($tasksPublicationMigration, "''calendar'', ''notes'', ''tasks''")
    && str_contains($source, 'WorkspaceSearchDraftStorage::publishDraft(')
    && str_contains($source, 'private bool $usePublishedSearchIndex = false')
    && str_contains($source, '$this->usePublishedSearchIndex ? $this->indexedSearchCandidates(')
    && str_contains($tasksRuntimeProvider, '$this->calendarLinks = new TasksCalendarLinkProvider();')
    && !str_contains($tasksRuntimeProvider, 'usePublishedSearchIndex: true'),
    'публикация Tasks должна иметь безопасное восстановление; индексный поиск остаётся изолированным и выключенным в runtime'
);

fwrite(STDOUT, "[OK] Tasks использует version + expected_version + command_id на HTTP/AJAX границе\n");
