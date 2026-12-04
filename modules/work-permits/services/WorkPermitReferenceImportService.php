<?php

declare(strict_types=1);

namespace Modules\WorkPermits\Services;

use Core\DatabaseManager;
use Core\ReferenceImport;
use InvalidArgumentException;

final class WorkPermitReferenceImportService
{
    private const array FIELDS = [
        'organizations' => [160, 64], 'departments' => [160, 160],
        'facilities' => [160, 180], 'employees' => [160, 180, -160, -12],
    ];

    private readonly ReferenceImport $import;
    private readonly WorkPermitReferenceService $references;

    public function __construct(DatabaseManager $database)
    {
        $this->import = new ReferenceImport($database);
        $this->references = new WorkPermitReferenceService($database);
    }

    public function preview(string $contents): array
    {
        return $this->import->preview(
            $contents, self::FIELDS, $this->validateRows(...), $this->identity(...), maxLineBytes: 2400,
        );
    }

    public function apply(string $contents, string $hash, int $actor): array
    {
        return $this->import->apply(
            $contents, $hash, $this->preview(...),
            ['organizations' => 0, 'departments' => 1, 'facilities' => 2, 'employees' => 3],
            fn (array $row): bool => $this->record($row) !== null,
            function (array $row) use ($actor): void {
                $fields = $row['fields'];
                $kind = $row['type'];
                if ($kind === 'organizations') {
                    $data = ['name' => $fields[0], 'time_zone' => $fields[1]];
                } else {
                    $organization = $this->organization($fields[0])
                        ?? throw new InvalidArgumentException('Организация не найдена');
                    $data = ['name' => $fields[1], 'organization_id' => $organization['id']];
                    if ($kind === 'employees') {
                        $data['electrical_group'] = $fields[3];
                        if ($fields[2] !== '') {
                            $department = $this->references->findForImport(
                                'departments', $fields[2], (int) $organization['id']
                            ) ?? throw new InvalidArgumentException('Подразделение не найдено');
                            $data['department_id'] = $department['id'];
                        }
                    }
                }
                $this->references->create($kind, $data, $actor);
            },
        );
    }

    private function identity(array $row): array
    {
        return array_slice($row['fields'], 0, $row['type'] === 'organizations' ? 1 : 2);
    }

    private function key(array $fields): string
    {
        return serialize(array_map(mb_strtolower(...), $fields));
    }

    private function organization(string $name): ?array
    {
        return $this->references->findForImport('organizations', $name);
    }

    private function record(array $row): ?array
    {
        $kind = $row['type'];
        $fields = $row['fields'];
        if ($kind === 'organizations') {
            return $this->organization($fields[0]);
        }
        $organization = $this->organization($fields[0]);
        return $organization === null ? null
            : $this->references->findForImport($kind, $fields[1], (int) $organization['id']);
    }

    private function validateRows(array $rows): array
    {
        $planned = ['organizations' => [], 'departments' => []];
        foreach ($rows as $row) {
            if (isset($planned[$row['type']])) {
                $planned[$row['type']][$this->key($this->identity($row))] = true;
            }
        }
        $errors = [];
        foreach ($rows as $row) {
            $kind = $row['type'];
            $fields = $row['fields'];
            try {
                $name = $kind === 'organizations' ? $fields[0] : $fields[1];
                $extra = $kind === 'organizations' ? $fields[1] : ($fields[3] ?? '');
                $this->references->validateImportValues($kind, $name, $extra);
                $old = $this->record($row);
                if ($old !== null && (int) $old['is_archived'] !== 0) {
                    throw new InvalidArgumentException('Запись архивирована; импорт не восстанавливает и не перезаписывает записи');
                }
                if ($kind === 'organizations') {
                    if ($old !== null && $old['time_zone'] !== $fields[1]) {
                        throw new InvalidArgumentException('Такое название уже есть с другим часовым поясом');
                    }
                    continue;
                }
                $org = $this->organization($fields[0]);
                if ($org === null && !isset($planned['organizations'][$this->key([$fields[0]])])
                    || $org !== null && (int) $org['is_archived'] !== 0) {
                    throw new InvalidArgumentException('Организация не найдена или архивирована');
                }
                if ($kind !== 'employees') {
                    continue;
                }
                $department = $fields[2] === '' || $org === null ? null
                    : $this->references->findForImport('departments', $fields[2], (int) $org['id']);
                if ($fields[2] !== '' && ($department === null
                    && !isset($planned['departments'][$this->key([$fields[0], $fields[2]])])
                    || $department !== null && (int) $department['is_archived'] !== 0)) {
                    throw new InvalidArgumentException('Подразделение не найдено в указанной организации или архивировано');
                }
                if ($old !== null && ((int) ($old['department_id'] ?? 0) !== (int) ($department['id'] ?? 0)
                    || $fields[2] !== '' && $department === null || $old['electrical_group'] !== $fields[3])) {
                    throw new InvalidArgumentException('Сотрудник уже существует с другими данными');
                }
            } catch (InvalidArgumentException $error) {
                $errors[] = 'Строка ' . $row['line'] . ': ' . $error->getMessage();
            }
        }
        return $errors;
    }
}
