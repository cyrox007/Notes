<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\CryptMethods;
use App\Models\UserModel;
use App\Services\ListQuery;
use App\Services\PermissionService;
use App\Services\OfflineAccess;
use Core\MutationCommandStore;
use DomainException;
use Core\Controller;
use Core\DatabaseManager;
use Core\ORM;
use Core\Request;
use Core\Router;
use Core\ScopedApiRead;
use Core\ScopedApiTokenProvider;
use Core\WorkspaceSearchDraftStorage;
use InvalidArgumentException;
use Modules\Notes\NotesCalendarLinkProvider;
use RuntimeException;

final class NoteController extends Controller
{
    /** @var array<string,string> */
    private const SORT_COLUMNS = [
        'notename' => 'notes.notename',
        'created_note' => 'notes.created_note',
        'updated_note' => 'notes.updated_note',
    ];

    /** Только заголовок личной заметки, без расшифровки и связей. */
    public function readMetadataExternal(Request $request, string $uid): void
    {
        ScopedApiRead::run($request, ScopedApiTokenProvider::SCOPE_NOTES_METADATA_READ, static function (int $actor) use ($uid): array {
            $note = (new NotesCalendarLinkProvider())->resolveCalendarLinkTarget($actor, $uid);
            return ['uid' => $note['uid'], 'title' => $note['title']];
        });
    }

    public function index(Request $request): void
    {
        $user = $this->currentUser($request);
        $query = ListQuery::fromRequest($request, self::SORT_COLUMNS, 'created_note');
        $db = DatabaseManager::getInstance();

        $personalWhere = ['user_id = :user_id', 'is_deleted = 0'];
        $personalParams = [':user_id' => (int) $user->id];
        if ($query['q'] !== '') {
            $personalWhere[] = 'notename LIKE :q';
            $personalParams[':q'] = '%' . $query['q'] . '%';
        }
        $personalWhereSql = implode(' AND ', $personalWhere);
        $personalTotal = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM notes WHERE ' . $personalWhereSql,
            $personalParams
        );
        $personalNotes = $db->fetchAll(
            'SELECT uid,notename,created_note,updated_note,content_type
             FROM notes
             WHERE ' . $personalWhereSql . '
             ORDER BY ' . $query['sort_column'] . ' ' . $query['direction_sql'] . ', id DESC
             LIMIT ' . (int) $query['limit'] . ' OFFSET ' . (int) $query['offset'],
            $personalParams
        );

        // Административный список содержит чужие метаданные: числовая роль
        // из исторической схемы не может вернуть отозванные полномочия.
        $roles = (new PermissionService($db))->roleCodesForUser((int) $user->id);
        $isAdmin = in_array('admin', $roles, true) || in_array('superadmin', $roles, true);
        $allNotes = [];
        $allTotal = 0;
        if ($isAdmin) {
            $allWhere = ['notes.is_deleted = 0'];
            $allParams = [];
            if ($query['q'] !== '') {
                $allWhere[] = '(notes.notename LIKE :q_name OR author.username LIKE :q_user OR author.email LIKE :q_email)';
                $allParams[':q_name'] = '%' . $query['q'] . '%';
                $allParams[':q_user'] = $allParams[':q_name'];
                $allParams[':q_email'] = $allParams[':q_name'];
            }
            $allWhereSql = implode(' AND ', $allWhere);
            $allTotal = (int) $db->fetchValue(
                'SELECT COUNT(*)
                 FROM notes
                 INNER JOIN users author ON author.id = notes.user_id
                 WHERE ' . $allWhereSql,
                $allParams
            );
            $allNotes = $db->fetchAll(
                'SELECT
                    notes.uid,notes.notename,notes.created_note,notes.updated_note,notes.content_type,
                    author.username AS author_username,author.id AS author_id
                 FROM notes
                 INNER JOIN users author ON author.id = notes.user_id
                 WHERE ' . $allWhereSql . '
                 ORDER BY ' . $query['sort_column'] . ' ' . $query['direction_sql'] . ', notes.id DESC
                 LIMIT ' . (int) $query['limit'] . ' OFFSET ' . (int) $query['offset'],
                $allParams
            );
        }

        $pagination = ListQuery::pagination($query, max($personalTotal, $allTotal));
        $this->render_template('@notes/index', [
            'personalNotes' => $personalNotes,
            'allNotes' => $allNotes,
            'user' => $user,
            'isAdmin' => $isAdmin,
            'pagination' => $pagination,
        ]);
    }

    public function create(Request $request): void
    {
        $user = $this->currentUser($request);
        $uid = bin2hex(random_bytes(16));
        $name = $this->noteName((string) $request->post('notename', ''));
        $content = (string) $request->post('content', '');
        $this->assertContentLength($content);

        try {
            $encrypted = CryptMethods::encrypt($content, $uid);
        } catch (\Throwable $e) {
            error_log('Note encryption failed on create: ' . $e->getMessage());
            throw new RuntimeException('Не удалось безопасно сохранить заметку');
        }

        $now = date('Y-m-d H:i:s');
        $db = DatabaseManager::getInstance();
        $actor = (int) $user->id;
        if (!$db->beginTransaction()) {
            throw new RuntimeException('Не удалось начать создание заметки');
        }
        try {
            WorkspaceSearchDraftStorage::lockState($db, $actor, 'notes');
            if (ORM::insertRow($db, 'notes', [
                'uid' => $uid,
                'user_id' => $actor,
                'notename' => $name,
                'content' => $encrypted,
                'content_type' => 'text',
                'is_encrypted' => 1,
                'created_note' => $now,
                'updated_note' => $now,
                'is_deleted' => 0,
                'deleted_at' => null,
            ]) !== 1) {
                throw new RuntimeException('Не удалось создать заметку');
            }
            WorkspaceSearchDraftStorage::advanceRevision($db, $actor, 'notes');
            $db->endTransaction();
        } finally {
            $db->endTransaction(false);
        }

        Router::getInstance()->redirect('edit_page', 'name', ['uid' => $uid]);
    }

    public function edit(Request $request, string $uid): void
    {
        $user = $this->currentUser($request);
        $db = DatabaseManager::getInstance();
        $note = $db->fetchOne(
            'SELECT
                n.id,n.uid,n.user_id,n.notename,n.content,n.content_type,n.is_encrypted,
                n.created_note,n.updated_note,n.is_deleted,n.deleted_at,
                u.username AS author_username,u.id AS author_id
             FROM notes n
             INNER JOIN users u ON u.id = n.user_id
             WHERE n.uid = :uid AND n.user_id = :user_id AND n.is_deleted = 0
             LIMIT 1',
            [':uid' => $uid, ':user_id' => (int) $user->id]
        );
        if (!$note) {
            Router::getInstance()->redirect('notes', 'name');
            return;
        }

        try {
            $note['revision'] = $this->textRevision($note);
            $note['content'] = $this->readText($note);
        } catch (\Throwable $e) {
            error_log('Note decrypt failed for ' . $uid . ': ' . $e->getMessage());
            http_response_code(500);
            echo 'Содержимое заметки временно недоступно';
            return;
        }

        $attachments = $db->fetchAll(
            'SELECT id,file_uid,file_name,file_type,mime_type,file_size,duration,uploaded_at
             FROM note_attachments
             WHERE note_id = :note_id AND is_deleted = 0
             ORDER BY id ASC',
            [':note_id' => (int) $note['id']]
        );
        foreach ($attachments as &$attachment) {
            $attachment['formatted_size'] = $this->formatBytes((int) ($attachment['file_size'] ?? 0));
        }
        unset($attachment);

        $shareInfo = $db->fetchOne(
            'SELECT share_token,access_type,expires_at,shared_at
             FROM shared_notes
             WHERE note_id = :note_id
               AND owner_id = :owner_id
               AND shared_with_user_id IS NULL
               AND is_active = 1
               AND (expires_at IS NULL OR expires_at >= :now)
             ORDER BY id DESC
             LIMIT 1',
            [
                ':note_id' => (int) $note['id'],
                ':owner_id' => (int) $user->id,
                ':now' => date('Y-m-d H:i:s'),
            ]
        );

        $this->render_template('@notes/edit_view', [
            'user' => $user,
            'note' => $note,
            'attachments' => $attachments,
            'shareInfo' => $shareInfo ?: null,
        ]);
    }

    /** Включаем зашифрованное состояние, а не только время с точностью до секунды. */
    private function textRevision(#[\SensitiveParameter] array $note): string
    {
        return CryptMethods::revisionToken(serialize([
            'notes:text', (int) $note['id'], (string) $note['uid'], (int) $note['user_id'],
            (string) $note['notename'], (string) $note['content'], (string) $note['content_type'],
            (int) $note['is_encrypted'], (string) $note['updated_note'],
        ]));
    }

    private function readText(#[\SensitiveParameter] array $note): string
    {
        return (int) $note['is_encrypted'] === 1
            ? CryptMethods::decrypt((string) $note['content'], (string) $note['uid'])
            : (string) $note['content'];
    }

    private function textUpdateFields(string $name, string $content, string $uid): array
    {
        return ['notename' => $name, 'content' => CryptMethods::encrypt($content, $uid),
            'content_type' => 'text', 'is_encrypted' => 1, 'updated_note' => date('Y-m-d H:i:s')];
    }

    private function offlineNoteQuery(DatabaseManager $db, int $actor, string $uid): ORM
    {
        return ORM::fromTable($db, 'notes', 'n', 'n.id', 'n.uid', 'n.user_id', 'n.notename', 'n.content',
            'n.content_type', 'n.is_encrypted', 'n.updated_note', 'n.is_profile_public')
            ->where('n.uid', '=', $uid)->where('n.user_id', '=', $actor)->where('n.is_deleted', '=', 0);
    }

    private function admittedOfflineNote(DatabaseManager $db, ORM $query, string $uid): array
    {
        $note = $query->firstRowForUpdate();
        if (!$note || $note['uid'] !== $uid || $note['content_type'] !== 'text' || (int) $note['is_profile_public'] !== 0) {
            throw new DomainException('Запись недоступна для автономного редактирования', 404);
        }
        // Родительская строка и связанные записи удерживаются до COMMIT.
        if ($db->fetchOne('SELECT id FROM note_attachments WHERE note_id=:id AND is_deleted=0 LIMIT 1 FOR UPDATE',
            [':id' => $note['id']]) !== null || $db->fetchOne('SELECT id FROM shared_notes
            WHERE note_id=:id AND is_active=1 AND (expires_at IS NULL OR expires_at>CURRENT_TIMESTAMP) LIMIT 1 FOR UPDATE',
            [':id' => $note['id']]) !== null) {
            throw new DomainException('Запись недоступна для автономного редактирования', 404);
        }
        return $note;
    }

    private function offlineSnapshotOf(array $note): array
    {
        return ['revision' => $this->textRevision($note), 'notename' => (string) $note['notename'],
            'content' => $this->readText($note)];
    }

    public function offlineSnapshot(Request $request, string $uid): void
    {
        $db = DatabaseManager::getInstance();
        OfflineAccess::respond(fn (): array => (new OfflineAccess($db))->run($request, 'notes', $uid,
            fn (int $actor): array => ['success' => true, 'current' => $this->offlineSnapshotOf(
                $this->admittedOfflineNote($db, $this->offlineNoteQuery($db, $actor, $uid), $uid))]));
    }

    public function offlineUpdate(Request $request, string $uid): void
    {
        $db = DatabaseManager::getInstance();
        OfflineAccess::respond(function () use ($db, $request, $uid): array {
            $command = OfflineAccess::command($request, 'notes', $uid);
            $changes = $command['changes'];
            if (array_diff(array_keys($changes), ['notename', 'content']) !== []
                || array_filter($changes, static fn ($value): bool => !is_string($value)) !== []) {
                throw new InvalidArgumentException('Недопустимые поля заметки');
            }
            if (isset($changes['notename'])) $changes['notename'] = $this->noteName($changes['notename']);
            if (isset($changes['content'])) $this->assertContentLength($changes['content']);
            return (new OfflineAccess($db))->run($request, 'notes', $uid,
                fn (int $actor): array => $this->applyOfflineNote($db, $actor, $uid, $command, $changes), exclusiveAccount: true);
        });
    }

    private function applyOfflineNote(DatabaseManager $db, int $actor, string $uid, array $command, array $changes): array
    {
        // Барьер поисковой проекции берётся до блокировки исходной заметки.
        WorkspaceSearchDraftStorage::lockState($db, $actor, 'notes');
        $query = $this->offlineNoteQuery($db, $actor, $uid);
        $note = $this->admittedOfflineNote($db, $query, $uid);
        $current = $this->offlineSnapshotOf($note);
        $store = new MutationCommandStore();
        // Не сохранять текст или его обычный хеш в платформенной квитанции.
        $hash = CryptMethods::revisionToken('notes:offline:' . $store->requestHash([
            'revision' => $command['revision'], 'changes' => $changes]));
        $receipt = $store->acquire($db, 'user:' . $actor, $command['command_id'], 'notes',
            'note.offline.update', 'note', $uid, $hash);
        if (!$receipt['owner']) {
            $result = $store->storedResponse($receipt['record']);
        } elseif (!hash_equals($current['revision'], $command['revision'])) {
            $result = ['success' => false, 'code' => 'version_conflict', 'applied_revision' => null];
        } else {
            $name = $changes['notename'] ?? $current['notename'];
            $content = $changes['content'] ?? $current['content'];
            $updated = $this->textUpdateFields($name, $content, $uid);
            if ($query->updateMatchingRows($updated) !== 1) throw new RuntimeException('Не удалось обновить заметку');
            if ($name !== $current['notename']) {
                WorkspaceSearchDraftStorage::advanceRevision($db, $actor, 'notes');
            }
            $current = $this->offlineSnapshotOf(array_replace($note, $updated));
            $result = ['success' => true, 'code' => 'applied', 'applied_revision' => $current['revision']];
        }
        if ($receipt['owner']) {
            $store->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                $result['success'] ? MutationCommandStore::STATUS_APPLIED : MutationCommandStore::STATUS_CONFLICT, $result, null);
        }
        return $result + ['current' => $current];
    }

    public function update(Request $request, string $uid): void
    {
        $ajax = $this->expectsJsonResponse($request);
        $user = $this->currentUser($request);
        $db = DatabaseManager::getInstance();
        $revision = (string) $request->post('revision', '');

        try {
            $name = $this->noteName((string) $request->post('notename', ''));
            $content = (string) $request->post('content', '');
            $this->assertContentLength($content);
            $noteQuery = ORM::fromTable(
                $db, 'notes', 'n', 'n.id', 'n.uid', 'n.user_id', 'n.notename', 'n.content',
                'n.content_type', 'n.is_encrypted', 'n.updated_note'
            )->where('n.uid', '=', $uid)->where('n.user_id', '=', (int) $user->id)
                ->where('n.is_deleted', '=', 0);
            if (!$db->beginTransaction()) {
                throw new RuntimeException('Не удалось начать сохранение заметки');
            }

            try {
                // Барьер владельца должен предшествовать блокировке исходной заметки.
                WorkspaceSearchDraftStorage::lockState($db, (int) $user->id, 'notes');
                $note = $noteQuery->firstRowForUpdate();
                if ($note === null) {
                    $db->endTransaction(false);
                    if ($ajax) {
                        $this->respondJsonError('Заметка не найдена или недоступна', 404);
                        return;
                    }
                    Router::getInstance()->redirect('notes', 'name');
                    return;
                }

                $currentRevision = $this->textRevision($note);
                if (!hash_equals($currentRevision, $revision)) {
                    $db->endTransaction(false);
                    if ($ajax) {
                        $currentContent = $this->readText($note);
                        header('Cache-Control: no-store');
                        http_response_code(409);
                        $this->responseJson([
                            'success' => false,
                            'code' => 'version_conflict',
                            'error' => 'Сохранена другая версия заметки. Ваша правка не сохранена.',
                            'current' => [
                                'revision' => $currentRevision,
                                'notename' => (string) $note['notename'],
                                'content' => $currentContent,
                                'updated_note' => (string) $note['updated_note'],
                            ],
                        ]);
                    } else {
                        http_response_code(409);
                        header('Cache-Control: no-store');
                        echo 'Сохранена другая версия заметки. Вернитесь в редактор и сравните правки.';
                    }
                    return;
                }

                $updated = $this->textUpdateFields($name, $content, (string) $note['uid']);
                $newRevision = $this->textRevision(array_replace($note, $updated));
                if ($noteQuery->updateMatchingRows($updated) !== 1) {
                    throw new RuntimeException('Не удалось обновить заметку');
                }
                if ($name !== (string) $note['notename']) {
                    WorkspaceSearchDraftStorage::advanceRevision($db, (int) $user->id, 'notes');
                }
                $db->endTransaction();
            } finally {
                $db->endTransaction(false);
            }
        } catch (InvalidArgumentException $e) {
            if (!$ajax) throw $e;
            $this->respondJsonError($e->getMessage(), 422);
            return;
        } catch (\Throwable $e) {
            error_log('Note update failed for ' . $uid . ': ' . $e->getMessage());
            if (!$ajax) {
                throw new RuntimeException('Не удалось безопасно сохранить заметку', 0, $e);
            }
            $this->respondJsonError('Не удалось сохранить заметку', 500);
            return;
        }

        if ($ajax) {
            $this->responseJson([
                'success' => true,
                'note' => [
                    'uid' => (string) $note['uid'],
                    'notename' => $name,
                    'updated_note' => $updated['updated_note'],
                    'revision' => $newRevision,
                ],
            ]);
            return;
        }

        Router::getInstance()->redirect('notes', 'name');
    }

    public function delete(Request $request, string $uid): void
    {
        $user = $this->currentUser($request);
        $db = DatabaseManager::getInstance();
        $userId = (int) $user->id;
        if (!$db->beginTransaction()) {
            throw new RuntimeException('Не удалось начать удаление заметки');
        }
        try {
            WorkspaceSearchDraftStorage::lockState($db, $userId, 'notes');
            $query = ORM::fromTable($db, 'notes', 'n', 'n.id')
                ->where('n.uid', '=', $uid)->where('n.user_id', '=', $userId)
                ->where('n.is_deleted', '=', 0);
            $note = $query->firstRowForUpdate();
            if ($note !== null) {
                $noteId = (int) $note['id'];
                $db->execute(
                    'UPDATE note_attachments SET is_deleted = 1, deleted_at = CURRENT_TIMESTAMP
                     WHERE note_id = :note_id AND is_deleted = 0',
                    [':note_id' => $noteId]
                );
                $db->execute(
                    'UPDATE shared_notes SET is_active = 0
                     WHERE note_id = :note_id AND owner_id = :owner_id AND is_active = 1',
                    [':note_id' => $noteId, ':owner_id' => $userId]
                );
                if ($query->updateMatchingRows([
                    'is_deleted' => 1, 'deleted_at' => date('Y-m-d H:i:s'),
                ]) !== 1) {
                    throw new RuntimeException('Не удалось удалить заметку');
                }
                WorkspaceSearchDraftStorage::advanceRevision($db, $userId, 'notes');
            }
            $db->endTransaction();
        } finally {
            $db->endTransaction(false);
        }

        Router::getInstance()->redirect('notes', 'name');
    }

    private function currentUser(Request $request): UserModel
    {
        $id = (int) $request->session('user_id', 0);
        $user = $id > 0
            ? UserModel::select('id', 'uid', 'username', 'firstname', 'lastname', 'avatar', 'role', 'is_active')
                ->where('id', '=', $id)
                ->where('is_active', '=', 1)
                ->first()
            : null;
        if (!$user) {
            throw new RuntimeException('Пользователь не найден или заблокирован');
        }
        return $user;
    }

    private function noteName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '') return 'Без названия';
        if (mb_strlen($name) > 255) throw new InvalidArgumentException('Название заметки слишком длинное');
        return $name;
    }

    private function assertContentLength(string $content): void
    {
        if (strlen($content) > 60000) {
            throw new InvalidArgumentException('Текст заметки слишком большой');
        }
    }

    private function expectsJsonResponse(Request $request): bool
    {
        $requestedWith = strtolower((string) $request->server('HTTP_X_REQUESTED_WITH', ''));
        if ($requestedWith === 'xmlhttprequest') return true;

        $accept = strtolower((string) $request->server('HTTP_ACCEPT', ''));
        return str_contains($accept, 'application/json');
    }

    private function respondJsonError(string $message, int $status): void
    {
        http_response_code($status);
        $this->responseJson([
            'success' => false,
            'error' => $message,
        ]);
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $value = max(0, $bytes);
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }
        return round($value, 2) . ' ' . $units[$unit];
    }
}
