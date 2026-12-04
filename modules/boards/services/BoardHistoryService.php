<?php

declare(strict_types=1);

namespace Modules\Boards\Services;

use Core\DatabaseManager;
use Core\ORM;
use DomainException;
use InvalidArgumentException;

final class BoardHistoryService
{
    private const int PAGE = 20;
    private const int EVENTS = 200;
    private const int POINTS = 10;
    private const int MAX_BYTES = 2_000_000;
    private const int FORMAT = 1;

    public function __construct(private DatabaseManager $db) {}

    /** Snapshot payloads, private file references and command parameters never leave this read path. */
    public function listing(int $actor, string $board, ?int $before): array
    {
        if ($before !== null && $before < 1) throw new InvalidArgumentException('Некорректная страница истории');
        $events = $this->visible('visual_board_events',$board,$actor,false,'h.version','h.author_id','h.action','h.created_at');
        if ($before !== null) $events->where('h.version','<',$before);
        $items = $events->orderBy('h.version','DESC')->limit(self::PAGE + 1)->rows();
        $more = count($items) > self::PAGE;
        if ($more) array_pop($items);
        $points = $before === null
            ? $this->visible('visual_board_checkpoints',$board,$actor,true,'h.version','h.author_id','h.created_at')
                ->orderBy('h.version','DESC')->limit(self::POINTS)->rows()
            : [];
        return ['items'=>array_map(self::publicRow(...),$items),
            'next_before'=>$more ? (int) end($items)['version'] : null,
            'checkpoints'=>array_map(self::publicRow(...),$points)];
    }

    private function visible(string $table, string $board, int $actor, bool $ownerOnly, string ...$columns): ORM
    {
        $query = ORM::fromTable($this->db,$table,'h',...$columns)
            ->joinTable('visual_boards','b','b.uid','h.board_uid')
            ->where('h.board_uid','=',$board)->where('b.lifecycle_state','<>','deleted');
        if ($ownerOnly) return $query->where('b.owner_user_id','=',$actor);
        return $query->whereGroup(static fn (ORM $access) => $access
            ->where('b.owner_user_id','=',$actor)
            ->whereExists('visual_board_members','m',static fn (ORM $member) => $member
                ->whereColumn('m.board_uid','=','b.uid')->where('m.user_id','=',$actor),true));
    }

    private static function publicRow(array $row): array
    {
        $visible = ['version'=>(int) $row['version'],'author_id'=>$row['author_id'] === null ? null : (int) $row['author_id']];
        if (isset($row['action'])) $visible['action'] = $row['action'];
        return $visible + ['created_at'=>$row['created_at']];
    }

    public function record(string $board, int $version, int $actor, string $action): void
    {
        $this->db->execute('INSERT INTO visual_board_events(board_uid,version,author_id,action) VALUES(:board,:version,:actor,:action)',
            [':board'=>$board,':version'=>$version,':actor'=>$actor,':action'=>$action]);
        if ($version > self::EVENTS) {
            $this->db->execute('DELETE FROM visual_board_events WHERE board_uid=:board AND version<=:cutoff',
                [':board'=>$board,':cutoff'=>$version-self::EVENTS]);
        }
    }

    public function checkpoint(string $board, int $version, int $actor, string $title, array $objects): void
    {
        $payload = json_encode(['format'=>self::FORMAT,'objects'=>$objects],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($payload) > self::MAX_BYTES) throw new InvalidArgumentException('Доска слишком велика для точки восстановления');
        $this->db->execute('INSERT INTO visual_board_checkpoints(board_uid,version,author_id,title,payload)
            VALUES(:board,:version,:author,:title,:payload)',
            [':board'=>$board,':version'=>$version,':author'=>$actor,':title'=>$title,':payload'=>$payload]);
        $this->trimPoints($board);
    }

    /** Caller holds the source board lock and has checked ownership. */
    public function snapshot(string $board, int $version): array
    {
        $row = ORM::fromTable($this->db,'visual_board_checkpoints','h','h.title','h.payload')
            ->where('h.board_uid','=',$board)->where('h.version','=',$version)->firstRow();
        if ($row === null) throw new DomainException('Точка восстановления не найдена',404);
        $data = json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        if (($data['format'] ?? null) !== self::FORMAT) throw new DomainException('Формат точки восстановления не поддержан',409);
        return ['title'=>$row['title'],'objects'=>$data['objects'] === [] ? [] : BoardObjectService::normalizeBatch($data['objects'])];
    }

    private function trimPoints(string $board): void
    {
        $floor = ORM::fromTable($this->db,'visual_board_checkpoints','h','h.version')->where('h.board_uid','=',$board)
            ->orderBy('h.version','DESC')->offset(self::POINTS)->firstRow();
        if ($floor !== null) $this->db->execute('DELETE FROM visual_board_checkpoints WHERE board_uid=:board AND version<=:floor',
            [':board'=>$board,':floor'=>(int) $floor['version']]);
    }
}
