<?php
declare(strict_types=1);

namespace Modules\Boards\Services;

use App\Services\AccountStateTransaction;
use App\Services\PermissionService;
use App\Services\LicenseService;
use Core\DatabaseManager;
use Core\BoardAutomationSourceProvider;
use App\Services\AutomationRuleService;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\DatabaseNotificationStore;
use Core\MutationCommandStore;
use Core\ModuleCapabilityRegistry;
use Core\ModuleRuntimeLoader;
use Core\ORM;
use Core\WorkspaceCalendarLinkTargetProvider;
use Core\WorkspaceSearchProvider;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** Метаданные личных визуальных досок, независимые от Tasks. */
final class BoardMetadataService implements WorkspaceCalendarLinkTargetProvider, WorkspaceSearchProvider, BoardAutomationSourceProvider
{
    private const PAGE_SIZE = 50;
    public function __construct(private ?DatabaseManager $db = null, private ?ModuleCapabilityRegistry $capabilities = null) {}

    public function automationBoards(DatabaseManager $db, int $actor, string $query, int $offset): array
    {
        (new PermissionService($db))->requirePermission($actor,'boards.use');
        $rows = ORM::fromTable($db,'visual_boards','b','b.uid','b.title')
            ->where('b.owner_user_id','=',$actor)->where('b.lifecycle_state','=','active');
        if ($query !== '') $rows->whereContainsLiteral('b.title',$query);
        return $rows->orderBy('b.uid')->offset($offset)->limit(51)->rows();
    }

    public function automationCards(DatabaseManager $db, int $actor, string $board, int $offset): array
    {
        (new PermissionService($db))->requirePermission($actor,'boards.use');
        $row = ORM::fromTable($db,'visual_boards','b','b.uid')->where('b.uid','=',$board)
            ->where('b.owner_user_id','=',$actor)->where('b.lifecycle_state','=','active')->firstRow();
        if ($row === null) throw new DomainException('Доска недоступна',404);
        $cards = array_values(array_filter((new BoardObjectService($db))->visible($board,$actor),
            static fn (array $card): bool => $card['type'] === 'resource' && $card['resource_kind'] === 'task'));
        return array_map(static fn (array $card): array => ['uid'=>$card['uid'],'task_uid'=>$card['resource_uid'],
            'color'=>$card['color']],array_slice($cards,$offset,51));
    }

    /** Источник только на активной доске владельца и с неизменённой связью. */
    public function assertAutomationCard(DatabaseManager $db, int $actor, string $board, string $object,
        string $task, ?string $color = null, bool $lock = true, int $minimumVersion = 0): void
    {
        (new PermissionService($db))->requirePermission($actor, 'boards.use');
        $query = ORM::fromTable($db, 'visual_boards', 'b', 'b.version')
            ->where('b.uid', '=', $board)->where('b.owner_user_id', '=', $actor)
            ->where('b.lifecycle_state', '=', 'active');
        $row = $lock ? $query->firstRowForUpdate() : $query->firstRow();
        if ($row === null || (int)$row['version'] < $minimumVersion) {
            throw new DomainException('Доска не найдена или недоступна', 404);
        }
        (new BoardObjectService($db))->assertTaskCard($board, $object, $task, $color, $lock);
    }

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
        $rows = $this->db()->fetchAll("SELECT uid,title,lifecycle_state,version,created_at,updated_at,'owner' AS access_role
            FROM visual_boards WHERE owner_user_id=:owner AND lifecycle_state=:state AND title LIKE :search ESCAPE '='
            UNION ALL
            SELECT b.uid,b.title,b.lifecycle_state,b.version,b.created_at,b.updated_at,m.role AS access_role
            FROM visual_board_members m JOIN visual_boards b ON b.uid=m.board_uid
            WHERE m.user_id=:member AND b.owner_user_id<>:member_owner AND b.lifecycle_state<>'deleted'
            AND b.lifecycle_state=:member_state AND b.title LIKE :member_search ESCAPE '='
            ORDER BY updated_at DESC,uid DESC LIMIT 51 OFFSET " . $offset,
            [':owner'=>$actor, ':state'=>$state, ':search'=>$pattern, ':member'=>$actor,
                ':member_owner'=>$actor, ':member_state'=>$state, ':member_search'=>$pattern]);
        return ['items'=>array_map(self::publicBoard(...), array_slice($rows, 0, self::PAGE_SIZE)),
            'page'=>$page, 'has_more'=>count($rows) > self::PAGE_SIZE];
    }

    public function listCalendarLinkTargets(int $userId, string $query = '', int $limit = 20): array
    {
        $boards = $this->listing($userId,'active',$query)['items'];
        return array_map(self::linkTarget(...),array_slice($boards,0,max(1,min(self::PAGE_SIZE,$limit))));
    }

    public function resolveCalendarLinkTarget(int $userId, string $uid): array
    {
        return $this->resolveCalendarLinkTargets($userId,[$uid])[$uid]
            ?? throw new DomainException('Доска не найдена или недоступна',404);
    }

    public function searchCandidateIds(int $actor, string $query, int $limit): array
    {
        $query = trim($query);
        if ($query === '' || !$this->validText($query, self::MAX_QUERY_LENGTH)
            || $limit < 1 || $limit > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный запрос поиска досок');
        }

        return array_column($this->listCalendarLinkTargets($actor, $query, $limit), 'uid');
    }

    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array
    {
        if (count($uids) > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Слишком много кандидатов поиска');
        }

        return array_map(static fn (array $board): array => [
            'uid' => $board['uid'], 'title' => $board['title'], 'href' => $board['href'],
        ], $this->resolveLinkTargets($actor, $uids, activeOnly: true, searchQuery: $searchQuery));
    }

    public function resolveCalendarLinkTargets(int $userId, array $uids): array
    {
        return $this->resolveLinkTargets($userId, $uids);
    }

    private function resolveLinkTargets(int $userId, array $uids, bool $activeOnly = false, ?string $searchQuery = null): array
    {
        $this->authorize($userId);
        if (!array_is_list($uids) || count($uids) > 100) throw new InvalidArgumentException('Некорректный набор ссылок на доски');
        if ($uids === []) return [];
        foreach ($uids as $uid) {
            if (!is_string($uid)) throw new InvalidArgumentException('Некорректный UID доски');
            $this->validUid($uid);
        }
        $uids = array_values(array_unique($uids));
        $query = ORM::fromTable($this->db(),'visual_boards','b','b.uid','b.title','b.lifecycle_state AS state');
        BoardAccessService::constrainToReadableBoards($query,$userId);
        if ($activeOnly) $query->where('b.lifecycle_state', '=', 'active');
        if ($searchQuery !== null) $query->whereContainsLiteral('b.title', $searchQuery, matchLike: true);
        $rows = $query->whereGroup(static function (ORM $matches) use ($uids): void {
                foreach ($uids as $uid) $matches->whereOR('b.uid','=',$uid);
            })->rows();
        $result = [];
        foreach ($rows as $row) $result[$row['uid']] = self::linkTarget($row);
        return $result;
    }

    private static function linkTarget(array $board): array
    {
        return ['uid'=>$board['uid'],'title'=>$board['title'],
            'subtitle'=>$board['state'] === 'archived' ? 'Архивная доска' : 'Визуальная доска',
            'href'=>'/boards/?board=' . $board['uid']];
    }

    private function readableBoard(int $actor, string $uid): array
    {
        $this->authorize($actor);
        $this->validUid($uid);
        // A single statement observes both metadata and the live access grant.
        $row = $this->db()->fetchOne("SELECT b.uid,b.title,b.lifecycle_state,b.version,b.created_at,b.updated_at,
                CASE WHEN b.owner_user_id=:projection_owner THEN 'owner' ELSE m.role END AS access_role
            FROM visual_boards b
            LEFT JOIN visual_board_members m ON m.board_uid=b.uid AND m.user_id=:member
            WHERE b.uid=:uid AND (b.owner_user_id=:owner OR (m.user_id IS NOT NULL AND b.lifecycle_state<>'deleted'))",
            [':projection_owner'=>$actor, ':member'=>$actor, ':uid'=>$uid, ':owner'=>$actor]);
        if ($row === null) throw new DomainException('Доска не найдена или недоступна', 404);
        return self::publicBoard($row);
    }

    public function discussions(int $actor, string $uid, ?string $thread, int $page): array
    {
        if ($thread !== null) $this->validUid($thread);
        if ($this->readableBoard($actor,$uid)['state'] === 'deleted') throw new DomainException('Доска не найдена или недоступна',404);
        $result = (new BoardDiscussionService($this->db()))->reading($uid,$thread,$page);
        if ($this->readableBoard($actor,$uid)['state'] === 'deleted') throw new DomainException('Доска не найдена или недоступна',404);
        return $result;
    }

    public function history(int $actor, string $uid, ?int $before): array
    {
        if ($this->readableBoard($actor,$uid)['state'] === 'deleted') throw new DomainException('Доска не найдена или недоступна',404);
        return (new BoardHistoryService($this->db()))->listing($actor,$uid,$before);
    }

    public function show(int $actor, string $uid): array
    {
        $board = $this->readableBoard($actor,$uid);
        if ($board['access_role'] === 'owner' && $board['state'] !== 'deleted') {
            $board += (new BoardAccessService($this->db()))->roster($uid);
        }
        if ($board['state'] !== 'deleted') {
            $objects = (new BoardObjectService($this->db()))->visible($uid,$actor);
            $targets = $this->resolveFiles($actor,$objects);
            $resources = $this->resolveResources($actor,$objects);
            foreach ($objects as &$object) {
                if ($object['type'] === 'resource') {
                    $target = $resources[$object['resource_kind']][$object['resource_uid']] ?? null;
                    if ($target !== null) $object['resource'] = $target;
                    else unset($object['resource_kind'],$object['resource_uid']);
                    continue;
                }
                if (!BoardObjectService::isFileType($object['type'])) continue;
                if (isset($targets[$object['file_ref']])) {
                    $target = $targets[$object['file_ref']];
                    if ($object['type'] === 'image' && !isset($target['preview_href'])) $target = null;
                    if ($target !== null) { $object['file'] = $target; continue; }
                }
                unset($object['file_ref']);
            }
            unset($object);
            $board['objects'] = $objects;
        }
        if (!empty($targets) || !empty($resources)) {
            // Providers may run multiple queries; do not emit their results after a board access change.
            $current = $this->readableBoard($actor,$uid);
            if ($current['state'] !== $board['state'] || $current['access_role'] !== $board['access_role']) {
                throw new DomainException('Доска не найдена или недоступна',404);
            }
        }
        return $board;
    }

    /** Return a fresh authorized projection; portable backups are owner-only. */
    public function forExport(int $actor, string $uid, string $format): array
    {
        if (!in_array($format,['png','svg','pdf','backup'],true)) throw new InvalidArgumentException('Неизвестный формат экспорта');
        $board = $this->show($actor,$uid);
        if ($board['state'] === 'deleted' || $this->readableBoard($actor,$uid)['state'] === 'deleted') {
            throw new DomainException('Доска не найдена или недоступна',404);
        }
        if ($format !== 'backup') return ['title'=>$board['title'],'version'=>$board['version'],'objects'=>$board['objects']];
        if ($board['access_role'] !== 'owner') throw new DomainException('Недостаточно прав для резервной копии',403);
        $objects = [];
        foreach ($board['objects'] as $object) {
            if ((BoardObjectService::isFileType($object['type']) && !isset($object['file_ref']))
                || ($object['type'] === 'resource' && !isset($object['resource_uid']))) {
                throw new InvalidArgumentException('В доске есть недоступный ресурс; копия не создана');
            }
            unset($object['file'],$object['resource']);
            $objects[] = $object;
        }
        $backup = ['format'=>'notes.visual-board','version'=>1,'title'=>$board['title'],
            'objects'=>$objects,'files_scope'=>$this->filesScope($objects)];
        $this->limitBackup($backup);
        return $backup;
    }

    /** Preview never inserts a board or reserves a target UID. */
    public function previewImport(int $actor, array $backup): array
    {
        $this->authorize($actor);
        $snapshot = $this->validateBackup($backup);
        $this->requireFiles($actor,$snapshot['objects']);
        $this->requireResources($actor,$snapshot['objects']);
        return ['title'=>$snapshot['title'],'object_count'=>count($snapshot['objects']),
            'file_count'=>count(array_column($snapshot['objects'],'file_ref')),
            'resource_count'=>count(array_column($snapshot['objects'],'resource_uid')),
            'expected_hash'=>(new MutationCommandStore())->requestHash($snapshot)];
    }

    private function filesScope(array $objects): ?string
    {
        if (array_column($objects,'file_ref') === [] && array_column($objects,'resource_uid') === []) return null;
        return hash('sha256','notes.boards.files.v1:' . (new LicenseService($this->db()))->installationId());
    }

    private function limitBackup(array $backup): void
    {
        // Leave headroom for the command envelope in Core Request's default JSON limit.
        if (strlen(json_encode($backup,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 900000) {
            throw new InvalidArgumentException('Копия доски превышает допустимый размер');
        }
    }

    private function validateBackup(array $backup): array
    {
        $this->limitBackup($backup);
        if (count($backup) !== 5 || array_diff(['format','version','title','objects','files_scope'],array_keys($backup))
            || $backup['format'] !== 'notes.visual-board' || $backup['version'] !== 1 || !is_string($backup['title'])
            || !$this->validText($title = trim($backup['title']),160) || $title === '' || !is_array($backup['objects'])) {
            throw new InvalidArgumentException('Неподдерживаемый или некорректный формат копии доски');
        }
        $objects = BoardObjectService::normalizeSnapshot($backup['objects']);
        $scope = $this->filesScope($objects);
        if ($scope !== $backup['files_scope']) throw new InvalidArgumentException('Ссылки на ресурсы из другой установки недоступны');
        return ['format'=>'notes.visual-board','version'=>1,'title'=>$title,'objects'=>$objects,'files_scope'=>$scope];
    }

    /** Short-lived presence. The only persisted state remains the existing command/version path. */
    public function sync(int $actor, string $uid, ?array $cursor, array $selection): array
    {
        $this->authorize($actor);
        $this->validUid($uid);
        if (($cursor !== null && (!array_is_list($cursor) || count($cursor) !== 2
                || array_filter($cursor, static fn ($value) => !is_int($value) || abs($value) > 1000000)))
            || !array_is_list($selection) || count($selection) > 20) {
            throw new InvalidArgumentException('Некорректное состояние присутствия');
        }
        foreach ($selection as $objectUid) {
            if (!is_string($objectUid)) throw new InvalidArgumentException('Некорректное выделение');
            $this->validUid($objectUid);
        }
        // Conditional atomic upsert: one presence row per account, never writes document data.
        $this->db()->execute("INSERT INTO visual_board_presence
            (user_id,board_uid,invite_uid,cursor_x,cursor_y,selection_json,expires_at)
            SELECT :actor,b.uid,m.invite_uid,:x,:y,:selection,DATE_ADD(CURRENT_TIMESTAMP(6),INTERVAL 14 SECOND)
            FROM visual_boards b
            LEFT JOIN visual_board_members m ON m.board_uid=b.uid AND m.user_id=:member
            WHERE b.uid=:uid AND b.lifecycle_state='active' AND (b.owner_user_id=:owner OR m.user_id IS NOT NULL)
            ON DUPLICATE KEY UPDATE board_uid=VALUES(board_uid),invite_uid=VALUES(invite_uid),
                cursor_x=VALUES(cursor_x),cursor_y=VALUES(cursor_y),
                selection_json=VALUES(selection_json),expires_at=VALUES(expires_at)",
            [':actor'=>$actor,':member'=>$actor,':owner'=>$actor,':uid'=>$uid,
                ':x'=>$cursor[0] ?? null,':y'=>$cursor[1] ?? null,':selection'=>json_encode(array_values(array_unique($selection)),JSON_THROW_ON_ERROR)]);
        // Actor membership and peers' current grants come from the same statement. Invitations,
        // expired rows, disabled accounts and revoked grants cannot expose peer presence.
        $rows = $this->db()->fetchAll("SELECT b.version,b.lifecycle_state,p.user_id,p.cursor_x,p.cursor_y,p.selection_json
            FROM visual_boards b
            LEFT JOIN visual_board_members v ON v.board_uid=b.uid AND v.user_id=:viewer
            LEFT JOIN (SELECT q.*,m.invite_uid AS current_invite
                FROM visual_board_presence q JOIN users u ON u.id=q.user_id AND u.is_active=1
                    AND u.account_status='active'
                LEFT JOIN visual_board_members m ON m.board_uid=q.board_uid AND m.user_id=q.user_id) p
                ON p.board_uid=b.uid AND p.user_id<>:self AND p.expires_at>CURRENT_TIMESTAMP(6)
                    AND b.lifecycle_state='active'
                    AND ((p.user_id=b.owner_user_id AND p.invite_uid IS NULL) OR p.current_invite=p.invite_uid)
            WHERE b.uid=:uid AND (b.owner_user_id=:owner OR (v.user_id IS NOT NULL AND b.lifecycle_state<>'deleted'))
            ORDER BY p.user_id LIMIT 40",[':viewer'=>$actor,':self'=>$actor,':uid'=>$uid,':owner'=>$actor]);
        if ($rows === []) throw new DomainException('Доска не найдена или недоступна',404);
        $peers = [];
        foreach ($rows as $row) {
            if ($row['user_id'] === null) break;
            $peers[] = ['user_id'=>(int) $row['user_id'],'cursor'=>$row['cursor_x'] === null ? null : [(int) $row['cursor_x'],(int) $row['cursor_y']],
                'selection'=>json_decode($row['selection_json'],true,16,JSON_THROW_ON_ERROR)];
        }
        return ['version'=>(int) $rows[0]['version'],'state'=>$rows[0]['lifecycle_state'],'peers'=>$peers];
    }

    public function fileTargets(int $actor, string $query): array
    {
        $this->authorize($actor);
        $provider = $this->fileProvider();
        if ($provider === null) throw new DomainException('Notes Files недоступен',404);
        return ['items'=>$provider->listCalendarLinkTargets($actor,$query)];
    }

    private function fileProvider(): ?WorkspaceCalendarLinkTargetProvider
    {
        return $this->resourceProvider('file');
    }

    private function resourceProvider(string $kind): ?WorkspaceCalendarLinkTargetProvider
    {
        $registry = $this->capabilities;
        if ($registry === null && ModuleRuntimeLoader::isBooted()) $registry = ModuleRuntimeLoader::getInstance()->capabilities();
        $name = match ($kind) {
            'file' => 'workspace.files.board-links',
            'note' => 'workspace.notes.calendar-links',
            'task' => 'workspace.tasks.calendar-links',
            'event' => 'workspace.calendar.calendar-links',
            default => throw new InvalidArgumentException('Неизвестный вид ресурса'),
        };
        return $registry !== null && $registry->has($name) ? $registry->require($name,WorkspaceCalendarLinkTargetProvider::class) : null;
    }

    public function resourceTargets(int $actor, string $kind, string $query): array
    {
        $this->authorize($actor);
        if (!$this->validText($query,190)) throw new InvalidArgumentException('Некорректный поиск ресурса');
        $provider = $this->resourceProvider($kind);
        if ($provider === null) return ['items'=>[]];
        $items = [];
        foreach ($provider->listCalendarLinkTargets($actor,trim($query),20) as $target) {
            $item = $this->resourceTarget($kind,$target['uid'],$target);
            if ($item !== null) $items[] = ['uid'=>$target['uid'],...$item];
        }
        return ['items'=>$items];
    }

    /** Derive focus paths only from a canonical UID returned by the source. */
    private function resourceTarget(string $kind, string $uid, array $target): ?array
    {
        if (($target['uid'] ?? null) !== $uid || !is_string($target['href'] ?? null)
            || !is_string($target['title'] ?? null)) return null;
        $href = $target['href'];
        $expected = match ($kind) {
            'note' => '/notes/' . rawurlencode($uid) . '/edit',
            'task' => '/tasks/',
            'event' => '/calendar/',
            'file' => preg_match('~^/files/(?:get|spaces/global/download)/[1-9][0-9]*/$~D',$href) ? $href : null,
        };
        if ($href !== $expected) return null;
        $href .= match ($kind) {
            'task' => '?task=' . rawurlencode($uid),
            'event' => '?event=' . rawurlencode($uid),
            default => '',
        };
        return ['title'=>$target['title'],'subtitle'=>is_string($target['subtitle'] ?? null) ? $target['subtitle'] : '','href'=>$href];
    }

    private function resolveResources(int $actor, array $objects): array
    {
        $groups = $resolved = [];
        foreach ($objects as $object) {
            if ($object['type'] === 'resource') $groups[$object['resource_kind']][] = $object['resource_uid'];
        }
        foreach ($groups as $kind => $uids) {
            $provider = $this->resourceProvider($kind);
            if ($provider === null) continue;
            try {
                foreach (array_chunk(array_values(array_unique($uids)),100) as $batch) {
                    $targets = $provider->resolveCalendarLinkTargets($actor,$batch);
                    foreach ($batch as $uid) {
                        if (!isset($targets[$uid])) continue;
                        $item = $this->resourceTarget($kind,$uid,$targets[$uid]);
                        if ($item !== null) $resolved[$kind][$uid] = $item;
                    }
                }
            } catch (DomainException $error) {
                if (!in_array((int) $error->getCode(),[401,403,404],true)) throw $error;
                unset($resolved[$kind]);
            }
        }
        return $resolved;
    }

    private function requireResources(int $actor, array $objects): void
    {
        $targets = $this->resolveResources($actor,$objects);
        foreach ($objects as $object) {
            if ($object['type'] === 'resource' && !isset($targets[$object['resource_kind']][$object['resource_uid']])) {
                throw new InvalidArgumentException('Ресурс не найден или недоступен');
            }
        }
    }

    private function resolveFiles(int $actor, array $objects): array
    {
        $refs = array_column($objects,'file_ref');
        if ($refs === []) return [];
        $provider = $this->fileProvider();
        if ($provider === null) return [];
        try { return $provider->resolveCalendarLinkTargets($actor,$refs); }
        catch (DomainException $error) {
            if (!in_array((int) $error->getCode(),[401,403,404],true)) throw $error;
            return [];
        }
    }

    private function requireFiles(int $actor, array $objects): void
    {
        $targets = $this->resolveFiles($actor,$objects);
        foreach ($objects as $object) {
            $ref = $object['file_ref'] ?? null;
            if ($ref === null) continue;
            if (!isset($targets[$ref])) throw new InvalidArgumentException('Файл недоступен в Notes Files');
            if ($object['type'] === 'image' && !isset($targets[$ref]['preview_href'])) {
                throw new InvalidArgumentException('Для вставки изображения нужен поддерживаемый растровый файл до 20 МБ');
            }
        }
    }

    public function invitations(int $actor, int $page): array
    {
        $this->authorize($actor);
        if ($page < 1 || $page > 1000) throw new InvalidArgumentException('Некорректная страница');
        $rows = (new BoardAccessService($this->db()))->inbox($actor, ($page - 1) * self::PAGE_SIZE);
        return ['items'=>array_slice($rows, 0, self::PAGE_SIZE), 'has_more'=>count($rows) > self::PAGE_SIZE];
    }

    public function change(int $actor, string $uid, string $action, string $commandId,
        ?int $expectedVersion = null, ?string $title = null, ?string $copyUid = null,
        ?int $subject = null, ?string $role = null, ?string $invitation = null,
        ?array $object = null, ?string $objectUid = null, ?array $objectBatch = null, ?array $removeUids = null,
        ?string $thread = null, ?string $anchor = null, ?string $comment = null, ?int $checkpointVersion = null, ?array $backup = null, ?string $previewHash = null): array
    {
        $this->validUid($uid);
        $accessActions = ['invite','accept','revoke_invitation','revoke_member'];
        $objectAction = in_array($action, ['object_save','object_remove','object_batch','object_patch'], true);
        $editorAction = $action === 'rename' || $objectAction;
        $discussionAction = in_array($action,BoardDiscussionService::ACTIONS,true);
        $historyAction = in_array($action,['checkpoint_create','checkpoint_copy'],true);
        $newBoard = in_array($action,['create','import_board'],true);
        if (!in_array($action, ['create','import_board','rename','duplicate','archive','restore','delete','object_save','object_remove','object_batch','object_patch','checkpoint_create','checkpoint_copy',...$accessActions,...BoardDiscussionService::ACTIONS], true)
            || (($action === 'object_save') !== ($object !== null))
            || (in_array($action, ['object_batch','object_patch'], true) !== ($objectBatch !== null))
            || (($action === 'object_patch') !== ($removeUids !== null))
            || (($action === 'object_remove') !== ($objectUid !== null))
            || ($discussionAction !== ($thread !== null))
            || (($action === 'thread_open') !== ($anchor !== null))
            || (in_array($action,['thread_open','thread_reply'],true) !== ($comment !== null))
            || (in_array($action, ['invite','revoke_invitation','revoke_member'], true) !== ($subject !== null))
            || ($subject !== null && ($subject < 1 || $subject === $actor))
            || (($action === 'invite') !== ($role !== null))
            || ($role !== null && !in_array($role, BoardAccessService::ROLES, true))
            || (($action === 'accept') !== ($invitation !== null))
            || ($newBoard ? $expectedVersion !== null : ($expectedVersion ?? 0) < 1)
            || in_array($action, ['create','rename'], true) !== ($title !== null)
            || in_array($action,['duplicate','checkpoint_copy'],true) !== ($copyUid !== null)
            || (($action === 'checkpoint_copy') !== ($checkpointVersion !== null))
            || ($checkpointVersion !== null && $checkpointVersion < 1)
            || (($action === 'import_board') !== ($backup !== null))
            || (($action === 'import_board') !== ($previewHash !== null))
            || ($previewHash !== null && preg_match('/^[a-f0-9]{64}$/D',$previewHash) !== 1)) throw new InvalidArgumentException('Некорректная команда доски');
        if ($title !== null && (!$this->validText($title = trim($title), 160) || $title === '')) {
            throw new InvalidArgumentException('Название: от 1 до 160 символов');
        }
        if ($copyUid !== null) {
            $this->validUid($copyUid);
            if ($uid === $copyUid) throw new InvalidArgumentException('Копии нужен новый UID');
        }
        if ($invitation !== null) $this->validUid($invitation);
        $access = new BoardAccessService($this->db());
        $objects = new BoardObjectService($this->db());
        if ($object !== null) $object = $objects::normalize($object);
        if ($removeUids !== null) [$objectBatch,$removeUids] = $objects::normalizePatch($objectBatch,$removeUids);
        elseif ($objectBatch !== null) $objectBatch = $objects::normalizeBatch($objectBatch);
        if ($objectUid !== null) $objects::uid($objectUid);
        if ($thread !== null) $this->validUid($thread);
        if ($anchor !== null) $objects::uid($anchor);
        if ($comment !== null) $comment = BoardDiscussionService::text($comment);
        $commands = new MutationCommandStore();
        $snapshot = null;
        if ($backup !== null) {
            $this->authorize($actor);
            $snapshot = $this->validateBackup($backup);
            if (!hash_equals($commands->requestHash($snapshot),$previewHash)) {
                throw new InvalidArgumentException('Копия изменилась: проверьте её ещё раз');
            }
        }
        $hash = $commands->requestHash(['uid'=>$uid,'title'=>$title,'copy_uid'=>$copyUid,'version'=>$expectedVersion]
            + (in_array($action, $accessActions, true) ? ['subject'=>$subject,'role'=>$role,'invitation'=>$invitation] : [])
            + ($objectAction ? ['object'=>$object,'object_uid'=>$objectUid] : [])
            + ($objectBatch === null ? [] : ['objects'=>$objectBatch])
            + ($removeUids === null ? [] : ['remove_uids'=>$removeUids])
            + ($discussionAction ? ['thread'=>$thread,'anchor'=>$anchor,'comment'=>$comment] : [])
            + ($checkpointVersion === null ? [] : ['checkpoint_version'=>$checkpointVersion])
            + ($previewHash === null ? [] : ['expected_hash'=>$previewHash]));
        $this->db()->beginTransaction();
        try {
            (new AccountStateTransaction($this->db()))->lockAccounts($subject === null ? [$actor] : [$actor,$subject], false);
            $this->authorize($actor);
            $uids = $copyUid === null ? [$uid] : [$uid, $copyUid];
            sort($uids, SORT_STRING);
            $locked = [];
            foreach ($uids as $targetUid) $locked[$targetUid] = $this->lockedBoard($actor, $targetUid, $targetUid === $uid && ($editorAction || $discussionAction || $action === 'accept'));
            $row = $locked[$uid];
            if (!$newBoard && $row === null) throw new DomainException('Доска не найдена или недоступна', 404);
            $copy = $copyUid === null ? null : $locked[$copyUid];
            $member = null;
            if ($row !== null && (int) $row['owner_user_id'] !== $actor) {
                if ($row['lifecycle_state'] === 'deleted') throw new DomainException('Доска не найдена или недоступна', 404);
                $member = $access->member($uid, $actor, true);
                if (($editorAction || $discussionAction) && $member === null) throw new DomainException('Доска не найдена или недоступна', 404);
                if ($discussionAction && !in_array($member,['editor','commenter'],true)) throw new DomainException('Недостаточно прав для обсуждения',403);
                if ($editorAction && $member !== 'editor') throw new DomainException('Недостаточно прав для операции', 403);
                if ($row['lifecycle_state'] !== 'active') throw new DomainException('Доска не найдена или недоступна', 404);
            }
            $inviteRole = null;
            if ($action === 'accept') {
                if ((int) $row['owner_user_id'] === $actor
                    || (($inviteRole = $access->eligibleAcceptance($uid, $actor, $invitation)) === null
                        && !$access->accepted($uid, $actor, $invitation))) {
                    throw new DomainException('Доска не найдена или недоступна', 404);
                }
            }
            if ($action === 'invite' && !(new PermissionService($this->db()))->hasPermission($subject, 'boards.use')) {
                throw new DomainException('Доска не найдена или недоступна', 404);
            }
            if (in_array($action, $accessActions, true) &&
                ($row['lifecycle_state'] === 'deleted' || ($action === 'invite' && $row['lifecycle_state'] !== 'active'))) {
                throw new DomainException('Действие недоступно для текущего состояния доски', 409);
            }
            if (($objectAction || $discussionAction) && $row['lifecycle_state'] !== 'active') {
                throw new DomainException('Архив и корзина недоступны для редактирования холста',409);
            }
            if ($historyAction && ($row['lifecycle_state'] === 'deleted'
                || ($action === 'checkpoint_create' && $row['lifecycle_state'] !== 'active'))) {
                throw new DomainException('Действие недоступно для текущего состояния доски',409);
            }
            $receipt = $commands->acquire($this->db(), 'user:' . $actor, $commandId, 'boards', 'board.' . $action,
                'visual_board', $uid, $hash);
            if (!$receipt['owner']) {
                $out = $commands->storedResponse($receipt['record']);
            } elseif ($action === 'accept' && $inviteRole === null) {
                throw new DomainException('Доска не найдена или недоступна', 404);
            } elseif ($row !== null && !$newBoard && (int) $row['version'] !== $expectedVersion) {
                $out = ['success'=>false,'error'=>'version_conflict','current_version'=>(int) $row['version']];
                $commands->complete($this->db(), (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_CONFLICT, $out, (int) $row['version']);
            } else {
                $history = new BoardHistoryService($this->db());
                if ($historyAction) {
                    $sourceVersion = (int) $row['version'] + 1;
                    if ($action === 'checkpoint_create') {
                        $history->checkpoint($uid,$sourceVersion,$actor,$row['title'],$objects->visible($uid,$actor));
                        $target = $uid;
                        $version = $sourceVersion;
                    } else {
                        if ($copy !== null) throw new DomainException('Идентификатор доски занят',409);
                        $snapshot = $history->snapshot($uid,$checkpointVersion);
                        // No copy is created if access to any referenced file has since been lost.
                        $this->requireFiles($actor,$snapshot['objects']);
                        $this->requireResources($actor,$snapshot['objects']);
                        $this->db()->execute('INSERT INTO visual_boards(uid,owner_user_id,title) VALUES(:uid,:owner,:title)',
                            [':uid'=>$copyUid, ':owner'=>$actor, ':title'=>$snapshot['title']]);
                        $objects->putBatch($copyUid,$snapshot['objects']);
                        $history->record($uid,$sourceVersion,$actor,$action);
                        $target = $copyUid;
                        $version = 1;
                    }
                    $this->db()->execute('UPDATE visual_boards SET version=version+1 WHERE uid=:uid', [':uid'=>$uid]);
                    $state = 'active';
                } elseif ($newBoard || $action === 'duplicate') {
                    if ($action === 'duplicate' && $row['lifecycle_state'] !== 'active') {
                        throw new DomainException('Дублировать можно только активную доску', 409);
                    }
                    if (($newBoard && $row !== null) || $copy !== null) {
                        throw new DomainException('Идентификатор доски занят', 409);
                    }
                    $target = $copyUid ?? $uid;
                    if ($snapshot !== null) {
                        $this->requireFiles($actor,$snapshot['objects']);
                        $this->requireResources($actor,$snapshot['objects']);
                    } elseif ($action === 'duplicate') {
                        $this->requireResources($actor,$objects->visible($uid,$actor));
                    }
                    $this->db()->execute('INSERT INTO visual_boards(uid,owner_user_id,title) VALUES(:uid,:owner,:title)',
                        [':uid'=>$target, ':owner'=>$actor, ':title'=>$title ?? $snapshot['title'] ?? $row['title']]);
                    if ($snapshot !== null) $objects->putBatch($uid,$snapshot['objects']);
                    if ($action === 'duplicate') $objects->copy($uid,$target);
                    $version = 1;
                    $state = 'active';
                } elseif ($objectAction) {
                    $updates = $objectBatch ?? ($object === null ? [] : [$object]);
                    $this->requireFiles($actor,$updates);
                    $this->requireResources($actor,$updates);
                    // Только изменения владельца; импорт и копирование не являются переходом цвета.
                    $colorChanges = $actor === (int)$row['owner_user_id'] && ModuleRuntimeLoader::isBooted()
                        ? $objects->taskColorTransitions($uid,$updates) : [];
                    if ($object !== null) $objects->put($uid,$object);
                    elseif ($removeUids !== null) $objects->patch($uid,$objectBatch,$removeUids);
                    elseif ($objectBatch !== null) $objects->putBatch($uid,$objectBatch);
                    else $objects->remove($uid,$objectUid);
                    $this->db()->execute('UPDATE visual_boards SET version=version+1 WHERE uid=:uid', [':uid'=>$uid]);
                    $target = $uid;
                    $state = 'active';
                    $version = (int) $row['version'] + 1;
                    if ($colorChanges !== []) $this->publishTaskColorChanges($actor,$uid,$version,$colorChanges);
                } elseif ($discussionAction) {
                    $target = $uid;
                    $state = 'active';
                    $version = (int) $row['version'] + 1;
                    (new BoardDiscussionService($this->db()))->mutate($uid,(int) $row['owner_user_id'],$actor,
                        $member ?? 'owner',$action,$thread,$anchor,$comment,$version);
                    $this->db()->execute('UPDATE visual_boards SET version=version+1 WHERE uid=:uid', [':uid'=>$uid]);
                } elseif (in_array($action, $accessActions, true)) {
                    $affectedUser = $subject ?? $actor;
                    $affectedRole = $inviteRole ?? $role
                        ?? $access->revokedRole($uid, $affectedUser, $action);
                    $access->change($uid, $affectedUser, $action, $inviteRole ?? $role, $invitation);
                    $this->db()->execute('UPDATE visual_boards SET version=version+1 WHERE uid=:uid', [':uid'=>$uid]);
                    $target = $uid;
                    $state = $row['lifecycle_state'];
                    $version = (int) $row['version'] + 1;
                } else {
                    $target = $uid;
                    if (in_array($action, ['archive','delete'], true)) $access->clearInvitations($uid);
                    [$state,$previous] = $this->transition($row, $action);
                    $this->db()->execute('UPDATE visual_boards
                        SET title=:title,lifecycle_state=:state,pre_delete_state=:previous,
                            version=version+1,updated_at=CURRENT_TIMESTAMP(6)
                        WHERE uid=:uid AND owner_user_id=:owner',
                        [':uid'=>$uid, ':owner'=>(int) $row['owner_user_id'], ':title'=>$title ?? $row['title'],
                            ':state'=>$state, ':previous'=>$previous]);
                    $version = (int) $row['version'] + 1;
                }
                $history->record($target,$version,$actor,$action);
                $out = ['success'=>true,'uid'=>$target,'state'=>$state,'version'=>$version];
                if ($discussionAction) $out['thread_uid'] = $thread;
                if ($objectBatch !== null) $out['object_uids'] = array_column($objectBatch,'uid');
                elseif ($objectAction) $out['object_uid'] = $object['uid'] ?? $objectUid;
                if (isset($affectedUser)) {
                    $out += ['access_subject'=>$affectedUser,'access_role'=>$affectedRole];
                }
                $commands->complete($this->db(), (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_APPLIED, $out, $version);
            }
            $this->db()->endTransaction();
            return $out;
        } catch (Throwable $e) { $this->db()->endTransaction(false); throw $e; }
    }

    /** Публикуем только явно настроенный переход, в транзакции изменения доски. */
    private function publishTaskColorChanges(int $actor, string $board, int $version, array $changes): void
    {
        $rules = new AutomationRuleService($this->db(), ModuleRuntimeLoader::getInstance());
        $notifications = new NotificationService(new DatabaseNotificationStore($this->db()));
        foreach ($changes as $card) {
            if (!$rules->hasBoardColorRule($actor,$board,$card['uid'],$card['resource_uid'],$card['color'])) continue;
            $notifications->publish(new NotificationEvent(
                'boards.task_card_color_changed', 1, 'boards:task-color:' . $board . ':' . $card['uid'] . ':v' . $version,
                'boards', 'boards.automation', NotificationEvent::IMPORTANCE_LOW,
                'Цвет карточки задачи изменён', 'Зарегистрировано изменение для правила автоматизации.', [$actor],
                ['board_uid'=>$board,'object_uid'=>$card['uid'],'task_uid'=>$card['resource_uid'],
                    'color'=>$card['color'],'board_version'=>$version]
            ));
        }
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

    private function lockedBoard(int $actor, string $uid, bool $allowShared = false): ?array
    {
        $row = $this->db()->fetchOne('SELECT owner_user_id,title,lifecycle_state,pre_delete_state,version
            FROM visual_boards WHERE uid=:uid FOR UPDATE', [':uid'=>$uid]);
        if (!$allowShared && $row !== null && (int) $row['owner_user_id'] !== $actor) {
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
            'created_at'=>$row['created_at'],'updated_at'=>$row['updated_at'],'access_role'=>$row['access_role']];
    }
}
