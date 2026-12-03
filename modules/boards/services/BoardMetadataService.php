<?php
declare(strict_types=1);

namespace Modules\Boards\Services;

use App\Services\AccountStateTransaction;
use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\MutationCommandStore;
use Core\ORM;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** Метаданные личных визуальных досок, независимые от Tasks. */
final class BoardMetadataService
{
    private const PAGE_SIZE = 50;
    public function __construct(private ?DatabaseManager $db = null) {}

    private function db(): DatabaseManager
    {
        return $this->db ??= DatabaseManager::getInstance();
    }

    public function listing(int $actor, string $state, string $search = '', int $page = 1): array
    {
        $this->authorize($actor);
        $search = trim($search);
        if (!in_array($state, ['active','archived','deleted'], true) || !$this->validText($search, 100)
            || $page < 1 || $page > 1000) throw new InvalidArgumentException('Некорректный фильтр досок');
        // Нужны ассоциативные строки и стабильный порядок по двум колонкам.
        $offset = ($page - 1) * self::PAGE_SIZE;
        $pattern = '%' . strtr($search, ['='=>'==','%'=>'=%','_'=>'=_']) . '%';
        $rows = $this->db()->fetchAll('SELECT uid,title,lifecycle_state,version,created_at,updated_at
            FROM visual_boards WHERE owner_user_id=:owner AND lifecycle_state=:state
            AND title LIKE :search ESCAPE \'=\' ORDER BY updated_at DESC,uid DESC LIMIT 51 OFFSET ' . $offset,
            [':owner'=>$actor, ':state'=>$state, ':search'=>$pattern]);
        return ['items'=>array_map(self::publicBoard(...), array_slice($rows, 0, self::PAGE_SIZE)),
            'page'=>$page, 'has_more'=>count($rows) > self::PAGE_SIZE];
    }

    public function show(int $actor, string $uid): array
    {
        $this->authorize($actor);
        $this->validUid($uid);
        $row = ORM::fromTable($this->db(), 'visual_boards', 'b', 'b.uid', 'b.title', 'b.lifecycle_state',
            'b.version', 'b.created_at', 'b.updated_at')->where('b.uid', '=', $uid)
            ->where('b.owner_user_id', '=', $actor)->firstRow();
        if ($row === null) throw new DomainException('Доска не найдена или недоступна', 404);
        return self::publicBoard($row);
    }

    public function change(int $actor, string $uid, string $action, string $commandId,
        ?int $expectedVersion = null, ?string $title = null, ?string $copyUid = null): array
    {
        $this->validUid($uid);
        if (!in_array($action, ['create','rename','duplicate','archive','restore','delete'], true)
            || ($action === 'create' ? $expectedVersion !== null : ($expectedVersion ?? 0) < 1)
            || in_array($action, ['create','rename'], true) !== ($title !== null)
            || ($action === 'duplicate') !== ($copyUid !== null)) throw new InvalidArgumentException('Некорректная команда доски');
        if ($title !== null && (!$this->validText($title = trim($title), 160) || $title === '')) {
            throw new InvalidArgumentException('Название: от 1 до 160 символов');
        }
        if ($copyUid !== null) {
            $this->validUid($copyUid);
            if ($uid === $copyUid) throw new InvalidArgumentException('Копии нужен новый UID');
        }
        $commands = new MutationCommandStore();
        $hash = $commands->requestHash(['uid'=>$uid,'title'=>$title,'copy_uid'=>$copyUid,'version'=>$expectedVersion]);
        $this->db()->beginTransaction();
        try {
            (new AccountStateTransaction($this->db()))->lockAccounts([$actor], false);
            $this->authorize($actor);
            $uids = $copyUid === null ? [$uid] : [$uid, $copyUid];
            sort($uids, SORT_STRING);
            $locked = [];
            foreach ($uids as $targetUid) $locked[$targetUid] = $this->lockedBoard($actor, $targetUid);
            $row = $locked[$uid];
            if ($action !== 'create' && $row === null) throw new DomainException('Доска не найдена или недоступна', 404);
            $copy = $copyUid === null ? null : $locked[$copyUid];
            $receipt = $commands->acquire($this->db(), 'user:' . $actor, $commandId, 'boards', 'board.' . $action,
                'visual_board', $uid, $hash);
            if (!$receipt['owner']) {
                $out = $commands->storedResponse($receipt['record']);
            } elseif ($row !== null && $action !== 'create' && (int) $row['version'] !== $expectedVersion) {
                $out = ['success'=>false,'error'=>'version_conflict','current_version'=>(int) $row['version']];
                $commands->complete($this->db(), (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_CONFLICT, $out, (int) $row['version']);
            } else {
                if ($action === 'create' || $action === 'duplicate') {
                    if ($action === 'duplicate' && $row['lifecycle_state'] !== 'active') {
                        throw new DomainException('Дублировать можно только активную доску', 409);
                    }
                    if (($action === 'create' && $row !== null) || $copy !== null) {
                        throw new DomainException('Идентификатор доски занят', 409);
                    }
                    $target = $copyUid ?? $uid;
                    $this->db()->execute('INSERT INTO visual_boards(uid,owner_user_id,title) VALUES(:uid,:owner,:title)',
                        [':uid'=>$target, ':owner'=>$actor, ':title'=>$title ?? $row['title']]);
                    $version = 1;
                    $state = 'active';
                } else {
                    $target = $uid;
                    [$state,$previous] = $this->transition($row, $action);
                    $this->db()->execute('UPDATE visual_boards
                        SET title=:title,lifecycle_state=:state,pre_delete_state=:previous,
                            version=version+1,updated_at=CURRENT_TIMESTAMP(6)
                        WHERE uid=:uid AND owner_user_id=:owner',
                        [':uid'=>$uid, ':owner'=>$actor, ':title'=>$title ?? $row['title'],
                            ':state'=>$state, ':previous'=>$previous]);
                    $version = (int) $row['version'] + 1;
                }
                $out = ['success'=>true,'uid'=>$target,'state'=>$state,'version'=>$version];
                $commands->complete($this->db(), (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_APPLIED, $out, $version);
            }
            $this->db()->endTransaction();
            return $out;
        } catch (Throwable $e) { $this->db()->endTransaction(false); throw $e; }
    }

    private function transition(array $row, string $action): array
    {
        $state = $row['lifecycle_state'];
        return match (true) {
            $action === 'rename' && $state === 'active' => ['active',null],
            $action === 'archive' && $state === 'active' => ['archived',null],
            $action === 'delete' && in_array($state, ['active','archived'], true) => ['deleted',$state],
            $action === 'restore' && $state === 'archived' => ['active',null],
            $action === 'restore' && $state === 'deleted'
                && in_array($row['pre_delete_state'], ['active','archived'], true) => [$row['pre_delete_state'],null],
            default => throw new DomainException('Действие недоступно для текущего состояния доски', 409),
        };
    }

    private function lockedBoard(int $actor, string $uid): ?array
    {
        $row = $this->db()->fetchOne('SELECT owner_user_id,title,lifecycle_state,pre_delete_state,version
            FROM visual_boards WHERE uid=:uid FOR UPDATE', [':uid'=>$uid]);
        if ($row !== null && (int) $row['owner_user_id'] !== $actor) {
            throw new DomainException('Доска не найдена или недоступна', 404);
        }
        return $row;
    }

    private function authorize(int $actor): void
    {
        (new PermissionService($this->db()))->requirePermission($actor, 'boards.use');
    }

    private function validUid(string $uid): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1) throw new InvalidArgumentException('Некорректный UID доски');
    }

    private function validText(string $text, int $max): bool
    {
        return mb_check_encoding($text, 'UTF-8') && mb_strlen($text) <= $max && preg_match('/[\x00-\x1F\x7F]/', $text) === 0;
    }

    private static function publicBoard(array $row): array
    {
        return ['uid'=>$row['uid'],'title'=>$row['title'],'state'=>$row['lifecycle_state'],'version'=>(int) $row['version'],
            'created_at'=>$row['created_at'],'updated_at'=>$row['updated_at']];
    }
}
