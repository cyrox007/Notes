<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Notifications\DatabaseNotificationStore;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationService;
use Core\DatabaseManager;
use Core\ORM;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Общие доски задач отделены от существующих личных задач.
 * Сервис отвечает за совместную работу, доступ к доскам и назначения,
 * а схема БД принадлежит только штатным миграциям.
 */
final class TaskBoardService
{
    private const STATUSES = ['pending', 'studying', 'in_progress', 'review', 'completed'];
    private const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    public function __construct(
        private ?DatabaseManager $db = null,
        private ?RolePolicyService $policies = null
    ) {
        $this->db ??= DatabaseManager::getInstance();
        $this->policies ??= new RolePolicyService($this->db);
    }

    /**
     * Сохранено как совместимый вызов для существующего кода.
     * Таблицы создаёт миграция 20260915_shared_task_boards.sql до запуска приложения.
     */
    public function ensureSchema(): void
    {
    }

    public const BOARD_PAGE_SIZE = 50;
    public const TASK_PAGE_SIZE = 30;
    public const PEOPLE_PAGE_SIZE = 50;

    /** @return list<array<string,mixed>> */
    public function listBoards(int $userId, ?int $page = null): array
    {
        $this->ensureSchema();
        $this->assertActiveUser($userId);
        $pagination = '';
        if ($page !== null) {
            $offset = (max(1, min($page, intdiv(PHP_INT_MAX, self::BOARD_PAGE_SIZE))) - 1) * self::BOARD_PAGE_SIZE;
            $pagination = ' LIMIT ' . (self::BOARD_PAGE_SIZE + 1) . ' OFFSET ' . $offset;
        }

        return $this->db->fetchAll(
            "SELECT DISTINCT
                b.id,b.uid,b.owner_user_id,b.name,b.audience,b.created_at,b.updated_at,
                owner.username AS owner_username,
                CASE
                    WHEN b.owner_user_id = :user_id_owner THEN 'owner'
                    WHEN bm.role IS NOT NULL THEN bm.role
                    WHEN b.audience = 'all_active' THEN 'member'
                    ELSE NULL
                END AS access_role,
                CASE
                    WHEN b.audience = 'all_active' THEN (
                        SELECT COUNT(*) FROM users au WHERE au.is_active = 1 AND au.account_status = 'active'
                    )
                    ELSE (
                        SELECT COUNT(*) FROM task_board_members m WHERE m.board_id = b.id
                    )
                END AS member_count,
                (SELECT COUNT(*) FROM task_board_items i WHERE i.board_id = b.id AND i.is_deleted = 0) AS task_count
             FROM task_boards b
             INNER JOIN users owner ON owner.id = b.owner_user_id
             LEFT JOIN task_board_members bm ON bm.board_id = b.id AND bm.user_id = :user_id_member
             WHERE b.is_archived = 0
               AND (b.owner_user_id = :user_id_filter OR bm.user_id IS NOT NULL OR b.audience = 'all_active')
             ORDER BY b.updated_at DESC,b.id DESC" . $pagination,
            [
                ':user_id_owner' => $userId,
                ':user_id_member' => $userId,
                ':user_id_filter' => $userId,
            ]
        );
    }

    /** @return array<string,mixed> */
    public function boardForUser(int $userId, string $boardUid, bool $sharedAudienceOnly = false): array
    {
        $this->ensureSchema();
        $this->assertActiveUser($userId);
        $boardUid = trim($boardUid);
        if ($boardUid === '') {
            throw new InvalidArgumentException('Доска не указана');
        }

        $row = $this->db->fetchOne(
            "SELECT
                b.id,b.uid,b.owner_user_id,b.name,b.audience,b.created_at,b.updated_at,
                owner.username AS owner_username,
                CASE
                    WHEN b.owner_user_id = :user_id_owner THEN 'owner'
                    WHEN bm.role IS NOT NULL THEN bm.role
                    WHEN b.audience = 'all_active' THEN 'member'
                    ELSE NULL
                END AS access_role
             FROM task_boards b
             INNER JOIN users owner ON owner.id = b.owner_user_id
             LEFT JOIN task_board_members bm ON bm.board_id = b.id AND bm.user_id = :user_id_member
             WHERE b.uid = :uid
               AND b.is_archived = 0
               AND (b.owner_user_id = :user_id_filter OR bm.user_id IS NOT NULL OR b.audience = 'all_active')
             LIMIT 1",
            [
                ':user_id_owner' => $userId,
                ':user_id_member' => $userId,
                ':user_id_filter' => $userId,
                ':uid' => $boardUid,
            ]
        );
        if (!$row || empty($row['access_role'])) {
            throw new DomainException('Доска не найдена или недоступна', 404);
        }

        if ($sharedAudienceOnly && ORM::fromTable($this->db, 'task_boards', 'b', 'b.id')
            ->where('b.id', '=', (int) $row['id'])
            ->whereGroup(self::sharedAudience(...))
            ->firstRow() === null) {
            throw new DomainException('Общая доска не найдена или недоступна', 404);
        }

        $row['can_write'] = in_array((string) $row['access_role'], ['owner', 'manager', 'member'], true);
        $row['can_manage'] = in_array((string) $row['access_role'], ['owner', 'manager'], true);
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function activeUsers(?int $page = null, ?int $excludeId = null): array
    {
        $this->ensureSchema();
        $exclude = $excludeId === null ? '' : ' AND id <> :excluded';
        $pagination = $page === null ? '' : ' LIMIT ' . (self::PEOPLE_PAGE_SIZE + 1)
            . ' OFFSET ' . ((ListQuery::pageNumber($page, self::PEOPLE_PAGE_SIZE) - 1) * self::PEOPLE_PAGE_SIZE);
        return $this->db->fetchAll(
            "SELECT id,uid,username,firstname,lastname
             FROM users
             WHERE is_active = 1 AND account_status = 'active'" . $exclude .
             " ORDER BY firstname ASC,lastname ASC,username ASC,id ASC" . $pagination,
            $excludeId === null ? [] : [':excluded' => $excludeId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function members(int $userId, string $boardUid, ?int $page = null): array
    {
        $board = $this->boardForUser($userId, $boardUid);
        if ((string) $board['audience'] === 'all_active') {
            $users = $this->activeUsers($page);
            foreach ($users as &$user) {
                $user['board_role'] = (int) $user['id'] === (int) $board['owner_user_id'] ? 'owner' : 'member';
            }
            unset($user);
            return $users;
        }

        $pagination = $page === null ? '' : ' LIMIT ' . (self::PEOPLE_PAGE_SIZE + 1)
            . ' OFFSET ' . ((ListQuery::pageNumber($page, self::PEOPLE_PAGE_SIZE) - 1) * self::PEOPLE_PAGE_SIZE);
        return $this->db->fetchAll(
            "SELECT u.id,u.uid,u.username,u.firstname,u.lastname,
                    CASE WHEN u.id = :owner_id THEN 'owner' ELSE bm.role END AS board_role
             FROM task_board_members bm
             INNER JOIN users u ON u.id = bm.user_id
             WHERE bm.board_id = :board_id
               AND u.is_active = 1
               AND u.account_status = 'active'
             ORDER BY (u.id = :owner_id_order) DESC,u.firstname,u.lastname,u.username,u.id" . $pagination,
            [
                ':owner_id' => (int) $board['owner_user_id'],
                ':board_id' => (int) $board['id'],
                ':owner_id_order' => (int) $board['owner_user_id'],
            ]
        );
    }

    /** Кандидаты состава: действующий участник отмечен до применения LIMIT. */
    public function memberCandidates(int $userId, string $boardUid, int $page = 1): array
    {
        $board = $this->boardForUser($userId, $boardUid);
        if (!$board['can_manage'] || $board['audience'] !== 'members') {
            throw new DomainException('Управление составом недоступно', 403);
        }
        $offset = (ListQuery::pageNumber($page, self::PEOPLE_PAGE_SIZE) - 1) * self::PEOPLE_PAGE_SIZE;
        return $this->db->fetchAll(
            "SELECT u.id,u.uid,u.username,u.firstname,u.lastname,bm.role AS board_role
             FROM users u LEFT JOIN task_board_members bm ON bm.user_id=u.id AND bm.board_id=:board
             WHERE u.is_active=1 AND u.account_status='active' AND u.id<>:owner
             ORDER BY u.firstname,u.lastname,u.username,u.id LIMIT " . (self::PEOPLE_PAGE_SIZE + 1) . ' OFFSET ' . $offset,
            [':board'=>(int) $board['id'], ':owner'=>(int) $board['owner_user_id']]
        );
    }

    public function createBoard(int $userId, string $name, string $audience, array $memberIds): string
    {
        $this->ensureSchema();
        $this->assertActiveUser($userId);
        $name = $this->name($name);
        $audience = in_array($audience, ['members', 'all_active'], true) ? $audience : 'members';

        if (!(bool) $this->policies->effectiveValue($userId, 'tasks', 'can_create_shared_boards')) {
            throw new DomainException('Создание общих досок отключено для вашей роли', 403);
        }

        $ownedLimit = (int) $this->policies->effectiveValue($userId, 'tasks', 'max_owned_boards');
        if ($ownedLimit > 0) {
            $owned = (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM task_boards WHERE owner_user_id = :user_id AND is_archived = 0',
                [':user_id' => $userId]
            );
            if ($owned >= $ownedLimit) {
                throw new DomainException('Достигнут лимит собственных общих досок', 403);
            }
        }

        $members = $audience === 'members' ? $this->normalizeMemberIds($memberIds, $userId) : [];
        $maxMembers = (int) $this->policies->effectiveValue($userId, 'tasks', 'max_board_members');
        $effectiveMemberCount = $audience === 'all_active'
            ? (int) $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE is_active = 1 AND account_status = 'active'")
            : count($members) + 1;
        if ($maxMembers > 0 && $effectiveMemberCount > $maxMembers) {
            throw new DomainException('Количество участников превышает лимит роли', 403);
        }

        $uid = bin2hex(random_bytes(16));
        $now = date('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            $this->db->execute(
                'INSERT INTO task_boards (uid,owner_user_id,name,audience,is_archived,created_at,updated_at)
                 VALUES (:uid,:owner_user_id,:name,:audience,0,:created_at,:updated_at)',
                [
                    ':uid' => $uid,
                    ':owner_user_id' => $userId,
                    ':name' => $name,
                    ':audience' => $audience,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );
            $boardId = (int) $this->db->lastInsertId();
            $this->db->execute(
                'INSERT INTO task_board_members (board_id,user_id,role,joined_at)
                 VALUES (:board_id,:user_id,"manager",:joined_at)',
                [':board_id' => $boardId, ':user_id' => $userId, ':joined_at' => $now]
            );
            foreach ($members as $memberId) {
                $this->db->execute(
                    'INSERT INTO task_board_members (board_id,user_id,role,joined_at)
                     VALUES (:board_id,:user_id,"member",:joined_at)',
                    [':board_id' => $boardId, ':user_id' => $memberId, ':joined_at' => $now]
                );
            }
            $this->db->endTransaction(true);
        } catch (Throwable $e) {
            $this->db->endTransaction(false);
            throw $e;
        }

        return $uid;
    }

    public function replaceMembers(int $userId, string $boardUid, array $memberIds, ?array $visibleIds = null): void
    {
        $this->db->beginTransaction();
        try {
            // Тот же порядок блокировок, что у версионного управления участниками.
            $lock = $this->db->prepare(
                'SELECT id FROM task_boards WHERE uid=:uid AND is_archived=0 FOR UPDATE'
            );
            $lock->execute([':uid' => trim($boardUid)]);
            if (!$lock->fetchColumn()) {
                throw new DomainException('Доска не найдена или недоступна', 404);
            }
            $board = $this->boardForUser($userId, $boardUid);
            if (!(bool) $board['can_manage']) {
                throw new DomainException('Недостаточно прав для управления участниками', 403);
            }
            if ((string) $board['audience'] !== 'members') {
                throw new InvalidArgumentException('Для доски «Все пользователи» состав определяется автоматически');
            }

            $boardId = (int) $board['id'];
            $ownerId = (int) $board['owner_user_id'];
            $members = $this->normalizeMemberIds($memberIds, $ownerId);
            $desired = array_fill_keys($members, true);
            // Веб-форма изменяет только показанные строки. Старый полный
            // контракт остаётся для существующих вызовов без visibleIds.
            $visible = $visibleIds === null ? null : array_fill_keys($this->normalizeIds($visibleIds), true);
            if ($visible !== null && array_diff_key($desired, $visible)) {
                throw new InvalidArgumentException('Выбран участник вне загруженного списка');
            }
            $existing = [];
            $rows = $this->db->fetchAll(
                'SELECT user_id,role FROM task_board_members WHERE board_id=:board_id FOR UPDATE',
                [':board_id' => $boardId]
            );
            foreach ($rows as $row) {
                $id = (int) $row['user_id'];
                if ($id === $ownerId) continue;
                $existing[$id] = (string) $row['role'];
                if ($visible !== null && !isset($visible[$id])) {
                    $desired[$id] = true;
                }
                // Руководитель не может исключить другого руководителя или себя.
                if ($board['access_role'] !== 'owner' && $row['role'] === 'manager') {
                    $desired[$id] = true;
                }
            }

            $maxMembers = (int) $this->policies->effectiveValue($userId, 'tasks', 'max_board_members');
            if ($maxMembers > 0 && count($desired) + 1 > $maxMembers) {
                throw new DomainException('Количество участников превышает лимит роли', 403);
            }
            foreach (array_diff_key($existing, $desired) as $id => $role) {
                $this->db->execute(
                    'DELETE FROM task_board_members WHERE board_id=:board_id AND user_id=:user_id',
                    [':board_id' => $boardId, ':user_id' => $id]
                );
            }
            foreach (array_diff_key($desired, $existing) as $id => $unused) {
                $this->db->execute(
                    'INSERT INTO task_board_members (board_id,user_id,role,joined_at)
                     VALUES (:board_id,:user_id,:role,:joined_at)',
                    [':board_id' => $boardId, ':user_id' => $id,
                     ':role' => 'member', ':joined_at' => date('Y-m-d H:i:s')]
                );
            }
            if (array_diff_key($existing, $desired) || array_diff_key($desired, $existing)) {
                $this->touchBoard($boardId);
            }
            $this->db->endTransaction(true);
        } catch (Throwable $e) {
            $this->db->endTransaction(false);
            throw $e;
        }
    }

    /** @return list<array<string,mixed>> */
    public function listTasks(int $userId, string $boardUid, ?string $taskUid = null): array
    {
        $board = $this->boardForUser($userId, $boardUid);
        return $this->attachTaskAssignees($this->taskRows((int) $board['id'], null, 1, $taskUid));
    }

    /** Курсор внешнего API не зависит от сортировки колонок и не раскрывает внутренние поля задач. */
    public function apiTaskPage(int $userId, string $boardUid, int $limit, int $afterId): array
    {
        if ($limit < 1 || $limit > 100 || $afterId < 0) {
            throw new InvalidArgumentException('Некорректные параметры списка');
        }

        $board = $this->boardForUser($userId, $boardUid);
        $rows = ORM::fromTable($this->db, 'task_board_items', 'i',
            'i.id', 'i.uid', 'i.title', 'i.description', 'i.status', 'i.priority', 'i.due_date', 'i.completed_at',
            'i.accepted_by_user_id', 'i.accepted_at', 'i.archived_at', 'i.version', 'i.updated_at')
            ->where('i.board_id', '=', (int) $board['id'])
            ->where('i.is_deleted', '=', 0)
            ->where('i.id', '>', $afterId)
            ->orderBy('i.id', 'ASC')
            ->limit($limit + 1)
            ->rows();

        $hasMore = count($rows) > $limit;
        if ($hasMore) array_pop($rows);
        $cursor = $hasMore ? (int) $rows[array_key_last($rows)]['id'] : null;
        foreach ($rows as &$row) {
            unset($row['id']);
            $row['version'] = (int) $row['version'];
        }
        unset($row);

        return ['board_uid' => (string) $board['uid'], 'access_role' => (string) $board['access_role'],
            'items' => $rows, 'has_more' => $hasMore, 'next_after_id' => $cursor, 'limit' => $limit];
    }

    /** Независимая страница для каждой колонки, включая архив; итоги по всей доске. */
    public function listTaskPages(int $userId, string $boardUid, array $pages): array
    {
        $board = $this->boardForUser($userId, $boardUid);
        $boardId = (int) $board['id'];
        $rows = [];
        $hasMore = [];
        foreach ([...self::STATUSES, 'archive'] as $column) {
            $page = ListQuery::pageNumber($pages[$column] ?? 1, self::TASK_PAGE_SIZE);
            $part = $this->taskRows($boardId, $column, $page);
            $hasMore[$column] = count($part) > self::TASK_PAGE_SIZE;
            if ($hasMore[$column]) array_pop($part);
            array_push($rows, ...$part);
        }
        $counts = array_fill_keys([...self::STATUSES, 'archive'], 0);
        foreach ($this->db->fetchAll(
            "SELECT CASE WHEN archived_at IS NULL THEN status ELSE 'archive' END AS column_code, COUNT(*) AS total
             FROM task_board_items WHERE board_id=:board AND is_deleted=0 GROUP BY column_code",
            [':board'=>$boardId]
        ) as $count) {
            $counts[$count['column_code']] = (int) $count['total'];
        }
        return ['items'=>$this->attachTaskAssignees($rows), 'has_more'=>$hasMore, 'counts'=>$counts];
    }

    private function taskRows(int $boardId, ?string $column, int $page, ?string $taskUid = null): array
    {
        $filter = '';
        $pagination = '';
        $params = [':board_id'=>$boardId];
        if ($taskUid !== null) {
            $filter = ' AND i.uid = :focused_uid';
            $params[':focused_uid'] = $taskUid;
            $pagination = ' LIMIT 1';
        } elseif ($column !== null) {
            if ($column === 'archive') {
                $filter = ' AND i.archived_at IS NOT NULL';
            } else {
                $filter = ' AND i.archived_at IS NULL AND i.status=:column';
                $params[':column'] = $this->status($column);
            }
            $pagination = ' LIMIT ' . (self::TASK_PAGE_SIZE + 1)
                . ' OFFSET ' . ((ListQuery::pageNumber($page, self::TASK_PAGE_SIZE) - 1) * self::TASK_PAGE_SIZE);
        }
        return $this->db->fetchAll(
            "SELECT i.*,creator.username AS creator_username
             FROM task_board_items i
             INNER JOIN users creator ON creator.id = i.creator_user_id
             WHERE i.board_id = :board_id AND i.is_deleted = 0" . $filter .
            " ORDER BY FIELD(i.status,'pending','studying','in_progress','review','completed'),i.updated_at DESC,i.id DESC" . $pagination,
            $params
        );
    }

    private function attachTaskAssignees(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_values(array_map(static fn(array $row): int => (int) $row['id'], $rows));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $assignees = $this->db->prepare(
            "SELECT a.task_id,u.id,u.uid,u.username,u.firstname,u.lastname
             FROM task_board_assignees a
             INNER JOIN users u ON u.id = a.user_id
             WHERE a.task_id IN ({$placeholders})
             ORDER BY u.firstname,u.lastname,u.username"
        );
        $assignees->execute($ids);
        $byTask = [];
        while ($row = $assignees->fetch(\PDO::FETCH_ASSOC)) {
            $byTask[(int) $row['task_id']][] = $row;
        }
        foreach ($rows as &$row) {
            $row['assignees'] = $byTask[(int) $row['id']] ?? [];
        }
        unset($row);
        return $rows;
    }

    public function createTask(
        int $userId,
        string $boardUid,
        string $title,
        string $description,
        string $status,
        string $priority,
        ?string $dueDate,
        array $assigneeIds
    ): string {
        $board = $this->boardForUser($userId, $boardUid);
        $this->requireWrite($board);
        $title = $this->title($title);
        $description = $this->description($description);
        $status = $this->status($status);
        $priority = $this->priority($priority);
        $dueDate = $this->dateTimeOrNull($dueDate);
        $assigneeIds = $this->validatedAssignees($userId, $board, $assigneeIds);

        $uid = bin2hex(random_bytes(16));
        $now = date('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            $this->db->execute(
                'INSERT INTO task_board_items (
                    uid,board_id,creator_user_id,title,description,status,priority,due_date,completed_at,
                    is_deleted,deleted_at,created_at,updated_at
                 ) VALUES (
                    :uid,:board_id,:creator_user_id,:title,:description,:status,:priority,:due_date,:completed_at,
                    0,NULL,:created_at,:updated_at
                 )',
                [
                    ':uid' => $uid,
                    ':board_id' => (int) $board['id'],
                    ':creator_user_id' => $userId,
                    ':title' => $title,
                    ':description' => $description,
                    ':status' => $status,
                    ':priority' => $priority,
                    ':due_date' => $dueDate,
                    ':completed_at' => $status === 'completed' ? $now : null,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]
            );
            $taskId = (int) $this->db->lastInsertId();
            self::replaceTaskAssigneesById($this->db, $taskId, $uid, $boardUid, 1, $assigneeIds);
            $this->touchBoard((int) $board['id']);
            $this->db->endTransaction(true);
        } catch (Throwable $e) {
            $this->db->endTransaction(false);
            throw $e;
        }
        return $uid;
    }

    /** @param array<string,mixed> $changes */
    public function updateTask(int $userId, string $taskUid, array $changes): array
    {
        $this->ensureSchema();
        $task = $this->taskForUser($userId, $taskUid);
        $board = $this->boardForUser($userId, (string) $task['board_uid']);
        $this->requireWrite($board);

        $set = [];
        $params = [':id' => (int) $task['id']];
        if (array_key_exists('archived', $changes)) {
            if (!in_array((string) $changes['archived'], ['0', '1'], true)) throw new InvalidArgumentException('Некорректное действие архива');
            $set['archived_at'] = (string) $changes['archived'] === '1' ? ($task['archived_at'] ?? date('Y-m-d H:i:s')) : null;
        }
        if (!empty($task['archived_at']) && array_key_exists('status', $changes)) throw new InvalidArgumentException('Сначала восстановите задачу из архива');
        if (array_key_exists('title', $changes)) {
            $set['title'] = $this->title((string) $changes['title']);
        }
        if (array_key_exists('description', $changes)) {
            $set['description'] = $this->description((string) $changes['description']);
        }
        if (array_key_exists('status', $changes)) {
            $set['status'] = $this->status((string) $changes['status']);
            $set['completed_at'] = $set['status'] === 'completed' ? date('Y-m-d H:i:s') : null;
        }
        if (array_key_exists('priority', $changes)) {
            $set['priority'] = $this->priority((string) $changes['priority']);
        }
        if (array_key_exists('due_date', $changes)) {
            $set['due_date'] = $this->dateTimeOrNull($changes['due_date'] === null ? null : (string) $changes['due_date']);
        }

        $assigneeIds = null;
        if (array_key_exists('assignee_ids', $changes)) {
            $assigneeIds = $this->validatedAssignees(
                $userId,
                $board,
                is_array($changes['assignee_ids']) ? $changes['assignee_ids'] : []
            );
        }

        if ($set === [] && $assigneeIds === null) {
            return $task;
        }

        $this->db->beginTransaction();
        try {
            if ($set !== []) {
                $set['updated_at'] = date('Y-m-d H:i:s');
                $sqlSet = [];
                foreach ($set as $column => $value) {
                    $key = ':' . $column;
                    $sqlSet[] = $column . ' = ' . $key;
                    $params[$key] = $value;
                }
                $this->db->execute(
                    'UPDATE task_board_items SET ' . implode(', ', $sqlSet) . ' WHERE id = :id AND is_deleted = 0',
                    $params
                );
            }
            if ($assigneeIds !== null) {
                // Совместимый старый вызов тоже сериализует назначения и обновляет версию.
                $version = $this->db->fetchValue(
                    'SELECT version FROM task_board_items WHERE id=:id AND is_deleted=0 FOR UPDATE',
                    [':id' => (int) $task['id']]
                );
                if ($version === null) {
                    throw new DomainException('Задача недоступна', 404);
                }
                $this->db->execute('UPDATE task_board_items SET version=version+1 WHERE id=:id',
                    [':id' => (int) $task['id']]);
                self::replaceTaskAssigneesById($this->db, (int) $task['id'], $taskUid,
                    (string) $task['board_uid'], (int) $version + 1, $assigneeIds);
            }
            $this->touchBoard((int) $board['id']);
            $this->db->endTransaction(true);
        } catch (Throwable $e) {
            $this->db->endTransaction(false);
            throw $e;
        }

        return $this->taskForUser($userId, $taskUid);
    }

    public function deleteTask(int $userId, string $taskUid): void
    {
        $task = $this->taskForUser($userId, $taskUid);
        $board = $this->boardForUser($userId, (string) $task['board_uid']);
        $this->requireWrite($board);
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE task_board_items SET is_deleted = 1,deleted_at = :now,updated_at = :now WHERE id = :id AND is_deleted = 0',
            [':now' => $now, ':id' => (int) $task['id']]
        );
        $this->touchBoard((int) $board['id']);
    }

    /** @return array<string,mixed> */
    public function policySnapshot(int $userId): array
    {
        return [
            'can_create_shared_boards' => (bool) $this->policies->effectiveValue($userId, 'tasks', 'can_create_shared_boards'),
            'can_assign_tasks' => (bool) $this->policies->effectiveValue($userId, 'tasks', 'can_assign_tasks'),
            'max_owned_boards' => (int) $this->policies->effectiveValue($userId, 'tasks', 'max_owned_boards'),
            'max_board_members' => (int) $this->policies->effectiveValue($userId, 'tasks', 'max_board_members'),
        ];
    }

    /** @return array<string,mixed> */
    public function taskForUser(int $userId, string $taskUid, bool $sharedAudienceOnly = false): array
    {
        $this->ensureSchema();
        $query = ORM::fromTable($this->db, 'task_board_items', 'i', 'i.*', 'b.uid AS board_uid')
            ->joinTable('task_boards', 'b', 'b.id', 'i.board_id')
            ->where('i.uid', '=', trim($taskUid))
            ->where('i.is_deleted', '=', 0)
            ->where('b.is_archived', '=', 0)
            ->whereExists('users', 'me', static fn (ORM $actor) => $actor
                ->where('me.id', '=', $userId)
                ->where('me.is_active', '=', 1)
                ->where('me.account_status', '=', 'active'))
            ->whereGroup(static fn (ORM $access) => $access
                ->where('b.owner_user_id', '=', $userId)
                ->whereExists('task_board_members', 'bm', static fn (ORM $member) => $member
                    ->whereColumn('bm.board_id', '=', 'b.id')
                    ->where('bm.user_id', '=', $userId), or: true)
                ->whereOR('b.audience', '=', 'all_active'));

        if ($sharedAudienceOnly) {
            // Отдельное ограничение Workspace: доска не должна остаться только у владельца.
            $query->whereGroup(self::sharedAudience(...));
        }

        $row = $query->firstRow();
        if (!$row) {
            throw new DomainException('Задача общей доски не найдена или недоступна', 404);
        }
        return $row;
    }

    /** Предметное правило общего источника для задачи и самой доски. */
    private static function sharedAudience(ORM $audience): ORM
    {
        return $audience
            ->where('b.audience', '=', 'all_active')
            ->whereGroup(static fn (ORM $members) => $members
                ->where('b.audience', '=', 'members')
                ->whereExists('task_board_members', 'shared_member', static fn (ORM $shared) => $shared
                    ->joinTable('users', 'participant', 'participant.id', 'shared_member.user_id')
                    ->whereColumn('shared_member.board_id', '=', 'b.id')
                    ->whereColumn('shared_member.user_id', '<>', 'b.owner_user_id')
                    ->where('participant.is_active', '=', 1)
                    ->where('participant.account_status', '=', 'active')), or: true);
    }

    public function automationSharedTasks(int $actor, string $query, int $offset): array
    {
        (new \App\Services\PermissionService($this->db))->requirePermission($actor,'tasks.use');
        $rows = ORM::fromTable($this->db,'task_board_items','i','i.uid','i.title','b.name AS board_name')
            ->joinTable('task_boards','b','b.id','i.board_id')->where('b.owner_user_id','=',$actor)
            ->where('b.is_archived','=',0)->where('i.is_deleted','=',0)->where('i.archived_at','IS',null);
        if ($query !== '') $rows->whereContainsLiteral('i.title',$query);
        return $rows->orderBy('i.id','DESC')->offset($offset)->limit(51)->rows();
    }

    public function automationRecipients(int $actor, string $task, string $query, int $offset): array
    {
        $permissions = new \App\Services\PermissionService($this->db);
        $permissions->requirePermission($actor,'tasks.use');
        $source = ORM::fromTable($this->db,'task_board_items','i','b.id')
            ->joinTable('task_boards','b','b.id','i.board_id')->where('i.uid','=',$task)
            ->where('b.owner_user_id','=',$actor)->where('b.is_archived','=',0)
            ->where('i.is_deleted','=',0)->where('i.archived_at','IS',null)->firstRow();
        if ($source === null) throw new DomainException('Общая задача недоступна',404);
        $rows = ORM::fromTable($this->db,'task_board_members','m','u.id','u.username AS title')
            ->joinTable('users','u','u.id','m.user_id')->where('m.board_id','=',(int)$source['id'])
            ->where('u.id','<>',$actor)->where('u.is_active','=',1)->where('u.account_status','=','active');
        if ($query !== '') $rows->whereContainsLiteral('u.username',$query);
        return array_map(static fn (array $row): ?array => $permissions->hasPermission((int)$row['id'],'tasks.use')
            ? $row : null,$rows->orderBy('u.id')->offset($offset)->limit(51)->rows());
    }

    /** Правило настраивает владелец, адресат — другой явный участник доски. */
    public function automationNotificationTarget(int $actor, string $uid, int $recipient, bool $lock = true): array
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Проверка участника требует транзакции или снимка');
        }
        if ($recipient === $actor) {
            throw new DomainException('Укажите другого участника доски', 404);
        }
        $permissions = new \App\Services\PermissionService($this->db);
        $permissions->requirePermission($actor, 'tasks.use');
        $task = $this->db->fetchOne(
            "SELECT i.status,b.uid AS board_uid FROM task_board_items i
             JOIN task_boards b ON b.id=i.board_id
             JOIN task_board_members m ON m.board_id=b.id AND m.user_id=:recipient
             JOIN users u ON u.id=m.user_id AND u.is_active=1 AND u.account_status='active'
             WHERE i.uid=:uid AND b.owner_user_id=:owner AND b.is_archived=0
               AND i.is_deleted=0 AND i.archived_at IS NULL LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            [':recipient' => $recipient, ':uid' => $uid, ':owner' => $actor]
        );
        if ($task === null || !$permissions->hasPermission($recipient, 'tasks.use')) {
            throw new DomainException('Общая задача или участник недоступны', 404);
        }
        return $task;
    }

    public function notifyAutomationMember(int $actor, string $uid, int $recipient, string $commandId): ?string
    {
        try {
            $task = $this->automationNotificationTarget($actor, $uid, $recipient);
        } catch (DomainException $error) {
            if (in_array($error->getCode(), [401, 403, 404], true)) return 'target_unavailable';
            throw $error;
        }
        if ($task['status'] !== 'completed') return 'target_unavailable';

        // Не помещаем название и описание задачи в сохраняемое уведомление.
        // Открытие цели проходит обычную проверку доступа к доске.
        $event = new NotificationEvent(
            'tasks.board_completion_notice', 1, 'tasks.board_completion_notice:' . $commandId,
            'tasks', 'tasks.automation', NotificationEvent::IMPORTANCE_NORMAL,
            'Общая задача завершена', 'Откройте задачу, чтобы ознакомиться с результатом.', [$recipient],
            ['task_uid' => $uid, 'board_uid' => $task['board_uid']],
            '/tasks/boards?board=' . rawurlencode($task['board_uid']) . '&task=' . rawurlencode($uid)
        );
        (new NotificationService(new DatabaseNotificationStore($this->db)))->publish($event);
        return null;
    }

    /** @param array<string,mixed> $task already authorized by taskForUser() */
    public function sharedTaskRoleSnapshot(int $actorId, array $task): array
    {
        $board = $this->boardForUser($actorId, (string) $task['board_uid']);
        $projected = $this->attachTaskAssignees([$task])[0];
        return [
            'creator_id' => (int) $task['creator_user_id'],
            'assignee_ids' => array_map(static fn (array $user): int => (int) $user['id'], $projected['assignees']),
            'can_edit' => $board['can_write'] && empty($task['archived_at']),
        ];
    }

    /** @param array<string,mixed> $board */
    private function requireWrite(array $board): void
    {
        if (!(bool) ($board['can_write'] ?? false)) {
            throw new DomainException('Доска доступна только для просмотра', 403);
        }
    }

    /** @param array<string,mixed> $board @return list<int> */
    private function validatedAssignees(int $actorId, array $board, array $assigneeIds): array
    {
        $ids = $this->normalizeIds($assigneeIds);
        if ($ids === []) {
            return [];
        }
        if (!(bool) $this->policies->effectiveValue($actorId, 'tasks', 'can_assign_tasks')) {
            throw new DomainException('Назначение задач участникам отключено для вашей роли', 403);
        }

        $allowed = [];
        if ((string) $board['audience'] === 'all_active') {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->prepare(
                "SELECT id FROM users WHERE id IN ({$placeholders}) AND is_active = 1 AND account_status = 'active'"
            );
            $stmt->execute($ids);
            $allowed = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        } else {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->prepare(
                "SELECT bm.user_id
                 FROM task_board_members bm
                 INNER JOIN users u ON u.id = bm.user_id AND u.is_active = 1 AND u.account_status = 'active'
                 WHERE bm.board_id = ? AND bm.user_id IN ({$placeholders})"
            );
            $stmt->execute([(int) $board['id'], ...$ids]);
            $allowed = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        }
        sort($allowed);
        $expected = $ids;
        sort($expected);
        if ($allowed !== $expected) {
            throw new InvalidArgumentException('Назначать задачу можно только доступным участникам доски');
        }
        return $ids;
    }

    /** @return list<int> */
    private function normalizeMemberIds(array $memberIds, int $ownerId): array
    {
        $ids = array_values(array_filter($this->normalizeIds($memberIds), static fn(int $id): bool => $id !== $ownerId));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT id FROM users WHERE id IN ({$placeholders}) AND is_active = 1 AND account_status = 'active'"
        );
        $stmt->execute($ids);
        $valid = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        sort($valid);
        sort($ids);
        if ($valid !== $ids) {
            throw new InvalidArgumentException('В состав доски можно добавить только активных пользователей');
        }
        return $ids;
    }

    /** @return list<int> */
    private function normalizeIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id !== false && (int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        return array_keys($ids);
    }

    /** @param list<int> $assigneeIds */
    /**
     * Сохраняет только разницу назначений и публикует событие в транзакции задачи.
     * Вызывающий код уже проверил права и создал либо заблокировал элемент доски.
     * @param list<int> $assigneeIds
     */
    public static function replaceTaskAssigneesById(
        DatabaseManager $db, int $taskId, string $taskUid, string $boardUid,
        int $version, array $assigneeIds
    ): void {
        if (!$db->inTransaction()) {
            throw new \LogicException('Назначение требует транзакции задачи');
        }
        $rows = $db->fetchAll('SELECT user_id FROM task_board_assignees WHERE task_id=:task FOR UPDATE',
            [':task' => $taskId]);
        $previous = array_map(static fn(array $row): int => (int) $row['user_id'], $rows);
        $added = array_values(array_diff($assigneeIds, $previous));
        foreach (array_diff($previous, $assigneeIds) as $userId) {
            $db->execute('DELETE FROM task_board_assignees WHERE task_id=:task AND user_id=:user',
                [':task' => $taskId, ':user' => $userId]);
        }
        foreach ($added as $userId) {
            $db->execute(
                'INSERT INTO task_board_assignees (task_id,user_id,assigned_at) VALUES (:task,:user,CURRENT_TIMESTAMP)',
                [':task' => $taskId, ':user' => $userId]
            );
        }
        if ($added === []) {
            return;
        }
        $root = dirname(__DIR__, 3);
        require_once $root . '/app/services/notifications/NotificationService.php';
        require_once $root . '/app/services/notifications/DatabaseNotificationStore.php';
        (new NotificationService(new DatabaseNotificationStore($db)))->publish(new NotificationEvent(
            name: 'tasks.board_assigned',
            version: 1,
            idempotencyKey: 'tasks:board-assigned:' . $taskUid . ':' . $version,
            source: 'tasks',
            category: 'tasks.reminders',
            importance: NotificationEvent::IMPORTANCE_NORMAL,
            title: 'Вам назначена командная задача',
            body: 'Откройте задачу, чтобы ознакомиться с ней и при необходимости принять в работу.',
            recipientUserIds: $added,
            payload: ['task_uid' => $taskUid, 'board_uid' => $boardUid],
            targetPath: '/tasks/boards?board=' . rawurlencode($boardUid) . '&task=' . rawurlencode($taskUid)
        ));
    }

    private function touchBoard(int $boardId): void
    {
        $this->db->execute(
            'UPDATE task_boards SET updated_at = :updated_at WHERE id = :id',
            [':updated_at' => date('Y-m-d H:i:s'), ':id' => $boardId]
        );
    }

    private function assertActiveUser(int $userId): void
    {
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        $active = $this->db->fetchValue(
            "SELECT id FROM users WHERE id = :id AND is_active = 1 AND account_status = 'active' LIMIT 1",
            [':id' => $userId]
        );
        if (!$active) {
            throw new DomainException('Пользователь недоступен', 403);
        }
    }

    private function name(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($value === '' || mb_strlen($value) > 160) {
            throw new InvalidArgumentException('Название доски должно содержать от 1 до 160 символов');
        }
        return $value;
    }

    private function title(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($value === '' || mb_strlen($value) > 255) {
            throw new InvalidArgumentException('Название задачи должно содержать от 1 до 255 символов');
        }
        return $value;
    }

    private function description(string $value): string
    {
        if (mb_strlen($value) > 10000) {
            throw new InvalidArgumentException('Описание задачи слишком длинное');
        }
        return trim($value);
    }

    private function status(string $value): string
    {
        return in_array($value, self::STATUSES, true)
            ? $value
            : throw new InvalidArgumentException('Некорректный статус задачи');
    }

    private function priority(string $value): string
    {
        return in_array($value, self::PRIORITIES, true)
            ? $value
            : throw new InvalidArgumentException('Некорректный приоритет задачи');
    }

    private function dateTimeOrNull(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $value)
            ?: \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
        if (!$date) {
            throw new InvalidArgumentException('Некорректная дата задачи');
        }
        return $date->format('Y-m-d H:i:s');
    }
}
