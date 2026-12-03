<?php

declare(strict_types=1);

namespace Modules\Tasks;

use App\Services\PermissionService;
use App\Services\TaskBoardService;
use Core\DatabaseManager;
use Core\RouteTemplate;
use Core\WorkspaceCalendarLinkTargetProvider;
use DomainException;

/** Только точные ссылки на общие задачи Tasks, отдельно от поиска личных задач Calendar. */
final class SharedTaskLinkProvider implements WorkspaceCalendarLinkTargetProvider
{
    public function __construct(private ?DatabaseManager $db = null, private readonly bool $includeWorkRoles = false, private readonly bool $boardTarget = false) {}

    public function listCalendarLinkTargets(int $userId, string $query = '', int $limit = 20): array
    {
        // Общие задачи не перечисляются: поддерживается поиск только по точному UID.
        return array_values($this->resolveCalendarLinkTargets($userId, [$query]));
    }

    public function resolveCalendarLinkTarget(int $userId, string $uid): array
    {
        $db = $this->db ??= DatabaseManager::getInstance();
        (new PermissionService($db))->requirePermission($userId, 'tasks.use');
        if (preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1) {
            throw new DomainException('Общая задача не найдена или недоступна', 404);
        }

        $tasks = new TaskBoardService($db);
        if ($this->boardTarget) {
            $board = $tasks->boardForUser($userId, $uid, sharedAudienceOnly: true);
            return ['uid' => $uid, 'title' => (string) $board['name'], 'subtitle' => '',
                'href' => RouteTemplate::normalize('/tasks/boards') . '?board=' . rawurlencode($uid)];
        }
        $item = $tasks->taskForUser($userId, $uid, sharedAudienceOnly: true);
        $boardUid = (string) $item['board_uid'];
        if (preg_match('/^[a-f0-9]{32}$/D', $boardUid) !== 1) {
            throw new DomainException('Общая задача не найдена или недоступна', 404);
        }
        // Как и у остальных поставщиков, href относителен корню установки.
        // Представление добавляет BASE_PATH один раз; UID передаются только в query.
        $target = ['uid' => $uid, 'title' => (string) $item['title'], 'subtitle' => '',
            'href' => RouteTemplate::normalize('/tasks/boards') . '?'
                . http_build_query(['board' => $boardUid, 'task' => $uid], '', '&', PHP_QUERY_RFC3986)];
        if ($this->includeWorkRoles) {
            $target['work_roles'] = $tasks->sharedTaskRoleSnapshot($userId, $item);
        }
        return $target;
    }

    public function resolveCalendarLinkTargets(int $userId, array $uids): array
    {
        $result = [];
        foreach (array_unique($uids) as $uid) {
            try {
                $result[$uid] = $this->resolveCalendarLinkTarget($userId, $uid);
            } catch (DomainException $error) {
                if ($error->getCode() !== 404) throw $error;
            }
        }
        return $result;
    }
}
