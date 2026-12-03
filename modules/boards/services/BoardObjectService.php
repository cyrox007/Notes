<?php
declare(strict_types=1);

namespace Modules\Boards\Services;

use Core\DatabaseManager;
use Core\ORM;
use DomainException;
use InvalidArgumentException;

/** Typed canvas objects. Writes run under BoardMetadataService's existing board lock. */
final class BoardObjectService
{
    private const LIMIT = 400;
    private const BLOCKS = ['sticky','text','rectangle','ellipse','diamond'];
    private const COLORS = ['yellow','blue','green','pink','white','ink'];

    public function __construct(private DatabaseManager $db) {}

    public static function uid(string $uid): string
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1) throw new InvalidArgumentException('Некорректный UID объекта');
        return $uid;
    }

    /** Normalize fields before hashing/comparing a command. No markup is accepted as formatting. */
    public static function normalize(array $data): array
    {
        $type = $data['type'] ?? null;
        $block = in_array($type,self::BLOCKS,true);
        $fields = match (true) {
            $block => ['uid','type','color','x','y','width','height','text','bold','italic'],
            $type === 'line', $type === 'arrow' => ['uid','type','color','x','y','x2','y2'],
            $type === 'connector' => ['uid','type','color','from','to'],
            default => throw new InvalidArgumentException('Неизвестный тип объекта'),
        };
        if (count($data) !== count($fields) || array_diff($fields,array_keys($data))
            || !in_array($data['color'],self::COLORS,true)) throw new InvalidArgumentException('Некорректные поля объекта');
        $out = [];
        foreach ($fields as $field) {
            $v = $data[$field];
            $out[$field] = match ($field) {
                'uid','from','to' => is_string($v) ? self::uid($v) : throw new InvalidArgumentException('Некорректная ссылка объекта'),
                'x','y','x2','y2' => self::integer($v,-10000000,10000000),
                'width','height' => self::integer($v,24,1600),
                'text' => is_string($v) && mb_check_encoding($v,'UTF-8') && mb_strlen($v) <= 500
                    && preg_match('/[\x00-\x09\x0B-\x1F\x7F]/',$v) === 0
                    ? $v : throw new InvalidArgumentException('Текст: до 500 символов'),
                'bold','italic' => is_bool($v) ? $v : throw new InvalidArgumentException('Некорректное оформление текста'),
                default => $v,
            };
        }
        if ($type === 'connector' && $out['from'] === $out['to']) throw new InvalidArgumentException('Выберите два разных объекта');
        if (in_array($type,['line','arrow'],true) && $out['x'] === $out['x2'] && $out['y'] === $out['y2']) {
            throw new InvalidArgumentException('У линии должны быть две разные точки');
        }
        return $out;
    }

    private static function integer(mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) throw new InvalidArgumentException('Некорректный размер или координата');
        return $value;
    }

    private function query(string $board): ORM
    {
        return ORM::fromTable($this->db,'visual_board_objects','o','o.payload')->where('o.board_uid','=',$board);
    }

    private static function decode(array $row): array
    {
        return json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
    }

    public function visible(string $board, int $actor): array
    {
        $rows = $this->query($board)->joinTable('visual_boards','b','b.uid','o.board_uid')
            ->where('b.lifecycle_state','<>','deleted')
            ->whereGroup(static fn (ORM $access) => $access
                ->where('b.owner_user_id','=',$actor)
                ->whereExists('visual_board_members','m',static fn (ORM $member) => $member
                    ->whereColumn('m.board_uid','=','b.uid')->where('m.user_id','=',$actor),true))
            ->orderBy('o.id')->limit(self::LIMIT)->rows();
        return array_map(self::decode(...),$rows);
    }

    private function selectOne(string $board, string $uid): ?array
    {
        $row = $this->query($board)->where('o.uid','=',$uid)->firstRow();
        return $row === null ? null : self::decode($row);
    }

    public function put(string $board, array $object): void
    {
        $uid = $object['uid'];
        $existing = $this->selectOne($board,$uid);
        if ($existing !== null && $existing['type'] !== $object['type']) throw new InvalidArgumentException('Тип существующего объекта не меняется');
        if ($object['type'] === 'connector') {
            foreach (['from','to'] as $side) {
                $target = $this->selectOne($board,$object[$side]);
                if ($target === null || !in_array($target['type'],self::BLOCKS,true)) {
                    throw new InvalidArgumentException('Соединитель привязывается к фигурам или тексту этой доски');
                }
            }
        }
        $payload = json_encode($object,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        // Existing ORM structured mutations do not provide same-connection upsert by the composite board/UID key.
        if ($existing === null) {
            if ($this->query($board)->count() >= self::LIMIT) throw new DomainException('Достигнут предел объектов доски',409);
            $this->db->execute('INSERT INTO visual_board_objects(board_uid,uid,payload) VALUES(:board,:uid,:payload)',
                [':board'=>$board,':uid'=>$uid,':payload'=>$payload]);
            return;
        }
        $this->db->execute('UPDATE visual_board_objects SET payload=:payload WHERE board_uid=:board AND uid=:uid',
            [':board'=>$board,':uid'=>$uid,':payload'=>$payload]);
    }

    public function remove(string $board, string $uid): void
    {
        if ($this->selectOne($board,$uid) === null) throw new DomainException('Объект не найден',404);
        // The atomic multi-object removal must use the already locked board transaction.
        $this->db->execute("DELETE FROM visual_board_objects WHERE board_uid=:board AND
            (uid=:uid OR (JSON_UNQUOTE(JSON_EXTRACT(payload,'$.type'))='connector'
                AND (JSON_UNQUOTE(JSON_EXTRACT(payload,'$.from'))=:from_uid OR JSON_UNQUOTE(JSON_EXTRACT(payload,'$.to'))=:to_uid)))",
            [':board'=>$board,':uid'=>$uid,':from_uid'=>$uid,':to_uid'=>$uid]);
    }

    public function copy(string $from, string $to): void
    {
        // UID is scoped by board, so copying the typed payload preserves only internal connector references.
        $this->db->execute('INSERT INTO visual_board_objects(board_uid,uid,payload)
            SELECT :target,uid,payload FROM visual_board_objects WHERE board_uid=:source ORDER BY id',
            [':target'=>$to,':source'=>$from]);
    }
}
