<?php

declare(strict_types=1);

namespace Modules\WorkPermits\Services;

use Core\DatabaseManager;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Первый функциональный этап: регистрация и личный журнал черновиков.
 * Выдача и закрытие не разрешаются до реализации проверок жизненного цикла.
 */
final class WorkPermitDraftService
{
    public function __construct(private readonly DatabaseManager $db)
    {
    }

    /**
     * @param array<string,mixed> $input
     * @return array{id:int,number:int,replayed:bool,state:string}
     */
    public function create(int $userId, array $input): array
    {
        return $this->createDraft($userId, $input);
    }

    /** @return array{id:int,number:int,replayed:bool,state:string} */
    public function copyDraft(int $id, int $version, int $actor, bool $canManage, array $input): array
    {
        if ($id < 1 || $version < 1 || array_keys($input) !== ['command_id']) {
            throw new InvalidArgumentException('Укажите версию и идентификатор команды копирования');
        }
        $command = $this->field($input, 'command_id', 96);
        if (preg_match('/^[a-f0-9]{32}$/D', $command) !== 1) {
            throw new InvalidArgumentException('Для записи нужен новый идентификатор команды');
        }
        // Проверяем текущий доступ и для повтора после потери ответа.
        $source = $this->snapshot($id, $actor, $canManage);
        if ($source === null) {
            throw new DomainException('Документ не найден или недоступен', 404);
        }
        $fingerprint = hash('sha256', json_encode(['copy-draft', $actor, $id, $version], JSON_THROW_ON_ERROR));
        $existing = $this->existing($command, $actor, $fingerprint);
        if ($existing !== null) return $existing;
        if ((int) $source['version'] !== $version || !in_array($source['state'], ['issued', 'closed'], true)) {
            throw new DomainException('Документ изменился или ещё не выдан. Откройте его заново', 409);
        }

        $draft = [
            'kind' => $source['kind'], 'work_description' => $source['work_description'],
            'command_id' => $command,
        ];
        if ($source['organization_id'] !== null && $source['facility_id'] !== null) {
            foreach (['organization_id', 'department_id', 'facility_id'] as $key) {
                $draft[$key] = $source[$key] === null ? null : (int) $source[$key];
            }
            if (($plan = $source['draft_plan']) !== null) {
                $draft['draft_plan'] = [
                    'time_zone' => $source['organization_time_zone'],
                    'special_instructions' => $plan['special_instructions'],
                    'work_conditions' => $plan['work_conditions'],
                    'measures' => $plan['measures'],
                ];
            }
        } else {
            foreach (['organization', 'subdivision', 'facility'] as $key) {
                $draft[$key] = $source[$key];
            }
        }
        // Старые даты, люди, подписи и фактические события не попадают в новый план.
        return $this->createDraft($actor, $draft, $fingerprint);
    }

    /** @return array{id:int,number:int,replayed:bool,state:string} */
    private function createDraft(int $userId, array $input, ?string $copyFingerprint = null): array
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('Укажите пользователя');
        }
        $kind = $this->kind($input['kind'] ?? null);
        $usesReferences = array_key_exists('organization_id', $input)
            || array_key_exists('facility_id', $input);
        $organization = $usesReferences ? '' : $this->field($input, 'organization', 160);
        $subdivision = $usesReferences ? '' : $this->field($input, 'subdivision', 160, false);
        $facility = $usesReferences ? '' : $this->field($input, 'facility', 180);
        $description = $this->field($input, 'work_description', 10000);
        $command = $this->field($input, 'command_id', 96);
        if (preg_match('/^[a-f0-9]{32}$/D', $command) !== 1) {
            throw new InvalidArgumentException('Для записи нужен новый идентификатор команды');
        }

        // Повтор команды не зависит от переименования справочника.
        $referenceIds = $usesReferences ? [
            $input['organization_id'] ?? null,
            $input['department_id'] ?? null,
            $input['facility_id'] ?? null,
        ] : null;
        $fingerprintParts = $usesReferences
            ? [$userId, $kind, $referenceIds, $description]
            : [$userId, $kind, $organization, $subdivision, $facility, $description];
        $hasCrew = array_key_exists('roles', $input) || array_key_exists('member_ids', $input);
        if ($hasCrew) {
            if (!$usesReferences) throw new InvalidArgumentException('Для состава бригады нужны справочники');
            $fingerprintParts[] = [$input['roles'] ?? null, $input['member_ids'] ?? null];
        }
        $hasPlan = array_key_exists('draft_plan', $input);
        if ($hasPlan) $fingerprintParts[] = ['draft_plan' => $input['draft_plan']];
        $fingerprint = $copyFingerprint ?? hash('sha256', json_encode(
            $fingerprintParts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        ));

        $existing = $this->existing($command, $userId, $fingerprint);
        if ($existing !== null) {
            return $existing;
        }

        $this->db->beginTransaction();
        try {
            $references = $usesReferences
                ? (new WorkPermitReferenceService($this->db))->resolveDraft($input)
                : [
                    'organization' => $organization, 'subdivision' => $subdivision,
                    'facility' => $facility, 'organization_id' => null,
                    'department_id' => null, 'facility_id' => null,
                ];
            $crewService = $hasCrew ? new WorkPermitCrewService($this->db) : null;
            $crew = $crewService?->prepare((int) $references['organization_id'], $input) ?? [];
            $plan = $hasPlan ? (new WorkPermitIssuanceService($this->db))->draftPlan(
                $input['draft_plan'], (int) $references['organization_id'], $kind
            ) : null;
            $this->db->execute(
                'INSERT INTO work_permit_documents
                 (kind,state,organization,subdivision,facility,organization_id,department_id,facility_id,
                  work_description,created_by_user_id,creation_command_id,creation_request_hash,draft_plan_json)
                 VALUES (:kind,\'draft\',:org,:unit,:facility,:org_id,:dept_id,:facility_id,
                         :description,:user,:command,:hash,:plan)',
                [
                    ':kind' => $kind,
                    ':org' => $references['organization'],
                    ':unit' => $references['subdivision'],
                    ':facility' => $references['facility'],
                    ':org_id' => $references['organization_id'],
                    ':dept_id' => $references['department_id'],
                    ':facility_id' => $references['facility_id'],
                    ':description' => $description,
                    ':user' => $userId,
                    ':command' => $command,
                    ':hash' => $fingerprint,
                    ':plan' => $plan === null ? null : json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]
            );
            $id = (int) $this->db->lastInsertId();
            if ($id < 1) {
                throw new DomainException('Не удалось получить номер документа', 409);
            }
            if ($crewService !== null) {
                $crewService->replace($id, $crew);
            }
            $this->db->execute(
                'INSERT INTO work_permit_history (document_id,actor_user_id,event_type,version)
                 VALUES (:id,:actor,\'draft_created\',1)',
                [':id' => $id, ':actor' => $userId]
            );
            $this->db->endTransaction();
            return ['id' => $id, 'number' => $id, 'replayed' => false, 'state' => 'draft'];
        } catch (Throwable $error) {
            $this->db->endTransaction(false);
            // Повтор после конкурентной вставки не создаёт второй документ.
            $existing = $this->existing($command, $userId, $fingerprint);
            if ($existing !== null) {
                return $existing;
            }
            throw $error;
        }
    }

    /**
     * Пагинация по монотонному идентификатору: не читаем журнал целиком.
     *
     * @return array{items:list<array<string,mixed>>,next_cursor:?int}
     */
    public function listMine(int $userId, int $limit = 20, int $beforeId = 0, string $state = 'active'): array
    {
        if ($userId < 1 || $limit < 1 || $limit > 50 || $beforeId < 0
            || !in_array($state, ['active', 'closed', 'all'], true)) {
            throw new InvalidArgumentException('Недопустимые параметры журнала');
        }
        $params = [':user' => $userId];
        $cursorSql = $state === 'active' ? " AND state <> 'closed'"
            : ($state === 'closed' ? " AND state = 'closed'" : '');
        if ($beforeId > 0) {
            $cursorSql = ' AND id < :cursor';
            $params[':cursor'] = $beforeId;
        }
        $rows = $this->db->fetchAll(
            'SELECT id,kind,state,organization,subdivision,facility,organization_id,department_id,facility_id,
                    work_description,version,created_at
             FROM work_permit_documents
             WHERE created_by_user_id = :user AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 MONTH'
             . $cursorSql . ' ORDER BY id DESC LIMIT ' . ($limit + 1),
            $params
        );
        $hasNext = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [
            'items' => $rows,
            'next_cursor' => $hasNext ? (int) $rows[array_key_last($rows)]['id'] : null,
        ];
    }

    /**
     * Журнал всех документов доступен только через HTTP-маршрут с
     * разрешением work_permits.manage. Состояние фильтруется по списку.
     *
     * @return array{items:list<array<string,mixed>>,next_cursor:?int}
     */
    public function managementList(int $limit = 20, int $beforeId = 0, string $state = 'active'): array
    {
        if ($limit < 1 || $limit > 50 || $beforeId < 0
            || !in_array($state, ['active', 'draft', 'issued', 'closed', 'all'], true)) {
            throw new InvalidArgumentException('Некорректный фильтр управленческого журнала');
        }
        $params = [];
        $stateFilter = match ($state) {
            'active' => "state <> 'closed'",
            'all' => '1=1',
            default => 'state = :state',
        };
        if ($state !== 'active' && $state !== 'all') {
            $params[':state'] = $state;
        }
        $cursor = '';
        if ($beforeId > 0) {
            $cursor = ' AND id<:cursor';
            $params[':cursor'] = $beforeId;
        }
        $rows = $this->db->fetchAll(
            'SELECT id,kind,state,organization,facility,work_description,version,
                    created_by_user_id,created_at,
                    (SELECT COUNT(*) FROM work_permit_first_admissions fa
                     WHERE fa.document_id=work_permit_documents.id) AS has_first_admission,
                    (SELECT COUNT(*) FROM work_permit_completions co
                     WHERE co.document_id=work_permit_documents.id) AS has_completion
             FROM work_permit_documents
             WHERE ' . $stateFilter . $cursor . ' ORDER BY id DESC LIMIT ' . ($limit + 1),
            $params
        );
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [
            'items' => $rows,
            'next_cursor' => $more ? (int) $rows[array_key_last($rows)]['id'] : null,
        ];
    }

    /** @return array<string,mixed>|null */
    public function detail(int $documentId, int $userId, bool $canManage = false): ?array
    {
        $document = $this->snapshot($documentId, $userId, $canManage);
        if ($document === null) return null;
        $document['crew'] = (new WorkPermitCrewService($this->db))->forDocument($documentId);
        $document['lifecycle'] = (new WorkPermitIssuanceService($this->db))->details($documentId);
        $document['lifecycle'] += (new WorkPermitChangeService($this->db))->details($documentId);
        $document['lifecycle'] += (new WorkPermitClosureService($this->db))->details($documentId);
        $document['lifecycle'] += (new WorkPermitSafetyAuthorizationService($this->db))->details($documentId);
        return $document;
    }

    /** @return array<string,mixed>|null */
    private function snapshot(int $documentId, int $userId, bool $canManage): ?array
    {
        if ($documentId < 1 || $userId < 1) {
            return null;
        }
        $where = $canManage ? 'd.id=:id' : 'd.id=:id AND d.created_by_user_id=:user';
        $params = $canManage ? [':id' => $documentId] : [':id' => $documentId, ':user' => $userId];
        $document = $this->db->fetchOne(
            'SELECT d.id,d.kind,d.state,d.organization,d.subdivision,d.facility,
                    d.organization_id,d.department_id,d.facility_id,
                    d.work_description,d.version,d.created_at,d.updated_at,d.draft_plan_json,
                    COALESCE(o.time_zone,\'UTC\') AS organization_time_zone
             FROM work_permit_documents d
             LEFT JOIN work_permit_organizations o ON o.id=d.organization_id
             WHERE ' . $where . ' LIMIT 1',
            $params
        );
        if ($document === null) {
            return null;
        }
        $document['draft_plan'] = $document['draft_plan_json'] === null ? null
            : json_decode($document['draft_plan_json'], true, 32, JSON_THROW_ON_ERROR);
        unset($document['draft_plan_json']);
        return $document;
    }

    /** @return array{id:int,number:int,replayed:bool,state:string}|null */
    private function existing(string $command, int $userId, string $fingerprint): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id,created_by_user_id,creation_request_hash,state
             FROM work_permit_documents WHERE creation_command_id=:command LIMIT 1',
            [':command' => $command]
        );
        if ($row === null) {
            return null;
        }
        if ((int) $row['created_by_user_id'] !== $userId
            || !hash_equals((string) $row['creation_request_hash'], $fingerprint)) {
            throw new DomainException('Команда уже использована с другим содержимым', 409);
        }
        return [
            'id' => (int) $row['id'],
            'number' => (int) $row['id'],
            'replayed' => true,
            'state' => (string) $row['state'],
        ];
    }

    private function kind(mixed $value): string
    {
        if (!in_array($value, ['permit', 'order'], true)) {
            throw new InvalidArgumentException('Выберите наряд или распоряжение');
        }
        return $value;
    }

    /** @param array<string,mixed> $data */
    private function field(array $data, string $name, int $max, bool $required = true): string
    {
        $value = $data[$name] ?? ($required ? null : '');
        if (!is_string($value)) {
            throw new InvalidArgumentException('Некорректное поле: ' . $name);
        }
        $value = trim($value);
        $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
        if (($required && $value === '') || $length > $max
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1) {
            throw new InvalidArgumentException('Недопустимое значение поля: ' . $name);
        }
        return $value;
    }
}
