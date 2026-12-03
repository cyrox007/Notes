<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/WorkspaceAccessProvider.php';
require_once __DIR__ . '/WorkspaceService.php';
require_once __DIR__ . '/WorkspaceInvitationService.php';
require_once __DIR__ . '/controllers/WorkspaceApiController.php';
require_once __DIR__ . '/controllers/WorkspacePageController.php';
require_once __DIR__ . '/WorkspaceRuntimeProvider.php';

return new \Modules\Workspaces\WorkspaceRuntimeProvider();
