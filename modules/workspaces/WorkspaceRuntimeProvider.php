<?php
declare(strict_types=1);
namespace Modules\Workspaces;

use App\Middlewares\ApiCredentialRateLimit;
use App\Middlewares\ApiLoginRequired;
use App\Middlewares\CSRFMiddleware;
use App\Middlewares\LoginRequared;
use Core\ModuleRuntimeProvider;
use Core\Router;
use Core\WorkspaceSearchProvider;

final class WorkspaceRuntimeProvider implements ModuleRuntimeProvider
{
    public function moduleId(): string { return 'workspaces'; }
    public function boot(): void {}
    public function capabilities(): array
    {
        $workspaces = new WorkspaceService();
        return ['workspace.workspaces' => $workspaces, WorkspaceSearchProvider::CAPABILITY_PREFIX . 'workspaces' => $workspaces];
    }
    public function registerRoutes(Router $router): void
    {
        $session = [ApiLoginRequired::class];
        $mutation = [ApiLoginRequired::class, CSRFMiddleware::class];

        $router->group('/workspaces')
            ->add('GET', '/', [WorkspacePageController::class, 'index'], [LoginRequared::class], 'workspaces')
            ->endGroup();

        $router->group('/api/v1/workspaces')
            ->add('POST', '/', [WorkspaceApiController::class, 'createExternal'], [ApiCredentialRateLimit::class], 'api_v1_workspace_create')
            ->add('GET', '/{str:uid}', [WorkspaceApiController::class, 'readExternal'], [ApiCredentialRateLimit::class], 'api_v1_workspace_read')
            ->add('POST', '/{str:uid}/archive', [WorkspaceApiController::class, 'archiveExternal'], [ApiCredentialRateLimit::class], 'api_v1_workspace_archive')
            ->add('POST', '/{str:uid}/restore-archive', [WorkspaceApiController::class, 'restoreArchiveExternal'], [ApiCredentialRateLimit::class], 'api_v1_workspace_restore_archive')
            ->add('PATCH', '/{str:uid}/members/{str:userId}', [WorkspaceApiController::class, 'changeMemberExternal'], [ApiCredentialRateLimit::class], 'api_v1_workspace_member_change')
            ->endGroup();

        $router->group('/api/workspaces')
            ->add('POST', '/', [WorkspaceApiController::class, 'create'], $mutation, 'workspace_create')
            ->add('GET', '/{str:uid}', [WorkspaceApiController::class, 'show'], $session, 'workspace_show')
            ->add('GET', '/{str:uid}/links', [WorkspaceApiController::class, 'resourceLinks'], $session, 'workspace_resource_links')
            ->add('PATCH', '/{str:uid}/links', [WorkspaceApiController::class, 'changeResourceLink'], $mutation, 'workspace_resource_link_change')
            ->add('GET', '/{str:uid}/shared-tasks/{str:taskUid}/roles', [WorkspaceApiController::class, 'sharedTaskRoles'], $session, 'workspace_shared_task_roles')
            ->add('PATCH', '/{str:uid}/shared-tasks/{str:taskUid}/watcher', [WorkspaceApiController::class, 'changeSharedTaskWatcher'], $mutation, 'workspace_shared_task_watcher')
            ->add('PATCH', '/{str:uid}/members/{str:userId}', [WorkspaceApiController::class, 'changeMember'], $mutation, 'workspace_member_change')
            ->add('POST', '/{str:uid}/archive', [WorkspaceApiController::class, 'archive'], $mutation, 'workspace_archive')
            ->add('POST', '/{str:uid}/restore-archive', [WorkspaceApiController::class, 'restoreArchive'], $mutation, 'workspace_restore_archive')
            ->add('POST', '/{str:uid}/soft-delete', [WorkspaceApiController::class, 'softDelete'], $mutation, 'workspace_soft_delete')
            ->add('POST', '/{str:uid}/restore-deleted', [WorkspaceApiController::class, 'restoreDeleted'], $mutation, 'workspace_restore_deleted')
            ->add('POST', '/{str:uid}/ownership', [WorkspaceApiController::class, 'transferOwnership'], $mutation, 'workspace_ownership_transfer')
            ->add('POST', '/{str:uid}/invitations', [WorkspaceApiController::class, 'createInvitation'], $mutation, 'workspace_invitation_create')
            ->add('GET', '/{str:uid}/invitations/{str:invite}', [WorkspaceApiController::class, 'showInvitation'], $session, 'workspace_invitation_show')
            ->add('POST', '/{str:uid}/invitations/{str:invite}/accept', [WorkspaceApiController::class, 'acceptInvitation'], $mutation, 'workspace_invitation_accept')
            ->add('POST', '/{str:uid}/invitations/{str:invite}/revoke', [WorkspaceApiController::class, 'revokeInvitation'], $mutation, 'workspace_invitation_revoke')
            ->endGroup();
    }
}
