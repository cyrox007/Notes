<?php

declare(strict_types=1);

namespace App\Sockets;

use App\Handlers\SocketTicket;
use App\Models\UserModel;
use App\Services\LicenseModuleEntitlementService;
use App\Services\LicenseRuntimePolicy;
use App\Services\MaintenanceModeService;
use App\Services\MessengerActivityService;
use App\Services\MessengerRealtimeRevisionService;
use App\Services\PermissionService;
use Closure;
use Core\DatabaseManager;
use Core\ModuleLifecycleStore;
use Core\ModuleRegistry;
use Core\OperatorRequestBarrier;
use Core\UserActionLog;
use Core\Version;
use RuntimeException;
use Throwable;

// Эти два класса нужны также автономным проверкам без загрузчика приложения.
require_once dirname(__DIR__, 3) . '/app/services/MaintenanceModeService.php';
require_once dirname(__DIR__, 3) . '/core/OperatorRequestBarrier.php';

/**
 * Vendor-free Messenger WebSocket runtime.
 *
 * TLS stays at the reverse proxy. This process owns the internal TCP listener,
 * RFC6455 upgrade/frame lifecycle and dispatch into the existing Messenger
 * socket handlers.
 */
final class NativeMessengerServer
{
    private const HEARTBEAT_INTERVAL_SECONDS = 5.0;
    private const HANDSHAKE_TIMEOUT_SECONDS = 10.0;
    private const FALLBACK_REVISION_CHECK_INTERVAL_SECONDS = 0.75;

    /** @var array<string,list<string>> */
    private const ALLOWED_ROUTES = [
        'PingSocket' => ['index'],
        'MessangerSocket' => [
            'get_dialogs',
            'load',
            'create_dialog',
            'message_send',
            'edit_message',
            'delete_message',
            'mark_read',
            'user_typing',
            'stop_typing',
            'activity',
        ],
        'DialogStateSocket' => ['list', 'pin', 'archive', 'mute'],
        'ReceiptSocket' => ['list', 'delivered'],
        'MediaSocket' => ['send'],
        'GroupSocket' => [
            'info',
            'refresh',
            'rename',
            'add_members',
            'remove_member',
            'set_role',
            'transfer_owner',
            'leave',
            'delete_group',
        ],
        'SearchSocket' => ['all', 'messages', 'dialogs'],
        'ForwardSocket' => ['saved', 'save_message', 'forward'],
        'ReactionSocket' => ['list', 'toggle'],
    ];

    /**
     * Actions proven not to persist user/application state. All other allowed
     * actions are treated as mutations and require a valid installation license
     * once a production trust root is configured. Activity/typing notifications
     * are ephemeral presence only and therefore remain available in read-only.
     *
     * @var array<string,list<string>>
     */
    private const READ_ONLY_ROUTES = [
        'PingSocket' => ['index'],
        'MessangerSocket' => ['get_dialogs', 'load', 'user_typing', 'stop_typing', 'activity'],
        'DialogStateSocket' => ['list'],
        'ReceiptSocket' => ['list'],
        'GroupSocket' => ['info', 'refresh'],
        'SearchSocket' => ['all', 'messages', 'dialogs'],
        'ReactionSocket' => ['list'],
    ];

    /** @var resource|null */
    private $listener = null;

    /** @var array<int,NativeSocketConnection> */
    private array $clients = [];

    /** @var array<string,array<int,SocketConnection>> */
    private array $connections = [];

    /** @var list<string> */
    private array $allowedOrigins;

    private LicenseRuntimePolicy $licensePolicy;
    private Closure $maintenanceStateResolver;
    private Closure $ticketValidator;
    private Closure $authSessionEpochChecker;
    private Closure $messengerPermissionChecker;
    private Closure $messengerEntitlementChecker;
    private Closure $userUidResolver;
    private bool $running = false;
    private float $lastHeartbeatAt = 0.0;
    private float $lastFallbackRevisionCheckAt = 0.0;
    private int $lastFallbackRevision = 0;
    private ?MessengerRealtimeRevisionService $fallbackRevisionService = null;
    private ?MessengerActivityService $activityService = null;
    private float $lastActivitySnapshotAt = 0.0;

    /**
     * @param list<string> $allowedOrigins
     */
    public function __construct(
        private string $host,
        private int $port,
        array $allowedOrigins,
        private int $maxConnections = 256,
        private int $maxPayloadBytes = SocketFrameCodec::DEFAULT_MAX_PAYLOAD_BYTES,
        ?LicenseRuntimePolicy $licensePolicy = null,
        ?callable $ticketValidator = null,
        ?callable $messengerPermissionChecker = null,
        ?callable $userUidResolver = null,
        ?callable $maintenanceStateResolver = null,
        ?callable $messengerEntitlementChecker = null,
        ?callable $authSessionEpochChecker = null
    ) {
        if ($this->port < 1 || $this->port > 65535) {
            throw new RuntimeException('Некорректный порт WebSocket listener');
        }
        if ($this->maxConnections < 1 || $this->maxConnections > 10000) {
            throw new RuntimeException('Некорректный лимит WebSocket-соединений');
        }
        if ($this->maxPayloadBytes < 1024 || $this->maxPayloadBytes > 16_777_216) {
            throw new RuntimeException('Некорректный лимит WebSocket payload');
        }

        $normalized = [];
        foreach ($allowedOrigins as $origin) {
            $origin = rtrim(trim((string) $origin), '/');
            if ($origin !== '') {
                $normalized[$origin] = true;
            }
        }
        $this->allowedOrigins = array_keys($normalized);
        $this->licensePolicy = $licensePolicy ?? new LicenseRuntimePolicy();
        $this->maintenanceStateResolver = $maintenanceStateResolver !== null
            ? Closure::fromCallable($maintenanceStateResolver)
            : static fn (): array => (new MaintenanceModeService())->state();
        $this->ticketValidator = $ticketValidator !== null
            ? Closure::fromCallable($ticketValidator)
            : static fn (string $ticket): ?array => SocketTicket::validateClaims($ticket);
        $this->authSessionEpochChecker = $authSessionEpochChecker !== null
            ? Closure::fromCallable($authSessionEpochChecker)
            : static function (int $userId, int $epoch): bool {
                $user = UserModel::select(
                    'is_active', 'account_status', 'auth_session_epoch'
                )->where('id', '=', $userId)->first();
                return $user
                    && (int) $user->is_active === 1
                    && (string) $user->account_status === 'active'
                    && \Core\SessionSecurity::matchesAuthSessionEpoch(
                        $epoch, $user->auth_session_epoch ?? null
                    );
            };
        $this->messengerPermissionChecker = $messengerPermissionChecker !== null
            ? Closure::fromCallable($messengerPermissionChecker)
            : static fn (int $userId): bool => (new PermissionService())->hasPermission($userId, 'messenger.use');
        $this->messengerEntitlementChecker = $messengerEntitlementChecker !== null
            ? Closure::fromCallable($messengerEntitlementChecker)
            : static fn (): bool => (new LicenseModuleEntitlementService())
                ->isFeatureEntitled('workspace.messenger');
        $this->userUidResolver = $userUidResolver !== null
            ? Closure::fromCallable($userUidResolver)
            : static function (int $userId): ?string {
                $user = UserModel::select('uid')->where('id', '=', $userId)->first();
                return $user && !empty($user->uid) ? (string) $user->uid : null;
            };
    }

    public function run(): void
    {
        $lease = OperatorRequestBarrier::sharedOperation(new MaintenanceModeService());
        if ($lease === false) throw new RuntimeException('Запуск WebSocket отложен: выполняется обслуживание');
        try {
            $this->bootLifecycleStore();
            $this->listener = $this->createListener();
            $this->running = true;
            $this->lastHeartbeatAt = microtime(true);
            $this->lastFallbackRevisionCheckAt = $this->lastHeartbeatAt;
            $this->initializeFallbackRevisionBridge();
        } finally {
            OperatorRequestBarrier::finishOperation($lease);
        }
        $this->installSignalHandlers();

        $startedMessage = sprintf(
            'Внутренний WebSocket listener запущен: tcp://%s:%d; pid=%d; max_connections=%d; max_payload=%d байт',
            $this->host,
            $this->port,
            getmypid(),
            $this->maxConnections,
            $this->maxPayloadBytes
        );
        error_log($startedMessage);
        if (defined('STDOUT')) {
            fwrite(STDOUT, '[RUNNING] WebSocket-сервер — ' . $startedMessage . PHP_EOL);
            fwrite(STDOUT, '[INFO] Для остановки нажмите Ctrl+C или используйте настроенный менеджер процессов.' . PHP_EOL);
        }

        try {
            while ($this->running) {
                $this->iterate();
            }
        } finally {
            $this->shutdown();
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /**
     * Dispatch one already-authenticated realtime payload through the same
     * allow-list, maintenance/license gates and Messenger handlers used by the
     * WebSocket runtime. HTTP long-poll fallback supplies an in-process
     * SocketConnection and its own connection map.
     *
     * @param array<string,array<int,SocketConnection>>|null $connections
     */
    public function dispatchTransportMessage(
        SocketConnection $client,
        string $message,
        ?array $connections = null,
        string $transport = 'websocket'
    ): void {
        $this->dispatchText($client, $message, $connections, $transport);
    }

    public function isDurableMutationAction(string $action): bool
    {
        if (substr_count($action, ':') !== 1) {
            return false;
        }
        [$className, $methodName] = explode(':', $action, 2);
        return isset(self::ALLOWED_ROUTES[$className])
            && in_array($methodName, self::ALLOWED_ROUTES[$className], true)
            && !$this->isReadOnlyAction($className, $methodName);
    }

    private function bootLifecycleStore(): void
    {
        DatabaseManager::resetInstance();
        ModuleRegistry::boot(
            SITEPATH . '/modules',
            Version::VERSION,
            new ModuleLifecycleStore(
                DatabaseManager::getInstance(),
                new LicenseModuleEntitlementService(),
            )
        );
    }

    /** @return resource */
    private function createListener()
    {
        $host = trim($this->host, '[]');
        $displayHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $errno = 0;
        $errstr = '';
        $listener = @stream_socket_server(
            sprintf('tcp://%s:%d', $displayHost, $this->port),
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );
        if (!is_resource($listener)) {
            throw new RuntimeException(sprintf(
                'Не удалось запустить WebSocket listener на %s:%d: %s (%d)',
                $this->host,
                $this->port,
                $errstr !== '' ? $errstr : 'неизвестная ошибка сокета',
                $errno
            ));
        }
        stream_set_blocking($listener, false);
        return $listener;
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        foreach (['SIGTERM', 'SIGINT', 'SIGHUP'] as $signalName) {
            if (!defined($signalName)) {
                continue;
            }
            $signal = constant($signalName);
            if (!is_int($signal)) {
                continue;
            }
            pcntl_signal($signal, function (): void {
                $this->stop();
            });
        }
    }

    private function iterate(): void
    {
        if (!is_resource($this->listener)) {
            throw new RuntimeException('WebSocket listener недоступен');
        }

        $read = [$this->listener];
        $write = [];
        foreach ($this->clients as $client) {
            $stream = $client->stream();
            if (!is_resource($stream) || $client->isDestroyed()) {
                continue;
            }
            if (!$client->isClosing()) {
                $read[] = $stream;
            }
            if ($client->hasPendingOutput()) {
                $write[] = $stream;
            }
        }

        $except = null;
        $selected = @stream_select($read, $write, $except, 0, 200_000);
        if ($selected === false) {
            $this->tick();
            return;
        }

        foreach ($read as $stream) {
            if ($stream === $this->listener) {
                try {
                    $this->acceptPendingClients();
                } catch (Throwable $e) {
                    error_log('Native WebSocket accept failure: ' . $e->getMessage());
                }
                continue;
            }
            $id = get_resource_id($stream);
            $client = $this->clients[$id] ?? null;
            if ($client === null) {
                continue;
            }
            try {
                $this->readClient($client);
            } catch (Throwable $e) {
                error_log(sprintf('Native WebSocket client read failure (%d): %s', $id, $e->getMessage()));
                $this->dropClient($client);
            }
        }

        foreach ($write as $stream) {
            if (!is_resource($stream)) {
                continue;
            }
            $id = get_resource_id($stream);
            $client = $this->clients[$id] ?? null;
            if ($client === null) {
                continue;
            }
            try {
                $this->flushClient($client);
            } catch (Throwable $e) {
                error_log(sprintf('Native WebSocket client write failure (%d): %s', $id, $e->getMessage()));
                $this->dropClient($client);
            }
        }

        $this->tick();
    }

    private function acceptPendingClients(): void
    {
        if (!is_resource($this->listener)) {
            return;
        }

        while (true) {
            $stream = @stream_socket_accept($this->listener, 0);
            if (!is_resource($stream)) {
                return;
            }

            if (count($this->clients) >= $this->maxConnections) {
                @fwrite(
                    $stream,
                    "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"
                );
                @fclose($stream);
                continue;
            }

            $client = new NativeSocketConnection($stream);
            $this->clients[$client->id()] = $client;
        }
    }

    private function readClient(NativeSocketConnection $client): void
    {
        if ($client->isClosing() || $client->isDestroyed()) {
            return;
        }

        $stream = $client->stream();
        if (!is_resource($stream)) {
            $this->dropClient($client);
            return;
        }

        $chunk = @fread($stream, 65536);
        if ($chunk === false) {
            $this->dropClient($client);
            return;
        }
        if ($chunk === '') {
            if (feof($stream)) {
                $this->dropClient($client);
            }
            return;
        }

        $client->appendInput($chunk);

        if (!$client->handshakeComplete) {
            if (!$this->processHandshake($client)) {
                return;
            }
        }

        if ($client->handshakeComplete && $client->inputBuffer() !== '' && !$client->isClosing()) {
            $this->processFrames($client);
        }
    }

    private function processHandshake(NativeSocketConnection $client): bool
    {
        try {
            $lease = OperatorRequestBarrier::sharedOperation(new MaintenanceModeService());
        } catch (Throwable $error) {
            error_log('Не удалось проверить барьер подключения WebSocket: ' . get_debug_type($error));
            $lease = false;
        }
        if ($lease === false) {
            $client->rejectHttp(503, 'Service Unavailable');
            return false;
        }
        try {
            return $this->processAdmittedHandshake($client);
        } finally {
            OperatorRequestBarrier::finishOperation($lease);
        }
    }

    private function processAdmittedHandshake(NativeSocketConnection $client): bool
    {
        try {
            $handshake = SocketHandshake::tryParse($client->inputBuffer());
        } catch (Throwable $e) {
            error_log('Native WebSocket handshake parse failed: ' . $e->getMessage());
            $client->rejectHttp(400, 'Bad Request');
            return false;
        }

        if ($handshake === null) {
            return false;
        }

        $client->consumeInput((int) $handshake['consumed']);
        $origin = rtrim((string) ($handshake['origin'] ?? ''), '/');
        if ($this->allowedOrigins !== [] && ($origin === '' || !in_array($origin, $this->allowedOrigins, true))) {
            error_log('Rejected WebSocket origin: ' . ($origin !== '' ? $origin : '[missing]'));
            $client->rejectHttp(403, 'Forbidden');
            return false;
        }

        $query = is_array($handshake['query'] ?? null) ? $handshake['query'] : [];
        $ticketValue = $query['ticket'] ?? '';
        $ticket = is_scalar($ticketValue) ? (string) $ticketValue : '';

        try {
            $claims = ($this->ticketValidator)($ticket);
        } catch (Throwable $e) {
            error_log('WebSocket ticket validation failed: ' . $e->getMessage());
            $client->rejectHttp(403, 'Forbidden');
            return false;
        }

        // Внешние испытательные транспорты используют прежний валидатор int.
        // Реальный слушатель всегда получает подписанные claims с эпохой.
        $userId = is_array($claims) ? ($claims['user_id'] ?? null) : $claims;
        $authEpoch = is_array($claims) ? ($claims['auth_session_epoch'] ?? null) : null;
        if (!is_int($userId) || $userId < 1
            || ($authEpoch !== null && (!is_int($authEpoch) || $authEpoch < 1))
        ) {
            $client->rejectHttp(403, 'Forbidden');
            return false;
        }

        if ($authEpoch !== null && !$this->authSessionEpochActive($userId, $authEpoch)) {
            $client->rejectHttp(403, 'Forbidden');
            return false;
        }

        if (!$this->messengerEntitled() || !$this->canUseMessenger($userId)) {
            $client->rejectHttp(403, 'Forbidden');
            return false;
        }

        try {
            $userUid = ($this->userUidResolver)($userId);
        } catch (Throwable $e) {
            error_log('WebSocket user lookup failed: ' . $e->getMessage());
            $client->rejectHttp(503, 'Service Unavailable');
            return false;
        }
        if (!is_string($userUid) || trim($userUid) === '') {
            $client->rejectHttp(403, 'Forbidden');
            return false;
        }

        $client->uid = $userUid;
        $client->userId = $userId;
        $client->authSessionEpoch = $authEpoch;
        $client->authenticated = true;
        $client->handshakeComplete = true;
        $this->connections[$client->uid][$client->id()] = $client;

        $client->queueRaw((string) $handshake['response']);
        $this->sendJson($client, [
            'action' => 'Authorized',
            'user_uid' => $client->uid,
        ]);
        $this->sendReadOnlyLicenseState($client);

        return true;
    }

    private function processFrames(NativeSocketConnection $client): void
    {
        try {
            $frames = $client->decodeFrames($this->maxPayloadBytes);
        } catch (Throwable $e) {
            error_log('Rejected WebSocket frame: ' . $e->getMessage());
            $client->closeWithCode(1002, 'Protocol error');
            return;
        }

        foreach ($frames as $frame) {
            if ($client->isClosing() || $client->isDestroyed()) {
                return;
            }

            $opcode = (int) $frame['opcode'];
            $payload = (string) $frame['payload'];
            $fin = (bool) $frame['fin'];

            if ($opcode === SocketFrameCodec::OPCODE_PING) {
                $client->sendPong($payload);
                if ($client->isClosing()) {
                    return;
                }
                continue;
            }
            if ($opcode === SocketFrameCodec::OPCODE_PONG) {
                continue;
            }
            if ($opcode === SocketFrameCodec::OPCODE_CLOSE) {
                try {
                    $close = SocketFrameCodec::decodeClosePayload($payload);
                } catch (Throwable $e) {
                    $code = str_contains($e->getMessage(), 'UTF-8') ? 1007 : 1002;
                    $client->closeWithCode($code, 'Invalid close frame');
                    return;
                }
                $client->closeWithCode($close['code'] ?? 1000, $close['reason']);
                return;
            }
            if ($opcode === SocketFrameCodec::OPCODE_BINARY) {
                $client->closeWithCode(1003, 'Binary messages are not supported');
                return;
            }

            if ($opcode === SocketFrameCodec::OPCODE_TEXT) {
                if ($client->fragmentOpcode !== null) {
                    $client->closeWithCode(1002, 'Unexpected data frame');
                    return;
                }
                if ($fin) {
                    $this->dispatchText($client, $payload);
                    if ($client->isClosing() || $client->isDestroyed()) {
                        return;
                    }
                    continue;
                }
                $client->fragmentOpcode = SocketFrameCodec::OPCODE_TEXT;
                $client->fragmentBuffer = $payload;
                continue;
            }

            if ($opcode === SocketFrameCodec::OPCODE_CONTINUATION) {
                if ($client->fragmentOpcode === null) {
                    $client->closeWithCode(1002, 'Unexpected continuation');
                    return;
                }
                $client->fragmentBuffer .= $payload;
                if (strlen($client->fragmentBuffer) > $this->maxPayloadBytes) {
                    $client->closeWithCode(1009, 'Message too large');
                    return;
                }
                if ($fin) {
                    $message = $client->fragmentBuffer;
                    $client->fragmentBuffer = '';
                    $client->fragmentOpcode = null;
                    $this->dispatchText($client, $message);
                    if ($client->isClosing() || $client->isDestroyed()) {
                        return;
                    }
                }
            }
        }
    }

    /**
     * @param array<string,array<int,SocketConnection>>|null $connections
     */
    private function dispatchText(
        SocketConnection $client,
        string $message,
        ?array $connections = null,
        string $transport = 'websocket'
    ): void
    {
        // Даже чтение диалога и временная активность могут обновлять БД.
        // Не держим блокировку между сообщениями постоянного соединения.
        try {
            $lease = OperatorRequestBarrier::sharedOperation(new MaintenanceModeService());
        } catch (Throwable $error) {
            error_log('Не удалось проверить барьер WebSocket: ' . get_debug_type($error));
            $lease = false;
        }
        if ($lease === false) {
            $this->sendJson($client, [
                'action' => 'MaintenanceMode',
                'message' => 'Workspace временно недоступен из-за обслуживания.',
            ]);
            return;
        }
        try {
            $this->dispatchAdmittedText($client, $message, $connections, $transport);
        } finally {
            OperatorRequestBarrier::finishOperation($lease);
        }
    }

    private function dispatchAdmittedText(
        SocketConnection $client,
        string $message,
        ?array $connections = null,
        string $transport = 'websocket'
    ): void
    {
        if (preg_match('//u', $message) !== 1) {
            $client->closeWithCode(1007, 'Invalid UTF-8');
            return;
        }

        if (!$client->authenticated || $client->uid === null || $client->userId === null) {
            $client->closeWithCode(1008, 'Authentication required');
            return;
        }

        if (!$this->messengerEntitled()) {
            $this->rejectUnavailableMessenger($client);
            return;
        }
        if ($client instanceof NativeSocketConnection
            && $client->authSessionEpoch !== null
            && !$this->authSessionEpochActive(
                $client->userId, $client->authSessionEpoch
            )
        ) {
            // Не отправляем старый буфер после отзыва сеанса.
            $this->dropClient($client);
            return;
        }

        if (!$this->canUseMessenger($client->userId)) {
            $client->closeWithCode(1008, 'Permission revoked');
            return;
        }

        $data = json_decode($message, true);
        if (!is_array($data) || !is_string($data['action'] ?? null)) {
            return;
        }

        $action = $data['action'];
        if (substr_count($action, ':') !== 1) {
            return;
        }

        [$className, $methodName] = explode(':', $action, 2);
        if (!isset(self::ALLOWED_ROUTES[$className])
            || !in_array($methodName, self::ALLOWED_ROUTES[$className], true)) {
            error_log('Rejected WebSocket action: ' . $action);
            return;
        }

        if (!$this->isReadOnlyAction($className, $methodName)) {
            try {
                $maintenanceState = ($this->maintenanceStateResolver)();
            } catch (Throwable $e) {
                error_log('WebSocket maintenance state evaluation failed: ' . $e->getMessage());
                $this->sendJson($client, [
                    'action' => 'MaintenanceMode',
                    'message' => 'Workspace maintenance state could not be verified safely.',
                ]);
                return;
            }
            if (!empty($maintenanceState['active'])) {
                $this->sendJson($client, [
                    'action' => 'MaintenanceMode',
                    'reason' => (string) ($maintenanceState['reason'] ?? ''),
                    'transaction_id' => $maintenanceState['transaction_id'] ?? null,
                ]);
                return;
            }

            $licenseState = $this->licensePolicy->state();
            if ($licenseState['enforced'] && !$licenseState['writable']) {
                $this->sendJson($client, [
                    'action' => 'LicenseReadOnly',
                    'code' => $licenseState['code'],
                    'message' => $licenseState['message'],
                ]);
                return;
            }
        }

        $fullClassName = __NAMESPACE__ . '\\' . $className;
        if (!class_exists($fullClassName) || !method_exists($fullClassName, $methodName)) {
            error_log('Configured WebSocket action is unavailable: ' . $action);
            return;
        }

        $payload = $data['data'] ?? [];
        if (!is_array($payload)) {
            return;
        }
        unset($payload['user_uid'], $payload['user_id'], $payload['from_user_id']);

        $mutatingAction = !$this->isReadOnlyAction($className, $methodName);
        $handlerConnections = $connections ?? $this->connections;
        try {
            $handler = new $fullClassName();
            $handler->$methodName($handlerConnections, $client, $client->uid, $payload);
            if ($mutatingAction) {
                $this->publishMutationRevision($transport);
                UserActionLog::emit(
                    $client->userId,
                    'ws.' . strtolower($className . '.' . $methodName),
                    'messenger',
                    'websocket',
                    'success',
                    null,
                    ['action' => $action, 'transport' => $transport]
                );
            }
        } catch (Throwable $e) {
            if ($mutatingAction) {
                UserActionLog::emit(
                    $client->userId,
                    'ws.' . strtolower($className . '.' . $methodName),
                    'messenger',
                    'websocket',
                    'failure',
                    null,
                    ['action' => $action, 'transport' => $transport, 'error_type' => get_debug_type($e)]
                );
            }
            error_log(sprintf('Realtime handler failure for %s via %s: %s', $action, $transport, $e->getMessage()));
        }
    }

    private function publishMutationRevision(string $transport): void
    {
        try {
            $service = $this->fallbackRevisionService ?? new MessengerRealtimeRevisionService();
            $knownRevision = $this->lastFallbackRevision;
            $revision = $service->bump();

            // Локальная мутация может безопасно продвинуть известную ревизию
            // только на один шаг. Если получился разрыв, между проверками уже
            // была внешняя HTTP Long Poll мутация. Не маскируем её локальной
            // записью: ближайший pollFallbackRevisionBridge отправит
            // sync_required всем WebSocket-клиентам.
            if (
                $this->fallbackRevisionService !== null
                && $revision === ($knownRevision + 1)
            ) {
                $this->lastFallbackRevision = $revision;
            }
        } catch (Throwable $e) {
            // Сама пользовательская мутация уже успешно завершилась. Ошибка
            // оптимизационного сигнала не должна превращать её в отказ:
            // Long Poll имеет периодическую полную сверку как страховку.
            error_log(sprintf(
                'Messenger realtime revision publish failed via %s: %s',
                $transport,
                $e->getMessage()
            ));
        }
    }

    private function isReadOnlyAction(string $className, string $methodName): bool
    {
        return isset(self::READ_ONLY_ROUTES[$className])
            && in_array($methodName, self::READ_ONLY_ROUTES[$className], true);
    }

    private function sendReadOnlyLicenseState(SocketConnection $client): void
    {
        $state = $this->licensePolicy->state();
        if (!$state['enforced'] || $state['writable']) {
            return;
        }

        $this->sendJson($client, [
            'action' => 'LicenseReadOnly',
            'code' => $state['code'],
            'message' => $state['message'],
        ]);
    }

    private function messengerEntitled(): bool
    {
        try {
            return (bool) ($this->messengerEntitlementChecker)();
        } catch (Throwable $e) {
            error_log('Проверка лицензионного разрешения Messenger завершилась ошибкой: ' . $e->getMessage());
            return false;
        }
    }

    private function rejectUnavailableMessenger(SocketConnection $client): void
    {
        $this->sendJson($client, [
            'action' => 'ModuleUnavailable',
            'module' => 'messenger',
            'message' => 'Модуль Messenger больше не разрешён текущей лицензией.',
        ]);
        $client->closeWithCode(1008, 'Messenger unavailable');
    }

    /** Проверяем право получателя непосредственно перед отправкой буфера. */
    private function admitRecipient(NativeSocketConnection $client): bool
    {
        if (!$client->authenticated) {
            return true; // До авторизации передаются только ответы рукопожатия HTTP.
        }
        if ($client->userId !== null
            && ($client->authSessionEpoch === null
                || $this->authSessionEpochActive($client->userId, $client->authSessionEpoch))
            && $this->canUseMessenger($client->userId)) {
            return true;
        }
        // Нельзя завершать соединение обычным close с допередачей старого буфера.
        // Уничтожение удаляет очередь и исключает соединение из рассылки.
        $this->dropClient($client);
        return false;
    }

    private function flushClient(NativeSocketConnection $client): void
    {
        if (!$client->authenticated) {
            $client->flush();
            return;
        }
        // Проверка прав читает БД: используем существующий короткий барьер
        // обслуживания, чтобы не читать восстанавливаемые данные.
        try {
            $lease = OperatorRequestBarrier::sharedOperation(new MaintenanceModeService());
        } catch (Throwable $error) {
            error_log('Не удалось проверить барьер отправки WebSocket: ' . $error::class);
            $lease = false;
        }
        if ($lease === false) {
            $this->dropClient($client);
            return;
        }
        try {
            if ($this->admitRecipient($client)) {
                $client->flush();
            }
        } finally {
            OperatorRequestBarrier::finishOperation($lease);
        }
    }

    private function authSessionEpochActive(int $userId, int $epoch): bool
    {
        try {
            return (bool) ($this->authSessionEpochChecker)($userId, $epoch);
        } catch (Throwable $e) {
            error_log('Проверка отзыва веб-сеанса Messenger: ' . $e::class);
            return false;
        }
    }

    private function canUseMessenger(int $userId): bool
    {
        try {
            return (bool) ($this->messengerPermissionChecker)($userId);
        } catch (Throwable $e) {
            error_log('Не удалось проверить разрешение Messenger: ' . $e::class);
            return false;
        }
    }

    /** @param array<string,mixed> $payload */
    private function sendJson(SocketConnection $connection, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            $connection->send($json);
        }
    }

    private function tick(): void
    {
        try {
            $lease = OperatorRequestBarrier::sharedOperation(new MaintenanceModeService());
        } catch (Throwable $error) {
            error_log('Не удалось проверить барьер фонового цикла WebSocket: ' . get_debug_type($error));
            $lease = false;
        }
        if ($lease === false) {
            // Закрытие транспорта не требует доступа к БД. Клиенты
            // переподключатся после обслуживания с новым состоянием.
            foreach ($this->clients as $client) {
                $this->dropClient($client);
            }
            return;
        }
        try {
            $this->tickAdmitted();
        } finally {
            OperatorRequestBarrier::finishOperation($lease);
        }
    }

    private function tickAdmitted(): void
    {
        $now = microtime(true);
        $this->pollFallbackRevisionBridge($now);
        $this->pollActivitySnapshots($now);

        foreach ($this->clients as $client) {
            $client->enforceCloseDeadline($now);
            if ($client->isDestroyed()) {
                $this->dropClient($client);
                continue;
            }
            if ($client->isClosing()) {
                continue;
            }
            if (!$client->handshakeComplete && ($now - $client->acceptedAt) >= self::HANDSHAKE_TIMEOUT_SECONDS) {
                $client->rejectHttp(408, 'Request Timeout');
            }
        }

        if (($now - $this->lastHeartbeatAt) >= self::HEARTBEAT_INTERVAL_SECONDS) {
            $this->lastHeartbeatAt = $now;

            if (!$this->messengerEntitled()) {
                foreach ($this->connections as $userConnections) {
                    foreach ($userConnections as $connection) {
                        if ($connection instanceof SocketConnection) {
                            $this->rejectUnavailableMessenger($connection);
                        }
                    }
                }
                error_log('WebSocket Messenger остановлен после отзыва лицензионного разрешения workspace.messenger');
                $this->running = false;
                return;
            }

            foreach ($this->connections as $uid => $userConnections) {
                foreach ($userConnections as $connectionId => $connection) {
                    if (!$connection instanceof NativeSocketConnection || $connection->isDestroyed()) {
                        unset($this->connections[$uid][$connectionId]);
                        continue;
                    }
                    if ($connection->isClosing() || !$this->admitRecipient($connection)) {
                        continue;
                    }
                    if ($connection->pingWithoutResponseCount >= 3) {
                        $connection->closeWithCode(1001, 'Heartbeat timeout');
                        continue;
                    }
                    $this->sendJson($connection, ['action' => 'Ping']);
                    $connection->pingWithoutResponseCount++;
                }
                if (empty($this->connections[$uid])) {
                    unset($this->connections[$uid]);
                }
            }
        }

        foreach ($this->clients as $client) {
            $client->enforceCloseDeadline($now);
            if ($client->isDestroyed()) {
                $this->dropClient($client);
            }
        }
    }

    private function initializeFallbackRevisionBridge(): void
    {
        try {
            $this->fallbackRevisionService = new MessengerRealtimeRevisionService();
            $this->lastFallbackRevision = $this->fallbackRevisionService->current();
        } catch (Throwable $e) {
            $this->fallbackRevisionService = null;
            error_log('Messenger fallback revision bridge unavailable at startup: ' . $e->getMessage());
        }
    }

    private function pollFallbackRevisionBridge(float $now): void
    {
        if ($this->fallbackRevisionService === null || $this->connections === []) {
            return;
        }
        if (($now - $this->lastFallbackRevisionCheckAt) < self::FALLBACK_REVISION_CHECK_INTERVAL_SECONDS) {
            return;
        }
        $this->lastFallbackRevisionCheckAt = $now;

        try {
            $revision = $this->fallbackRevisionService->current();
        } catch (Throwable $e) {
            error_log('Messenger fallback revision bridge check failed: ' . $e->getMessage());
            return;
        }

        if ($revision === $this->lastFallbackRevision) {
            return;
        }
        $this->lastFallbackRevision = $revision;

        foreach ($this->connections as $uid => $userConnections) {
            foreach ($userConnections as $connectionId => $connection) {
                if (!$connection instanceof NativeSocketConnection || $connection->isDestroyed()) {
                    unset($this->connections[$uid][$connectionId]);
                    continue;
                }
                if ($connection->isClosing()) {
                    continue;
                }
                $this->sendJson($connection, [
                    'action' => 'sync_required',
                    'reason' => 'http_fallback_revision',
                    'revision' => $revision,
                ]);
            }
            if (empty($this->connections[$uid])) {
                unset($this->connections[$uid]);
            }
        }
    }

    private function pollActivitySnapshots(float $now): void
    {
        if ($now - $this->lastActivitySnapshotAt < self::FALLBACK_REVISION_CHECK_INTERVAL_SECONDS) {
            return;
        }
        $this->lastActivitySnapshotAt = $now;
        $targets = [];
        $recipients = [];
        foreach ($this->clients as $client) {
            if (!$client->authenticated || $client->userId === null || $client->activityDialogUid === null
                || $client->isClosing() || $client->isDestroyed()) {
                continue;
            }
            $key = $client->userId . ':' . $client->activityDialogUid;
            $targets[$key] = ['user_id' => $client->userId, 'dialog_uid' => $client->activityDialogUid];
            $recipients[$key][] = $client;
        }
        if ($targets === []) return;

        try {
            $this->activityService ??= new MessengerActivityService();
            $snapshots = $this->activityService->snapshotsForConnectedDialogs($targets);
        } catch (Throwable $error) {
            // Отказ снимка не сбрасывает транспорт или постоянную ревизию.
            error_log('Messenger activity snapshot temporarily unavailable: ' . $error::class);
            return;
        }

        foreach ($recipients as $key => $clients) {
            $snapshot = $snapshots[$key] ?? [];
            foreach ($clients as $client) {
                if ($snapshot === $client->previousActivitySnapshot) continue;
                $client->previousActivitySnapshot = $snapshot;
                $this->sendJson($client, [
                    'action' => 'activity_snapshot',
                    'dialog_uid' => $client->activityDialogUid,
                    'activities' => array_map(static fn (array $row): array => [
                        'user_uid' => $row['user_uid'],
                        'activity' => $row['activity'],
                    ], $snapshot),
                ]);
            }
        }
    }

    private function dropClient(NativeSocketConnection $client): void
    {
        $id = $client->id();
        if ($client->uid !== null && isset($this->connections[$client->uid][$id])) {
            unset($this->connections[$client->uid][$id]);
            if (empty($this->connections[$client->uid])) {
                unset($this->connections[$client->uid]);
            }
        }
        unset($this->clients[$id]);
        $client->destroy();
    }

    private function shutdown(): void
    {
        foreach ($this->clients as $client) {
            $client->destroy();
        }
        $this->clients = [];
        $this->connections = [];

        if (is_resource($this->listener)) {
            @fclose($this->listener);
        }
        $this->listener = null;
        error_log('Native WebSocket listener stopped');
    }
}
