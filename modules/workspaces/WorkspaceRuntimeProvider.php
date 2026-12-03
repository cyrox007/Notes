<?php
declare(strict_types=1);
namespace Modules\Workspaces;

use Core\ModuleRuntimeProvider;
use Core\Router;

final class WorkspaceRuntimeProvider implements ModuleRuntimeProvider
{
    public function moduleId(): string { return 'workspaces'; }
    public function boot(): void {}
    public function capabilities(): array { return ['workspace.workspaces' => new WorkspaceService()]; }
    public function registerRoutes(Router $router): void {}
}
