<?php
declare(strict_types=1);
namespace Core;

/** Публичная граница актуального проектного доступа; ACL ресурсов проверяют их владельцы. */
interface WorkspaceAccessProvider
{
    /** @return array{uid:string,name:string,version:int,role:string} */
    public function requireWorkspaceAccess(int $actorId, string $uid, bool $write = false): array;
}
