<?php

declare(strict_types=1);

namespace Modules\Workspaces;

use Core\Request;
use Core\ScopedApiRead;
use Core\ScopedApiTokenProvider;
use DomainException;
use InvalidArgumentException;

final class WorkspaceApiController
{
    public function create(Request $request): void
    {
        $this->run(fn (WorkspaceService $service): array =>
            $this->createCommand($service, $request, (int) $request->session('user_id')), 201);
    }

    /** Внешнее создание от имени владельца Bearer-ключа, без выбора другого владельца. */
    public function createExternal(Request $request): void
    {
        ScopedApiRead::runCommand($request, ScopedApiTokenProvider::SCOPE_WORKSPACES_CREATE,
            fn (int $actor): array => $this->createCommand(new WorkspaceService(), $request, $actor), 201);
    }

    private function createCommand(WorkspaceService $service, Request $request, int $actor): array
    {
        $input = $this->command($request, ['uid', 'name', 'command_id']);
        if (!is_string($input['uid']) || !is_string($input['name'])) {
            throw new InvalidArgumentException('Некорректные данные пространства');
        }

        return $service->create($actor, $input['uid'], $input['name'], $input['command_id']);
    }

    public function show(Request $request, string $uid): void
    {
        $this->run(static fn (WorkspaceService $service): array =>
            $service->showWorkspace((int) $request->session('user_id'), $uid));
    }

    /** Только метаданные пространства, без корзины, участников и связанных ресурсов. */
    public function readExternal(Request $request, string $uid): void
    {
        ScopedApiRead::run($request, ScopedApiTokenProvider::SCOPE_WORKSPACES_READ, static function (int $actor) use ($uid): array {
            $access = (new WorkspaceService())->requireWorkspaceAccess($actor, $uid);
            return ['uid' => $access['uid'], 'name' => $access['name'], 'version' => $access['version'],
                'role' => $access['role'], 'state' => $access['state']];
        });
    }

    /** Внешний ключ разрешает только архивирование, не восстановление и не удаление. */
    public function archiveExternal(Request $request, string $uid): void
    {
        $this->changeArchiveExternal($request, $uid, true);
    }

    public function restoreArchiveExternal(Request $request, string $uid): void
    {
        $this->changeArchiveExternal($request, $uid, false);
    }

    private function changeArchiveExternal(Request $request, string $uid, bool $archive): void
    {
        $scope = $archive ? ScopedApiTokenProvider::SCOPE_WORKSPACES_ARCHIVE : ScopedApiTokenProvider::SCOPE_WORKSPACES_RESTORE_ARCHIVE;
        ScopedApiRead::runCommand($request, $scope,
            function (int $actor) use ($request, $uid, $archive): array {
                $input = $this->command($request, ['expected_version', 'command_id']);
                if (!is_int($input['expected_version']) || $input['expected_version'] < 1) {
                    throw new InvalidArgumentException('Некорректная версия пространства');
                }
                return (new WorkspaceService())->changeArchiveState($actor, $uid, $archive,
                    $input['expected_version'], $input['command_id']);
            });
    }

    public function resourceLinks(Request $request, string $uid): void
    {
        $this->run(static function (WorkspaceService $service) use ($request, $uid): array {
            $page = filter_var($request->get('page', '1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($page === false) throw new InvalidArgumentException('Некорректная страница');
            return $service->resourceLinkPage((int) $request->session('user_id'), $uid, $page);
        });
    }

    public function changeResourceLink(Request $request, string $uid): void
    {
        $this->run(function (WorkspaceService $service) use ($request, $uid): array {
            $input = $this->command($request, ['type', 'resource_uid', 'attach', 'expected_version', 'command_id']);
            if (!is_string($input['type']) || !is_string($input['resource_uid'])
                || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $input['resource_uid']) !== 1
                || !is_bool($input['attach']) || !is_int($input['expected_version'])) {
                throw new InvalidArgumentException('Некорректная команда связи');
            }
            return $service->changeResourceLink((int) $request->session('user_id'), $uid, $input['type'],
                $input['resource_uid'], $input['attach'], $input['expected_version'], $input['command_id']);
        });
    }

    public function sharedTaskRoles(Request $request, string $uid, string $taskUid): void
    {
        $this->run(static fn (WorkspaceService $service): array =>
            $service->sharedTaskRoles((int) $request->session('user_id'), $uid, $taskUid));
    }

    public function changeSharedTaskWatcher(Request $request, string $uid, string $taskUid): void
    {
        $this->run(function (WorkspaceService $service) use ($request, $uid, $taskUid): array {
            $input = $this->command($request, ['user_id', 'watch', 'expected_version', 'command_id']);
            if (!is_int($input['user_id']) || !is_bool($input['watch']) || !is_int($input['expected_version'])) {
                throw new InvalidArgumentException('Некорректная команда наблюдателя');
            }

            return $service->changeSharedTaskWatcher((int) $request->session('user_id'), $uid, $taskUid,
                $input['user_id'], $input['watch'], $input['expected_version'], $input['command_id']);
        });
    }

    public function changeMember(Request $request, string $uid, string $userId): void
    {
        $this->run(fn (WorkspaceService $service): array =>
            $this->memberCommand($service, $request, (int) $request->session('user_id'), $uid, $userId));
    }

    /** Внешний ключ меняет членство только в рамках текущих предметных полномочий. */
    public function changeMemberExternal(Request $request, string $uid, string $userId): void
    {
        ScopedApiRead::runCommand($request, ScopedApiTokenProvider::SCOPE_WORKSPACES_MEMBERS_WRITE,
            fn (int $actor): array => $this->memberCommand(new WorkspaceService(), $request, $actor, $uid, $userId));
    }

    private function memberCommand(WorkspaceService $service, Request $request, int $actor, string $uid, string $userId): array
    {
        $input = $this->command($request, ['role', 'expected_version', 'command_id']);
        $targetId = filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (preg_match('/^[1-9][0-9]*$/D', $userId) !== 1 || $targetId === false
            || !is_int($input['expected_version']) || $input['expected_version'] < 1
            || !in_array($input['role'], [null, 'manager', 'member', 'viewer'], true)) {
            throw new InvalidArgumentException('Некорректные данные участника');
        }

        return $service->changeMember($actor, $uid, $targetId, $input['role'],
            $input['expected_version'], $input['command_id']);
    }

    public function archive(Request $request, string $uid): void
    {
        $this->changeLifecycle($request, $uid, false, true);
    }

    public function restoreArchive(Request $request, string $uid): void
    {
        $this->changeLifecycle($request, $uid, false, false);
    }

    public function softDelete(Request $request, string $uid): void
    {
        $this->changeLifecycle($request, $uid, true, true);
    }

    public function restoreDeleted(Request $request, string $uid): void
    {
        $this->changeLifecycle($request, $uid, true, false);
    }

    private function changeLifecycle(Request $request, string $uid, bool $deletion, bool $apply): void
    {
        $this->run(function (WorkspaceService $service) use ($request, $uid, $deletion, $apply): array {
            $input = $this->command($request, ['expected_version', 'command_id']);
            if (!is_int($input['expected_version'])) {
                throw new InvalidArgumentException('Некорректная версия пространства');
            }
            $actor = (int) $request->session('user_id');
            return $deletion
                ? $service->changeDeletionState($actor, $uid, $apply, $input['expected_version'], $input['command_id'])
                : $service->changeArchiveState($actor, $uid, $apply, $input['expected_version'], $input['command_id']);
        });
    }

    public function transferOwnership(Request $request, string $uid): void
    {
        $this->run(function (WorkspaceService $service) use ($request, $uid): array {
            $input = $this->command($request, ['recipient_id', 'expected_version', 'command_id']);
            if (!is_int($input['recipient_id']) || !is_int($input['expected_version'])) {
                throw new InvalidArgumentException('Некорректные данные передачи владения');
            }

            return $service->transferOwnership((int) $request->session('user_id'), $uid,
                $input['recipient_id'], $input['expected_version'], $input['command_id']);
        });
    }

    public function createInvitation(Request $request, string $uid): void
    {
        $this->run(function () use ($request, $uid): array {
            $input = $this->command($request, ['uid', 'recipient_id', 'role', 'expires_in_seconds', 'expected_version', 'command_id']);
            if (!is_string($input['uid']) || !is_int($input['recipient_id']) || !is_string($input['role'])
                || !is_int($input['expires_in_seconds']) || !is_int($input['expected_version'])) {
                throw new InvalidArgumentException('Некорректные данные приглашения');
            }

            return (new WorkspaceInvitationService())->create((int) $request->session('user_id'), $uid, $input['uid'],
                $input['recipient_id'], $input['role'], $input['expires_in_seconds'], $input['expected_version'], $input['command_id']);
        }, 201);
    }

    public function showInvitation(Request $request, string $uid, string $invite): void
    {
        $this->run(static fn (): array => (new WorkspaceInvitationService())
            ->show((int) $request->session('user_id'), $uid, $invite));
    }

    public function acceptInvitation(Request $request, string $uid, string $invite): void
    {
        $this->respondToInvitation($request, $uid, $invite, true);
    }

    public function revokeInvitation(Request $request, string $uid, string $invite): void
    {
        $this->respondToInvitation($request, $uid, $invite, false);
    }

    private function respondToInvitation(Request $request, string $uid, string $invite, bool $accept): void
    {
        $this->run(function () use ($request, $uid, $invite, $accept): array {
            $input = $this->command($request, ['expected_version', 'command_id']);
            if (!is_int($input['expected_version'])) {
                throw new InvalidArgumentException('Некорректная версия пространства');
            }

            $service = new WorkspaceInvitationService();
            $actor = (int) $request->session('user_id');
            return $accept
                ? $service->accept($actor, $uid, $invite, $input['expected_version'], $input['command_id'])
                : $service->revoke($actor, $uid, $invite, $input['expected_version'], $input['command_id']);
        });
    }

    private function command(Request $request, array $fields): array
    {
        $input = $request->rawJson();
        if (!is_array($input) || array_is_list($input)
            || count($input) !== count($fields) || array_diff($fields, array_keys($input)) !== []
            || !is_string($input['command_id'])
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/D', $input['command_id']) !== 1) {
            throw new InvalidArgumentException('Некорректный состав JSON-команды или command_id');
        }

        return $input;
    }

    private function run(callable $operation, int $successStatus = 200): void
    {
        try {
            $result = $operation(new WorkspaceService());
            $status = match (true) {
                ($result['error'] ?? null) === 'version_conflict' => 409,
                ($result['replayed'] ?? false) === true => 200,
                default => $successStatus,
            };
        } catch (InvalidArgumentException $error) {
            $status = 422;
            $result = ['error' => 'invalid_command', 'message' => $error->getMessage()];
        } catch (DomainException $error) {
            $status = (int) $error->getCode();
            $result = ['error' => match ($status) {
                401 => 'authentication_required',
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'workspace_conflict',
                default => throw $error,
            }];
        }

        $this->respond($result, $status);
    }

    /** @param array<string,mixed> $result */
    private function respond(array $result, int $status): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
