<?php

declare(strict_types=1);

namespace Modules\WorkPermits;

use App\Services\PermissionService;
use Core\DatabaseManager;
use Modules\WorkPermits\Services\WorkPermitDraftService;

/** Только явный интерфейс собственного модуля; чужие таблицы не используются. */
final class WorkPermitsCapability
{
    public function __construct(private ?DatabaseManager $database = null)
    {
    }

    /** @return array<string,mixed>|null */
    public function draft(int $documentId, int $userId): ?array
    {
        $database = $this->database ?? DatabaseManager::getInstance();
        $permissions = new PermissionService($database);
        $permissions->requirePermission($userId, 'work_permits.use');
        return (new WorkPermitDraftService($database))->detail(
            $documentId, $userId, $permissions->hasPermission($userId, 'work_permits.manage')
        );
    }
}
