<?php

declare(strict_types=1);

namespace App\Services;

use Core\DatabaseManager;
use DomainException;
use InvalidArgumentException;

final class MessengerActivityService
{
    private const TTL_SECONDS = 6;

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

        $rows = $this->db->fetchAll(
            'SELECT u.uid AS user_uid, ma.activity
             FROM messenger_activity ma
             INNER JOIN users u ON u.id = ma.user_id
             INNER JOIN user_to_dialogs member
                ON member.dialog_id = ma.dialog_id AND member.user_id = ma.user_id AND member.is_deleted = 0
             WHERE ma.dialog_id = :dialog_id
               AND ma.activity <> "presence"
               AND ma.user_id <> :viewer_id
               AND ma.expires_at > CURRENT_TIMESTAMP(3)
               AND u.is_active = 1
             ORDER BY ma.updated_at ASC, ma.activity ASC',
            [
                ':dialog_id' => $dialogId,
                ':viewer_id' => $viewerId,
            ]
        );

        return array_values(array_map(
            static fn (array $row): array => [
                'user_uid' => (string) $row['user_uid'],
                'activity' => (string) $row['activity'],
            ],
            $rows
        ));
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
