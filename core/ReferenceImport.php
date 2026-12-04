<?php

declare(strict_types=1);

namespace Core;

use InvalidArgumentException;
use Throwable;

/**
 * Общий протокол текстового импорта. Модуль задаёт схему, права,
 * поиск существующей записи и её создание штатным сервисом.
 */
final class ReferenceImport
{
    private const int MAX_BYTES = 524288;
    private const int MAX_ROWS = 200;

    public function __construct(private readonly DatabaseManager $database)
    {
    }

    public static function uploadedText(Request $request): string
    {
        $file = $request->file('file');
        if (!is_array($file)) {
            throw new InvalidArgumentException('Файл справочников не загружен');
        }
        $path = $file['tmp_name'] ?? null;
        if (!is_string($path) || !is_uploaded_file($path) || is_link($path)) {
            throw new InvalidArgumentException('Недопустимый загруженный файл');
        }
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('Файл должен быть не больше 512 КиБ');
        }
        $data = file_get_contents($path);
        if (!is_string($data)) {
            throw new InvalidArgumentException('Не удалось прочитать файл');
        }
        return $data;
    }

    /**
     * @param array<string,list<int>> $fieldLimits Максимальная длина поля, отрицательное значение допускает пустое поле.
     * @param callable(array):array $validate Проверка ссылок и правил справочника без записи.
     * @param null|callable(array):array $identity Поля естественного ключа (по умолчанию все поля).
     * @return array{hash:string,total:int,rows:list<array<string,mixed>>,errors:list<string>}
     */
    public function preview(string $contents, array $fieldLimits, callable $validate, ?callable $identity = null, int $maxLineBytes = 512): array
    {
        if ($contents === '' || strlen($contents) > self::MAX_BYTES
            || str_contains($contents, "\0") || !mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidArgumentException('Нужен текстовый файл UTF-8 размером не более 512 КиБ');
        }

        $hash = hash('sha256', $contents);
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        $lines = preg_split('/\r\n|\n|\r/', $contents) ?: [];
        $rows = [];
        $errors = [];
        $seen = [];
        $total = 0;
        foreach ($lines as $offset => $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }

            $number = $offset + 1;
            if (++$total > self::MAX_ROWS) {
                throw new InvalidArgumentException('Импорт ограничен 200 записями за одну операцию');
            }
            if (strlen($line) > $maxLineBytes) {
                $errors[] = 'Строка ' . $number . ': превышена длина';
                continue;
            }

            $columns = array_map(static fn ($value): string => trim((string) $value), str_getcsv($line, ';', '"', ''));
            $type = strtolower((string) array_shift($columns));
            $limits = $fieldLimits[$type] ?? null;
            if ($limits === null || count($columns) !== count($limits)) {
                $errors[] = 'Строка ' . $number . ': неверный тип, количество полей или длина';
                continue;
            }
            foreach ($columns as $index => $value) {
                if (($value === '' && $limits[$index] > 0) || mb_strlen($value) > abs($limits[$index])) {
                    $errors[] = 'Строка ' . $number . ': неверный тип, количество полей или длина';
                    continue 2;
                }
            }

            $row = ['line' => $number, 'type' => $type, 'fields' => $columns];
            $values = $identity === null ? $columns : $identity($row);
            $key = serialize([$type, array_map(mb_strtolower(...), $values)]);
            if (isset($seen[$key])) {
                $errors[] = 'Строка ' . $number . ': повтор записи';
                continue;
            }
            $seen[$key] = true;
            $rows[] = $row;
        }

        if ($rows === [] && $errors === []) {
            $errors[] = 'Файл не содержит записей';
        }

        return ['hash' => $hash, 'total' => count($rows), 'rows' => $rows, 'errors' => $errors ?: $validate($rows)];
    }

    /**
     * @param callable(string):array $preview Тот же предпросмотр, который показан пользователю.
     * @param array<string,int> $priority Порядок для зависимых записей.
     * @param callable(array):bool $exists Уже есть без перезаписи.
     * @param callable(array):void $create Создать запись с её штатной историей.
     * @return array{created:int,existing:int,total:int}
     */
    public function apply(
        string $contents,
        string $expectedHash,
        callable $preview,
        array $priority,
        callable $exists,
        callable $create,
    ): array {
        if (preg_match('/^[0-9a-f]{64}$/D', $expectedHash) !== 1
            || !hash_equals($expectedHash, hash('sha256', $contents))) {
            throw new InvalidArgumentException('Файл изменился после предварительного просмотра');
        }

        $this->database->beginTransaction();
        try {
            $checked = $preview($contents);
            if ($checked['errors'] !== []) {
                throw new InvalidArgumentException(implode('; ', array_slice($checked['errors'], 0, 3)));
            }

            $rows = $checked['rows'];
            usort($rows, static fn (array $a, array $b): int =>
                ($priority[$a['type']] <=> $priority[$b['type']]) ?: ($a['line'] <=> $b['line']));

            $created = 0;
            $existing = 0;
            foreach ($rows as $row) {
                if ($exists($row)) {
                    $existing++;
                } else {
                    $create($row);
                    $created++;
                }
            }
            $this->database->endTransaction();
            return ['created' => $created, 'existing' => $existing, 'total' => count($rows)];
        } catch (Throwable $error) {
            $this->database->endTransaction(false);
            throw $error;
        }
    }
}
