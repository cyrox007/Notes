<?php

declare(strict_types=1);

namespace Modules\Defects\Services;

use Core\DatabaseManager;
use Core\ReferenceImport;
use InvalidArgumentException;

/**
 * Импорт только справочников модуля. Результат сначала просматривается,
 * затем повторно проверяется и применяется в одной транзакции ядра.
 */
final class DefectReferenceImportService
{
    private const array FIELD_LIMITS = [
        'area' => [160], 'service' => [160], 'category' => [160, 160], 'object' => [160, 160, 160],
    ];

    public function __construct(private readonly DatabaseManager $database)
    {
    }

    /** @return array{hash:string,total:int,rows:list<array<string,mixed>>,errors:list<string>} */
    public function preview(string $contents): array
    {
        return (new ReferenceImport($this->database))->preview(
            $contents, self::FIELD_LIMITS, $this->validateParents(...),
        );
    }

    /** @return array{created:int,existing:int,total:int} */
    public function apply(string $contents, string $expectedHash, ?int $actorId = null): array
    {
        $references = new DefectReferenceService($this->database);
        return (new ReferenceImport($this->database))->apply(
            $contents,
            $expectedHash,
            $this->preview(...),
            ['area' => 0, 'service' => 1, 'category' => 2, 'object' => 3],
            fn (array $row): bool => $this->findExisting($row) !== null,
            fn (array $row) => $this->createRow($references, $row, $actorId),
        );
    }

    /** @param list<array<string,mixed>> $rows @return list<string> */
    private function validateParents(array $rows): array
    {
        $plannedAreas = [];
        $plannedCategories = [];
        foreach ($rows as $row) {
            if ($row['type'] === 'area') {
                $plannedAreas[mb_strtolower($row['fields'][0])] = true;
            }
            if ($row['type'] === 'category') {
                $plannedCategories[mb_strtolower(implode('|', $row['fields']))] = true;
            }
        }

        $errors = [];
        foreach ($rows as $row) {
            $fields = $row['fields'];
            if ($row['type'] === 'category' && !isset($plannedAreas[mb_strtolower($fields[0])])
                && $this->findArea($fields[0]) === null) {
                $errors[] = 'Строка ' . $row['line'] . ': участок не найден';
            }
            if ($row['type'] === 'object' && !isset($plannedCategories[mb_strtolower($fields[0] . '|' . $fields[1])])
                && $this->findCategory($fields[0], $fields[1]) === null) {
                $errors[] = 'Строка ' . $row['line'] . ': категория не найдена';
            }
        }

        return $errors;
    }

    /** @param array<string,mixed> $row */
    private function findExisting(array $row): ?int
    {
        $fields = $row['fields'];
        return match ($row['type']) {
            'area' => $this->findArea($fields[0]),
            'service' => $this->findService($fields[0]),
            'category' => $this->findCategory($fields[0], $fields[1]),
            'object' => $this->findObject($fields[0], $fields[1], $fields[2]),
        };
    }

    /** @param array<string,mixed> $row */
    private function createRow(DefectReferenceService $service, array $row, ?int $actorId): void
    {
        $fields = $row['fields'];
        match ($row['type']) {
            'area' => $service->createArea($fields[0], $actorId),
            'service' => $service->createService($fields[0], $actorId),
            'category' => $service->createCategory(
                $this->requiredId($this->findArea($fields[0])), $fields[1], $actorId
            ),
            'object' => $service->createObject(
                $this->requiredId($this->findCategory($fields[0], $fields[1])), $fields[2], $actorId
            ),
        };
    }

    private function requiredId(?int $id): int
    {
        if ($id === null) {
            throw new InvalidArgumentException('Внешняя ссылка справочника отсутствует');
        }
        return $id;
    }

    private function findArea(string $name): ?int
    {
        $id = $this->database->fetchValue(
            'SELECT id FROM defect_areas WHERE name=:name AND is_archived=0 LIMIT 1',
            ['name' => $name]
        );
        return $id === null ? null : (int) $id;
    }

    private function findService(string $name): ?int
    {
        $id = $this->database->fetchValue(
            'SELECT id FROM defect_services WHERE name=:name AND is_archived=0 LIMIT 1',
            ['name' => $name]
        );
        return $id === null ? null : (int) $id;
    }

    private function findCategory(string $area, string $category): ?int
    {
        $areaId = $this->findArea($area);
        if ($areaId === null) {
            return null;
        }
        $id = $this->database->fetchValue(
            'SELECT id FROM defect_object_categories
             WHERE area_id=:area AND name=:name AND is_archived=0 LIMIT 1',
            ['area' => $areaId, 'name' => $category]
        );
        return $id === null ? null : (int) $id;
    }

    private function findObject(string $area, string $category, string $name): ?int
    {
        $categoryId = $this->findCategory($area, $category);
        if ($categoryId === null) {
            return null;
        }
        $id = $this->database->fetchValue(
            'SELECT id FROM defect_objects
             WHERE category_id=:category AND name=:name AND is_archived=0 LIMIT 1',
            ['category' => $categoryId, 'name' => $name]
        );
        return $id === null ? null : (int) $id;
    }
}
