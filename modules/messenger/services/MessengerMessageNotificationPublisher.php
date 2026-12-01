<?php

declare(strict_types=1);

namespace App\Services;

require_once dirname(__DIR__, 3) . '/app/services/notifications/NotificationService.php';
require_once dirname(__DIR__, 3) . '/app/services/notifications/DatabaseNotificationStore.php';
require_once dirname(__DIR__, 3) . '/app/services/notifications/NotificationRetryPolicy.php';

use App\Services\Notifications\DatabaseNotificationRecipientResolver;
use App\Services\Notifications\DatabaseNotificationStore;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationRetryPolicy;
use App\Services\Notifications\NotificationService;
use Core\DatabaseManager;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** Надёжная публикация минимальных событий Messenger через общую очередь. */
final class MessengerMessageNotificationPublisher
{
    public function __construct(
        private ?DatabaseManager $db = null,
        private ?NotificationService $notifications = null
    ) {
        $this->db ??= DatabaseManager::getInstance();
    }

    /** Снимок получателей сохраняется в транзакции нового сообщения. */
    public function enqueue(int $messageId): void
    {
        if ($messageId < 1 || !$this->db->inTransaction()) {
            throw new LogicException('Исходящее событие требует транзакции нового сообщения');
        }

        $this->db->execute(
            "INSERT INTO messenger_notification_outbox (message_id, recipient_user_id, occurred_at, next_attempt_at)
             SELECT msg.id,m.user_id,UTC_TIMESTAMP(),UTC_TIMESTAMP()
             FROM messages msg JOIN user_to_dialogs m ON m.dialog_id=msg.dialog_id
             JOIN users u ON u.id=m.user_id
             WHERE msg.id=:message AND msg.is_deleted=0 AND m.user_id<>msg.from_user_id
               AND m.is_deleted=0 AND (m.muted_until IS NULL OR m.muted_until<=UTC_TIMESTAMP())
               AND u.is_active=1 AND u.account_status='active'
               AND u.deletion_requested_at IS NULL AND u.anonymized_at IS NULL
             ON DUPLICATE KEY UPDATE attempts=attempts",
            [':message' => $messageId]
        );
    }

    /** @return array{published:int,discarded:int,failed:int} */
    public function drain(int $limit = 20, ?int $messageId = null): array
    {
        if ($limit < 1 || $limit > 100 || ($messageId !== null && $messageId < 1)
            || $this->db->inTransaction()) {
            throw new InvalidArgumentException('Некорректный проход исходящих событий Messenger');
        }

        $params = [];
        $sql = 'SELECT id FROM messenger_notification_outbox WHERE next_attempt_at<=UTC_TIMESTAMP()';
        if ($messageId !== null) {
            $sql .= ' AND message_id=:message';
            $params[':message'] = $messageId;
        }
        $rows = $this->db->fetchAll($sql . ' ORDER BY next_attempt_at,id LIMIT ' . $limit, $params);
        $stats = ['published' => 0, 'discarded' => 0, 'failed' => 0];
        foreach ($rows as $candidate) {
            $id = (int) $candidate['id'];
            $row = null;
            $this->db->beginTransaction();
            try {
                $row = $this->db->fetchOne(
                    'SELECT id,message_id,recipient_user_id,occurred_at,attempts FROM messenger_notification_outbox
                     WHERE id=:id AND next_attempt_at<=UTC_TIMESTAMP() FOR UPDATE',
                    [':id' => $id]
                );
                if ($row === null) {
                    $this->db->endTransaction(true);
                    continue;
                }

                $published = $this->publishCurrent($row);
                $this->db->execute('DELETE FROM messenger_notification_outbox WHERE id=:id', [':id' => $id]);
                $this->db->endTransaction(true);
                ++$stats[$published ? 'published' : 'discarded'];
            } catch (Throwable) {
                if ($this->db->inTransaction()) {
                    $this->db->endTransaction(false);
                }
                ++$stats['failed'];
                // Ошибка не погашает событие. Остальные записи не ждут неисправную.
                if ($row !== null) {
                    $this->defer($id, (int) $row['attempts']);
                }
                error_log('Публикация уведомления Messenger отложена');
            }
        }
        return $stats;
    }

    /** @param array<string,mixed> $row */
    private function publishCurrent(array $row): bool
    {
        $message = $this->db->fetchOne(
            'SELECT msg.uid AS message_uid,d.uid AS dialog_uid FROM messages msg
             JOIN dialogs d ON d.id=msg.dialog_id WHERE msg.id=:message AND msg.is_deleted=0',
            [':message' => (int) $row['message_id']]
        );
        if ($message === null) {
            return false;
        }
        $userId = (int) $row['recipient_user_id'];
        $payload = ['dialog_uid' => (string) $message['dialog_uid'], 'message_uid' => (string) $message['message_uid']];
        $allowed = (new DatabaseNotificationRecipientResolver($this->db))->canDeliver([
            'recipient_user_id' => $userId, 'source_name' => 'messenger',
            'event_name' => 'messenger.message_received', 'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        if (!$allowed) {
            return false;
        }

        $this->notifications ??= new NotificationService(new DatabaseNotificationStore($this->db));
        $this->notifications->publish(new NotificationEvent(
            name: 'messenger.message_received',
            version: 1,
            idempotencyKey: 'message:' . $payload['message_uid'] . ':batch-0',
            source: 'messenger',
            category: 'messenger.messages',
            importance: NotificationEvent::IMPORTANCE_NORMAL,
            title: 'Новое сообщение в Messenger',
            body: 'Вам пришло сообщение. Откройте диалог в Notes.',
            recipientUserIds: [$userId],
            payload: $payload,
            targetPath: '/messenger?dialog=' . rawurlencode($payload['dialog_uid'])
                . '&message=' . rawurlencode($payload['message_uid']),
            occurredAt: new DateTimeImmutable((string) $row['occurred_at'], new DateTimeZone('UTC'))
        ));
        return true;
    }

    private function defer(int $id, int $attempts): void
    {
        try {
            $next = min(65535, $attempts + 1);
            $retryAt = (new NotificationRetryPolicy())->nextAttemptAt($next)->format('Y-m-d H:i:s');
            $this->db->execute(
                'UPDATE messenger_notification_outbox SET attempts=:next,next_attempt_at=:retry_at
                 WHERE id=:id AND attempts=:previous',
                [':next' => $next, ':retry_at' => $retryAt, ':id' => $id, ':previous' => $attempts]
            );
        } catch (Throwable) {
            // Если запись задержки не удалась, следующий проход снова увидит событие.
            error_log('Не удалось записать повтор публикации Messenger');
        }
    }
}
