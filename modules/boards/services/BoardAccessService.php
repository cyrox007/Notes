<?php
declare(strict_types=1);

namespace Modules\Boards\Services;

use Core\DatabaseManager;
use Core\ORM;
use DomainException;

final class BoardAccessService
{
    public const ROLES = ['viewer', 'commenter', 'editor'];

    public function __construct(private DatabaseManager $db) {}

    /** Shared read rule for board queries whose visual_boards alias is b. */
    public static function constrainToReadableBoards(ORM $query, int $actor): ORM
    {
        return $query->where('b.lifecycle_state','<>','deleted')
            ->whereGroup(static fn (ORM $access) => $access
                ->where('b.owner_user_id','=',$actor)
                ->whereExists('visual_board_members','m',static fn (ORM $member) => $member
                    ->whereColumn('m.board_uid','=','b.uid')->where('m.user_id','=',$actor),true));
    }

    public function member(string $board, int $user, bool $lock = false): ?string
    {
        if ($lock) {
            return $this->db->fetchValue('SELECT role FROM visual_board_members WHERE board_uid=:board AND user_id=:user LOCK IN SHARE MODE',
                [':board'=>$board, ':user'=>$user]);
        }
        return ORM::fromTable($this->db, 'visual_board_members', 'm', 'm.role')
            ->where('m.board_uid', '=', $board)->where('m.user_id', '=', $user)->firstRow()['role'] ?? null;
    }

    /** Roster is available only after the caller has verified current ownership. */
    public function roster(string $board): array
    {
        return [
            'members'=>$this->db->fetchAll('SELECT user_id,role FROM visual_board_members
                WHERE board_uid=:board ORDER BY user_id', [':board'=>$board]),
            'invitations'=>$this->db->fetchAll('SELECT user_id,role,expires_at FROM visual_board_invitations
                WHERE board_uid=:board AND expires_at>CURRENT_TIMESTAMP(6) ORDER BY user_id', [':board'=>$board]),
        ];
    }

    public function inbox(int $user, int $offset): array
    {
        return $this->db->fetchAll("SELECT b.uid,b.title,b.version,i.role,i.invite_uid,i.expires_at
            FROM visual_board_invitations i JOIN visual_boards b ON b.uid=i.board_uid
            WHERE i.user_id=:user AND i.expires_at>CURRENT_TIMESTAMP(6) AND b.lifecycle_state='active'
            ORDER BY i.expires_at,i.board_uid LIMIT 51 OFFSET " . $offset, [':user'=>$user]);
    }

    /** Call under the same board row lock as all mutations. No other module writes these tables. */
    public function eligibleAcceptance(string $board, int $user, string $invitation): ?string
    {
        return $this->db->fetchValue('SELECT role FROM visual_board_invitations
            WHERE board_uid=:board AND user_id=:user AND invite_uid=:invite AND expires_at>CURRENT_TIMESTAMP(6) LOCK IN SHARE MODE',
            [':board'=>$board, ':user'=>$user, ':invite'=>$invitation]);
    }

    public function accepted(string $board, int $user, string $invitation): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM visual_board_members
            WHERE board_uid=:board AND user_id=:user AND invite_uid=:invite LOCK IN SHARE MODE',
            [':board'=>$board, ':user'=>$user, ':invite'=>$invitation]) !== null;
    }

    public function revokedRole(string $board, int $user, string $action): ?string
    {
        if ($action === 'revoke_member') return $this->member($board, $user, true);
        return $this->db->fetchValue('SELECT role FROM visual_board_invitations
            WHERE board_uid=:board AND user_id=:user LOCK IN SHARE MODE', [':board'=>$board, ':user'=>$user]);
    }

    public function change(string $board, int $user, string $action, ?string $role, ?string $invitation): void
    {
        $scope = [':board'=>$board, ':user'=>$user];
        if ($action === 'invite') {
            if ($this->member($board, $user) !== null) throw new DomainException('Уже участник доски', 409);
            $this->db->execute('DELETE FROM visual_board_invitations WHERE board_uid=:board AND user_id=:user', $scope);
            $this->db->execute('INSERT INTO visual_board_invitations(board_uid,user_id,invite_uid,role,expires_at)
                VALUES(:board,:user,:invite,:role,DATE_ADD(CURRENT_TIMESTAMP(6), INTERVAL 7 DAY))',
                $scope + [':invite'=>bin2hex(random_bytes(16)), ':role'=>$role]);
            return;
        }
        if ($action === 'accept') {
            $this->db->execute('INSERT INTO visual_board_members(board_uid,user_id,role,invite_uid) VALUES(:board,:user,:role,:invite)',
                $scope + [':role'=>$role, ':invite'=>$invitation]);
        } elseif ($action === 'revoke_member') {
            $this->db->execute('DELETE FROM visual_board_members WHERE board_uid=:board AND user_id=:user', $scope);
        }
        $this->db->execute('DELETE FROM visual_board_invitations WHERE board_uid=:board AND user_id=:user', $scope);
    }

    public function clearInvitations(string $board): void
    {
        $this->db->execute('DELETE FROM visual_board_invitations WHERE board_uid=:board', [':board'=>$board]);
    }
}
