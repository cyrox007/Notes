<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Notifications\DatabaseNotificationRecipientResolver;
use App\Services\Notifications\NotificationRetryPolicy;
use Core\DatabaseManager;
use Core\ModuleRuntimeLoader;
use Core\ORM;
use Core\PersonalTaskAutomationProvider;
use Core\SharedTaskAutomationProvider;
use Core\FileAutomationSourceProvider;
use Core\AutoAutomationSourceProvider;
use Core\BoardAutomationSourceProvider;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PDOException;

/** Подготовка операций и защищённая граница будущих предметных обработчиков. */
final class AutomationOperationQueue
{
    private const TABLE = 'automation_operations';
    public const ORIGIN_KEY = '_automation_origin_operation_id';
    private static ?int $executingId = null;
    private static ?DatabaseManager $executingDb = null;
    private const MAX_ATTEMPTS = 5;
    private const MAX_ACTIVE_PER_OWNER = 100;
    private readonly AccountStateTransaction $accounts;
    private readonly AutomationRuleService $rules;
    private readonly DatabaseNotificationRecipientResolver $recipients;
    private readonly NotificationRetryPolicy $retry;

    public function __construct(private readonly DatabaseManager $db, private readonly ModuleRuntimeLoader $runtime)
    {
        $this->accounts = new AccountStateTransaction($db);
        $this->rules = new AutomationRuleService($db, $runtime);
        $this->recipients = new DatabaseNotificationRecipientResolver($db);
        $this->retry = new NotificationRetryPolicy();
    }

    public function run(int $limit = 20, ?DateTimeImmutable $now = null): array
    {
        if (self::$executingId !== null) {
            throw new LogicException('Вложенный проход автоматизации запрещён');
        }
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Размер прохода автоматизации должен быть от 1 до 100');
        }
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
        $at = $now->format('Y-m-d H:i:s');
        $stats = ['queued' => 0, 'ready' => 0, 'retry' => 0, 'cancelled' => 0, 'failed' => 0, 'skipped' => 0];
        $candidates = ORM::fromTable($this->db, 'notification_events', 'e', 'e.id AS event_id',
            'e.idempotency_key AS event_key', 'r.id AS rule_id', 'r.owner_user_id')
            ->joinTable('notifications', 'n', 'n.event_id', 'e.id')
            ->joinTable('automation_rules', 'r', 'r.owner_user_id', 'n.recipient_user_id')
            ->whereGroup(static fn (ORM $q) => $q
                ->whereGroup(static fn (ORM $s) => $s->where('e.event_name', '=', 'calendar.reminder_due')->where('e.source_name', '=', 'calendar'))
                ->whereGroup(static fn (ORM $s) => $s->where('e.event_name', '=', 'tasks.personal_completed')->where('e.source_name', '=', 'tasks'), or: true)
                ->whereGroup(static fn (ORM $s) => $s->where('e.event_name', '=', 'tasks.board_completed')->where('e.source_name', '=', 'tasks'), or: true)
                ->whereGroup(static fn (ORM $s) => $s->where('e.event_name', '=', 'files.personal_uploaded')->where('e.source_name', '=', 'files'), or: true)
                ->whereGroup(static fn (ORM $s) => $s->where('e.event_name', '=', 'auto.maintenance_due')->where('e.source_name', '=', 'auto'), or: true)
                ->whereGroup(static fn (ORM $s) => $s->where('e.event_name', '=', 'boards.task_card_color_changed')->where('e.source_name', '=', 'boards'), or: true))
            ->whereColumn('r.event_id', '=', 'e.event_name')->where('r.enabled', '=', 1)
            ->whereColumn('e.id', '>', 'r.start_after_event_id')
            // Не допускаем потомков автоматизации к постановке, даже при свободной квоте.
            ->whereExists('notification_events', 'derived', static fn (ORM $q) => $q
                ->whereColumn('derived.id', '=', 'e.id')->whereContainsLiteral('derived.payload_json', '"' . self::ORIGIN_KEY . '"'), negated: true)
            ->whereExists(self::TABLE, 'o', static fn (ORM $q) => $q->whereColumn('o.rule_id', '=', 'r.id')
                ->whereColumn('o.event_key', '=', 'e.idempotency_key'), negated: true)
            // Exclude a saturated owner before the batch limit, not after it.
            ->whereExists(self::TABLE, 'quota_op', static fn (ORM $q) => self::activeOwnerOperations($q)
                ->whereColumn('quota_rule.owner_user_id', '=', 'r.owner_user_id')->limit(1), negated: true)
            ->orderBy('e.id')->limit($limit)->rows();
        foreach ($candidates as $candidate) {
            $stats['queued'] += (int) $this->enqueue($candidate, $at);
        }
        $due = ORM::fromTable($this->db, self::TABLE, 'o', 'o.id', 'o.attempts', 'r.owner_user_id')
            ->joinTable('automation_rules', 'r', 'r.id', 'o.rule_id')
            ->whereGroup(static fn (ORM $q) => $q->where('o.state', '=', 'pending')->whereOR('o.state', '=', 'retry'))
            ->where('o.next_attempt_at', '<=', $at)->orderBy('o.id')->limit($limit)->rows();
        foreach ($due as $candidate) {
            try {
                $state = $this->process($candidate, $at);
            } catch (PDOException) {
                // Внутри транзакции не было внешнего действия: откат допускает повтор.
                $state = $this->scheduleRetry($candidate, $now);
            }
            ++$stats[$state];
        }
        return $stats;
    }

    /** Отдельный ограниченный проход только по явно настроенным сценариям. */
    public function runConfigured(int $limit = 20, ?DateTimeImmutable $now = null): array
    {
        if (self::$executingId !== null || $limit < 1 || $limit > 100) {
            throw new LogicException('Недопустимый проход выполнения автоматизации');
        }
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
        $at = $now->format('Y-m-d H:i:s');
        $stats = ['completed' => 0, 'cancelled' => 0, 'retry' => 0, 'failed' => 0, 'skipped' => 0];
        $ready = ORM::fromTable($this->db, self::TABLE, 'o', 'o.id', 'o.attempts', 'r.owner_user_id')
            ->joinTable('automation_rules', 'r', 'r.id', 'o.rule_id')
            ->where('o.state', '=', 'ready')->where('r.scenario_json', 'IS NOT', null)
            ->where('o.next_attempt_at', '<=', $at)->orderBy('o.id')->limit($limit)->rows();
        foreach ($ready as $candidate) {
            $actor = (int) $candidate['owner_user_id'];
            try {
                $state = $this->executeReady($actor, (int) $candidate['id'], function (array $context) use ($actor): ?string {
                    $scenario = $context['rule']['scenario'] ?? null;
                    if ($scenario === null) return 'scenario_invalid';
                    if ($context['rule']['action'] === 'tasks.notify_board_member') {
                        return $this->runtime->capabilities()->require('workspace.tasks', SharedTaskAutomationProvider::class)
                            ->notifyBoardMember($this->db, $actor, $scenario['source_task_uid'],
                                $scenario['recipient_user_id'], $context['command_id']);
                    }
                    $provider = $this->runtime->capabilities()->require('workspace.tasks', PersonalTaskAutomationProvider::class);
                    return match ($context['rule']['action']) {
                        'tasks.create_personal' => $provider->createAutomationTask($this->db, $actor,
                            $scenario['task_template'], $context['command_id']),
                        'tasks.complete_personal' => $provider->completeAutomationTarget($this->db, $actor,
                            $scenario['task_uid'], $scenario['expected_version'], $context['command_id']),
                        default => 'scenario_invalid',
                    };
                });
            } catch (PDOException) {
                // SQL-исключение откатывает и задачу, и квитанцию, и состояние операции.
                $state = $this->scheduleExecutionRetry($candidate, $now);
            }
            ++$stats[$state];
        }
        return $stats;
    }

    /**
     * Проверяет конкретное опубликованное напоминание в одном READ ONLY снимке.
     * Не захватывает операцию, не вызывает исполнитель и не создаёт квитанцию.
     */
    public function preview(int $actor, int $ruleId, ?int $eventId = null, ?DateTimeImmutable $now = null): array
    {
        if (self::$executingId !== null) throw new LogicException('Вложенный тестовый прогон запрещён');
        if ($eventId !== null && $eventId < 1) throw new InvalidArgumentException('Некорректный ID напоминания');

        $this->db->beginReadSnapshot();
        try {
            // check возвращает 401/404 для неактивного аккаунта/чужого правила.
            $rule = $this->rules->check($actor, $ruleId);
            if (!$rule['valid']) return self::previewResult($this->rules->operationInvalidReason($rule));
            if (!isset($rule['scenario'])) return self::previewResult('scenario_invalid');
            $stored = ORM::fromTable($this->db, 'automation_rules', 'r', 'r.start_after_event_id',
                'r.event_id', 'r.condition_id', 'r.action_id')
                ->where('r.id', '=', $ruleId)->where('r.owner_user_id', '=', $actor)->firstRow();
            if ($stored === null) return self::previewResult('rule_unavailable');
            if (!$this->enabledModules($stored, false)) return self::previewResult('module_unavailable');

            $query = $this->sourceQuery($actor, $rule['event']);
            if ($eventId !== null) {
                $query->where('e.id', '=', $eventId);
            } else {
                $sourceKey = match ($rule['event']) {
                    'calendar.reminder_due' => 'calendar_event_uid',
                    'files.personal_uploaded' => 'source_folder_uid',
                    'auto.maintenance_due' => 'source_vehicle_uid',
                    'boards.task_card_color_changed' => 'source_object_uid',
                    default => 'source_task_uid',
                };
                $query->whereContainsLiteral('e.payload_json', '"' . $rule['scenario'][$sourceKey] . '"');
                if ($rule['event'] === 'boards.task_card_color_changed') {
                    // UID объекта может совпадать у исходной доски и её копии.
                    $query->whereContainsLiteral('e.payload_json', '"' . $rule['scenario']['source_board_uid'] . '"');
                }
                $query->orderBy('e.id', 'DESC');
            }
            $event = $query->firstRow();
            if ($event === null) return self::previewResult('source_unavailable');
            $reason = $this->sourceReason($rule, $event);
            // Не раскрываем метаданные недоступного или постороннего источника.
            if ($reason !== null) return self::previewResult($reason);
            if ($stored['start_after_event_id'] === null || (int) $event['id'] <= (int) $stored['start_after_event_id']) {
                return self::previewResult('event_before_rule', $event);
            }
            $operation = ORM::fromTable($this->db, self::TABLE, 'o', 'o.state', 'o.next_attempt_at')
                ->where('o.rule_id', '=', $ruleId)->where('o.event_key', '=', $event['idempotency_key'])->firstRow();
            if ($operation !== null && in_array($operation['state'], ['completed', 'cancelled', 'failed'], true)) {
                return self::previewResult('already_processed', $event);
            }
            $scenario = $rule['scenario'];
            try {
                if ($rule['action'] === 'tasks.notify_board_member') {
                    $this->runtime->capabilities()->require('workspace.tasks', SharedTaskAutomationProvider::class)
                        ->assertBoardNotificationTarget($this->db, $actor, $scenario['source_task_uid'], $scenario['recipient_user_id'], false);
                } else {
                    $provider = $this->runtime->capabilities()->require('workspace.tasks', PersonalTaskAutomationProvider::class);
                    if ($rule['action'] === 'tasks.create_personal') {
                        if (!$provider->canCreateAutomationTask($this->db, $actor)) {
                            return self::previewResult('target_quota_exceeded', $event);
                        }
                    } else {
                        $provider->assertAutomationTarget($this->db, $actor, $scenario['task_uid'], $scenario['expected_version'], false);
                    }
                }
            } catch (DomainException $error) {
                return self::previewResult(match ($error->getCode()) {
                    401, 403 => 'access_revoked',
                    404 => 'target_unavailable',
                    409 => 'version_conflict',
                    default => throw $error,
                }, $event);
            }
            if ($operation === null && self::activeOwnerOperations(ORM::fromTable($this->db, self::TABLE, 'quota_op', 'quota_op.id'))
                ->where('quota_rule.owner_user_id', '=', $actor)->firstRow() !== null) {
                return self::previewResult('quota_deferred', $event);
            }
            if ($operation !== null && $operation['next_attempt_at'] > ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')) {
                return self::previewResult('retry_deferred', $event);
            }
            return self::previewResult(null, $event);
        } finally {
            $this->db->endTransaction(false);
        }
    }

    private static function previewResult(?string $reason, ?array $event = null): array
    {
        return [
            'would_execute' => $reason === null, 'reason_code' => $reason,
            'event_id' => $event === null ? null : (string) $event['id'],
            'occurred_at_utc' => $event === null ? null : str_replace(' ', 'T', $event['occurred_at']) . 'Z',
        ];
    }

    private function scheduleExecutionRetry(array $candidate, DateTimeImmutable $now): string
    {
        return $this->accounts->run([(int) $candidate['owner_user_id']], function () use ($candidate, $now): string {
            $row = ORM::fromTable($this->db, self::TABLE, 'o', 'o.*')->where('o.id', '=', $candidate['id'])->firstRowForUpdate();
            if ($row === null || $row['state'] !== 'ready' || (int) $row['attempts'] !== (int) $candidate['attempts']) {
                return 'skipped';
            }
            $attempt = max(1, (int) $row['attempts']);
            $state = $attempt < self::MAX_ATTEMPTS ? 'retry' : 'failed';
            // Следующая подготовка увеличит тот же счётчик; двойного увеличения нет.
            $this->update((int) $row['id'], ['state' => $state, 'reason_code' => $this->retryReason($state),
                'next_attempt_at' => $this->retry->nextAttemptAt($attempt, $now)->format('Y-m-d H:i:s')]);
            return $state;
        });
    }

    private function enqueue(array $candidate, string $at): bool
    {
        $actor = (int) $candidate['owner_user_id'];
        $ruleId = (int) $candidate['rule_id'];
        return $this->accounts->run([$actor], function () use ($actor, $ruleId, $candidate, $at): bool {
            $rule = ORM::fromTable($this->db, 'automation_rules', 'r', 'r.enabled', 'r.start_after_event_id')
                ->where('r.id', '=', $ruleId)->where('r.owner_user_id', '=', $actor)->firstRowForUpdate();
            if ($rule === null || (int) $rule['enabled'] !== 1 || $rule['start_after_event_id'] === null
                || (int) $candidate['event_id'] <= (int) $rule['start_after_event_id']
                || ORM::fromTable($this->db, self::TABLE, 'o', 'o.id')->where('o.rule_id', '=', $ruleId)
                    ->where('o.event_key', '=', $candidate['event_key'])->firstRow() !== null) {
                return false;
            }
            // The account lock serializes admission for all rules belonging to the owner.
            $quota = self::activeOwnerOperations(ORM::fromTable($this->db, self::TABLE, 'quota_op', 'quota_op.id'))
                ->where('quota_rule.owner_user_id', '=', $actor)->firstRow();
            if ($quota !== null) {
                return false;
            }
            ORM::insertRow($this->db, self::TABLE, [
                'rule_id' => $ruleId, 'notification_event_id' => $candidate['event_id'],
                'event_key' => $candidate['event_key'], 'next_attempt_at' => $at,
            ]);
            return true;
        });
    }

    private static function activeOwnerOperations(ORM $query): ORM
    {
        return $query->joinTable('automation_rules', 'quota_rule', 'quota_rule.id', 'quota_op.rule_id')
            ->whereGroup(static fn (ORM $q) => $q->where('quota_op.state', '=', 'pending')
                ->whereOR('quota_op.state', '=', 'retry')->whereOR('quota_op.state', '=', 'ready'))
            ->offset(self::MAX_ACTIVE_PER_OWNER - 1);
    }

    public static function currentOperationId(): ?int
    {
        return self::$executingId;
    }

    public static function publicationPayload(DatabaseManager $db, array $payload): array
    {
        if (self::$executingId === null) return $payload;
        if (self::$executingDb !== $db || !$db->inTransaction()) {
            throw new LogicException('Публикация автоматизации требует общую транзакцию');
        }
        $payload[self::ORIGIN_KEY] = (string) self::$executingId;
        return $payload;
    }

    /**
     * Внутренний контракт для доверенного обработчика SQL, не маршрут HTTP.
     * Обработчик обязан проверить цель, версию и предметные полномочия в этой же
     * транзакции; запрещены самостоятельный COMMIT, сеть и отложенные цепочки.
     * null/true — успех; false или разрешённый код отказа — отмена без изменений.
     * Исключение откатывает всё действие.
     */
    public function executeReady(int $actor, int $operationId, callable $action): string
    {
        if (self::$executingId !== null) {
            throw new LogicException('Вложенное выполнение автоматизации запрещено');
        }
        if ($actor < 1 || $operationId < 1) return 'skipped';
        return $this->accounts->run([$actor], function () use ($actor, $operationId, $action): string {
            // Блокировки до первого обычного чтения снимка RBAC.
            (new PermissionService($this->db))->lockGrantsForUser($actor);
            $row = ORM::fromTable($this->db, self::TABLE, 'o', 'o.*')
                ->where('o.id', '=', $operationId)->where('o.state', '=', 'ready')
                ->whereExists('automation_rules', 'r', static fn (ORM $q) => $q
                    ->whereColumn('r.id', '=', 'o.rule_id')->where('r.owner_user_id', '=', $actor))
                ->firstRowForUpdate();
            if ($row === null) return 'skipped';
            $rule = ORM::fromTable($this->db, 'automation_rules', 'r', 'r.event_id', 'r.condition_id', 'r.action_id', 'r.scenario_json')
                ->where('r.id', '=', $row['rule_id'])->where('r.owner_user_id', '=', $actor)->firstRowForUpdate();
            // До первого снимка RBAC удерживаем также аккаунт и полномочия адресата.
            if (($rule['action_id'] ?? null) === 'tasks.notify_board_member') {
                $recipient = json_decode((string) $rule['scenario_json'], true)['recipient_user_id'] ?? null;
                if (is_int($recipient) && $recipient > 0) {
                    $this->accounts->lockAccounts([$recipient], false);
                    (new PermissionService($this->db))->lockGrantsForUser($recipient);
                }
            }
            $context = $rule === null ? 'rule_unavailable' : ($this->enabledModules($rule, true)
                ? $this->authorizedContext($actor, $row, true) : 'module_unavailable');
            if (is_string($context)) {
                $this->update($operationId, ['state' => 'cancelled', 'reason_code' => $context]);
                return 'cancelled';
            }
            self::$executingId = $operationId;
            self::$executingDb = $this->db;
            try {
                $applied = $action($context + ['operation_id' => $operationId, 'command_id' => 'automation:' . $operationId]);
                $reason = $applied === false || is_string($applied)
                    ? (in_array($applied, ['target_unavailable', 'version_conflict', 'target_quota_exceeded', 'scenario_invalid'], true) ? $applied : 'action_rejected')
                    : null;
                $state = $reason === null ? 'completed' : 'cancelled';
                $this->update($operationId, ['state' => $state, 'reason_code' => $reason]);
                return $state;
            } finally {
                self::$executingId = null;
                self::$executingDb = null;
            }
        });
    }

    private function enabledModules(array $rule, bool $lock): bool
    {
        $modules = [];
        foreach ([$rule['event_id'], $rule['condition_id'], $rule['action_id']] as $identifier) {
            if (is_string($identifier)) $modules[] = explode('.', $identifier, 2)[0];
        }
        $modules = array_unique($modules);
        sort($modules, SORT_STRING);
        foreach ($modules as $module) {
            if ($this->db->fetchValue('SELECT effective_state FROM module_lifecycle WHERE module_id=:module' . ($lock ? ' LOCK IN SHARE MODE' : ''),
                [':module' => $module]) !== 'enabled') return false;
        }
        return true;
    }

    private function authorizedContext(int $actor, array $row, bool $lockSource = false): array|string
    {
        try {
            $rule = $this->rules->check($actor, (int) $row['rule_id']);
            if (!$rule['valid']) return $this->rules->operationInvalidReason($rule);
            $event = $this->sourceQuery($actor, $rule['event'])
                ->where('e.id', '=', $row['notification_event_id'])->where('e.idempotency_key', '=', $row['event_key'])->firstRow();
            $reason = $this->sourceReason($rule, $event, $lockSource);
            return $reason ?? ['rule' => $rule, 'event' => $event];
        } catch (DomainException $error) {
            if (!in_array($error->getCode(), [401, 403, 404], true)) throw $error;
            return $error->getCode() === 404 ? 'rule_unavailable' : 'access_revoked';
        }
    }

    private function sourceQuery(int $actor, string $eventName): ORM
    {
        return ORM::fromTable($this->db, 'notification_events', 'e', 'e.id', 'e.idempotency_key', 'e.occurred_at',
            'e.event_name', 'e.event_version', 'e.source_name', 'e.payload_json', 'n.recipient_user_id')
            ->joinTable('notifications', 'n', 'n.event_id', 'e.id')
            ->where('e.event_name', '=', $eventName)->where('e.source_name', '=', explode('.', $eventName, 2)[0])
            ->where('n.recipient_user_id', '=', $actor);
    }

    private function sourceReason(array $rule, ?array $event, bool $lockSource = false): ?string
    {
        if ($event === null) return 'source_unavailable';
        $payload = json_decode((string) $event['payload_json'], true);
        // Только корневые события; потомок любого правила не начинает новую цепочку.
        if (!is_array($payload)) return 'invalid_event';
        if (array_key_exists(self::ORIGIN_KEY, $payload)) return 'cycle_blocked';
        if (isset($rule['scenario'])) {
            [$payloadKey, $sourceKey] = match ($rule['event']) {
                'calendar.reminder_due' => ['event_uid', 'calendar_event_uid'],
                'files.personal_uploaded' => ['folder_uid', 'source_folder_uid'],
                'auto.maintenance_due' => ['vehicle_uid', 'source_vehicle_uid'],
                'boards.task_card_color_changed' => ['object_uid', 'source_object_uid'],
                default => ['task_uid', 'source_task_uid'],
            };
            if (($payload[$payloadKey] ?? null) !== $rule['scenario'][$sourceKey]) return 'source_mismatch';
        }
        if ($rule['event'] === 'boards.task_card_color_changed') {
            $scenario = $rule['scenario'];
            if (($payload['board_uid'] ?? null) !== $scenario['source_board_uid']
                || ($payload['task_uid'] ?? null) !== $scenario['task_uid']
                || ($payload['color'] ?? null) !== $scenario['color']) return 'source_mismatch';
            $version = $payload['board_version'] ?? null;
            if ((int) $event['event_version'] !== 1 || !is_int($version) || $version < 1
                || $event['idempotency_key'] !== 'boards:task-color:' . $scenario['source_board_uid']
                    . ':' . $scenario['source_object_uid'] . ':v' . $version) return 'invalid_event';
            try {
                $this->runtime->capabilities()->require('workspace.boards', BoardAutomationSourceProvider::class)
                    ->assertAutomationCard($this->db, (int) $event['recipient_user_id'],
                        $scenario['source_board_uid'], $scenario['source_object_uid'], $scenario['task_uid'],
                        $scenario['color'], $lockSource, $version);
            } catch (DomainException $error) {
                if (in_array($error->getCode(), [401, 403, 404], true)) return 'source_unavailable';
                throw $error;
            }
            return null;
        }
        if ($rule['event'] === 'auto.maintenance_due') {
            $uid = $payload['maintenance_uid'] ?? null;
            if ((int) $event['event_version'] !== 1 || !is_string($uid)
                || preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1
                || $event['idempotency_key'] !== 'auto:maintenance:' . $uid) return 'invalid_event';
            try {
                $this->runtime->capabilities()->require('workspace.auto', AutoAutomationSourceProvider::class)
                    ->assertMaintenanceSource($this->db, (int) $event['recipient_user_id'],
                        $rule['scenario']['source_vehicle_uid'], $uid, (string) $event['occurred_at'], $lockSource);
            } catch (DomainException $error) {
                if (in_array($error->getCode(), [401, 403, 404], true)) return 'source_unavailable';
                throw $error;
            }
            return null;
        }
        if ($rule['event'] === 'files.personal_uploaded') {
            $uid = $payload['file_uid'] ?? null;
            if ((int) $event['event_version'] !== 1 || !is_string($uid)
                || preg_match('/^[a-f0-9]{64}$/D', $uid) !== 1) return 'invalid_event';
            try {
                $this->runtime->capabilities()->require('workspace.files', FileAutomationSourceProvider::class)
                    ->assertUploadedSource($this->db, (int) $event['recipient_user_id'],
                        $rule['scenario']['source_folder_uid'], $uid, $lockSource);
            } catch (DomainException $error) {
                if (in_array($error->getCode(), [401, 403, 404], true)) return 'source_unavailable';
                throw $error;
            }
            return null;
        }
        return $this->recipients->canDeliver($event, $lockSource) ? null : 'source_unavailable';
    }

    private function process(array $candidate, string $at): string
    {
        $actor = (int) $candidate['owner_user_id'];
        return $this->accounts->run([$actor], function () use ($candidate, $actor, $at): string {
            $row = $this->lockDue($candidate, $at);
            if ($row === null) return 'skipped';
            $context = $this->authorizedContext($actor, $row);
            $reason = is_string($context) ? $context : null;
            $state = $reason === null ? 'ready' : 'cancelled';
            $this->update((int) $row['id'], ['state' => $state, 'reason_code' => $reason, 'attempts' => (int) $row['attempts'] + 1]);
            return $state;
        });
    }

    private function scheduleRetry(array $candidate, DateTimeImmutable $now): string
    {
        return $this->accounts->run([(int) $candidate['owner_user_id']], function () use ($candidate, $now): string {
            $row = $this->lockDue($candidate, $now->format('Y-m-d H:i:s'));
            if ($row === null) return 'skipped';
            $attempt = (int) $row['attempts'] + 1;
            $state = $attempt < self::MAX_ATTEMPTS ? 'retry' : 'failed';
            $this->update((int) $row['id'], ['state' => $state, 'reason_code' => $this->retryReason($state), 'attempts' => $attempt,
                'next_attempt_at' => $this->retry->nextAttemptAt($attempt, $now)->format('Y-m-d H:i:s')]);
            return $state;
        });
    }

    private function retryReason(string $state): string
    {
        return $state === 'retry' ? 'temporary_failure' : 'retry_exhausted';
    }

    private function lockDue(array $candidate, string $at): ?array
    {
        $row = ORM::fromTable($this->db, self::TABLE, 'o', 'o.*')->where('o.id', '=', $candidate['id'])->firstRowForUpdate();
        return $row !== null && in_array($row['state'], ['pending', 'retry'], true)
            && (int) $row['attempts'] === (int) $candidate['attempts'] && $row['next_attempt_at'] <= $at ? $row : null;
    }

    private function update(int $id, array $fields): void
    {
        ORM::fromTable($this->db, self::TABLE, 'o')->where('o.id', '=', $id)->updateMatchingRows($fields);
    }
}
