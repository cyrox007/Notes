<?php
declare(strict_types=1);

namespace Modules\Boards;

use App\Middlewares\ApiCredentialRateLimit;
use App\Middlewares\ApiLoginRequired;
use App\Middlewares\CSRFMiddleware;
use App\Middlewares\LoginRequared;
use Core\ModuleRuntimeProvider;
use Core\Router;
use Core\WorkspaceSearchProvider;
use Modules\Boards\Controllers\BoardApiController;
use Modules\Boards\Controllers\BoardPageController;
use Modules\Boards\Services\BoardMetadataService;

final class BoardsRuntimeProvider implements ModuleRuntimeProvider
{
    public function moduleId(): string { return 'boards'; }
    public function boot(): void {}
    public function capabilities(): array
    {
        $boards = new BoardMetadataService();
        return ['workspace.boards'=>$boards,'workspace.boards.resource-links'=>$boards,
            WorkspaceSearchProvider::CAPABILITY_PREFIX . 'boards' => $boards];
    }

    public function registerRoutes(Router $router): void
    {
        $router->group('/boards')
            ->add('GET', '/', [BoardPageController::class, 'index'], [LoginRequared::class], 'boards')
            ->endGroup();
        $router->add('GET', '/api/v1/boards/{str:uid}', [BoardApiController::class, 'readExternal'],
            [ApiCredentialRateLimit::class], 'boards_external_metadata');
        $router->group('/api/boards')
            ->add('GET', '/', [BoardApiController::class, 'index'], [ApiLoginRequired::class], 'boards_list')
            ->add('GET', '/invitations/list', [BoardApiController::class, 'invitations'], [ApiLoginRequired::class], 'boards_invitations')
            ->add('GET', '/file-targets', [BoardApiController::class, 'fileTargets'], [ApiLoginRequired::class], 'boards_file_targets')
            ->add('GET', '/resource-targets', [BoardApiController::class, 'resourceTargets'], [ApiLoginRequired::class], 'boards_resource_targets')
            ->add('GET', '/{str:uid}/discussions', [BoardApiController::class, 'discussions'], [ApiLoginRequired::class], 'boards_discussions')
            ->add('GET', '/{str:uid}/history', [BoardApiController::class, 'history'], [ApiLoginRequired::class], 'boards_history')
            ->add('GET', '/{str:uid}/export', [BoardApiController::class, 'export'], [ApiLoginRequired::class], 'boards_export')
            ->add('POST', '/import/preview', [BoardApiController::class, 'previewImport'], [ApiLoginRequired::class, CSRFMiddleware::class], 'boards_import_preview')
            ->add('GET', '/{str:uid}', [BoardApiController::class, 'show'], [ApiLoginRequired::class], 'boards_show')
            ->add('POST', '/{str:uid}/sync', [BoardApiController::class, 'sync'], [ApiLoginRequired::class, CSRFMiddleware::class], 'boards_sync')
            ->add('POST', '/{str:uid}', [BoardApiController::class, 'command'], [ApiLoginRequired::class, CSRFMiddleware::class], 'boards_command')
            ->endGroup();
    }
}
