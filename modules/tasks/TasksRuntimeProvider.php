<?php
declare(strict_types=1);

namespace Modules\Tasks;

use App\Controllers\TaskBoardController;
use App\Controllers\TaskController;
use App\Controllers\TaskAssigneeQueueController;
use App\Controllers\TaskReadApiController;
use App\Controllers\TaskApiTokenController;
use App\Controllers\TaskWriteApiController;
use App\Controllers\TaskBoardApiController;
use App\Controllers\TaskDayOrderController;
use App\Controllers\TaskMutationController;
use App\Controllers\TaskRelationController;
use App\Middlewares\ApiCredentialRateLimit;
use App\Middlewares\ApiLoginRequired;
use App\Middlewares\CSRFMiddleware;
use App\Middlewares\EnforceTaskCreatePolicy;
use App\Middlewares\LoginRequared;
use App\Middlewares\RequireTasksUse;
use Core\ApiTokenTrafficProvider;
use Core\ModuleRuntimeProvider;
use Core\Router;
use Core\ScopedApiTokenProvider;

final class TasksRuntimeProvider implements ModuleRuntimeProvider
{
    private TasksCapability $capability;
    private TasksCalendarLinkProvider $calendarLinks;

    public function __construct()
    {
        $this->capability = new TasksCapability();
        $this->calendarLinks = new TasksCalendarLinkProvider();
    }

    public function moduleId(): string
    {
        return 'tasks';
    }

    public function boot(): void
    {
        // Классы модуля загружаются явно через runtime.php.
    }

    /** @return array<string,object> */
    public function capabilities(): array
    {
        return [
            'workspace.tasks' => $this->capability,
            ScopedApiTokenProvider::CAPABILITY => new TaskApiTokenService(),
            ApiTokenTrafficProvider::CAPABILITY => new TaskApiTrafficService(),
            'workspace.tasks.calendar-links' => $this->calendarLinks,
            'workspace.search.tasks' => $this->calendarLinks,
            'workspace.tasks.shared-task-links' => new SharedTaskLinkProvider(),
            'workspace.tasks.shared-board-links' => new SharedTaskLinkProvider(boardTarget: true),
            'workspace.tasks.shared-task-roles' => new SharedTaskLinkProvider(includeWorkRoles: true),
        ];
    }

    public function registerRoutes(Router $router): void
    {
        $router->add('GET', '/api/offline/tasks/{str:uid}', [TaskMutationController::class, 'offlineSnapshot'], [ApiLoginRequired::class], 'offline_tasks_snapshot');
        $router->add('POST', '/api/offline/tasks/{str:uid}', [TaskMutationController::class, 'offlineUpdate'], [ApiLoginRequired::class, CSRFMiddleware::class], 'offline_tasks_update');
        $router->add('GET', '/tasks/assignment-queue', [TaskAssigneeQueueController::class, 'index'], [LoginRequared::class, RequireTasksUse::class], 'tasks_assignee_queue');
        $router->add('POST', '/tasks/assignment-queue/timezone', [TaskAssigneeQueueController::class, 'timezone'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'tasks_assignee_timezone');
        $router->group('/api/v1/task-boards')
            ->add('GET', '/', [TaskBoardApiController::class, 'boards'], [ApiCredentialRateLimit::class], 'api_v1_task_boards_index')
            ->add('GET', '/{str:boardUid}/tasks', [TaskBoardApiController::class, 'tasks'], [ApiCredentialRateLimit::class], 'api_v1_task_boards_tasks')
            ->add('POST', '/{str:boardUid}/tasks', [TaskBoardApiController::class, 'create'], [ApiCredentialRateLimit::class], 'api_v1_task_boards_create')
            ->add('PUT', '/{str:boardUid}/members/{int:userId}', [TaskBoardApiController::class, 'changeMember'], [ApiCredentialRateLimit::class], 'api_v1_task_board_member_change')
            ->endGroup();

        $router->group('/api/v1/task-board-items')
            ->add('PATCH', '/{str:taskUid}', [TaskBoardApiController::class, 'update'], [ApiCredentialRateLimit::class], 'api_v1_task_board_items_update')
            ->add('POST', '/{str:taskUid}/accept', [TaskBoardApiController::class, 'accept'], [ApiCredentialRateLimit::class], 'api_v1_task_board_items_accept')
            ->endGroup();

        $router->group('/api/v1/tasks')
            ->add('GET', '/', [TaskReadApiController::class, 'index'], [ApiCredentialRateLimit::class], 'api_v1_tasks_index')
            ->add('POST', '/', [TaskWriteApiController::class, 'create'], [ApiCredentialRateLimit::class], 'api_v1_tasks_create')
            ->add('PATCH', '/{str:uid}', [TaskWriteApiController::class, 'update'], [ApiCredentialRateLimit::class], 'api_v1_tasks_update')
            ->endGroup();

        $router->group('/tasks/api-tokens')
            ->add('GET', '/history', [TaskApiTokenController::class, 'history'], [LoginRequared::class, RequireTasksUse::class], 'tasks_api_token_history')
            ->add('GET', '/manage', [TaskApiTokenController::class, 'page'], [LoginRequared::class, RequireTasksUse::class], 'tasks_api_token_manage')
            ->add('GET', '/', [TaskApiTokenController::class, 'index'], [LoginRequared::class, RequireTasksUse::class], 'tasks_api_token_list')
            ->add('POST', '/', [TaskApiTokenController::class, 'create'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'tasks_api_token_create')
            ->add('POST', '/{int:tokenId}/revoke', [TaskApiTokenController::class, 'revoke'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'tasks_api_token_revoke')
            ->endGroup();

        $router->group('/tasks')
            ->add('GET', '/', [TaskController::class, 'index'], [LoginRequared::class, RequireTasksUse::class], 'tasks')
            ->add('POST', '/notification/{int:notificationId}/inspect', [TaskMutationController::class, 'inspectExternalNotification'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_notification_inspect')
            ->add('GET', '/notification/{int:notificationId}/preview', [TaskMutationController::class, 'previewExternalNotification'], [LoginRequared::class, RequireTasksUse::class], 'task_notification_preview')
            ->add('POST', '/notification/{int:notificationId}/confirm', [TaskMutationController::class, 'confirmFromExternalNotification'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_notification_confirm')
            ->add('POST', '/notification/{int:notificationId}/complete', [TaskMutationController::class, 'completeFromNotification'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_notification_complete')
            ->add('POST', '/day-order', [TaskDayOrderController::class, 'move'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_day_order')
            ->add('POST', '/', [TaskController::class, 'create'], [LoginRequared::class, RequireTasksUse::class, EnforceTaskCreatePolicy::class], 'task_create')
            ->add('GET', '/boards', [TaskBoardController::class, 'index'], [LoginRequared::class, RequireTasksUse::class], 'task_boards')
            ->add('GET', '/boards/picker', [TaskBoardController::class, 'picker'], [LoginRequared::class, RequireTasksUse::class], 'task_board_picker')
            ->add('POST', '/boards', [TaskBoardController::class, 'createBoard'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_board_create')
            ->add('POST', '/boards/{str:uid}/members', [TaskBoardController::class, 'saveMembers'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_board_members')
            ->add('POST', '/boards/{str:uid}/tasks', [TaskBoardController::class, 'createTask'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_board_task_create')
            ->add('POST', '/boards/task/{str:uid}/update', [TaskBoardController::class, 'updateTask'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_board_task_update')
            ->add('POST', '/boards/task/{str:uid}/delete', [TaskBoardController::class, 'deleteTask'], [LoginRequared::class, RequireTasksUse::class, CSRFMiddleware::class], 'task_board_task_delete')
            ->add('GET', '/published/{str:uid}', [TaskController::class, 'published'], [LoginRequared::class, RequireTasksUse::class], 'task_published')
            ->add('POST', '/{str:uid}/update', [TaskMutationController::class, 'update'], [LoginRequared::class, RequireTasksUse::class], 'update_task')
            ->add('POST', '/{str:uid}/delete', [TaskMutationController::class, 'delete'], [LoginRequared::class, RequireTasksUse::class], 'delete_task')
            ->add('POST', '/{str:taskUid}/subtask', [TaskRelationController::class, 'addSubtask'], [LoginRequared::class, RequireTasksUse::class], 'add_subtask')
            ->add('POST', '/subtask/{int:subtaskId}/toggle', [TaskRelationController::class, 'toggleSubtask'], [LoginRequared::class, RequireTasksUse::class], 'toggle_subtask')
            ->add('POST', '/subtask/{int:subtaskId}/delete', [TaskRelationController::class, 'deleteSubtask'], [LoginRequared::class, RequireTasksUse::class], 'delete_subtask')
            ->add('POST', '/category', [TaskRelationController::class, 'createCategory'], [LoginRequared::class, RequireTasksUse::class], 'create_category')
            ->add('POST', '/{str:taskUid}/category/{int:categoryId}', [TaskRelationController::class, 'attachCategory'], [LoginRequared::class, RequireTasksUse::class], 'attach_category')
            ->add('POST', '/{str:taskUid}/category/{int:categoryId}/detach', [TaskRelationController::class, 'detachCategory'], [LoginRequared::class, RequireTasksUse::class], 'detach_category')
            ->endGroup();
    }
}
