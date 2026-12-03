<?php

declare(strict_types=1);

namespace Modules\Workspaces;

use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\MutationCommandStore;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** Все изменения блокируют строку пространства, как прямое изменение состава. */
final class WorkspaceInvitationService
{
    private readonly DatabaseManager $db;
    private readonly WorkspaceService $workspaces;
    private readonly PermissionService $permissions;

    public function __construct(?DatabaseManager $db = null)
    {
        $this->db = $db ?? DatabaseManager::getInstance();
        $this->workspaces = new WorkspaceService($this->db);
        $this->permissions = new PermissionService($this->db);
    }

    public function create(int $actor, string $workspace, string $invite, int $recipient, string $role,
        int $expiresIn, int $version, string $command): array
    {
        if ($recipient < 1 || !in_array($role, ['manager', 'member', 'viewer'], true)
            || $expiresIn < 60 || $expiresIn > 604800) {
            throw new InvalidArgumentException('Некорректный адресат, роль или срок приглашения');
        }

        return $this->mutate($actor, $workspace, $invite, $version, $command, 'create',
            ['recipient_id' => $recipient, 'role' => $role, 'expires_in_seconds' => $expiresIn],
            function (array $space) use ($actor, $workspace, $recipient, $role): void {
                $this->assertInviter($actor, $workspace, $role, true);
                $this->permissions->requirePermission($recipient, 'workspaces.use');
                if ($recipient === (int) $space['owner_user_id']) {
                    throw new DomainException('Уже владелец пространства', 409);
                }
            },
            function (?array $row) use ($actor, $workspace, $invite, $recipient, $role, $expiresIn): void {
                if ($row !== null || $this->memberExists($workspace, $recipient)
                    || $this->db->fetchValue("SELECT 1 FROM project_workspace_invitations
                        WHERE workspace_uid=:workspace AND recipient_id=:recipient
                          AND state='pending' AND expires_at>UTC_TIMESTAMP() LIMIT 1",
                        [':workspace' => $workspace, ':recipient' => $recipient]) !== null) {
                    throw new DomainException('Членство или приглашение уже существует', 409);
                }
                $this->db->execute("INSERT INTO project_workspace_invitations
                      (workspace_uid,uid,recipient_id,inviter_id,role,state,expires_at)
                      VALUES (:workspace,:invite,:recipient,:actor,:role,'pending',TIMESTAMPADD(SECOND,:ttl,UTC_TIMESTAMP()))",
                    [':workspace' => $workspace, ':invite' => $invite, ':recipient' => $recipient,
                     ':actor' => $actor, ':role' => $role, ':ttl' => $expiresIn]);
            });
    }

    public function show(int $actor, string $workspace, string $invite): array
    {
        $this->validateUids($workspace, $invite);
        $this->permissions->requirePermission($actor, 'workspaces.use');
        $row = $this->db->fetchOne("SELECT i.recipient_id,i.inviter_id,i.role,i.expires_at,
                CASE WHEN i.state='pending' AND i.expires_at<=UTC_TIMESTAMP()
                     THEN 'expired' ELSE i.state END AS state,
                w.owner_user_id,w.version
            FROM project_workspace_invitations i JOIN project_workspaces w ON w.uid=i.workspace_uid
            WHERE i.workspace_uid=:workspace AND i.uid=:invite AND w.lifecycle_state<>'deleted'",
            [':workspace' => $workspace, ':invite' => $invite]);
        $this->assertAudience($actor, $workspace, $row);
        // Версия нужна только для ответа на действующее предложение. После его
        // завершения адресат не получает дальнейшие изменения пространства.
        $result = ['uid' => $invite, 'role' => (string) $row['role'], 'state' => (string) $row['state'],
            'expires_at' => str_replace(' ', 'T', (string) $row['expires_at']) . 'Z'];
        if ($row['state'] === 'pending') {
            $this->assertActiveIssuer((int) $row['inviter_id'], $workspace, (string) $row['role'], true);
            $result['version'] = (int) $row['version'];
            $result['can_accept'] = $actor === (int) $row['recipient_id'] && !$this->memberExists($workspace, $actor);
            // assertAudience и assertActiveIssuer уже проверили актуальные полномочия автора.
            $result['can_revoke'] = $actor === (int) $row['owner_user_id'] || $actor === (int) $row['inviter_id'];
        }
        return $result;
    }

    public function accept(int $actor, string $workspace, string $invite, int $version, string $command): array
    {
        return $this->mutate($actor, $workspace, $invite, $version, $command, 'accept', [],
            function (array $space, ?array $row) use ($actor, $workspace): void {
                if ($row === null || (int) $row['recipient_id'] !== $actor) {
                    throw new DomainException('Приглашение недоступно', 404);
                }
                $this->assertActiveIssuer((int) $row['inviter_id'], $workspace, (string) $row['role']);
                if ($space['lifecycle_state'] !== 'active') {
                    throw new DomainException('Принятие приглашения в архиве недоступно', 409);
                }
                if ($row['state'] === 'accepted' && !$this->memberExists($workspace, $actor)) {
                    throw new DomainException('Приглашение недоступно', 404);
                }
            },
            function (array $row, array $space) use ($actor, $workspace, $invite): void {
                if ($actor === (int) $space['owner_user_id'] || $this->memberExists($workspace, $actor)) {
                    throw new DomainException('Прямое членство уже существует', 409);
                }
                $this->workspaces->assertMemberCapacity((int) $row['inviter_id'], $workspace);
                $this->db->execute('INSERT INTO project_workspace_members(workspace_uid,user_id,role)
                    VALUES (:workspace,:actor,:role)', [':workspace' => $workspace, ':actor' => $actor, ':role' => $row['role']]);
                $this->setState($workspace, $invite, 'accepted');
            });
    }

    public function revoke(int $actor, string $workspace, string $invite, int $version, string $command): array
    {
        return $this->mutate($actor, $workspace, $invite, $version, $command, 'revoke', [],
            function (array $space, ?array $row) use ($actor, $workspace): void {
                $access = $this->workspaces->requireWorkspaceAccess($actor, $workspace);
                if ($row === null || ((int) $space['owner_user_id'] !== $actor && (int) $row['inviter_id'] !== $actor)) {
                    throw new DomainException('Приглашение недоступно', 404);
                }
                if (!$this->canInvite((string) $access['role'], (string) $row['role'])) {
                    throw new DomainException('Отзыв приглашения недоступен', 403);
                }
            },
            function () use ($workspace, $invite): void {
                $this->setState($workspace, $invite, 'revoked');
            });
    }

    private function mutate(int $actor, string $workspace, string $invite, int $version, string $command,
        string $action, array $input, callable $authorize, callable $apply): array
    {
        $this->validateUids($workspace, $invite);
        if ($version < 1) {
            throw new InvalidArgumentException('Некорректная версия пространства');
        }

        $db = $this->db;
        $commands = new MutationCommandStore();
        $hash = $commands->requestHash($input + ['workspace_uid' => $workspace, 'expected_version' => $version]);
        $db->beginTransaction();
        try {
            $space = $db->fetchOne('SELECT owner_user_id,version,lifecycle_state FROM project_workspaces WHERE uid=:uid FOR UPDATE',
                [':uid' => $workspace]);
            $this->permissions->requirePermission($actor, 'workspaces.use');
            if ($space === null || $space['lifecycle_state'] === 'deleted') {
                throw new DomainException('Приглашение недоступно', 404);
            }
            $row = $db->fetchOne("SELECT inviter_id,recipient_id,role,
                   CASE WHEN state='pending' AND expires_at<=UTC_TIMESTAMP()
                        THEN 'expired' ELSE state END AS state
                FROM project_workspace_invitations WHERE workspace_uid=:workspace AND uid=:invite FOR UPDATE",
                [':workspace' => $workspace, ':invite' => $invite]);
            $authorize($space, $row);
            $receipt = $commands->acquire($db, 'user:' . $actor, $command, 'workspaces',
                'workspace.invitation.' . $action, 'workspace_invitation', $invite, $hash);
            if (!$receipt['owner']) {
                // Отозванное или просроченное предложение не становится действующим из-за старой квитанции.
                if (in_array($action, ['create', 'accept'], true)
                    && in_array($row['state'] ?? null, ['revoked', 'expired'], true)) {
                    throw new DomainException('Приглашение недействительно', 409);
                }
                $result = $commands->storedResponse($receipt['record']);
            } elseif ($action !== 'create' && ($row['state'] ?? null) !== 'pending') {
                throw new DomainException('Приглашение больше не действует', 409);
            } elseif ($version !== (int) $space['version']) {
                $result = ['success' => false, 'error' => 'version_conflict', 'current_version' => (int) $space['version']];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_CONFLICT, $result, (int) $space['version']);
            } else {
                $apply($row, $space);
                $db->execute('UPDATE project_workspaces SET version=version+1 WHERE uid=:uid', [':uid' => $workspace]);
                $result = ['success' => true, 'uid' => $invite, 'version' => $version + 1];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_APPLIED, $result, $version + 1);
            }
            $db->endTransaction();
            return $result;
        } catch (Throwable $e) {
            $db->endTransaction(false);
            throw $e;
        }
    }

    private function assertAudience(int $actor, string $workspace, ?array $row): void
    {
        if ($row === null) {
            throw new DomainException('Приглашение недоступно', 404);
        }
        if ($actor === (int) $row['recipient_id'] || $actor === (int) $row['owner_user_id']) {
            return;
        }
        if ($actor !== (int) $row['inviter_id']) {
            throw new DomainException('Приглашение недоступно', 404);
        }
        $this->assertInviter($actor, $workspace, (string) $row['role']);
    }

    private function assertActiveIssuer(int $actor, string $workspace, string $role, bool $requireActive = false): void
    {
        try {
            $this->assertInviter($actor, $workspace, $role, $requireActive);
        } catch (DomainException) {
            throw new DomainException('Приглашение недоступно', 404);
        }
    }

    private function assertInviter(int $actor, string $workspace, string $role, bool $requireActive = false): void
    {
        $access = $this->workspaces->requireWorkspaceAccess($actor, $workspace);
        if ($requireActive && $access['state'] !== 'active') {
            throw new DomainException('Приглашения в архивном пространстве недоступны', 409);
        }
        if (!$this->canInvite((string) $access['role'], $role)) {
            throw new DomainException('Нельзя пригласить на эту роль', 403);
        }
    }

    private function canInvite(string $actorRole, string $offeredRole): bool
    {
        return $actorRole === 'owner' || ($actorRole === 'manager' && in_array($offeredRole, ['member', 'viewer'], true));
    }

    private function setState(string $workspace, string $invite, string $state): void
    {
        $this->db->execute('UPDATE project_workspace_invitations SET state=:state
            WHERE workspace_uid=:workspace AND uid=:invite', [':state' => $state, ':workspace' => $workspace, ':invite' => $invite]);
    }

    private function memberExists(string $workspace, int $actor): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM project_workspace_members WHERE workspace_uid=:workspace AND user_id=:actor',
            [':workspace' => $workspace, ':actor' => $actor]) !== null;
    }

    private function validateUids(string $workspace, string $invite): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $workspace) !== 1 || preg_match('/^[a-f0-9]{32}$/D', $invite) !== 1) {
            throw new InvalidArgumentException('Некорректный UID пространства или приглашения');
        }
    }
}
