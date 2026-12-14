<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/BoardAutomationSourceProvider.php';
require_once __DIR__ . '/services/BoardAccessService.php';
require_once __DIR__ . '/services/BoardObjectService.php';
require_once __DIR__ . '/services/BoardDiscussionService.php';
require_once __DIR__ . '/services/BoardHistoryService.php';
require_once __DIR__ . '/services/BoardMetadataService.php';
require_once __DIR__ . '/controllers/BoardApiController.php';
require_once __DIR__ . '/controllers/BoardPageController.php';
require_once __DIR__ . '/BoardsRuntimeProvider.php';
return new \Modules\Boards\BoardsRuntimeProvider();
