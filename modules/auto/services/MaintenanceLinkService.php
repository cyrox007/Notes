<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

use Core\DatabaseManager;
use Core\ModuleCapabilityRegistry;
use Core\ModuleRuntimeLoader;
use Core\MutationCommandStore;
use Core\ORM;
use Core\WorkspaceCalendarLinkTargetProvider;
use DomainException;
use InvalidArgumentException;
use Modules\Auto\Models\MaintenanceLink;

final class MaintenanceLinkService
{
    private const array SOURCES = [
        'file' => 'workspace.files.resource-links',
        'event' => 'workspace.calendar.calendar-links',
    ];
    private readonly VehicleService $vehicles;
    private readonly MutationCommandStore $commands;

    public function __construct(private readonly DatabaseManager $db, private readonly ?ModuleCapabilityRegistry $registry = null)
    {
        $this->vehicles = new VehicleService($db);
        $this->commands = new MutationCommandStore();
    }

    private function provider(string $kind): ?WorkspaceCalendarLinkTargetProvider
    {
        $name = self::SOURCES[$kind] ?? throw new InvalidArgumentException('Неизвестный вид связи');
        $registry = $this->registry ?? (ModuleRuntimeLoader::isBooted() ? ModuleRuntimeLoader::getInstance()->capabilities() : null);
        return $registry !== null && $registry->has($name)
            ? $registry->require($name, WorkspaceCalendarLinkTargetProvider::class) : null;
    }

    private function entry(int $vehicle, string $uid): array
    {
        return ORM::fromTable($this->db, 'auto_maintenance', 'm', 'm.id', 'm.actor_user_id')
            ->where('m.uid', '=', JournalInput::uid($uid))->where('m.vehicle_id', '=', $vehicle)->firstRow()
            ?? throw new DomainException('Запись обслуживания не найдена', 404);
    }

    private function links(int $entry): ORM
    {
        return ORM::fromTable($this->db, 'auto_maintenance_links', 'l', 'l.id', 'l.link_kind', 'l.target_uid')
            ->where('l.maintenance_id', '=', $entry);
    }

    private function allowed(array $access, string $kind): bool
    {
        return $kind !== 'file' || $access['can_view_finance'];
    }

    private function canEdit(array $access, array $entry, int $actor): bool
    {
        return !(bool)$access['vehicle']['archived'] && (in_array($access['role'], ['owner','manager'], true)
            || (int)$entry['actor_user_id'] === $actor);
    }

    private function target(string $kind, string $uid, array $resource): ?array
    {
        $href = $resource['href'] ?? null;
        if (($resource['uid'] ?? null) !== $uid || !is_string($href) || !is_string($resource['title'] ?? null)
            || ($kind === 'file' ? preg_match('#^/files/get/[1-9][0-9]{0,18}/?$#D', $href) !== 1 : $href !== '/calendar/')) {
            return null;
        }
        return ['uid'=>$uid, 'kind'=>$kind, 'title'=>$resource['title'], 'href'=>$href];
    }

    public function listing(int $actor, string $vehicleUid, string $entryUid, ?string $searchKind, string $query = ''): array
    {
        if (mb_strlen($query) > 190) throw new InvalidArgumentException('Слишком длинный запрос');
        $access = $this->vehicles->journalAccess($actor, $vehicleUid);
        $entry = $this->entry((int)$access['vehicle']['id'], $entryUid);
        $canEdit = $this->canEdit($access, $entry, $actor);
        $items = [];
        $kinds = [];
        foreach (array_keys(self::SOURCES) as $kind) {
            if (!$this->allowed($access, $kind) || ($provider = $this->provider($kind)) === null) continue;
            $kinds[] = $kind;
            if ($searchKind !== null) {
                if ($kind !== $searchKind) continue;
                if (!$canEdit) throw new DomainException('Изменение связей недоступно', 403);
                foreach ($provider->listCalendarLinkTargets($actor, trim($query), 20) as $resource) {
                    if ($item = $this->target($kind, (string)($resource['uid'] ?? ''), $resource)) $items[] = $item;
                }
                continue;
            }
            $rows = $this->links((int)$entry['id'])->where('l.link_kind', '=', $kind)->orderBy('l.id','ASC')->limit(30)->rows();
            $uids = array_column($rows, 'target_uid');
            try {
                $sources = $provider->resolveCalendarLinkTargets($actor, $uids);
            } catch (DomainException $error) {
                if (!in_array($error->getCode(), [403,404], true)) throw $error;
                continue;
            }
            foreach ($uids as $uid) {
                if (isset($sources[$uid]) && ($item = $this->target($kind, $uid, $sources[$uid]))) $items[] = $item;
            }
        }
        if ($searchKind !== null && !in_array($searchKind, $kinds, true)) {
            throw new DomainException('Источник связи недоступен', 404);
        }
        $now = $this->vehicles->journalAccess($actor, $vehicleUid);
        if ($now['role'] !== $access['role'] || $now['can_view_finance'] !== $access['can_view_finance']
            || $this->canEdit($now, $entry, $actor) !== $canEdit) {
            throw new DomainException('Права на журнал изменились', 403);
        }
        return ['items'=>$items, 'kinds'=>$kinds, 'can_edit'=>$canEdit];
    }

    public function change(int $actor, string $vehicleUid, string $entryUid, array $input): array
    {
        $kind = $input['kind'] ?? null;
        $uid = $input['target_uid'] ?? null;
        $action = $input['action'] ?? null;
        $command = $input['command_id'] ?? null;
        if (!is_string($kind) || !isset(self::SOURCES[$kind]) || !is_string($uid)
            || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $uid) !== 1 || !in_array($action, ['add','remove'], true)
            || !is_string($command)) {
            throw new InvalidArgumentException('Некорректная команда связи');
        }
        return $this->vehicles->withJournalWrite($actor, $vehicleUid, function (array $access) use (
            $actor, $kind, $uid, $action, $command, $entryUid
        ): array {
            $entry = $this->entry((int)$access['vehicle']['id'], $entryUid);
            if (!$this->allowed($access, $kind) || !$this->canEdit($access, $entry, $actor)) {
                throw new DomainException('Изменение связи недоступно', 403);
            }
            $id = (int)$entry['id'];
            $receipt = $this->commands->acquire($this->db, 'user:' . $actor, $command, 'auto',
                'maintenance_link_' . $action, 'maintenance', $entryUid, $this->commands->requestHash([$kind,$uid]));
            if (!$receipt['owner']) return $this->commands->storedResponse($receipt['record']);
            $existing = $this->links($id)->where('l.link_kind', '=', $kind)->where('l.target_uid', '=', $uid)->firstRow();
            if ($action === 'add') {
                $source = $this->provider($kind) ?? throw new DomainException('Источник связи недоступен', 404);
                if ($this->target($kind, $uid, $source->resolveCalendarLinkTarget($actor, $uid)) === null) {
                    throw new DomainException('Цель связи недоступна', 404);
                }
                if ($existing === null) {
                    if (count($this->links($id)->limit(30)->rows()) >= 30) {
                        throw new DomainException('В записи уже 30 связей', 409);
                    }
                    $query = (new MaintenanceLink(['maintenance_id'=>$id,'link_kind'=>$kind,'target_uid'=>$uid,
                        'actor_user_id'=>$actor]))->insert();
                    $this->db->execute($query['query'], $query['parameters']);
                }
            } elseif ($existing !== null) {
                $query = (new MaintenanceLink(['id'=>(int)$existing['id']]))->delete();
                $this->db->execute($query['query'], $query['parameters']);
            }
            $result = ['replayed'=>false];
            $this->commands->complete($this->db, (int)$receipt['record']['id'], $receipt['token'],
                MutationCommandStore::STATUS_APPLIED, $result, null);
            return $result;
        });
    }
}
