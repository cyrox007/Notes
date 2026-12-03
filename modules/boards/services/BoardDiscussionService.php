<?php
declare(strict_types=1);

namespace Modules\Boards\Services;

use App\Services\Notifications\DatabaseNotificationStore;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationService;
use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\ORM;
use DomainException;
use InvalidArgumentException;

/** Board-local threads. Access and the board transaction are owned by BoardMetadataService. */
final class BoardDiscussionService
{
    public const ACTIONS = ['thread_open','thread_reply','thread_resolve','thread_reopen'];
    private const PAGE_SIZE = 25;

    public function __construct(private DatabaseManager $db) {}

    public static function text(string $body): string
    {
        $body = trim(str_replace(["\r\n","\r"],"\n",$body));
        if ($body === '' || !mb_check_encoding($body,'UTF-8') || mb_strlen($body)>2000
            || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/',$body)) {
            throw new InvalidArgumentException('Текст комментария должен содержать от 1 до 2000 символов');
        }
        return $body;
    }

    private function threads(string $board): ORM
    {
        return ORM::fromTable($this->db,'visual_board_threads','t','t.uid','t.anchor_uid','t.author_id','t.body',
            't.created_at','t.updated_at','t.resolved_at')->where('t.board_uid','=',$board);
    }

    private function thread(string $board, string $uid): ?array
    {
        return $this->threads($board)->where('t.uid','=',$uid)->firstRow();
    }

    public function reading(string $board, ?string $thread, int $page): array
    {
        if ($page<1 || $page>1000) throw new InvalidArgumentException('Некорректная страница обсуждений');
        $count = self::PAGE_SIZE;
        $first = ($page-1)*$count;
        if ($thread === null) {
            $rows = $this->threads($board)->orderBy('t.updated_at','DESC')->orderBy('t.uid','DESC')
                ->limit($count+1)->offset($first)->rows();
            return ['items'=>array_slice($rows,0,$count),'page'=>$page,'has_more'=>count($rows)>$count];
        }
        $entry = $this->thread($board,$thread);
        if ($entry === null) throw new DomainException('Обсуждение не найдено',404);
        $replies = ORM::fromTable($this->db,'visual_board_replies','r','r.author_id','r.body','r.created_at')
            ->where('r.board_uid','=',$board)->where('r.thread_uid','=',$thread)
            ->orderBy('r.id','DESC')->limit($count+1)->offset($first)->rows();
        return ['thread'=>$entry,'replies'=>array_reverse(array_slice($replies,0,$count)),'page'=>$page,'has_more'=>count($replies)>$count];
    }

    public function mutate(string $board, int $owner, int $actor, string $role, string $action, string $thread,
        ?string $anchor, ?string $body, int $version): void
    {
        $scope = [':board'=>$board,':thread'=>$thread];
        $entry = $this->thread($board,$thread);
        if ($action === 'thread_open') {
            if ($entry !== null) throw new DomainException('Идентификатор обсуждения занят',409);
            $found = ORM::fromTable($this->db,'visual_board_objects','o','o.uid')->where('o.board_uid','=',$board)
                ->where('o.uid','=',$anchor)->firstRow();
            if ($found === null) throw new DomainException('Объект обсуждения не найден',404);
            $this->db->execute('INSERT INTO visual_board_threads(board_uid,uid,anchor_uid,author_id,body)
                VALUES(:board,:thread,:anchor,:actor,:body)',$scope+[':anchor'=>$anchor,':actor'=>$actor,':body'=>$body]);
            $this->notify($board,$thread,$owner,$actor,$version,[],false);
            return;
        }
        if ($entry === null) throw new DomainException('Обсуждение не найдено',404);
        $resolved = $entry['resolved_at'] !== null;
        if ($action === 'thread_reply') {
            if ($resolved) throw new DomainException('Сначала откройте обсуждение снова',409);
            $this->db->execute('INSERT INTO visual_board_replies(board_uid,thread_uid,author_id,body)
                VALUES(:board,:thread,:actor,:body)',$scope+[':actor'=>$actor,':body'=>$body]);
        } else {
            if ($role === 'commenter' && (int) $entry['author_id'] !== $actor) {
                throw new DomainException('Закрыть или открыть обсуждение может автор или редактор',403);
            }
            if ($resolved === ($action === 'thread_resolve')) throw new DomainException('Состояние обсуждения уже изменилось',409);
        }
        $set = match ($action) {
            'thread_resolve'=>',resolved_at=CURRENT_TIMESTAMP(6)',
            'thread_reopen'=>',resolved_at=NULL',
            default=>'',
        };
        $this->db->execute('UPDATE visual_board_threads SET updated_at=CURRENT_TIMESTAMP(6)' . $set .
            ' WHERE board_uid=:board AND uid=:thread',$scope);
        $previous = $this->db->fetchAll('SELECT author_id FROM visual_board_replies
            WHERE board_uid=:board AND thread_uid=:thread AND author_id IS NOT NULL GROUP BY author_id ORDER BY MAX(id) DESC LIMIT 20',$scope);
        $this->notify($board,$thread,$owner,$actor,$version,[(int) $entry['author_id'],...array_column($previous,'author_id')],true);
    }

    private function notify(string $board, string $thread, int $owner, int $actor, int $version, array $participants, bool $updated): void
    {
        $permissions = new PermissionService($this->db);
        $access = new BoardAccessService($this->db);
        $recipients = [];
        foreach (array_unique([$owner,...array_map('intval',$participants)]) as $user) {
            if ($user > 0 && $user !== $actor && ($user === $owner || $access->member($board,$user) !== null)
                && $permissions->hasPermission($user,'boards.use')) $recipients[] = $user;
        }
        if (!$recipients) return;
        $root = dirname(__DIR__,3);
        require_once $root . '/app/services/notifications/NotificationService.php';
        require_once $root . '/app/services/notifications/DatabaseNotificationStore.php';
        // Never put board/title, comment text or file data in a notification. Following the link rechecks access.
        (new NotificationService(new DatabaseNotificationStore($this->db)))->publish(new NotificationEvent(
            name:$updated ? 'boards.discussion_updated' : 'boards.discussion_started',version:1,
            idempotencyKey:'boards:discussion:' . $board . ':' . $thread . ':' . $version,
            source:'boards',category:'boards.discussions',importance:NotificationEvent::IMPORTANCE_NORMAL,
            title:$updated ? 'Обновилось обсуждение на доске' : 'Новое обсуждение на доске',
            body:'Откройте доску, чтобы посмотреть обсуждение.',recipientUserIds:$recipients,
            targetPath:'/boards/?board=' . $board . '&thread=' . $thread
        ));
    }
}
