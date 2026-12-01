<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\UserModel;
use App\Services\MessengerActivityService;
use App\Services\MessengerLongPollService;
use App\Services\PermissionService;
use App\Sockets\BufferedSocketConnection;
use App\Sockets\NativeMessengerServer;
use Core\Controller;
use Core\Request;
use JsonException;

final class MessengerRealtimeController extends Controller
{
    public function action(Request $request): void
    {
        $user = $this->currentUser($request);
        if ($user === null) {
            return;
        }

        $action = trim((string) $request->rawPost('action', ''));
        $rawData = (string) $request->rawPost('data', '{}');
        if ($action === '' || strlen($action) > 128 || substr_count($action, ':') !== 1) {
            $this->jsonFailure('Некорректное realtime-действие', 422);
            return;
        }

        try {
            $data = json_decode($rawData, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->jsonFailure('Некорректные данные realtime-действия', 422);
            return;
        }
        if (!is_array($data)) {
            $this->jsonFailure('Некорректные данные realtime-действия', 422);
            return;
        }

        [$server, $connection, $connections] = $this->transport($user);
        try {
            $message = json_encode(
                ['action' => $action, 'data' => $data],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $server->dispatchTransportMessage($connection, $message, $connections, 'long_poll');
        } catch (\Throwable $e) {
            error_log('Messenger long-poll action failed: ' . $e->getMessage());
            $this->jsonFailure('Не удалось выполнить действие мессенджера', 500);
            return;
        }

        if (!$this->canReturnEvents($user['id'])) {
            return;
        }
        $events = $connection->drainPayloads();
        $error = $this->actionError($action, $events);
        if ($error !== null) {
            // Внутренний обработчик сообщает об отказе событием, а не исключением.
            // Нельзя подтверждать сохранение только потому, что HTTP завершился успешно.
            $this->responseJson([
                'status' => 'error',
                'transport' => 'long_poll',
                'message' => $error,
                'events' => $events,
            ]);
            return;
        }

        $this->responseJson([
            'status' => 'ok',
            'transport' => 'long_poll',
            'events' => $events,
        ]);
    }

    /**
     * Отделяем подтверждённую запись от успешной доставки команды обработчику.
     *
     * @param list<array<string, mixed>> $events
     */
    private function actionError(string $action, array $events): ?string
    {
        foreach ($events as $event) {
            if (!in_array((string) ($event['action'] ?? ''), [
                'error', 'MaintenanceMode', 'LicenseReadOnly', 'ModuleUnavailable',
            ], true)) {
                continue;
            }

            return trim((string) ($event['message'] ?? '')) ?: 'Действие отклонено сервером';
        }

        $acknowledgements = [
            'MessangerSocket:message_send' => 'send_message',
            'MessangerSocket:edit_message' => 'message_edited',
            'MediaSocket:send' => 'send_message',
        ];
        $expected = $acknowledgements[$action] ?? null;
        if ($expected === null) {
            return null;
        }

        foreach ($events as $event) {
            if (($event['action'] ?? null) === $expected) {
                return null;
            }
        }

        return 'Не получено подтверждение сохранения сообщения';
    }

    public function poll(Request $request): void
    {
        $user = $this->currentUser($request);
        if ($user === null) {
            return;
        }

        (new MessengerActivityService())->touchPresence($user['uid']);

        $cursor = trim((string) $request->get('cursor', ''));
        if ($cursor !== '' && preg_match('/^[a-f0-9]{64}$/D', $cursor) !== 1) {
            $cursor = '';
        }

        $dialogUid = trim((string) $request->get('dialog_uid', ''));
        if ($dialogUid !== '' && preg_match('/^[A-Za-z0-9._~-]{1,128}$/D', $dialogUid) !== 1) {
            $dialogUid = '';
        }

        $revisionRaw = trim((string) $request->get('revision', ''));
        $revision = ctype_digit($revisionRaw) ? (int) $revisionRaw : null;

        $activityCursor = trim((string) $request->get('activity_cursor', ''));
        if ($activityCursor !== '' && preg_match('/^[a-f0-9]{64}$/D', $activityCursor) !== 1) {
            $activityCursor = '';
        }

        $waitSecondsRaw = trim((string) $request->get('wait_seconds', ''));
        $waitSeconds = ctype_digit($waitSecondsRaw) ? (int) $waitSecondsRaw : null;

        // Длительный запрос не должен удерживать блокировку PHP-сессии:
        // иначе тот же браузер не сможет отправить fallback-действие до завершения poll.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('X-Accel-Buffering: no');

        try {
            $wait = (new MessengerLongPollService())->waitForChange(
                (int) $user['id'],
                $cursor,
                static fn (): bool => connection_aborted() === 1,
                $revision,
                $activityCursor,
                $waitSeconds
            );
        } catch (\Throwable $e) {
            // Фоновый Long Poll не должен превращать временно неполную схему БД
            // во время установки, обновления или миграций в HTTP 5xx всей страницы.
            // Пользовательские действия по-прежнему завершаются ошибкой через action().
            error_log('Messenger long-poll временно приостановлен: ' . $e->getMessage());
            $this->responseJson([
                'status' => 'ok',
                'transport' => 'long_poll',
                'changed' => false,
                'cursor' => $cursor,
                'events' => [],
                'revision' => $revision,
                'activity_cursor' => $activityCursor,
                'suspended' => true,
                'retry_after_ms' => 3000,
            ]);
            return;
        }

        if (connection_aborted() === 1 || !$this->canReturnEvents($user['id'])) {
            return;
        }

        if (!$wait['changed']) {
            $this->responseJson([
                'status' => 'ok',
                'transport' => 'long_poll',
                'changed' => false,
                'cursor' => $wait['cursor'],
                'revision' => $wait['revision'],
                'activity_cursor' => $wait['activity_cursor'],
                'events' => [],
            ]);
            return;
        }

        [$server, $connection, $connections] = $this->transport($user);
        // Старые клиенты сохраняют полный снимок; интерфейс реестра
        // передаёт ту же страницу, которую запросил через WebSocket.
        $dialogPayload = [];
        $scope = (string) $request->get('dialog_scope', '');
        if ($scope === 'notifications') {
            $dialogPayload = ['scope'=>'notifications'];
        } elseif ($scope === 'page') {
            $dialogPayload = [
                'scope' => 'page',
                'folder' => (string) $request->get('dialog_folder', 'active'),
                'search' => htmlspecialchars_decode((string) $request->get('dialog_search', ''), ENT_QUOTES),
                'offset' => $request->get('dialog_offset', 0),
                'request_id' => (int) $request->get('dialog_request_id', 0),
                'current_dialog_uid' => $dialogUid,
            ];
        }
        $actions = [];
        if ($scope === 'notifications') {
            $actions[] = ['DialogStateSocket:list', ['scope'=>'muted']];
        } elseif ($scope !== 'page') {
            $actions[] = ['DialogStateSocket:list', []];
        }
        $actions[] = $dialogPayload === [] ? ['MessangerSocket:get_dialogs', []] : ['MessangerSocket:get_dialogs', $dialogPayload];
        if ($dialogUid !== '') {
            $actions[] = ['MessangerSocket:load', ['dialog_uid' => $dialogUid]];
            $actions[] = ['ReceiptSocket:list', ['dialog_uid' => $dialogUid]];
        }

        try {
            foreach ($actions as [$action, $data]) {
                $message = json_encode(
                    ['action' => $action, 'data' => $data],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
                $server->dispatchTransportMessage($connection, $message, $connections, 'long_poll');
            }
        } catch (\Throwable $e) {
            // Snapshot — фоновая синхронизация. Во время переключения версии
            // часть таблиц/обработчиков может быть кратковременно недоступна;
            // это не должно создавать 5xx на пользовательской странице.
            error_log('Messenger long-poll snapshot временно приостановлен: ' . $e->getMessage());
            $this->responseJson([
                'status' => 'ok',
                'transport' => 'long_poll',
                'changed' => false,
                'cursor' => $cursor,
                'events' => [],
                'revision' => $revision,
                'activity_cursor' => $activityCursor,
                'suspended' => true,
                'retry_after_ms' => 3000,
            ]);
            return;
        }

        $events = $connection->drainPayloads();
        if ($dialogUid !== '') {
            try {
                $events[] = [
                    'action' => 'activity_snapshot',
                    'dialog_uid' => $dialogUid,
                    'activities' => (new MessengerActivityService())->snapshot(
                        (string) $user['uid'],
                        $dialogUid
                    ),
                ];
            } catch (\Throwable $e) {
                error_log('Messenger activity snapshot временно недоступен: ' . $e->getMessage());
            }
        }

        // Право могло измениться во время сбора событий и снимка активности.
        if (!$this->canReturnEvents($user['id'])) {
            return;
        }
        $this->responseJson([
            'status' => 'ok',
            'transport' => 'long_poll',
            'changed' => true,
            'cursor' => $wait['cursor'],
            'revision' => $wait['revision'],
            'activity_cursor' => $wait['activity_cursor'],
            'events' => $events,
        ]);
    }

    /** Не возвращаем накопленные события после отзыва права или ошибки проверки. */
    private function canReturnEvents(int $userId): bool
    {
        try {
            if ((new PermissionService())->hasPermission($userId, 'messenger.use')) {
                return true;
            }
        } catch (\Throwable $error) {
            error_log('Не удалось проверить разрешение Messenger: ' . $error::class);
            $this->jsonFailure('Не удалось проверить право доступа', 503);
            return false;
        }
        $this->jsonFailure('Доступ к Messenger отозван', 403);
        return false;
    }

    /** @return array{id:int,uid:string}|null */
    private function currentUser(Request $request): ?array
    {
        $userId = (int) $request->session('user_id', 0);
        if ($userId <= 0) {
            $this->jsonFailure('Требуется авторизация', 401);
            return null;
        }

        $user = UserModel::select('id', 'uid', 'is_active')
            ->where('id', '=', $userId)
            ->first();

        if (!$user || (int) $user->is_active !== 1 || trim((string) $user->uid) === '') {
            $this->jsonFailure('Пользователь недоступен', 403);
            return null;
        }

        return ['id' => (int) $user->id, 'uid' => (string) $user->uid];
    }

    /**
     * @param array{id:int,uid:string} $user
     * @return array{0:NativeMessengerServer,1:BufferedSocketConnection,2:array<string,array<int,BufferedSocketConnection>>}
     */
    private function transport(array $user): array
    {
        $connection = new BufferedSocketConnection();
        $connection->authenticated = true;
        $connection->userId = $user['id'];
        $connection->uid = $user['uid'];

        // No listener is opened here. NativeMessengerServer owns the canonical
        // action allow-list, maintenance/license checks and handler dispatch;
        // HTTP fallback only supplies a different SocketConnection transport.
        $server = new NativeMessengerServer('127.0.0.1', 1, []);
        $connections = [$user['uid'] => [0 => $connection]];

        return [$server, $connection, $connections];
    }

    private function jsonFailure(string $message, int $status): void
    {
        http_response_code($status);
        $this->responseJson([
            'status' => 'error',
            'message' => $message,
        ]);
    }
}
