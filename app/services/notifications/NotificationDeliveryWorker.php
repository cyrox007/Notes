<?php

declare(strict_types=1);

namespace App\Services\Notifications;

require_once __DIR__ . '/NotificationDeliveryQueue.php';
require_once __DIR__ . '/NotificationTargetedQueue.php';
require_once __DIR__ . '/NotificationDeliveryChannel.php';
require_once __DIR__ . '/NotificationDeliveryResult.php';

use InvalidArgumentException;
use Throwable;

final class NotificationDeliveryWorker
{
    /** @var array<string,NotificationDeliveryChannel> */
    private array $channels = [];

    /**
     * @param iterable<NotificationDeliveryChannel> $channels
     */
    public function __construct(
        private NotificationDeliveryQueue $queue,
        iterable $channels,
        private ?NotificationDeliveryActionLinks $actionLinks = null,
        private ?\Closure $recipientCheck = null
    ) {
        foreach ($channels as $channel) {
            $name = trim($channel->name());
            if (preg_match('/^[a-z][a-z0-9_.-]{1,31}$/', $name) !== 1) {
                throw new InvalidArgumentException('Имя канала доставки имеет недопустимый формат');
            }
            if (isset($this->channels[$name])) {
                throw new InvalidArgumentException('Канал доставки зарегистрирован повторно: ' . $name);
            }
            $this->channels[$name] = $channel;
        }
    }

    /**
     * @return array{claimed:int,sent:int,retry:int,failed:int}
     */
    public function run(string $workerId, int $limit = 20): array
    {
        return $this->deliverJobs($workerId, $this->queue->claimBatch($workerId, $limit));
    }

    /**
     * Точечная доставка использует тот же путь проверки прав и фиксации
     * результата, что и фоновый обработчик. Чужие задания не захватываются.
     * @return array{claimed:int,sent:int,retry:int,failed:int}
     */
    public function runJob(string $workerId, int $jobId): array
    {
        if (!$this->queue instanceof NotificationTargetedQueue) {
            throw new InvalidArgumentException('Очередь не поддерживает точечную обработку');
        }
        return $this->deliverJobs($workerId, $this->queue->claimJob($workerId, $jobId));
    }

    /**
     * @param list<array<string,mixed>> $jobs
     * @return array{claimed:int,sent:int,retry:int,failed:int}
     */
    private function deliverJobs(string $workerId, array $jobs): array
    {
        $stats = [
            'claimed' => count($jobs),
            'sent' => 0,
            'retry' => 0,
            'failed' => 0,
        ];

        foreach ($jobs as $job) {
            $jobId = (int) ($job['id'] ?? 0);
            if ($jobId <= 0) {
                continue;
            }

            if (($job['recipient_eligible'] ?? false) !== true) {
                $this->completeFailure(
                    $job,
                    $workerId,
                    'recipient_ineligible',
                    'Получатель отключён, удаляется или недоступен',
                    false,
                    $stats
                );
                continue;
            }

            if (($job['channel_enabled'] ?? false) !== true) {
                $this->completeFailure(
                    $job,
                    $workerId,
                    'channel_disabled',
                    'Конфигурация канала отключена',
                    false,
                    $stats
                );
                continue;
            }

            $channelName = (string) ($job['channel'] ?? '');
            $channel = $this->channels[$channelName] ?? null;
            if (!$channel instanceof NotificationDeliveryChannel) {
                $this->completeFailure(
                    $job,
                    $workerId,
                    'channel_unavailable',
                    'Адаптер канала доставки недоступен',
                    true,
                    $stats
                );
                continue;
            }

            // Между захватом пачки и отправкой права могли измениться.
            try {
                $allowed = $this->recipientCheck === null || ($this->recipientCheck)($job);
            } catch (Throwable) {
                $this->completeFailure($job, $workerId, 'recipient_check_failed',
                    'Не удалось проверить актуальный доступ получателя', true, $stats);
                continue;
            }
            if (!$allowed) {
                $this->completeFailure($job, $workerId, 'recipient_ineligible',
                    'Доступ получателя к событию отозван', false, $stats);
                continue;
            }

            if ($this->queue instanceof DatabaseNotificationDeliveryQueue) {
                try {
                    $subscribed = $this->queue->subscriptionIsCurrent($job);
                } catch (Throwable) {
                    $this->completeFailure($job, $workerId, 'subscription_check_failed',
                        'Не удалось проверить актуальную подписку', true, $stats);
                    continue;
                }
                if (!$subscribed) {
                    $this->completeFailure($job, $workerId, 'subscription_revoked',
                        'Подписка категории или канала отключена', false, $stats);
                    continue;
                }
            }

            if ($channelName === 'sms' && $this->queue instanceof DatabaseNotificationDeliveryQueue) {
                try {
                    $reserved = $this->queue->reserveSmsAttempt($jobId, $workerId);
                } catch (Throwable) {
                    // При недоступной квоте нельзя обращаться к платному шлюзу.
                    $this->completeFailure($job, $workerId, 'sms_quota_unavailable',
                        'Не удалось проверить суточную квоту SMS', true, $stats);
                    continue;
                }
                if (!$reserved) {
                    ++$stats['retry'];
                    continue;
                }
            }

            $result = $this->deliverSafely($channel, $job);
            if ($result->success) {
                $this->queue->markSent($jobId, $workerId, $result->code);
                ++$stats['sent'];
                continue;
            }

            $this->completeFailure(
                $job,
                $workerId,
                $result->code,
                $result->errorSummary,
                $result->retryable,
                $stats
            );
        }

        return $stats;
    }

    /**
     * @param array<string,mixed> $job
     * @param array{claimed:int,sent:int,retry:int,failed:int} $stats
     */
    private function completeFailure(
        array $job,
        string $workerId,
        string $resultCode,
        ?string $errorSummary,
        bool $retryable,
        array &$stats
    ): void {
        $jobId = (int) ($job['id'] ?? 0);
        $this->queue->markFailed($jobId, $workerId, $resultCode, $errorSummary, $retryable);

        $attemptNo = max(1, (int) ($job['attempt_no'] ?? 1));
        $maxAttempts = max(1, (int) ($job['max_attempts'] ?? PHP_INT_MAX));
        $state = $retryable && $attemptNo < $maxAttempts ? 'retry' : 'failed';
        ++$stats[$state];
    }

    /** @param array<string,mixed> $job */
    private function deliverSafely(NotificationDeliveryChannel $channel, array $job): NotificationDeliveryResult
    {
        try {
            $outbound = $this->actionLinks?->decorate($job) ?? $job;
            return $channel->deliver($outbound);
        } catch (Throwable $e) {
            return NotificationDeliveryResult::failed(
                'channel_exception',
                'Адаптер канала завершился исключением типа ' . $e::class,
                true
            );
        }
    }
}
