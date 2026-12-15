<?php

declare(strict_types=1);

namespace App\Services;

use Core\DatabaseManager;
use Core\ModuleRuntimeLoader;
use Core\ORM;
use Core\UserActionLog;
use Core\PersonalTaskAutomationProvider;
use Core\SharedTaskAutomationProvider;
use Core\FileAutomationSourceProvider;
use Core\AutoAutomationSourceProvider;
use Core\BoardAutomationSourceProvider;
use Core\CalendarAutomationSourceProvider;
use DomainException;
use InvalidArgumentException;

/** Только управление личными правилами; ни один метод не запускает действие. */
final class AutomationRuleService
{
    private const TABLE = 'automation_rules';
    private const PAGE_SIZE = 50;
    private const MAX_ENABLED_PER_OWNER = 100;
    private const HISTORY_ACTIONS = ['automation.rule.created' => 'created', 'automation.rule.disabled' => 'disabled'];
    private const OPERATION_REASONS = [
        'rule_disabled', 'rule_unavailable', 'access_revoked', 'module_unavailable',
        'event_unavailable', 'action_unavailable', 'condition_unavailable', 'scenario_invalid',
        'source_unavailable', 'source_mismatch', 'invalid_event', 'cycle_blocked',
        'target_unavailable', 'version_conflict', 'target_quota_exceeded', 'action_rejected', 'temporary_failure', 'retry_exhausted',
    ];
    private readonly PermissionService $permissions;
    private readonly AccountStateTransaction $accounts;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ModuleRuntimeLoader $runtime,
    ) {
        $this->permissions = new PermissionService($db);
        $this->accounts = new AccountStateTransaction($db);
    }

    public function listing(int $actor, ?int $before = null): array
    {
        $this->requireActive($actor);
        $catalog = $this->catalog($actor);
        $query = $this->owned($actor)->orderBy('rule.id', 'DESC')->limit(self::PAGE_SIZE + 1);
        if ($before !== null) {
            $query->where('rule.id', '<', $before);
        }
        $rows = $query->rows();
        $hasMore = count($rows) > self::PAGE_SIZE;
        $rules = array_map(fn (array $row): array => $this->view($row, $catalog), array_slice($rows, 0, self::PAGE_SIZE));
        return [
            'catalog' => array_map('array_keys', $catalog),
            'rules' => $rules,
            'next_before' => $hasMore ? $rules[array_key_last($rules)]['id'] : null,
        ];
    }

    /** Подбор ресурсов только через активные предметные поставщики и в снимке без записи. */
    public function choices(int $actor, string $kind, string $query, int $offset, ?string $parent = null): array
    {
        $map = [
            'events'=>['calendar','calendar.reminder_due','events',CalendarAutomationSourceProvider::class,'automationEvents'],
            'tasks'=>['tasks','tasks.complete_personal','actions',PersonalTaskAutomationProvider::class,'automationTasks'],
            'shared_tasks'=>['tasks','tasks.notify_board_member','actions',SharedTaskAutomationProvider::class,'automationSharedTasks'],
            'recipients'=>['tasks','tasks.notify_board_member','actions',SharedTaskAutomationProvider::class,'automationRecipients'],
            'folders'=>['files','files.personal_uploaded','events',FileAutomationSourceProvider::class,'automationFolders'],
            'vehicles'=>['auto','auto.maintenance_due','events',AutoAutomationSourceProvider::class,'automationVehicles'],
            'boards'=>['boards','boards.task_card_color_changed','events',BoardAutomationSourceProvider::class,'automationBoards'],
            'cards'=>['boards','boards.task_card_color_changed','events',BoardAutomationSourceProvider::class,'automationCards'],
        ];
        if (!isset($map[$kind]) || $offset < 0 || $offset > 100000 || $offset % 50 !== 0
            || !mb_check_encoding($query,'UTF-8') || mb_strlen($query)>100 || preg_match('/[\x00-\x1f\x7f]/',$query)
            || (in_array($kind,['recipients','cards'],true) !== ($parent !== null))
            || ($parent !== null && preg_match('/^[a-f0-9]{32}$/D',$parent) !== 1)) {
            throw new InvalidArgumentException('Некорректные параметры подбора');
        }
        [$module,$component,$group,$interface,$method] = $map[$kind];
        $this->db->beginReadSnapshot();
        try {
            $this->requireActive($actor);
            $catalog = $this->catalog($actor);
            if (!isset($catalog[$group][$component])
                && !($kind === 'tasks' && isset($catalog['events']['tasks.personal_completed']))) {
                throw new DomainException('Компонент правила недоступен',403);
            }
            $provider = $this->runtime->capabilities()->require('workspace.'.$module,$interface);
            $rows = match ($kind) {
                'recipients' => $provider->$method($this->db,$actor,$parent,$query,$offset),
                'cards' => $provider->$method($this->db,$actor,$parent,$offset),
                default => $provider->$method($this->db,$actor,$query,$offset),
            };
            $more = count($rows)>50;
            $items = [];
            foreach (array_slice($rows,0,50) as $row) {
                if ($row === null) continue;
                if ($kind === 'cards') {
                    if (!isset($catalog['actions']['tasks.complete_personal'])) continue;
                    $tasks = $this->runtime->capabilities()->require('workspace.tasks',PersonalTaskAutomationProvider::class);
                    $task = $tasks->automationTasks($this->db,$actor,'',0,$row['task_uid'])[0] ?? null;
                    if ($task === null || !in_array($task['status'],['pending','studying','in_progress','review'],true)) continue;
                    $row += ['title'=>$task['title'],'version'=>$task['version']];
                }
                $item = ['id'=>(string)($row['uid'] ?? $row['id']),'title'=>(string)$row['title']];
                foreach (['version','status','task_uid','color','board_name'] as $field) {
                    if (isset($row[$field])) $item[$field] = $field === 'version' ? (int)$row[$field] : (string)$row[$field];
                }
                $items[] = $item;
            }
            return ['items'=>$items,'next_offset'=>$more && $offset<100000 ? $offset+50 : null];
        } finally {
            $this->db->endTransaction(false);
        }
    }

    public function check(int $actor, int $ruleId): array
    {
        $this->requireActive($actor);
        return $this->view($this->requiredRule($actor, $ruleId), $this->catalog($actor));
    }

    /** Прогноз по реальному источнику без постановки или исполнения операции. */
    public function preview(int $actor, int $ruleId, ?int $eventId = null, ?\DateTimeImmutable $now = null): array
    {
        return (new AutomationOperationQueue($this->db, $this->runtime))->preview($actor, $ruleId, $eventId, $now);
    }

    /** Личный журнал подготовки, без данных исходного уведомления и без записи. */
    public function operations(int $actor, int $ruleId, ?int $before = null): array
    {
        $this->requireActive($actor);
        $this->requiredRule($actor, $ruleId);
        $query = ORM::fromTable($this->db, 'automation_operations', 'o', 'o.id', 'o.state',
            'o.attempts', 'o.next_attempt_at', 'o.reason_code')
            ->where('o.rule_id', '=', $ruleId)->orderBy('o.id', 'DESC')->limit(self::PAGE_SIZE + 1);
        if ($before !== null) {
            $query->where('o.id', '<', $before);
        }
        $rows = $query->rows();
        $operations = array_map(static fn (array $row): array => [
            'id' => (string) $row['id'], 'state' => $row['state'], 'attempts' => (int) $row['attempts'],
            'retry_at_utc' => $row['state'] === 'retry'
                ? str_replace(' ', 'T', $row['next_attempt_at']) . 'Z' : null,
            'reason_code' => in_array($row['state'], ['retry', 'cancelled', 'failed'], true)
                ? self::publicOperationReason($row['reason_code']) : null,
        ], array_slice($rows, 0, self::PAGE_SIZE));
        return [
            'operations' => $operations,
            'next_before' => count($rows) > self::PAGE_SIZE ? $operations[array_key_last($operations)]['id'] : null,
        ];
    }

    /** Только фактически зафиксированные изменения личного правила, без содержимого аудита. */
    public function history(int $actor, int $ruleId, ?int $before = null): array
    {
        $this->requireActive($actor);
        $this->requiredRule($actor, $ruleId);
        if ($before !== null && $before < 1) {
            throw new InvalidArgumentException('Некорректный курсор истории');
        }
        // ORM пока не поддерживает точное сравнение JSON-поля; не используем LIKE по details.
        $sql = "SELECT id,action,occurred_at FROM user_action_log
            WHERE actor_id=:actor AND module_id='core' AND outcome='success'
              AND action IN ('automation.rule.created','automation.rule.disabled')
              AND JSON_TYPE(JSON_EXTRACT(details,'$.rule_id'))='INTEGER'
              AND JSON_UNQUOTE(JSON_EXTRACT(details,'$.rule_id'))=:rule_id";
        $params = [':actor' => $actor, ':rule_id' => (string) $ruleId];
        if ($before !== null) {
            $sql .= ' AND id < :before';
            $params[':before'] = $before;
        }
        $rows = $this->db->fetchAll($sql . ' ORDER BY id DESC LIMIT ' . (self::PAGE_SIZE + 1), $params);
        $items = array_map(static fn (array $row): array => [
            'id' => (string) $row['id'], 'change' => self::HISTORY_ACTIONS[$row['action']],
            'occurred_at' => $row['occurred_at'],
        ], array_slice($rows, 0, self::PAGE_SIZE));
        return ['history' => $items, 'next_before' => count($rows) > self::PAGE_SIZE
            ? $items[array_key_last($items)]['id'] : null];
    }

    private function recordHistory(int $actor, int $ruleId, string $action): void
    {
        // record, а не emit: ошибка аудита должна откатить само изменение.
        (new UserActionLog($this->db))->record($actor, $action, 'core', 'system',
            'success', null, ['rule_id' => $ruleId]);
    }

    public function create(int $actor, array $input): array
    {
        if (array_diff(array_keys($input), ['event', 'condition', 'action', 'scenario']) !== []) {
            throw new InvalidArgumentException('Правило содержит неподдерживаемые поля');
        }
        $event = self::identifier($input['event'] ?? null);
        $action = self::identifier($input['action'] ?? null);
        $condition = ($input['condition'] ?? null) === null ? null : self::identifier($input['condition']);

        $scenario = array_key_exists('scenario', $input) ? self::parseScenario($input['scenario'], $event, $condition, $action) : null;

        if (self::requiresScenario($event, $action) && $scenario === null) {
            throw new InvalidArgumentException('Требуется явно настроенный сценарий');
        }

        return $this->accounts->run([$actor], function () use ($actor, $event, $condition, $action, $scenario): array {
            $this->requireActive($actor);
            $catalog = $this->catalog($actor);
            if (self::unavailableComponent($catalog, $event, $condition, $action) !== null) {
                throw new DomainException('Один из компонентов правила недоступен', 403);
            }
            if ($scenario !== null) {
                if ($event === 'boards.task_card_color_changed') {
                    $this->runtime->capabilities()->require('workspace.boards', BoardAutomationSourceProvider::class)
                        ->assertAutomationCard($this->db, $actor, $scenario['source_board_uid'],
                            $scenario['source_object_uid'], $scenario['task_uid']);
                } elseif ($event === 'auto.maintenance_due') {
                    $this->runtime->capabilities()->require('workspace.auto', AutoAutomationSourceProvider::class)
                        ->assertMaintenanceVehicle($this->db, $actor, $scenario['source_vehicle_uid']);
                } elseif ($event === 'files.personal_uploaded') {
                    $this->runtime->capabilities()->require('workspace.files', FileAutomationSourceProvider::class)
                        ->assertUploadFolder($this->db, $actor, $scenario['source_folder_uid']);
                } elseif ($event === 'tasks.board_completed') {
                    $this->runtime->capabilities()->require('workspace.tasks', SharedTaskAutomationProvider::class)
                        ->assertBoardNotificationTarget($this->db, $actor, $scenario['source_task_uid'], $scenario['recipient_user_id']);
                } elseif ($event === 'tasks.personal_completed') {
                    $this->runtime->capabilities()->require('workspace.tasks', PersonalTaskAutomationProvider::class)
                        ->assertCompletionSource($this->db, $actor, $scenario['source_task_uid']);
                } else {
                    $this->runtime->capabilities()->require('workspace.calendar', CalendarAutomationSourceProvider::class)
                        ->assertAutomationSource($this->db, $actor, $scenario['calendar_event_uid']);
                }
                if ($action === 'tasks.complete_personal') {
                    $this->runtime->capabilities()->require('workspace.tasks', PersonalTaskAutomationProvider::class)
                        ->assertAutomationTarget($this->db, $actor, $scenario['task_uid'], $scenario['expected_version']);
                }
            }
            // Тот же замок владельца сериализует создание и отключение правил.
            $quota = $this->owned($actor)->where('rule.enabled', '=', 1)
                ->orderBy('rule.id')->offset(self::MAX_ENABLED_PER_OWNER - 1)->firstRow();
            if ($quota !== null) {
                throw new DomainException('Достигнут лимит включённых правил. Отключите одно из них.', 409);
            }
            $latestEvent = ORM::fromTable($this->db, 'notification_events', 'e', 'e.id')
                ->orderBy('e.id', 'DESC')->firstRow();
            $fields = [
                'owner_user_id' => $actor, 'event_id' => $event, 'condition_id' => $condition,
                'action_id' => $action, 'enabled' => 1,
                'start_after_event_id' => (int) ($latestEvent['id'] ?? 0),
                'scenario_json' => $scenario === null ? null : json_encode($scenario, JSON_THROW_ON_ERROR),
            ];
            ORM::insertRow($this->db, self::TABLE, $fields);
            $id = (int) $this->db->lastInsertId();
            $this->recordHistory($actor, $id, 'automation.rule.created');
            return $this->view($this->requiredRule($actor, $id), $catalog);
        });
    }

    public function disable(int $actor, int $ruleId): array
    {
        return $this->accounts->run([$actor], function () use ($actor, $ruleId): array {
            $this->requireActive($actor);
            $row = $this->requiredRule($actor, $ruleId);
            if ((int) $row['enabled'] === 1) {
                $this->owned($actor)->where('rule.id', '=', $ruleId)->updateMatchingRows(['enabled' => 0]);
                ORM::fromTable($this->db, 'automation_operations', 'o')->where('o.rule_id', '=', $ruleId)
                    ->whereGroup(static fn (ORM $q) => $q->where('o.state', '=', 'pending')
                        ->whereOR('o.state', '=', 'retry')->whereOR('o.state', '=', 'ready'))
                    ->updateMatchingRows(['state' => 'cancelled', 'reason_code' => 'rule_disabled']);
                $this->recordHistory($actor, $ruleId, 'automation.rule.disabled');
                $row['enabled'] = 0;
            }
            return $this->view($row, $this->catalog($actor));
        });
    }

    /** Историческая причина операции не пересчитывается при чтении журнала. */
    public static function publicOperationReason(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::OPERATION_REASONS, true) ? $value : null;
    }

    /** Отличаем отозванное право активного поставщика от недоступного компонента. */
    public function operationInvalidReason(array $rule): string
    {
        $reason = $rule['invalid_reason'];
        if ($reason === 'disabled') return 'rule_disabled';
        $component = match ($reason) {
            'event_unavailable' => ['events', 'event'],
            'action_unavailable' => ['actions', 'action'],
            'condition_unavailable' => ['conditions', 'condition'],
            default => null,
        };
        if ($component !== null
            && $this->runtime->automationRequiredPermission($component[0], $rule[$component[1]]) !== null) {
            // invalid_reason уже вычислен каталогом с актуальными правами владельца.
            return 'access_revoked';
        }
        return self::publicOperationReason($reason) ?? 'rule_unavailable';
    }

    /** Публикуем завершение только для явно настроенного источника. */
    public function hasTaskCompletionRule(int $actor, string $uid, bool $shared = false): bool
    {
        return $this->hasSourceRule($actor, $shared ? 'tasks.board_completed' : 'tasks.personal_completed',
            $shared ? 'tasks.notify_board_member' : 'tasks.create_personal', 'source_task_uid', $uid);
    }

    public function hasFileUploadRule(int $actor, string $uid): bool
    {
        return $this->hasSourceRule($actor, 'files.personal_uploaded', 'tasks.create_personal', 'source_folder_uid', $uid);
    }

    public function hasBoardColorRule(int $actor, string $board, string $object, string $task, string $color): bool
    {
        return $this->hasSourceRule($actor, 'boards.task_card_color_changed', 'tasks.complete_personal',
            'source_object_uid', $object, ['source_board_uid' => $board, 'task_uid' => $task, 'color' => $color]);
    }

    private function hasSourceRule(int $actor, string $event, string $action, string $key, string $uid, array $extra = []): bool
    {
        $rows = $this->owned($actor)->where('rule.enabled', '=', 1)
            ->where('rule.event_id', '=', $event)->where('rule.action_id', '=', $action)->rows();
        foreach ($rows as $row) {
            try {
                $scenario = self::parseScenario(json_decode((string) $row['scenario_json'], true),
                    $row['event_id'], $row['condition_id'], $row['action_id']);
            } catch (InvalidArgumentException) {
                continue;
            }
            if (($scenario[$key] ?? null) === $uid
                && array_diff_assoc($extra, array_intersect_key($scenario, $extra)) === []) return true;
        }
        return false;
    }

    private function catalog(int $actor): array
    {
        return $this->runtime->automationCatalog($this->permissions->permissionsForUser($actor));
    }

    private function requireActive(int $actor): void
    {
        if ($actor <= 0 || ORM::fromTable($this->db, 'users', 'actor', 'actor.id')
            ->where('actor.id', '=', $actor)->where('actor.is_active', '=', 1)
            ->where('actor.account_status', '=', 'active')->firstRow() === null
        ) {
            throw new DomainException('Требуется активная пользовательская сессия', 401);
        }
    }

    private function owned(int $actor): ORM
    {
        return ORM::fromTable($this->db, self::TABLE, 'rule', 'rule.id', 'rule.owner_user_id',
            'rule.event_id', 'rule.condition_id', 'rule.action_id', 'rule.enabled', 'rule.scenario_json')
            ->where('rule.owner_user_id', '=', $actor);
    }

    private function requiredRule(int $actor, int $ruleId): array
    {
        return $this->owned($actor)->where('rule.id', '=', $ruleId)->firstRow()
            ?? throw new DomainException('Правило не найдено', 404);
    }

    private static function requiresScenario(string $event, string $action): bool
    {
        return in_array($event, ['tasks.personal_completed', 'tasks.board_completed', 'files.personal_uploaded', 'auto.maintenance_due', 'boards.task_card_color_changed'], true)
            || in_array($action, ['tasks.create_personal', 'tasks.notify_board_member'], true);
    }

    /** Только явно разрешённые сценарии, без произвольных параметров и условий. */
    private static function parseScenario(mixed $value, string $event, ?string $condition, string $action): array
    {
        if ($event === 'boards.task_card_color_changed' && $action === 'tasks.complete_personal' && $condition === null) {
            $keys = ['source_board_uid', 'source_object_uid', 'task_uid', 'color', 'expected_version'];
            if (!is_array($value) || count($value) !== count($keys) || array_diff(array_keys($value), $keys) !== []) {
                throw new InvalidArgumentException('Требуются доска, карточка, связанная задача, цвет и версия задачи');
            }
            foreach (['source_board_uid', 'source_object_uid', 'task_uid'] as $key) {
                if (!is_string($value[$key] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $value[$key]) !== 1) {
                    throw new InvalidArgumentException('Некорректный UID источника или задачи');
                }
            }
            if (!is_string($value['color'] ?? null) || !in_array($value['color'], ['yellow','blue','green','pink','white','ink'], true)
                || !is_int($value['expected_version'] ?? null) || $value['expected_version'] < 1) {
                throw new InvalidArgumentException('Некорректный цвет карточки или версия задачи');
            }
            return array_replace(array_fill_keys($keys, null), $value);
        }
        if ($event === 'tasks.board_completed' && $action === 'tasks.notify_board_member' && $condition === null) {
            if (!is_array($value) || count($value) !== 2
                || array_diff(array_keys($value), ['source_task_uid', 'recipient_user_id']) !== []
                || !is_string($value['source_task_uid'] ?? null)
                || preg_match('/^[a-f0-9]{32}$/D', $value['source_task_uid']) !== 1
                || !is_int($value['recipient_user_id'] ?? null) || $value['recipient_user_id'] < 1) {
                throw new InvalidArgumentException('Требуются UID общей задачи и ID участника');
            }
            return ['source_task_uid' => $value['source_task_uid'], 'recipient_user_id' => $value['recipient_user_id']];
        }
        if (in_array($event, ['calendar.reminder_due', 'tasks.personal_completed', 'files.personal_uploaded', 'auto.maintenance_due'], true)
            && $action === 'tasks.create_personal' && $condition === null) {
            [$sourceKey, $pattern] = match ($event) {
                'tasks.personal_completed' => ['source_task_uid', '/^[a-f0-9]{32}$/D'],
                'files.personal_uploaded' => ['source_folder_uid', '/^[a-f0-9]{64}$/D'],
                'auto.maintenance_due' => ['source_vehicle_uid', '/^[a-f0-9]{32}$/D'],
                default => ['calendar_event_uid', '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D'],
            };
            if (!is_array($value) || count($value) !== 2
                || array_diff(array_keys($value), [$sourceKey, 'task_template']) !== []
                || !is_string($value[$sourceKey] ?? null)
                || preg_match($pattern, $value[$sourceKey]) !== 1
                || !is_array($value['task_template'] ?? null)) {
                throw new InvalidArgumentException('Для создания задачи нужны UID источника и шаблон');
            }
            $template = $value['task_template'];
            $title = $template['title'] ?? null;
            $description = $template['description'] ?? '';
            $priority = $template['priority'] ?? 'medium';
            if (array_diff(array_keys($template), ['title', 'description', 'priority']) !== []
                || !is_string($title) || ($title = trim($title)) === '' || mb_strlen($title) > 255
                || !is_string($description) || mb_strlen($description) > 10000
                || !is_string($priority) || !in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
                throw new InvalidArgumentException('Некорректный шаблон личной задачи');
            }
            return [$sourceKey => $value[$sourceKey], 'task_template' => [
                'title' => $title, 'description' => $description, 'priority' => $priority,
            ]];
        }
        if ($event !== 'calendar.reminder_due' || $action !== 'tasks.complete_personal' || $condition !== null
            || !is_array($value) || count($value) !== 3
            || array_diff(array_keys($value), ['calendar_event_uid', 'task_uid', 'expected_version']) !== []
            || !is_string($value['calendar_event_uid'] ?? null)
            || preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value['calendar_event_uid']) !== 1
            || !is_string($value['task_uid'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $value['task_uid']) !== 1
            || !is_int($value['expected_version'] ?? null) || $value['expected_version'] < 1) {
            throw new InvalidArgumentException('Для сценария Calendar → Tasks нужны UID события, UID задачи и её версия; условия пока не поддерживаются');
        }
        return ['calendar_event_uid' => $value['calendar_event_uid'], 'task_uid' => $value['task_uid'],
            'expected_version' => $value['expected_version']];
    }

    private static function identifier(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 160 || preg_match('/^[a-z][a-z0-9_.-]*\.[a-z][a-z0-9_.-]*$/D', $value) !== 1) {
            throw new InvalidArgumentException('Ожидается идентификатор из реестра');
        }
        return $value;
    }

    private static function unavailableComponent(array $catalog, string $event, ?string $condition, string $action): ?string
    {
        return match (true) {
            !isset($catalog['events'][$event]) => 'event_unavailable',
            !isset($catalog['actions'][$action]) => 'action_unavailable',
            $condition !== null && !isset($catalog['conditions'][$condition]) => 'condition_unavailable',
            default => null,
        };
    }

    private function view(array $row, array $catalog): array
    {
        $enabled = (int) $row['enabled'] === 1;
        $reason = $enabled
            ? self::unavailableComponent($catalog, $row['event_id'], $row['condition_id'], $row['action_id'])
            : 'disabled';
        $scenario = null;
        if ($row['scenario_json'] === null && self::requiresScenario($row['event_id'], $row['action_id'])) {
            $reason ??= 'scenario_invalid';
        }
        if ($row['scenario_json'] !== null) {
            try {
                $scenario = self::parseScenario(json_decode($row['scenario_json'], true), $row['event_id'], $row['condition_id'], $row['action_id']);
            } catch (InvalidArgumentException) {
                $reason ??= 'scenario_invalid';
            }
        }
        return [
            'id' => (int) $row['id'], 'owner_user_id' => (int) $row['owner_user_id'], 'scope' => 'personal',
            'event' => $row['event_id'], 'condition' => $row['condition_id'], 'action' => $row['action_id'],
            'enabled' => $enabled,
            'valid' => $reason === null, 'invalid_reason' => $reason,
            ...($scenario === null ? [] : ['scenario' => $scenario]),
        ];
    }
}
