<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Notifications\DatabaseNotificationRecipientResolver;
use App\Services\Notifications\NotificationRetryPolicy;
use Core\DatabaseManager;
use Core\ModuleRuntimeLoader;
use Core\ORM;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use PDOException;

/** Подготовка операций из общего журнала событий, без исполнения действий. */
final class AutomationOperationQueue
{
    private const TABLE = 'automation_operations';
    private const MAX_ATTEMPTS = 5;
    private const MAX_ACTIVE_PER_OWNER = 100;
    private readonly AccountStateTransaction $accounts;
    private readonly AutomationRuleService $rules;
    private readonly DatabaseNotificationRecipientResolver $recipients;
    private readonly NotificationRetryPolicy $retry;

    public function __construct(private readonly DatabaseManager $db, ModuleRuntimeLoader $runtime)
    {
        $this->accounts = new AccountStateTransaction($db);
        $this->rules = new AutomationRuleService($db, $runtime);
        $this->recipients = new DatabaseNotificationRecipientResolver($db);
        $this->retry = new NotificationRetryPolicy();
    }

    public function run(int $limit = 20, ?DateTimeImmutable $now = null): array
    {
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
            ->where('e.event_name', '=', 'calendar.reminder_due')->where('e.source_name', '=', 'calendar')
            ->whereColumn('r.event_id', '=', 'e.event_name')->where('r.enabled', '=', 1)
            ->whereColumn('e.id', '>', 'r.start_after_event_id')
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

    private function process(array $candidate, string $at): string
    {
        $actor = (int) $candidate['owner_user_id'];
        return $this->accounts->run([$actor], function () use ($candidate, $actor, $at): string {
            $row = $this->lockDue($candidate, $at);
            if ($row === null) return 'skipped';
            $valid = false;
            try {
                $rule = $this->rules->check($actor, (int) $row['rule_id']);
                if ($rule['valid']) {
                    $event = ORM::fromTable($this->db, 'notification_events', 'e', 'e.event_name', 'e.event_version',
                        'e.source_name', 'e.payload_json', 'n.recipient_user_id')
                        ->joinTable('notifications', 'n', 'n.event_id', 'e.id')
                        ->where('e.id', '=', $row['notification_event_id'])->where('e.idempotency_key', '=', $row['event_key'])
                        ->where('e.event_name', '=', $rule['event'])->where('n.recipient_user_id', '=', $actor)->firstRow();
                    $valid = $event !== null && $this->recipients->canDeliver($event);
                }
            } catch (DomainException $error) {
                if (!in_array($error->getCode(), [401, 403, 404], true)) throw $error;
            }
            $state = $valid ? 'ready' : 'cancelled';
            $this->update((int) $row['id'], ['state' => $state, 'attempts' => (int) $row['attempts'] + 1]);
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
            $this->update((int) $row['id'], ['state' => $state, 'attempts' => $attempt,
                'next_attempt_at' => $this->retry->nextAttemptAt($attempt, $now)->format('Y-m-d H:i:s')]);
            return $state;
        });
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
