<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Helpers\CryptMethods;
use App\Models\UserModel;
use App\Services\AdminBackupService;
use App\Services\PermissionService;
use Core\Controller;
use Core\Request;
use Core\Router;
use Core\SecurityEventLog;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * Серверная граница резервного копирования: только суперпользователь,
 * пароль текущей сессии, CSRF из маршрутов и отсутствие произвольных путей.
 */
final class AdminBackupController extends Controller
{
    public function index(Request $request): void
    {
        $actor = (int) $request->session('user_id', 0);
        if (!$this->authorized($actor)) {
            http_response_code(403);
            echo 'Доступ к резервным копиям разрешён только суперпользователю';
            return;
        }

        $user = UserModel::select()->where('id', '=', $actor)->first();
        if (!$user) {
            http_response_code(401);
            return;
        }

        $flash = $request->session('admin_backup_flash');
        $request->unsetSession('admin_backup_flash');
        $backups = [];
        $error = null;
        try {
            $backups = (new AdminBackupService())->list();
        } catch (Throwable) {
            $error = 'Приватное хранилище недоступно; создание и восстановление заблокированы';
        }

        $operationToken = bin2hex(random_bytes(32));
        $request->setSession('admin_backup_operation', $operationToken);
        $this->render_template('@admin/backups', [
            'backup_operation_token' => $operationToken,
            'user' => $user,
            'backups' => $backups,
            'backup_error' => $error,
            'backup_flash' => is_array($flash) ? $flash : null,
        ]);
    }

    public function create(Request $request): void
    {
        $actor = $this->requireCurrentPassword($request);
        if ($actor === null) return;
        if (!$this->consumeOperatorOperation($request)) return;

        try {
            $this->releaseOperatorSession();
            $created = (new AdminBackupService())->create();
            $this->audit($actor, 'backup.created', 'info', $created['id']);
            $success = true;
            $message = 'Резервная копия создана и проверена: ' . $created['id'];
        } catch (Throwable $error) {
            // Источник исключения позволяет различить барьер, БД и файловый снимок
            // без публикации текста ошибки, путей хранилища и параметров запроса.
            error_log('Не удалось создать операторскую копию: ' . get_debug_type($error)
                . ' [' . basename($error->getFile()) . ':' . $error->getLine() . ']');
            $this->audit($actor, 'backup.creation_failed', 'warning');
            $success = false;
            $message = 'Создание резервной копии не завершено. Проверьте место на диске и журнал сервера.';
        }
        $this->operatorFlash($request, $actor, $success, $message);
    }

    public function verify(Request $request): void
    {
        $actor = (int) $request->session('user_id', 0);
        if (!$this->authorized($actor)) {
            http_response_code(403);
            return;
        }
        try {
            $id = (string) $request->post('backup_id', '');
            (new AdminBackupService())->verify($id);
            $this->audit($actor, 'backup.verified', 'info', $id);
            $this->flash($request, true, 'Контроль целостности копии пройден: ' . $id);
        } catch (Throwable) {
            $this->audit($actor, 'backup.verification_failed', 'warning');
            $this->flash($request, false, 'Резервная копия повреждена либо недоступна; восстановление запрещено');
        }
    }

    public function restore(Request $request): void
    {
        $actor = $this->requireCurrentPassword($request);
        if ($actor === null) return;

        if (!hash_equals('ВОССТАНОВИТЬ', (string) $request->post('confirmation', ''))) {
            $this->flash($request, false, 'Для восстановления введите слово ВОССТАНОВИТЬ');
            return;
        }
        if (!$this->consumeOperatorOperation($request)) return;
        try {
            $id = (string) $request->post('backup_id', '');
            $this->releaseOperatorSession();
            $result = (new AdminBackupService())->restore($id);
            $this->audit($actor, 'backup.restored', 'critical', $result['id']);
            $success = true;
            $message = 'Данные восстановлены. Защитная копия перед операцией: ' . $result['safety_id'];
        } catch (Throwable $error) {
            $this->audit($actor, 'backup.restore_failed', 'critical');
            error_log('Ошибка восстановления операторской копии: ' . get_debug_type($error));
            $success = false;
            $message = 'Восстановление не завершено. Не повторяйте операцию до проверки журнала и режима обслуживания.';
        }
        $this->operatorFlash($request, $actor, $success, $message);
    }

    private function consumeOperatorOperation(Request $request): bool
    {
        $expected = $request->session('admin_backup_operation');
        $submitted = $request->post('operation_token', '');
        if (!is_string($expected) || $expected === '' || !is_string($submitted)
            || !hash_equals($expected, $submitted)) {
            $this->flash($request, false, 'Запрос уже использован или устарел. Проверьте историю копий и состояние установки перед новой операцией.');
            return false;
        }
        // Сохраняется при закрытии сессии до начала операции, даже если ответ потерян.
        $request->unsetSession('admin_backup_operation');
        return true;
    }

    // Запрос уже прошёл проверку прав, пароля и CSRF. Нельзя удерживать
    // сессию во время ожидания исключительного файлового барьера: обычный
    // запрос мог получить общий барьер и ждать эту же PHP-сессию.
    private function releaseOperatorSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !session_write_close()) {
            throw new RuntimeException('Не удалось освободить сессию перед операторской операцией');
        }
    }

    private function operatorFlash(Request $request, int $actor, bool $success, string $message): void
    {
        $sessionId = session_id();
        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
            http_response_code(500);
            echo 'Не удалось восстановить сессию. Проверьте журнал операций и войдите повторно.';
            return;
        }

        // Не возвращаем старую авторизацию и не записываем результат в
        // новую или завершённую параллельным запросом сессию.
        if (!hash_equals($sessionId, session_id()) || (int) ($_SESSION['user_id'] ?? 0) !== $actor) {
            Router::getInstance()->redirect('admin_backups');
            return;
        }
        $this->flash($request, $success, $message);
    }

    private function authorized(int $actor): bool
    {
        return $actor > 0 && (new PermissionService())->hasRole($actor, 'superadmin')
            && (new PermissionService())->hasPermission($actor, 'admin.settings.manage');
    }

    private function requireCurrentPassword(Request $request): ?int
    {
        $actor = (int) $request->session('user_id', 0);
        if (!$this->authorized($actor)) {
            http_response_code(403);
            return null;
        }
        $user = UserModel::select()->where('id', '=', $actor)->first();
        $password = (string) $request->post('current_password', '');
        if (!$user || $password === ''
            || !CryptMethods::verifyPassword($password, (string) $user->password_hash)) {
            $this->audit($actor, 'backup.reauthentication_failed', 'warning');
            $this->flash($request, false, 'Неверный текущий пароль');
            return null;
        }
        return $actor;
    }

    private function audit(int $actor, string $event, string $severity, string $id = ''): void
    {
        SecurityEventLog::emit(
            $event, $severity, 'admin', 'user', $actor,
            $id !== '' ? ['backup_id' => $id] : []
        );
    }

    private function flash(Request $request, bool $success, string $message): void
    {
        $request->setSession('admin_backup_flash', [
            'type' => $success ? 'success' : 'error',
            'message' => $message,
        ]);
        Router::getInstance()->redirect('admin_backups');
    }
}
