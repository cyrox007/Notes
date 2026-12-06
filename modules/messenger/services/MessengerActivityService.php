<?php

declare(strict_types=1);

namespace App\Services;

use Core\DatabaseManager;
use Core\ORM;
use DomainException;
use InvalidArgumentException;

final class MessengerActivityService
{
    private const TTL_SECONDS = 6;
    private const SNAPSHOT_BATCH_SIZE = 64;

    /** @var list<string> */
    private const ALLOWED_TYPES = [
        'typing',
        'recording_voice',
        'recording_video',
        'uploading_image',
        'uploading_voice',
        'uploading_audio',
        'uploading_video',
        'uploading_document',
        'uploading_file',
    ];

    public function __construct(private ?DatabaseManager $db = null)
    {
        $this->db ??= DatabaseManager::getInstance();
    }

    // Shared heartbeat: HTTP workers and WebSocket clients use the same state.
    public function touchPresence(string $userUid): void
    {
        $this->db->execute(
            "INSERT INTO messenger_activity (dialog_id,user_id,activity,expires_at,updated_at)
             SELECT me.dialog_id,u.id,'presence',DATE_ADD(CURRENT_TIMESTAMP(3), INTERVAL 75 SECOND),CURRENT_TIMESTAMP(3)
             FROM users u INNER JOIN user_to_dialogs me ON me.user_id=u.id AND me.is_deleted=0
             WHERE u.uid=:uid AND u.is_active=1
             ON DUPLICATE KEY UPDATE expires_at=VALUES(expires_at),updated_at=VALUES(updated_at)",
            [':uid' => $userUid]
        );
    }

    public function onlineUids(string $viewerUid, ?array $memberUids = null): array
    {
        if ($memberUids === []) return [];
        $params = [$viewerUid];
        $filter = $this->memberFilter($memberUids, $params);
        return array_column($this->db->fetchAll(
            "SELECT DISTINCT u.uid FROM messenger_activity ma
             INNER JOIN users u ON u.id=ma.user_id AND u.is_active=1
             INNER JOIN user_to_dialogs member ON member.dialog_id=ma.dialog_id AND member.user_id=u.id AND member.is_deleted=0
             INNER JOIN user_to_dialogs me ON me.dialog_id=ma.dialog_id AND me.is_deleted=0
             INNER JOIN users viewer ON viewer.id=me.user_id
             WHERE viewer.uid=? AND ma.activity='presence' AND ma.expires_at>CURRENT_TIMESTAMP(3)" . $filter,
            $params
        ), 'uid');
    }

    /** Last activity is shared only with current dialog members. */
    public function lastSeenByUid(string $viewerUid, ?array $memberUids = null): array
    {
        if ($memberUids === []) return [];
        $params = [$viewerUid];
        $filter = $this->memberFilter($memberUids, $params);
        $rows=$this->db->fetchAll(
            "SELECT u.uid, UNIX_TIMESTAMP(MAX(ma.updated_at)) AS last_seen
             FROM messenger_activity ma
             INNER JOIN users u ON u.id=ma.user_id AND u.is_active=1
             INNER JOIN user_to_dialogs member ON member.dialog_id=ma.dialog_id AND member.user_id=u.id AND member.is_deleted=0
             INNER JOIN user_to_dialogs me ON me.dialog_id=ma.dialog_id AND me.is_deleted=0
             INNER JOIN users viewer ON viewer.id=me.user_id AND viewer.is_active=1
             WHERE viewer.uid=? AND ma.activity='presence'" . $filter . ' GROUP BY u.uid',
            $params
        );
        $result=[];
        foreach ($rows as $row) $result[(string)$row['uid']]=(int)$row['last_seen'];
        return $result;
    }

    private function memberFilter(?array $memberUids, array &$params): string
    {
        if ($memberUids === null) return '';
        $ids = array_values(array_unique(array_filter($memberUids, 'is_string')));
        array_push($params, ...$ids);
        return ' AND u.uid IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    }

    public function publish(string $userUid, string $dialogUid, string $activity, bool $active): void
    {
        if (!in_array($activity, self::ALLOWED_TYPES, true)) {
            throw new InvalidArgumentException('Неизвестный тип активности Messenger');
        }

        [$userId, $dialogId] = $this->membership($userUid, $dialogUid);
        $this->cleanupExpired();

        if (!$active) {
            $this->db->execute(
                'DELETE FROM messenger_activity
                 WHERE dialog_id = :dialog_id
                   AND user_id = :user_id
                   AND activity = :activity',
                [
                    ':dialog_id' => $dialogId,
                    ':user_id' => $userId,
                    ':activity' => $activity,
                ]
            );
            return;
        }

        $this->db->execute(
            'INSERT INTO messenger_activity
                (dialog_id, user_id, activity, expires_at, updated_at)
             VALUES
                (:dialog_id, :user_id, :activity,
                 DATE_ADD(CURRENT_TIMESTAMP(3), INTERVAL ' . self::TTL_SECONDS . ' SECOND),
                 CURRENT_TIMESTAMP(3))
             ON DUPLICATE KEY UPDATE
                expires_at = VALUES(expires_at),
                updated_at = CURRENT_TIMESTAMP(3)',
            [
                ':dialog_id' => $dialogId,
                ':user_id' => $userId,
                ':activity' => $activity,
            ]
        );
    }

    /** @return list<array{user_uid:string,activity:string}> */
    public function snapshot(string $viewerUid, string $dialogUid): array
    {
        [$viewerId, $dialogId] = $this->membership($viewerUid, $dialogUid);
        $this->cleanupExpired();

        $rows = $this->activeActivityQuery('u.uid AS user_uid', 'ma.activity', 'ma.updated_at')
            ->where('ma.dialog_id', '=', $dialogId)
            ->where('ma.user_id', '<>', $viewerId)
            ->rows();
        self::sortSnapshot($rows);

        return array_values(array_map(
            static fn (array $row): array => [
                'user_uid' => (string) $row['user_uid'],
                'activity' => (string) $row['activity'],
            ],
            $rows
        ));
    }

    /**
     * Снимки только для пар подключённый участник / открытый диалог.
     * Права получателя и автора проверяются одним запросом на каждую пачку.
     *
     * @param array<string,array{user_id:int,dialog_uid:string}> $targets
     * @return array<string,list<array{user_uid:string,activity:string,updated_at:string}>>
     */
    public function snapshotsForConnectedDialogs(array $targets): array
    {
        $snapshots = [];
        foreach (array_chunk($targets, self::SNAPSHOT_BATCH_SIZE, true) as $batch) {
            $rows = $this->activeActivityQuery(
                'me.user_id AS viewer_id', 'd.uid AS dialog_uid', 'u.uid AS user_uid', 'ma.activity', 'ma.updated_at'
            )->joinTable('dialogs', 'd', 'd.id', 'ma.dialog_id')
                ->joinTable('user_to_dialogs', 'me', 'me.dialog_id', 'ma.dialog_id')
                ->joinTable('users', 'viewer', 'viewer.id', 'me.user_id')
                ->where('me.is_deleted', '=', 0)->where('viewer.is_active', '=', 1)
                ->whereColumn('me.user_id', '<>', 'ma.user_id')
                ->whereGroup(static function (ORM $pairs) use ($batch): void {
                    foreach ($batch as $target) {
                        $pairs->whereGroup(static fn (ORM $pair) => $pair
                            ->where('me.user_id', '=', $target['user_id'])
                            ->where('d.uid', '=', $target['dialog_uid']), true);
                    }
                })
                ->rows();

            foreach ($rows as $row) {
                $key = (int) $row['viewer_id'] . ':' . $row['dialog_uid'];
                $snapshots[$key][] = [
                    'user_uid' => (string) $row['user_uid'],
                    'activity' => (string) $row['activity'],
                    'updated_at' => (string) $row['updated_at'],
                ];
            }
        }
        foreach ($snapshots as &$snapshot) {
            self::sortSnapshot($snapshot);
        }
        unset($snapshot);
        return $snapshots;
    }

    private static function sortSnapshot(array &$rows): void
    {
        usort($rows, static fn (array $a, array $b): int => [$a['updated_at'], $a['activity'], $a['user_uid']]
            <=> [$b['updated_at'], $b['activity'], $b['user_uid']]);
    }

    private function activeActivityQuery(string ...$columns): ORM
    {
        return ORM::fromTable($this->db, 'messenger_activity', 'ma', ...$columns)
            ->joinTable('users', 'u', 'u.id', 'ma.user_id')
            ->joinTable('user_to_dialogs', 'member', 'member.dialog_id', 'ma.dialog_id')
            ->whereColumn('member.user_id', '=', 'ma.user_id')->where('member.is_deleted', '=', 0)
            ->where('ma.activity', '<>', 'presence')->whereAfterDatabaseNow('ma.expires_at')
            ->where('u.is_active', '=', 1);
    }

    private function cleanupExpired(): void
    {
        $this->db->execute(
            'DELETE FROM messenger_activity WHERE activity <> "presence" AND expires_at <= CURRENT_TIMESTAMP(3)'
        );
    }

    /** @return array{0:int,1:int} */
    private function membership(string $userUid, string $dialogUid): array
    {
        $row = $this->db->fetchOne(
            'SELECT u.id AS user_id, d.id AS dialog_id
             FROM users u
             INNER JOIN user_to_dialogs utd ON utd.user_id = u.id AND utd.is_deleted = 0
             INNER JOIN dialogs d ON d.id = utd.dialog_id
             WHERE u.uid = :user_uid
               AND u.is_active = 1
               AND d.uid = :dialog_uid
             LIMIT 1',
            [
                ':user_uid' => trim($userUid),
                ':dialog_uid' => trim($dialogUid),
            ]
        );

        if (!$row) {
            throw new DomainException('Нет доступа к диалогу');
        }

        return [(int) $row['user_id'], (int) $row['dialog_id']];
    }
}
