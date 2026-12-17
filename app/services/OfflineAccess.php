<?php

declare(strict_types=1);

namespace App\Services;

use Core\DatabaseManager;
use Core\ModuleRuntimeLoader;
use Core\Request;
use Core\SessionSecurity;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/** Общая транзакционная граница только для личных автономных Tasks и Notes. */
final class OfflineAccess
{
    public function __construct(private readonly DatabaseManager $db) {}

    /** Сессионная область, права и допуск проверяются заново даже при повторе квитанции. */
    public function run(Request $request, string $module, string $uid, callable $operation, bool $exclusiveAccount = false): array
    {
        if (!in_array($module, ['tasks', 'notes'], true) || preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1) {
            throw new InvalidArgumentException('Некорректная автономная запись');
        }
        $actor = (int) $request->session('user_id', 0);
        $scope = SessionSecurity::offlineScope($request);
        $claimed = $request->server('HTTP_X_OFFLINE_SCOPE', '');
        if (!$request->session('auth') || $actor < 1 || $scope === null
            || !is_string($claimed) || !hash_equals($scope, $claimed)) {
            throw new DomainException('Сессия автономного хранилища изменилась', 401);
        }

        return $this->db->retryRolledBackWrite(function () use ($request, $module, $uid, $operation, $actor, $scope, $exclusiveAccount): array {
            // Отсутствие связи в необязательной таблице также блокируется до COMMIT.
            $this->db->getPdo()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            if (!$this->db->beginTransaction()) throw new RuntimeException('Не удалось начать транзакцию');
            try {
                // Писатель поисковой проекции берёт исключительный барьер сразу, без повышения shared-блокировки.
                (new AccountStateTransaction($this->db))->lockAccounts([$actor], $exclusiveAccount);
                $account = $this->db->fetchOne('SELECT is_active,account_status,auth_session_epoch FROM users
                    WHERE id=:id LOCK IN SHARE MODE', [':id' => $actor]);
                if (!$account || (int) $account['is_active'] !== 1 || $account['account_status'] !== 'active'
                    || !SessionSecurity::matchesAuthSessionEpoch($request->session('auth_session_epoch'), $account['auth_session_epoch'])) {
                    throw new DomainException('Сессия автономного хранилища изменилась', 401);
                }
                $permission = new PermissionService($this->db);
                $permission->lockGrantsForUser($actor);
                $permission->requirePermission($actor, $module . '.use');
                $state = $this->db->fetchOne('SELECT configured_state,effective_state FROM module_lifecycle
                    WHERE module_id=:module LOCK IN SHARE MODE', [':module' => $module]);
                if (($state['configured_state'] ?? null) !== 'enabled' || ($state['effective_state'] ?? null) !== 'enabled'
                    || !ModuleRuntimeLoader::isBooted() || !isset(ModuleRuntimeLoader::getInstance()->providers()[$module])) {
                    throw new DomainException('Модуль недоступен', 404);
                }
                // Модуль Workspaces может быть не установлен или отключён. Существующие связи
                // исключаются независимо от его текущей активности; префикс обрабатывает DatabaseManager.
                $workspaceState = $this->db->fetchOne('SELECT configured_state,effective_state FROM module_lifecycle
                    WHERE module_id=:module LOCK IN SHARE MODE', [':module' => 'workspaces']);
                $hasLinks = $this->db->fetchValue('SELECT 1 FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:name', [':name' => 'project_workspace_links']) !== null;
                if (!$hasLinks && ($workspaceState['effective_state'] ?? null) === 'enabled') {
                    throw new RuntimeException('Таблица связей рабочего пространства недоступна');
                }
                if ($hasLinks && $this->db->fetchOne('SELECT workspace_uid FROM project_workspace_links
                    WHERE resource_type=:type AND resource_uid=:uid LIMIT 1 FOR UPDATE',
                    [':type' => $module === 'tasks' ? 'task' : 'note', ':uid' => $uid]) !== null) {
                    throw new DomainException('Запись недоступна для автономного редактирования', 404);
                }

                $result = $operation($actor);
                $this->db->endTransaction();
                return ['scope' => $scope] + $result;
            } catch (\Throwable $error) {
                $this->db->endTransaction(false);
                throw $error;
            }
        });
    }

    /** Проверяет ограниченный формат команды, а не произвольный повтор HTTP-запроса. */
    public static function command(Request $request, string $module, string $uid): array
    {
        $data = $request->rawJson();
        $version = $module === 'tasks' ? 'expected_version' : 'revision';
        $fields = ['schema_version', 'module', 'entity_type', 'uid', 'command_id', $version, 'changes'];
        if (!is_array($data) || count($data) !== count($fields) || array_diff(array_keys($data), $fields) !== []
            || ($data['schema_version'] ?? null) !== 1 || ($data['module'] ?? null) !== $module
            || ($data['entity_type'] ?? null) !== ($module === 'tasks' ? 'task' : 'note') || ($data['uid'] ?? null) !== $uid
            || !is_string($data['command_id'] ?? null) || strlen($data['command_id']) < 8 || strlen($data['command_id']) > 96
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D', $data['command_id']) !== 1
            || !is_array($data['changes'] ?? null) || $data['changes'] === [] || array_is_list($data['changes'])) {
            throw new InvalidArgumentException('Некорректная автономная команда');
        }
        $expected = $data[$version] ?? null;
        if ($module === 'tasks' ? (!is_int($expected) || $expected < 1 || $expected > 9007199254740991)
            : (!is_string($expected) || preg_match('/^[a-f0-9]{64}$/D', $expected) !== 1)) {
            throw new InvalidArgumentException('Некорректная исходная версия');
        }
        return $data;
    }

    /** Единый ответ без кэширования и без выдачи внутренних исключений. */
    public static function respond(callable $operation): void
    {
        header('Cache-Control: no-store, private');
        header('Content-Type: application/json; charset=utf-8');
        try {
            $result = $operation();
            http_response_code(($result['success'] ?? false) ? 200 : 409);
        } catch (DomainException $error) {
            $status = in_array($error->getCode(), [401, 403, 404], true) ? $error->getCode() : 403;
            http_response_code($status);
            $result = ['success' => false, 'code' => $status === 401 ? 'authentication_required' : 'offline_unavailable'];
        } catch (InvalidArgumentException $error) {
            http_response_code(422);
            $result = ['success' => false, 'code' => 'invalid_command', 'message' => $error->getMessage()];
        } catch (\Throwable $error) {
            error_log('Offline operation failed: ' . get_class($error));
            http_response_code(500);
            $result = ['success' => false, 'code' => 'temporary_failure'];
        }
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
