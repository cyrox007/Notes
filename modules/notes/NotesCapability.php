<?php

declare(strict_types=1);

namespace Modules\Notes;

use App\Helpers\CryptMethods;
use App\Services\PermissionService;
use App\Services\RolePolicyService;
use Core\DatabaseManager;
use Core\ORM;
use Core\ProfileContentProvider;
use Core\ServiceLog;
use Core\WorkspaceNoteCreator;
use Core\WorkspaceSearchDraftStorage;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class NotesCapability implements ProfileContentProvider, WorkspaceNoteCreator
{
    public function moduleId(): string
    {
        return 'notes';
    }

    /** @return list<array<string,mixed>> */
    public function ownerProfileItems(int $userId, int $limit): array
    {
        $limit = max(1, min(50, $limit));
        return $this->db()->fetchAll(
            'SELECT uid, notename AS title, is_profile_public, updated_note AS updated_at
             FROM notes
             WHERE user_id = :user_id AND is_deleted = 0
             ORDER BY updated_note DESC
             LIMIT ' . $limit,
            [':user_id' => $userId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function publicProfileItems(int $userId, int $limit): array
    {
        if (!(new PermissionService($this->db()))->hasPermission($userId, 'notes.use')) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        return $this->db()->fetchAll(
            'SELECT uid, notename AS title, updated_note AS updated_at
             FROM notes
             WHERE user_id = :user_id AND is_deleted = 0 AND is_profile_public = 1
             ORDER BY updated_note DESC
             LIMIT ' . $limit,
            [':user_id' => $userId]
        );
    }

    public function setProfileVisibility(int $userId, string $uid, bool $isPublic): void
    {
        $uid = trim($uid);
        if ($userId <= 0 || $uid === '' || strlen($uid) > 64) {
            throw new InvalidArgumentException('Некорректный объект публикации');
        }

        // Отмена публикации остаётся возможной даже после отзыва notes.use.
        if ($isPublic && !(new PermissionService($this->db()))->hasPermission($userId, 'notes.use')) {
            throw new InvalidArgumentException('Публикация заметок недоступна');
        }

        $id = $this->db()->fetchValue(
            'SELECT id FROM notes WHERE uid = :uid AND user_id = :user_id AND is_deleted = 0 LIMIT 1',
            [':uid' => $uid, ':user_id' => $userId]
        );
        if ($id === null) {
            throw new InvalidArgumentException('Объект не найден или недоступен');
        }

        $this->db()->execute(
            'UPDATE notes SET is_profile_public = :is_public WHERE id = :id AND user_id = :user_id AND is_deleted = 0',
            [':is_public' => $isPublic ? 1 : 0, ':id' => (int) $id, ':user_id' => $userId]
        );
    }

    /**
     * Общая точка чтения публикации для текста и вложений.
     * Для скачивания не выбираем зашифрованный текст заметки.
     * @return array<string,mixed>|null
     */
    public function resolvePublishedNote(int $viewerId, string $uid, bool $includeContent = false): ?array
    {
        $db = $this->db();
        $permissions = new PermissionService($db);
        if (!$permissions->hasPermission($viewerId, 'notes.use')) {
            return null;
        }
        $columns = $includeContent ? ',n.notename,n.content,n.is_encrypted,u.username AS owner' : '';
        $note = $db->fetchOne(
            'SELECT n.id,n.uid,n.user_id' . $columns
            . ' FROM notes n INNER JOIN users u ON u.id=n.user_id'
            . ' WHERE n.uid=:uid AND n.is_deleted=0 AND n.is_profile_public=1 LIMIT 1',
            [':uid' => $uid]
        );
        return $note && $permissions->hasPermission((int) $note['user_id'], 'notes.use') ? $note : null;
    }

    /** @return array<string,mixed>|null */
    public function resolveSharedNote(string $token, bool $includeContent = false): ?array
    {
        $db = $this->db();
        $columns = $includeContent
            ? ',n.notename,n.content,n.content_type,n.is_encrypted,n.created_note,n.updated_note,u.username AS owner_username'
            : '';
        $note = $db->fetchOne(
            'SELECT n.id,n.uid,n.user_id' . $columns
            . ' FROM shared_notes s'
            . ' INNER JOIN notes n ON n.id=s.note_id AND n.user_id=s.owner_id AND n.is_deleted=0'
            . ' INNER JOIN users u ON u.id=n.user_id'
            . ' WHERE s.share_token=:token AND s.shared_with_user_id IS NULL'
            . " AND s.access_type='view' AND s.is_active=1 AND (s.expires_at IS NULL OR s.expires_at>=:now) LIMIT 1",
            [':token' => $token, ':now' => date('Y-m-d H:i:s')]
        );
        return $note && (new PermissionService($db))->hasPermission((int) $note['user_id'], 'notes.use') ? $note : null;
    }

    /** @return array<string,mixed> */
    public function profileMetrics(int $userId): array
    {
        return [
            'notes_count' => max(0, (int) $this->db()->fetchValue(
                'SELECT COUNT(*) FROM notes WHERE user_id = :user_id AND is_deleted = 0',
                [':user_id' => $userId]
            )),
        ];
    }

    /** @return array{uid:string,title:string} */
    public function createWorkspaceNote(int $userId, string $title, string $content): array
    {
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }

        $db = $this->db();
        (new PermissionService($db))->requirePermission($userId, 'notes.use');

        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            $title = 'Без названия';
        }
        if (mb_strlen($title) > 255) {
            throw new InvalidArgumentException('Название заметки слишком длинное');
        }
        if (strlen($content) > 60000) {
            throw new InvalidArgumentException('Текст заметки слишком большой');
        }

        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction && !$db->beginTransaction()) {
            throw new RuntimeException('Не удалось начать создание заметки');
        }
        try {
            // Внешний владелец транзакции отвечает за её фиксацию или откат.
            WorkspaceSearchDraftStorage::lockState($db, $userId, 'notes', requireIndexAccess: true);
            $limit = (int) (new RolePolicyService($db))->effectiveValue($userId, 'notes', 'max_notes');
            if ($limit > 0) {
                $count = (int) $db->fetchValue(
                    'SELECT COUNT(*) FROM notes WHERE user_id = :user_id AND is_deleted = 0',
                    [':user_id' => $userId]
                );
                if ($count >= $limit) {
                    throw new DomainException('Достигнут лимит заметок для вашей роли', 403);
                }
            }

            $uid = bin2hex(random_bytes(16));
            try {
                $encrypted = CryptMethods::encrypt($content, $uid);
            } catch (Throwable $e) {
                ServiceLog::emit(
                    'notes.workspace_encrypt_failed',
                    'error',
                    'notes',
                    ['exception' => $e::class]
                );
                throw new RuntimeException('Не удалось безопасно сохранить заметку');
            }

            $now = date('Y-m-d H:i:s');
            if (ORM::insertRow($db, 'notes', [
                'uid' => $uid,
                'user_id' => $userId,
                'notename' => $title,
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
            WorkspaceSearchDraftStorage::advanceRevision($db, $userId, 'notes');
            if ($ownsTransaction) {
                $db->endTransaction();
            }
            return ['uid' => $uid, 'title' => $title];
        } finally {
            if ($ownsTransaction) {
                $db->endTransaction(false);
            }
        }
    }

    private function db(): DatabaseManager
    {
        return DatabaseManager::getInstance();
    }
}
