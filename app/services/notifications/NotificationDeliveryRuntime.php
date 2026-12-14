<?php

declare(strict_types=1);

namespace App\Services\Notifications;

require_once dirname(__DIR__, 3) . '/core/DatabaseManager.php';
require_once __DIR__ . '/DatabaseNotificationDeliveryQueue.php';
require_once __DIR__ . '/DatabaseNotificationEmailRecipientResolver.php';
require_once __DIR__ . '/EnvironmentNotificationSecretResolver.php';
require_once __DIR__ . '/NotificationDeliveryWorker.php';
require_once __DIR__ . '/DatabaseNotificationRecipientResolver.php';
require_once __DIR__ . '/SmtpNotificationChannel.php';
require_once __DIR__ . '/SocketSmtpTransport.php';
require_once __DIR__ . '/CurlNotificationHttpTransport.php';
require_once __DIR__ . '/SignedWebhookNotificationChannel.php';
require_once __DIR__ . '/BotNotificationChannel.php';
require_once __DIR__ . '/SmsGatewayNotificationChannel.php';
require_once __DIR__ . '/PushSubscriptionService.php';
require_once __DIR__ . '/CurlWebPushHttpTransport.php';
require_once __DIR__ . '/WebPushNotificationChannel.php';
require_once __DIR__ . '/NotificationDeliveryActionLinks.php';

use App\Services\LicenseModuleEntitlementService;
use App\Services\LicenseService;
use Core\DatabaseManager;
use Core\ORM;
use DateTimeImmutable;
use DateTimeZone;

final class NotificationDeliveryRuntime
{
    public const HTTP_LIMIT = 3;
    public const HTTP_INTERVAL_SECONDS = 60;

    private const HTTP_LOCK_NAME = 'workspace.notifications.delivery.http_fallback';
    private const HTTP_STATE_KEY = 'delivery_http_fallback';

    private DatabaseManager $db;
    private ?NotificationDeliveryWorker $worker;

    public function __construct(?DatabaseManager $db = null, ?NotificationDeliveryWorker $worker = null)
    {
        $this->db = $db ?? DatabaseManager::getInstance();
        $this->worker = $worker;
    }

    /** @return array{claimed:int,sent:int,retry:int,failed:int} */
    public function run(string $workerId, int $limit = 20): array
    {
        $this->publishPendingMessenger($limit);
        $this->publishDueAutoMaintenance($limit);
        $this->prepareAutomation($limit);
        return $this->worker()->run($workerId, $limit);
    }

    /** @return array{claimed:int,sent:int,retry:int,failed:int} */
    public function runJob(string $workerId, int $jobId): array
    {
        return $this->worker()->runJob($workerId, $jobId);
    }

    /**
     * Резервный проход для виртуального хостинга без постоянного worker.
     *
     * @return array{locked:bool,throttled:bool,claimed:int,sent:int,retry:int,failed:int}
     */
    public function runHttpFallback(?DateTimeImmutable $now = null): array
    {
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));

        if (!$this->httpRunDue($now)) {
            return $this->emptyHttpResult(false, true);
        }
        if (!$this->acquireHttpLock()) {
            return $this->emptyHttpResult(true, false);
        }

        try {
            if (!$this->httpRunDue($now)) {
                return $this->emptyHttpResult(false, true);
            }

            $this->rememberHttpRun($now);
            $stats = $this->run($this->httpWorkerId(), self::HTTP_LIMIT);
            return [
                'locked' => false,
                'throttled' => false,
                ...$stats,
            ];
        } finally {
            $this->releaseHttpLock();
        }
    }

    /** Штатные CLI и HTTP-проходы восстанавливают публикацию до доставки. */
    private function publishPendingMessenger(int $limit): void
    {
        $path = dirname(__DIR__, 3) . '/modules/messenger/services/MessengerMessageNotificationPublisher.php';
        if (!is_file($path) || $limit < 1 || $limit > 100) {
            return;
        }
        try {
            if ($this->db->fetchValue(
                "SELECT 1 FROM module_lifecycle WHERE module_id='messenger' AND effective_state='enabled'"
            ) === null) {
                return;
            }
            require_once $path;
            (new \App\Services\MessengerMessageNotificationPublisher($this->db))->drain($limit);
        } catch (\Throwable) {
            // Отказ источника не прерывает обработку остальных каналов и модулей.
            error_log('Восстановление исходящих событий Messenger отложено');
        }
    }

    /** Авто подключается к штатному проходу, без отдельного cron и без обхода лицензии. */
    private function publishDueAutoMaintenance(int $limit): void
    {
        $path = dirname(__DIR__, 3) . '/modules/auto/runtime.php';
        if (!is_file($path) || $limit < 1 || $limit > 100) return;
        try {
            $enabled = ORM::fromTable($this->db,'module_lifecycle','m','m.module_id')
                ->where('m.module_id','=','auto')->where('m.effective_state','=','enabled')->firstRow();
            if ($enabled === null || !(new LicenseModuleEntitlementService(new LicenseService($this->db)))->isFeatureEntitled('workspace.auto')) return;
            require_once $path;
            require_once __DIR__ . '/NotificationService.php';
            require_once __DIR__ . '/DatabaseNotificationStore.php';
            (new \Modules\Auto\Services\MaintenanceReminderService($this->db,
                new NotificationService(new DatabaseNotificationStore($this->db))))->run($limit);
        } catch (\Throwable) {
            error_log('Проверка сроков обслуживания Авто отложена');
        }
    }

    /** Один ограниченный проход по общему журналу, независимо от внешних подписок. */
    private function prepareAutomation(int $limit): void
    {
        if ($limit < 1 || $limit > 100 || !class_exists(\App\Services\AutomationOperationQueue::class)) return;
        try {
            // Старый или неполный тестовый пакет не содержит очередь автоматизации.
            if ($this->db->fetchValue('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=:table LIMIT 1',
                [':table' => 'automation_operations']) === null
                || ORM::fromTable($this->db, 'automation_rules', 'r', 'r.id')->firstRow() === null) {
                return;
            }
            if (!\Core\ModuleRuntimeLoader::isBooted()) {
                $root = dirname(__DIR__, 3);
                if (!defined('SITEPATH')) define('SITEPATH', $root);
                $registry = \Core\ModuleRegistry::boot($root . '/modules', \Core\Version::VERSION,
                    new \Core\ModuleLifecycleStore($this->db, new LicenseModuleEntitlementService(new LicenseService($this->db))));
                \Core\ModuleRuntimeLoader::boot($registry, $registry->enabledComposition());
            }
            $queue = new \App\Services\AutomationOperationQueue($this->db, \Core\ModuleRuntimeLoader::getInstance());
            $queue->run($limit);
            $queue->runConfigured($limit);
        } catch (\Throwable $error) {
            // Сбой подготовки не останавливает внешние уведомления; журнал сохраняется.
            error_log('Подготовка операций автоматизации отложена: ' . $error::class);
        }
    }

    private function worker(): NotificationDeliveryWorker
    {
        if ($this->worker instanceof NotificationDeliveryWorker) {
            return $this->worker;
        }

        $siteUrl = getenv('SITEURL');
        $email = new SmtpNotificationChannel(
            new DatabaseNotificationEmailRecipientResolver($this->db),
            new EnvironmentNotificationSecretResolver(),
            new SocketSmtpTransport(),
            $siteUrl === false ? '' : $siteUrl
        );
        $https = new CurlNotificationHttpTransport();
        $secrets = new EnvironmentNotificationSecretResolver();
        $this->worker = new NotificationDeliveryWorker(
            new DatabaseNotificationDeliveryQueue($this->db),
            [
                $email,
                new SignedWebhookNotificationChannel($secrets, $https),
                new BotNotificationChannel('telegram', $secrets, $https),
                new BotNotificationChannel('max', $secrets, $https),
                new SmsGatewayNotificationChannel($secrets, $https),
                new WebPushNotificationChannel(
                    new PushSubscriptionService($this->db),
                    new CurlWebPushHttpTransport()
                ),
            ],
            new NotificationDeliveryActionLinks(
                new NotificationActionTokenStore($this->db),
                $siteUrl === false ? '' : $siteUrl
            ),
            (new DatabaseNotificationRecipientResolver($this->db))->canDeliver(...)
        );
        return $this->worker;
    }

    private function httpRunDue(DateTimeImmutable $now): bool
    {
        $row = $this->db->fetchOne(
            'SELECT last_http_run_at
             FROM notification_runtime_state
             WHERE state_key = :state_key
             LIMIT 1',
            [':state_key' => self::HTTP_STATE_KEY]
        );
        $lastRun = trim((string) ($row['last_http_run_at'] ?? ''));
        if ($lastRun === '') {
            return true;
        }

        $last = new DateTimeImmutable($lastRun, new DateTimeZone('UTC'));
        return $last <= $now->modify('-' . self::HTTP_INTERVAL_SECONDS . ' seconds');
    }

    private function rememberHttpRun(DateTimeImmutable $now): void
    {
        $timestamp = $now->format('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO notification_runtime_state (state_key, last_http_run_at, updated_at)
             VALUES (:state_key, :last_http_run_at, :updated_at)
             ON DUPLICATE KEY UPDATE
                last_http_run_at = VALUES(last_http_run_at),
                updated_at = VALUES(updated_at)',
            [
                ':state_key' => self::HTTP_STATE_KEY,
                ':last_http_run_at' => $timestamp,
                ':updated_at' => $timestamp,
            ]
        );
    }

    private function acquireHttpLock(): bool
    {
        return (int) $this->db->fetchValue(
            'SELECT GET_LOCK(:lock_name, 0)',
            [':lock_name' => self::HTTP_LOCK_NAME]
        ) === 1;
    }

    private function releaseHttpLock(): void
    {
        $this->db->fetchValue(
            'SELECT RELEASE_LOCK(:lock_name)',
            [':lock_name' => self::HTTP_LOCK_NAME]
        );
    }

    private function httpWorkerId(): string
    {
        $host = (string) (gethostname() ?: 'host');
        $fingerprint = substr(hash('sha256', $host), 0, 12);
        return 'notifications-http-' . $fingerprint . '-' . max(1, (int) getmypid());
    }

    /** @return array{locked:bool,throttled:bool,claimed:int,sent:int,retry:int,failed:int} */
    private function emptyHttpResult(bool $locked, bool $throttled): array
    {
        return [
            'locked' => $locked,
            'throttled' => $throttled,
            'claimed' => 0,
            'sent' => 0,
            'retry' => 0,
            'failed' => 0,
        ];
    }
}
