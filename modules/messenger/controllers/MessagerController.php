<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Handlers\SocketTicket;
use App\Models\UserModel;
use App\Services\MessengerMediaService;
use App\Services\MessengerService;
use App\Services\ListQuery;
use App\Services\PermissionService;
use Core\Controller;
use Core\ModuleRuntimeLoader;
use Core\Request;
use Core\WebSocketEndpoint;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

final class MessagerController extends Controller
{
    public function index(Request $request): void
    {
        $user = UserModel::select()
            ->where('id', '=', (int) $request->session('user_id'))
            ->first();

        if (!$user) {
            http_response_code(401);
            return;
        }

        $contacts = (new MessengerService())->contactPage((int) $user->id);

        $socketTicket = '';
        $socketUrl = '';
        try {
            if (WebSocketEndpoint::enabled()) {
                $socketTicket = SocketTicket::issue(
                    (int) $user->id, null,
                    (int) $request->session('auth_session_epoch', 1)
                );
                $socketUrl = WebSocketEndpoint::browserUrl();
            }
        } catch (\Throwable $e) {
            error_log('WebSocket ускоритель недоступен: ' . $e->getMessage());
        }

        $workspaceActions = ['notes' => false, 'tasks' => false, 'files' => false, 'profile' => false];
        try {
            $permissions = new PermissionService();
            $capabilities = ModuleRuntimeLoader::getInstance()->capabilities();
            $workspaceActions = [
                'notes' => $capabilities->has('workspace.notes')
                    && $permissions->hasPermission((int) $user->id, 'notes.use'),
                'tasks' => $capabilities->has('workspace.tasks')
                    && $permissions->hasPermission((int) $user->id, 'tasks.use'),
                'files' => $capabilities->has('workspace.files')
                    && $permissions->hasPermission((int) $user->id, 'files.use'),
                'profile' => $capabilities->has('workspace.profile')
                    && $permissions->hasPermission((int) $user->id, 'profile.use'),
            ];
        } catch (\Throwable $e) {
            error_log('Messenger workspace actions are unavailable: ' . $e->getMessage());
        }

        $this->render_template('@messenger/index', [
            'user' => get_object_vars($user),
            'contacts' => $contacts['items'],
            'contacts_next_page' => $contacts['next_page'],
            'workspace_actions' => $workspaceActions,
            'socket_ticket' => $socketTicket,
            'socket_url' => $socketUrl,
        ]);
    }

    /**
     * Issue a short-lived ticket from the authenticated HTTP session.
     */
    public function contacts(Request $request): void
    {
        $user = UserModel::select('id', 'is_active')
            ->where('id', '=', (int) $request->session('user_id', 0))->first();
        if (!$user || (int) $user->is_active !== 1) {
            $this->jsonError('Пользователь недоступен', 403);
            return;
        }
        $page = ListQuery::pageNumber($request->get('page', 1));
        $search = htmlspecialchars_decode((string) $request->get('q', ''), ENT_QUOTES);
        $this->responseJson(['success'=>true, ...(new MessengerService())->contactPage((int) $user->id, $page, $search)]);
    }

    public function socketTicket(Request $request): void
    {
        $userId = (int) $request->session('user_id');
        if ($userId <= 0) {
            http_response_code(401);
            $this->responseJson([
                'status' => 'error',
                'message' => 'Требуется авторизация',
            ]);
            return;
        }

        $user = UserModel::select('id', 'is_active')
            ->where('id', '=', $userId)
            ->first();

        if (!$user || (int) $user->is_active !== 1) {
            http_response_code(403);
            $this->responseJson([
                'status' => 'error',
                'message' => 'Пользователь недоступен',
            ]);
            return;
        }

        try {
            if (!WebSocketEndpoint::enabled()) {
                http_response_code(409);
                $this->responseJson([
                    'status' => 'disabled',
                    'message' => 'WebSocket-ускоритель отключён. Messenger работает через Long Poll.',
                ]);
                return;
            }

            $this->responseJson([
                'status' => 'ok',
                'ticket' => SocketTicket::issue(
                    $userId, null, (int) $request->session('auth_session_epoch', 1)
                ),
                'expires_in' => 120,
            ]);
        } catch (\Throwable $e) {
            error_log('WebSocket ticket refresh failed: ' . $e->getMessage());
            http_response_code(503);
            $this->responseJson([
                'status' => 'error',
                'message' => 'WebSocket временно недоступен',
            ]);
        }
    }

    /**
     * Upload binary contents over HTTP into private storage.
     * Создание и публикация сообщения выполняются отдельным realtime-действием через общий transport.
     */
    public function uploadFile(Request $request): void
    {
        $userId = (int) $request->session('user_id', 0);
        $dialogUid = trim((string) $request->post('dialog_uid', ''));
        $file = $request->file('file');

        if ($userId <= 0) {
            $this->jsonError('Требуется авторизация', 401);
            return;
        }
        if ($dialogUid === '' || !is_array($file)) {
            $this->jsonError('Не выбран диалог или файл', 422);
            return;
        }

        try {
            $attachment = (new MessengerMediaService())->upload(
                $userId,
                $dialogUid,
                $file,
                filter_var($request->post('voice', false), FILTER_VALIDATE_BOOLEAN)
            );
            $this->responseJson([
                'success' => true,
                'attachment' => $attachment,
            ]);
        } catch (DomainException $e) {
            $this->jsonError($e->getMessage(), 403);
        } catch (InvalidArgumentException $e) {
            $this->jsonError($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            error_log('Messenger upload failure: ' . $e->getMessage());
            $this->jsonError('Не удалось сохранить вложение', 500);
        } catch (\Throwable $e) {
            error_log('Unexpected messenger upload failure: ' . $e->getMessage());
            $this->jsonError('Ошибка загрузки вложения', 500);
        }
    }

    /**
     * Stream an attachment only to an authenticated current dialog member.
     * Supports a single HTTP byte range so audio/video seeking works normally.
     */
    public function media(Request $request, string $uid): void
    {
        $userId = (int) $request->session('user_id', 0);
        if ($userId <= 0) {
            http_response_code(401);
            return;
        }

        try {
            $attachment = (new MessengerMediaService())->download($userId, $uid);
        } catch (DomainException) {
            http_response_code(404);
            return;
        } catch (\Throwable $e) {
            error_log('Messenger media access failure: ' . $e->getMessage());
            http_response_code(404);
            return;
        }

        $path = (string) $attachment['path'];
        $size = (int) filesize($path);
        if ($size <= 0) {
            http_response_code(404);
            return;
        }

        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');

        if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches) === 1) {
            $startPart = $matches[1];
            $endPart = $matches[2];

            if ($startPart === '' && $endPart !== '') {
                $suffixLength = (int) $endPart;
                if ($suffixLength <= 0) {
                    $this->rangeNotSatisfiable($size);
                    return;
                }
                $start = max(0, $size - $suffixLength);
            } elseif ($startPart !== '') {
                $start = (int) $startPart;
            } else {
                $this->rangeNotSatisfiable($size);
                return;
            }

            if ($endPart !== '' && $startPart !== '') {
                $end = min((int) $endPart, $size - 1);
            }

            if ($start < 0 || $start >= $size || $end < $start) {
                $this->rangeNotSatisfiable($size);
                return;
            }
            $status = 206;
        }

        $length = $end - $start + 1;
        $inline = in_array((string) $attachment['media_kind'], ['image', 'audio', 'video', 'voice'], true);
        $originalName = (string) $attachment['original_name'];
        $fallbackName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $originalName) ?: 'attachment';

        http_response_code($status);
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, no-store, max-age=0');
        header('Content-Type: ' . (string) $attachment['mime_type']);
        header('Content-Length: ' . $length);
        header(
            'Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
            . '; filename="' . $fallbackName . '"'
            . "; filename*=UTF-8''" . rawurlencode($originalName)
        );
        if ($status === 206) {
            header(sprintf('Content-Range: bytes %d-%d/%d', $start, $end, $size));
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            http_response_code(500);
            return;
        }

        try {
            if ($start > 0) {
                fseek($handle, $start);
            }
            $remaining = $length;
            while ($remaining > 0 && !feof($handle)) {
                $chunk = fread($handle, min(8192, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($handle);
        }
        exit;
    }

    private function rangeNotSatisfiable(int $size): void
    {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
    }

    private function jsonError(string $message, int $status): void
    {
        http_response_code($status);
        $this->responseJson([
            'success' => false,
            'message' => $message,
        ]);
    }
}