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
    private const BLOCKS = ['sticky','text','rectangle','ellipse','diamond','terminator','data','topic'];
    private const COLORS = ['yellow','blue','green','pink','white','ink'];

    public function __construct(private DatabaseManager $db) {}

    public static function uid(string $uid): string
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1) throw new InvalidArgumentException('Некорректный UID объекта');
        return $uid;
    }

    /** Normalize fields before hashing/comparing a command. No markup is accepted as formatting. */
    public static function isFileType(mixed $type): bool
    {
        return in_array($type,['image','file','link'],true);
    }

    public static function normalize(array $data): array
    {
        $type = $data['type'] ?? null;
        $block = in_array($type,self::BLOCKS,true);
        $region = $type === 'frame' || $type === 'area';
        $attachment = self::isFileType($type);
        $fields = match (true) {
            $attachment => ['uid','type','color','x','y','width','height','file_ref'],
            $type === 'resource' => ['uid','type','color','x','y','width','height','resource_kind','resource_uid'],
            $region => ['uid','type','color','x','y','width','height','text'],
            $block => ['uid','type','color','x','y','width','height','text','bold','italic'],
            $type === 'line', $type === 'arrow' => ['uid','type','color','x','y','x2','y2'],
            $type === 'stroke' => ['uid','type','color','points'],
            $type === 'connector' => ['uid','type','color','from','to'],
            default => throw new InvalidArgumentException('Неизвестный тип объекта'),
        };
        $optional = ['layer','group','locked'];
        if ($block || $region || $attachment || $type === 'resource') $optional[] = 'rotation';
        if ($type === 'connector') $optional[] = 'caption';
        if (array_diff(array_keys($data),[...$fields,...$optional]) || array_diff($fields,array_keys($data))
            || !in_array($data['color'],self::COLORS,true)) throw new InvalidArgumentException('Некорректные поля объекта');
        $out = [];
        foreach ($fields as $field) {
            $v = $data[$field];
            $out[$field] = match ($field) {
                'uid','from','to' => is_string($v) ? self::uid($v) : throw new InvalidArgumentException('Некорректная ссылка объекта'),
                'x','y','x2','y2' => self::integer($v,-10000000,10000000),
                'width','height' => self::integer($v,24,$region ? 10000 : 1600),
                'text' => $region ? self::regionName($v) : (is_string($v) && mb_check_encoding($v,'UTF-8') && mb_strlen($v) <= 500
                    && preg_match('/[\x00-\x09\x0B-\x1F\x7F]/',$v) === 0
                    ? $v : throw new InvalidArgumentException('Текст: до 500 символов')),
                'file_ref' => is_string($v) && preg_match('/^(?:[A-Za-z0-9._-]{1,64}|global:[1-9][0-9]{0,17})$/D',$v) === 1
                    ? $v : throw new InvalidArgumentException('Некорректная ссылка на Notes Files'),
                'resource_kind' => in_array($v,['note','task','file','event'],true)
                    ? $v : throw new InvalidArgumentException('Неизвестный вид ресурса'),
                'resource_uid' => is_string($v) && preg_match('/^(?:[A-Za-z0-9._-]{1,64}|global:[1-9][0-9]{0,17})$/D',$v) === 1
                    && ($data['resource_kind'] === 'file' || !str_contains($v,':')) && !in_array($v,['.','..'],true)
                    ? $v : throw new InvalidArgumentException('Некорректный идентификатор ресурса'),
                'points' => self::points($v),
                'bold','italic' => is_bool($v) ? $v : throw new InvalidArgumentException('Некорректное оформление текста'),
                default => $v,
            };
        }
        foreach ($optional as $key) {
            if (!array_key_exists($key,$data)) continue;
            $value = $data[$key];
            $out[$key] = match ($key) {
                'layer' => self::integer($value,-1000000,1000000),
                'rotation' => self::integer($value,-180,180),
                'caption' => self::connectorCaption($value),
                'group' => $value === null ? null : (is_string($value) ? self::uid($value) : throw new InvalidArgumentException('Некорректная группа')),
                'locked' => is_bool($value) ? $value : throw new InvalidArgumentException('Некорректная блокировка'),
            };
        }
        if ($type === 'connector' && $out['from'] === $out['to']) throw new InvalidArgumentException('Выберите два разных объекта');
        if (in_array($type,['line','arrow'],true) && $out['x'] === $out['x2'] && $out['y'] === $out['y2']) {
            throw new InvalidArgumentException('У линии должны быть две разные точки');
        }
        return $out;
    }

    private static function connectorCaption(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value) > 80
            || preg_match('/[\x00-\x1F\x7F]/',$value)) {
            throw new InvalidArgumentException('Подпись соединителя: до 80 символов');
        }
        return trim($value);
    }

    private static function regionName(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || preg_match('/[\x00-\x1F\x7F]/',$value)
            || ($value = trim($value)) === '' || mb_strlen($value) > 160) {
            throw new InvalidArgumentException('Название области: от 1 до 160 символов');
        }
        return $value;
    }

    private static function points(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) < 2 || count($value) > 128) {
            throw new InvalidArgumentException('Штрих: от 2 до 128 точек');
        }
        $out = [];
        foreach ($value as $point) {
            if (!is_array($point) || !array_is_list($point) || count($point) !== 2) {
                throw new InvalidArgumentException('Некорректная точка штриха');
            }
            $out[] = [self::integer($point[0],-10000000,10000000),self::integer($point[1],-10000000,10000000)];
        }
        if (count(array_filter($out,static fn (array $point): bool => $point !== $out[0])) === 0) {
            throw new InvalidArgumentException('Штрих должен содержать разные точки');
        }
        return $out;
    }

    /** Normalize once before hashing; dependent connectors are written after their anchors. */
    public static function normalizeBatch(array $input): array
    {
        if (!array_is_list($input) || !$input || count($input) > self::LIMIT) throw new InvalidArgumentException('Некорректный набор объектов');
        $objects = [];
        foreach ($input as $object) {
            if (!is_array($object)) throw new InvalidArgumentException('Некорректный объект');
            $item = self::normalize($object);
            if (isset($objects[$item['uid']])) throw new InvalidArgumentException('Объект повторён в команде');
            $objects[$item['uid']] = $item;
        }
        return array_values($objects);
    }

    /** Validate a self-contained snapshot against the same connector rules as writes. */
    public static function normalizeSnapshot(array $input): array
    {
        $objects = $input === [] ? [] : self::normalizeBatch($input);
        $types = array_column($objects,'type','uid');
        foreach ($objects as $object) {
            if ($object['type'] === 'connector' && (!in_array($types[$object['from']] ?? null,self::BLOCKS,true)
                || !in_array($types[$object['to']] ?? null,self::BLOCKS,true))) {
                throw new InvalidArgumentException('В копии соединитель ссылается на отсутствующую фигуру');
            }
        }
        return $objects;
    }

    public function putBatch(string $board, array $objects): void
    {
        foreach ($objects as $object) if ($object['type'] !== 'connector') $this->put($board,$object);
        foreach ($objects as $object) if ($object['type'] === 'connector') $this->put($board,$object);
    }

    public static function normalizePatch(array $objects, array $removals): array
    {
        if (!array_is_list($removals) || count($removals) > self::LIMIT || ($objects === [] && $removals === [])) {
            throw new InvalidArgumentException('Некорректный набор изменений');
        }
        $objects = $objects === [] ? [] : self::normalizeBatch($objects);
        $changes = array_fill_keys(array_column($objects,'uid'),true);
        foreach ($removals as $uid) {
            if (!is_string($uid) || isset($changes[self::uid($uid)])) throw new InvalidArgumentException('Объект повторён в команде');
            $changes[$uid] = true;
        }
        return [$objects,$removals];
    }

    /** All changes are under the existing board lock and command transaction. */
    public function patch(string $board, array $objects, array $removals): void
    {
        $typed = [];
        foreach ($removals as $uid) {
            $current = $this->selectOne($board,$uid);
            if ($current === null) throw new DomainException('Объект не найден',404);
            $typed[$uid] = $current['type'];
        }
        // Remove explicit connectors first; anchor removal may cascade to its remaining connectors.
        foreach ($typed as $uid => $type) if ($type === 'connector') $this->remove($board,(string) $uid);
        foreach ($typed as $uid => $type) if ($type !== 'connector') $this->remove($board,(string) $uid);
        $this->putBatch($board,$objects);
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
        $query = $this->query($board)->joinTable('visual_boards','b','b.uid','o.board_uid');
        $rows = BoardAccessService::constrainToReadableBoards($query,$actor)
            ->orderBy('o.id')->limit(self::LIMIT)->rows();
        return array_map(self::decode(...),$rows);
    }

    private function selectOne(string $board, string $uid, bool $lock = false): ?array
    {
        $query = $this->query($board)->where('o.uid','=',$uid);
        $row = $lock ? $query->firstRowForUpdate() : $query->firstRow();
        return $row === null ? null : self::decode($row);
    }

    /** Смена цвета существующей карточки без подмены связанной задачи. */
    public function taskColorTransitions(string $board, array $updates): array
    {
        $changes = [];
        foreach ($updates as $card) {
            if ($card['type'] !== 'resource' || $card['resource_kind'] !== 'task') continue;
            $before = $this->selectOne($board,$card['uid']);
            if ($before === null || $before['type'] !== 'resource' || $before['resource_kind'] !== 'task'
                || $before['resource_uid'] !== $card['resource_uid'] || $before['color'] === $card['color']) continue;
            $changes[] = $card;
        }
        return $changes;
    }

    public function assertTaskCard(string $board, string $uid, string $task, ?string $color, bool $lock): void
    {
        $card = $this->selectOne($board,$uid,$lock);
        if ($card === null || $card['type'] !== 'resource' || $card['resource_kind'] !== 'task'
            || $card['resource_uid'] !== $task || ($color !== null && $card['color'] !== $color)) {
            throw new DomainException('Связанная карточка задачи недоступна или изменилась',404);
        }
    }

    public function put(string $board, array $object): void
    {
        $uid = $object['uid'];
        $existing = $this->selectOne($board,$uid);
        if ($existing !== null && $existing['type'] !== $object['type']) throw new InvalidArgumentException('Тип существующего объекта не меняется');
        if ($existing['locked'] ?? false) {
            $before = self::normalize($existing);
            $after = $object;
            unset($before['locked'],$after['locked']);
            if ($before !== $after) throw new DomainException('Снимите блокировку объекта перед изменением',409);
        }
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
        $existing = $this->selectOne($board,$uid);
        if ($existing === null) throw new DomainException('Объект не найден',404);
        if ($existing['locked'] ?? false) throw new DomainException('Заблокированный объект нельзя удалить',409);
        // A locked connector cannot be removed indirectly by deleting one of its anchors.
        $dependent = $this->query($board)->limit(self::LIMIT)->rows();
        foreach ($dependent as $row) {
            $object = self::decode($row);
            if (($object['type'] === 'connector') && ($object['locked'] ?? false)
                && ($object['from'] === $uid || $object['to'] === $uid)) {
                throw new DomainException('Снимите блокировку связанных соединителей перед удалением',409);
            }
        }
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
