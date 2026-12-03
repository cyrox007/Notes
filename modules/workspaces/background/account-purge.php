<?php
declare(strict_types=1);

/** Не позволяет фоновой очистке удалить владельца даже при выключенном runtime. */
return new class($database) implements \Core\BackgroundAccountRetentionGuard, \Core\AccountDeactivationGuard {
    public function __construct(private readonly \Core\DatabaseManager $database) {}
    public function moduleId(): string { return 'workspaces'; }
    public function accountDeactivationBlocker(int $userId): ?array
    {
        return $this->blockingReason($userId) === null ? null : [
            'code' => 'owned_project_workspace',
            'message' => 'Перед изменением состояния аккаунта передайте все принадлежащие ему рабочие пространства.',
        ];
    }

    public function blockingReason(int $userId): ?string
    {
        return $this->database->fetchValue('SELECT uid FROM project_workspaces WHERE owner_user_id=:id LIMIT 1',
            [':id' => $userId]) === null ? null : 'owned_project_workspace';
    }
};
