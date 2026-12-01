<?php

declare(strict_types=1);

namespace Modules\Defects;

use App\Services\PermissionService;
use Core\DatabaseManager;
use Modules\Defects\Services\DefectRegistryService;

/**
 * Явный интерфейс данных модуля для будущих разрешённых интеграций.
 */
final class DefectsCapability
{
    public function __construct(private ?DatabaseManager $database = null)
    {
    }

    /** @return array<string,mixed>|null */
    public function detail(int $id, int $userId): ?array
    {
        $database = $this->database ?? DatabaseManager::getInstance();
        $permissions = new PermissionService($database);
        $permissions->requirePermission($userId, 'defects.use');
        $record = (new DefectRegistryService($database))->detail($id);
        if ($record !== null && (int) $record['is_archived'] === 1) {
            $permissions->requirePermission($userId, 'defects.manage');
        }
        return $record;
    }
}
