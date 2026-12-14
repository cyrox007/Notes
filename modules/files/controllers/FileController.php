<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\FileModel;
use App\Models\UserModel;
use App\Services\FileUploadLimitService;
use App\Services\ListQuery;
use App\Services\Files\FileUploadTypes;
use App\Services\RolePolicyService;
use App\Services\FileShareService;
use App\Services\FileLifecycleService;
use App\Services\Files\FileDownloadStream;
use Core\Controller;
use Core\DatabaseManager;
use Core\Request;
use Core\Router;
use Core\ScopedApiRead;
use Core\ScopedApiTokenProvider;
use Exception;

/**
 * Контроллер файлового менеджера.
 * Пользовательские файлы сохраняются вне document root и выдаются только
 * через getFile() после ownership-проверки.
 */
class FileController extends Controller
{
    /** Только разрешённое имя личного файла, без пути и содержимого. */
    public function readMetadataExternal(Request $request, string $uid): void
    {
        ScopedApiRead::run($request, ScopedApiTokenProvider::SCOPE_FILES_METADATA_READ, static fn (int $actor): array =>
            (new FileShareService())->readFileMetadata($actor, $uid));
    }

    public function index(Request $request): void
    {
        $user = $this->currentUser($request);
        if (!$user) {
            Router::getInstance()->redirect('authpage');
            return;
        }

        $actor = (int) $user->id;
        $file = $request->get('file');
        $focused = $file !== null;
        $folder = null;
        $breadcrumb = [['name' => 'Главная', 'id' => 0]];
        if ($focused) {
            $item = (new FileShareService())->personalFileCard($actor, $file);
            $files = $item === null ? [] : [$item];
            $page = 1;
            $hasNext = false;
            if ($item === null) {
                http_response_code(404);
            } elseif ((int) $item['parent_id'] > 0) {
                $parentId = (int) $item['parent_id'];
                $folder = ['id' => $parentId];
                $breadcrumb = $this->buildBreadcrumb($parentId, $actor);
            }
        } else {
            $page = ListQuery::pageNumber($request->get('page', 1));
            [$files, $hasNext] = $this->listingPage($actor, null, $page);
        }

        $this->renderListing($user, $files, $page, $hasNext, $folder, $breadcrumb, $focused);
    }

    public function folder(Request $request, int $folderId): void
    {
        $user = $this->currentUser($request);
        if (!$user) {
            Router::getInstance()->redirect('authpage');
            return;
        }

        $folder = FileModel::select()
            ->where('id', '=', $folderId)
            ->where('user_id', '=', $user->id)
            ->where('type', '=', 'folder')
            ->where('is_deleted', '=', 0)
            ->first();

        if (!$folder) {
            Router::getInstance()->redirect('files');
            return;
        }

        try {
            (new FileShareService())->assertActiveAncestors((array) $folder);
        } catch (\DomainException) {
            Router::getInstance()->redirect('files');
            return;
        }

        $page = ListQuery::pageNumber($request->get('page', 1));
        [$files, $hasNext] = $this->listingPage((int) $user->id, $folderId, $page);

        $this->renderListing($user, $files, $page, $hasNext, $folder, $this->buildBreadcrumb($folderId, (int) $user->id));
    }

    private function renderListing(
        object $user, array $files, int $page, bool $hasNext, array|object|null $folder,
        array $breadcrumb, bool $focused = false
    ): void {
        $uploadLimits = $this->uploadLimitContext();
        $this->render_template('@files/index', [
            'user' => $user,
            'files' => $files,
            'filesPage' => $page,
            'filesHasNextPage' => $hasNext,
            'filesFocused' => $focused,
            'current_folder' => $folder,
            'breadcrumb' => $breadcrumb,
            'can_share_files' => $this->canShareFiles((int) $user->id),
            'global_files_available' => $this->canViewGlobalFiles((int) $user->id),
            'max_upload_bytes' => $uploadLimits['configured_bytes'],
            'effective_upload_bytes' => $uploadLimits['effective_known_file_bytes'],
        ]);
    }

    /** @return array{0:array,1:bool} */
    private function listingPage(int $userId, ?int $parentId, int $page): array
    {
        $files = FileModel::select('id', 'uid', 'name', 'type', 'mime_type', 'size', 'extension')
            ->where('user_id', '=', $userId)
            ->where('parent_id', $parentId === null ? 'IS' : '=', $parentId)
            ->where('is_deleted', '=', 0)
            ->orderBy('type', 'DESC')
            ->orderBy('name', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit(ListQuery::PAGE_SIZE + 1)
            ->offset(($page - 1) * ListQuery::PAGE_SIZE)
            ->get();

        $hasNext = count($files) > ListQuery::PAGE_SIZE;
        if ($hasNext) {
            array_pop($files);
        }

        return [$files, $hasNext];
    }

    public function createFolder(Request $request): void
    {
        $user = $this->currentUser($request);
        if (!$user) {
            $this->jsonError('Unauthorized', 401);
            return;
        }

        $folderName = trim((string) $request->post('name', ''));
        $parentId = (int) $request->post('parent_id', 0);

        if ($folderName === '' || mb_strlen($folderName) > 190) {
            $this->jsonError('Некорректное имя папки', 422);
            return;
        }

        if ($parentId === 0) {
            $parentId = null;
        } else {
            $parent = FileModel::select()
                ->where('id', '=', $parentId)
                ->where('user_id', '=', $user->id)
                ->where('type', '=', 'folder')
                ->where('is_deleted', '=', 0)
                ->first();
            if (!$parent) {
                $this->jsonError('Родительская папка не найдена', 404);
                return;
            }
        }

        try {
            $newFolder = [
                'uid' => bin2hex(random_bytes(32)),
                'user_id' => $user->id,
                'parent_id' => $parentId,
                'name' => $folderName,
                'type' => 'folder',
                'mime_type' => 'directory',
                'size' => 0,
                'path' => null,
                'extension' => null,
            ];

            $dbManager = DatabaseManager::getInstance();
            $dbManager->queueInsert($newFolder, 'user_files');
            $result = $dbManager->commit();

            if ($result && is_array($result) && !empty($result[0]['last_insert_id'])) {
                $newFolder['id'] = $result[0]['last_insert_id'];
            } else {
                $createdFolder = FileModel::select()
                    ->where('uid', '=', $newFolder['uid'])
                    ->where('user_id', '=', $user->id)
                    ->first();
                if ($createdFolder) {
                    $newFolder['id'] = $createdFolder->id;
                }
            }

            $this->jsonSuccess(['message' => 'Папка создана успешно', 'folder' => $newFolder]);
        } catch (Exception $e) {
            error_log('Error creating folder: ' . $e->getMessage());
            $this->jsonError('Ошибка при создании папки', 500);
        }
    }

    public function uploadFile(Request $request): void
    {
        $user = $this->currentUser($request);
        if (!$user) {
            $this->jsonError('Unauthorized', 401);
            return;
        }

        $uploadLimitService = new FileUploadLimitService();
        if ($uploadLimitService->postLimitExceededByCurrentRequest()) {
            $this->jsonError(
                'Размер HTTP-запроса превышает PHP post_max_size. Администратору нужно согласовать лимиты в системных настройках.',
                413
            );
            return;
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file)) {
            $this->jsonError('Файл не выбран', 422);
            return;
        }

        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            $this->jsonError($this->uploadErrorMessage($uploadError), 422);
            return;
        }

        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            $this->jsonError('Некорректная загрузка файла', 422);
            return;
        }

        $size = (int) ($file['size'] ?? 0);
        $maxSize = $uploadLimitService->configuredLimitBytes();
        if ($size <= 0 || $size > $maxSize) {
            $this->jsonError('Размер файла превышает лимит ' . $this->formatBytes($maxSize), 413);
            return;
        }

        $parentId = (int) $request->post('parent_id', 0);
        if ($parentId > 0) {
            $parent = FileModel::select()
                ->where('id', '=', $parentId)
                ->where('user_id', '=', $user->id)
                ->where('type', '=', 'folder')
                ->where('is_deleted', '=', 0)
                ->first();
            if (!$parent) {
                $this->jsonError('Папка не найдена', 404);
                return;
            }
        } else {
            $parentId = null;
        }

        $uploadId = $request->post('upload_id', '');
        if (!is_string($uploadId) || ($uploadId !== '' && preg_match('/^[a-f0-9]{32}$/D', $uploadId) !== 1)) {
            $this->jsonError('Некорректный идентификатор загрузки', 422);
            return;
        }

        $originalName = basename((string) ($file['name'] ?? 'file'));
        $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        $nameWithoutExt = trim((string) pathinfo($originalName, PATHINFO_FILENAME));

        if ($extension === '' || !array_key_exists($extension, FileUploadTypes::ALLOWED_UPLOADS)) {
            $this->jsonError('Файлы данного типа запрещены', 415);
            return;
        }

        $mimeType = FileUploadTypes::detectMime($tmpName, $extension);
        if ($mimeType === '' || !in_array($mimeType, FileUploadTypes::ALLOWED_UPLOADS[$extension], true)) {
            $this->jsonError('Расширение файла не соответствует его содержимому', 415);
            return;
        }

        $storageRoot = $this->privateStorageRoot();
        $userDir = $storageRoot . DIRECTORY_SEPARATOR . 'file_manager' . DIRECTORY_SEPARATOR . (int) $user->id . DIRECTORY_SEPARATOR . 'files';
        if (!is_dir($userDir) && !mkdir($userDir, 0700, true) && !is_dir($userDir)) {
            $this->jsonError('Не удалось подготовить защищённое хранилище', 500);
            return;
        }

        $storedName = bin2hex(random_bytes(24)) . '.' . $extension;
        $filePath = $userDir . DIRECTORY_SEPARATOR . $storedName;

        try {
            if (!move_uploaded_file($tmpName, $filePath)) {
                throw new Exception('Failed to move uploaded file');
            }
            @chmod($filePath, 0600);

            $newFile = [
                'uid' => bin2hex(random_bytes(32)),
                'user_id' => $user->id,
                'parent_id' => $parentId,
                'name' => $nameWithoutExt !== '' ? mb_substr($nameWithoutExt, 0, 190) : 'file',
                'type' => $this->detectFileType($extension, $mimeType),
                'mime_type' => $mimeType,
                'size' => $size,
                'path' => $filePath,
                'extension' => $extension,
            ];

            $result = (new FileLifecycleService())->registerUploadedFile($newFile,
                $uploadId === '' ? null : 'file-upload:' . $uploadId);
            $fileId = $result['id'];
            $newFile['uid'] = $result['uid'];
            if ($result['replayed']) {
                // Повторная передача не заменяет ранее сохранённый файл.
                if (!@unlink($filePath)) error_log('Не удалось удалить временный повтор загрузки');
            }

            $publicFile = [
                'id' => $fileId,
                'uid' => $newFile['uid'],
                'parent_id' => $newFile['parent_id'],
                'name' => $newFile['name'],
                'type' => $newFile['type'],
                'mime_type' => $newFile['mime_type'],
                'size' => $newFile['size'],
                'extension' => $newFile['extension'],
            ];
            $this->jsonSuccess(['message' => 'Файл загружен успешно', 'file' => $publicFile]);
        } catch (\Throwable $e) {
            error_log('Error uploading file: ' . $e->getMessage());
            if (is_file($filePath)) {
                @unlink($filePath);
            }
            $status = $e instanceof \InvalidArgumentException ? 422
                : ($e instanceof \DomainException && in_array($e->getCode(), [401, 403, 404], true) ? $e->getCode() : 500);
            $this->jsonError($status === 500 ? 'Ошибка при загрузке файла' : $e->getMessage(), $status);
        }
    }

    public function rename(Request $request): void
    {
        $user = $this->currentUser($request);
        if (!$user) {
            $this->jsonError('Unauthorized', 401);
            return;
        }

        $fileId = (int) $request->post('id', 0);
        $newName = trim((string) $request->post('name', ''));
        if ($fileId <= 0 || $newName === '' || mb_strlen($newName) > 190) {
            $this->jsonError('Неверные данные', 422);
            return;
        }

        $file = FileModel::select()->where('id', '=', $fileId)->where('user_id', '=', $user->id)->first();
        if (!$file) {
            $this->jsonError('Файл не найден', 404);
            return;
        }

        try {
            $dbManager = DatabaseManager::getInstance();
            $dbManager->queueUpdate(['name' => $newName], 'user_files', $fileId);
            $dbManager->commit();
            $this->jsonSuccess(['message' => 'Переименовано успешно']);
        } catch (Exception $e) {
            error_log('Error renaming file: ' . $e->getMessage());
            $this->jsonError('Ошибка при переименовании', 500);
        }
    }

    public function getFile(Request $request, int $fileId): void
    {
        $user = $this->currentUser($request);
        if (!$user) {
            http_response_code(403);
            echo 'Forbidden';
            return;
        }

        $file = FileModel::select()
            ->where('id', '=', $fileId)
            ->where('user_id', '=', $user->id)
            ->where('is_deleted', '=', 0)
            ->first();

        if ($file) {
            try {
                (new FileShareService())->assertActiveAncestors((array) $file);
            } catch (\DomainException) {
                $file = null;
            }
        }
        $this->serveFile($file);
    }

    public function publishedFile(Request $request, string $uid): void
    {
        try {
            $file = (new FileShareService())->resolvePublishedFile($uid, (int) $request->session('user_id', 0));
        } catch (\DomainException $error) {
            header('Cache-Control: private, no-store, max-age=0');
            http_response_code($error->getCode() === 404 ? 404 : 403);
            return;
        }
        $this->serveFile((object) $file);
    }

    private function serveFile(?object $file): void
    {
        if (!$file || $file->type === 'folder' || empty($file->path)) {
            http_response_code(404);
            echo 'File not found';
            return;
        }

        $fullPath = $this->resolveStoredPath((string) $file->path);
        if ($fullPath === null || !is_file($fullPath)) {
            http_response_code(404);
            echo 'File not found on disk';
            return;
        }

        $safeName = str_replace(["\r", "\n", '"', '\\'], '_', (string) $file->name);
        if ($safeName === '') {
            $safeName = 'file';
        }
        $extension = preg_replace('/[^a-z0-9]+/i', '', (string) $file->extension);
        $downloadName = $safeName . ($extension !== '' ? '.' . $extension : '');
        $disposition = in_array((string) $file->type, ['image', 'audio', 'video'], true) ? 'inline' : 'attachment';

        try {
            $stream = FileDownloadStream::open($fullPath);
        } catch (\DomainException) {
            http_response_code(404);
            echo 'File not found on disk';
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . (string) $file->mime_type);
        header('Content-Length: ' . (string) filesize($fullPath));
        header('Content-Disposition: ' . $disposition . '; filename="' . $downloadName . '"');
        header('Cache-Control: private, no-store, max-age=0');
        FileDownloadStream::send($stream);
        exit;
    }

    private function currentUser(Request $request): ?object
    {
        $userId = (int) $request->session('user_id', 0);
        return $userId > 0 ? UserModel::select()->where('id', '=', $userId)->first() : null;
    }

    private function privateStorageRoot(): string
    {
        $configured = getenv('PRIVATE_STORAGE_PATH');
        $root = is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : dirname(SITEPATH) . DIRECTORY_SEPARATOR . 'notes-private-storage';
        return rtrim($root, DIRECTORY_SEPARATOR);
    }

    private function resolveStoredPath(string $storedPath): ?string
    {
        $candidate = $this->isAbsolutePath($storedPath)
            ? $storedPath
            : rtrim(SITEPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($storedPath, '/\\');

        $realPath = realpath($candidate);
        if ($realPath === false) {
            return null;
        }

        $allowedRoots = [];
        $privateRoot = realpath($this->privateStorageRoot());
        if ($privateRoot !== false) {
            $allowedRoots[] = rtrim($privateRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }
        $legacyRoot = realpath(rtrim(SITEPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'file_manager');
        if ($legacyRoot !== false) {
            $allowedRoots[] = rtrim($legacyRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }

        foreach ($allowedRoots as $root) {
            if (str_starts_with(rtrim($realPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $root)) {
                return $realPath;
            }
        }

        error_log('Blocked file path outside storage roots: ' . $storedPath);
        return null;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private function detectFileType(string $extension, string $mimeType): string
    {
        if (in_array($extension, ['pdf', 'djvu', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'vsd', 'vsdx', 'odt', 'ods', 'odp'], true)) return 'document';
        if (str_starts_with($mimeType, 'image/')) return 'image';
        if (str_starts_with($mimeType, 'audio/')) return 'audio';
        if (str_starts_with($mimeType, 'video/')) return 'video';
        return 'file';
    }

    private function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE => 'Файл превышает серверный лимит PHP upload_max_filesize (' . (new FileUploadLimitService())->phpUploadLimitLabel() . ')',
            UPLOAD_ERR_FORM_SIZE => 'Файл превышает допустимый размер формы',
            UPLOAD_ERR_PARTIAL => 'Файл загружен не полностью',
            UPLOAD_ERR_NO_FILE => 'Файл не выбран',
            UPLOAD_ERR_NO_TMP_DIR => 'На сервере отсутствует временная директория',
            UPLOAD_ERR_CANT_WRITE => 'Сервер не смог записать файл',
            UPLOAD_ERR_EXTENSION => 'Загрузка остановлена расширением PHP',
            default => 'Ошибка загрузки файла',
        };
    }

    /** @return array{configured_bytes:int,effective_known_file_bytes:int} */
    private function uploadLimitContext(): array
    {
        $service = new FileUploadLimitService();
        $diagnostics = $service->diagnostics();
        return [
            'configured_bytes' => (int) $diagnostics['configured_bytes'],
            'effective_known_file_bytes' => (int) $diagnostics['effective_known_file_bytes'],
        ];
    }

    private function canViewGlobalFiles(int $userId): bool
    {
        try {
            $access = new \App\Services\Files\FileSpaceAccessService(DatabaseManager::getInstance());
            return $access->decision($userId, 'global', null, 'view')['allowed'];
        } catch (\Throwable $error) {
            error_log('Не удалось проверить доступ к общим файлам: ' . $error->getMessage());
            return false;
        }
    }

    private function canShareFiles(int $userId): bool
    {
        try {
            return (bool) (new RolePolicyService())->effectiveValue($userId, 'files', 'can_share');
        } catch (\Throwable $e) {
            error_log('File share role policy evaluation failed: ' . $e->getMessage());
            return false;
        }
    }

    private function formatBytes(int $bytes): string
    {
        return $bytes >= 1024 * 1024 ? round($bytes / (1024 * 1024), 1) . ' МБ' : round($bytes / 1024, 1) . ' КБ';
    }

    /** @param array<string, mixed> $payload */
    private function jsonSuccess(array $payload = []): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => true] + $payload, JSON_UNESCAPED_UNICODE);
    }

    private function jsonError(string $message, int $status): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
    }

    private function buildBreadcrumb(int $folderId, int $userId): array
    {
        $breadcrumb = [['name' => 'Главная', 'id' => 0]];
        $folders = [];
        $currentId = $folderId;
        $visited = [];

        while ($currentId > 0 && !isset($visited[$currentId])) {
            $visited[$currentId] = true;
            $folder = FileModel::select()
                ->where('id', '=', $currentId)
                ->where('user_id', '=', $userId)
                ->where('type', '=', 'folder')
                ->where('is_deleted', '=', 0)
                ->first();
            if (!$folder) break;
            $folders[] = ['name' => $folder->name, 'id' => $folder->id];
            $currentId = (int) ($folder->parent_id ?? 0);
        }

        return array_merge($breadcrumb, array_reverse($folders));
    }
}
