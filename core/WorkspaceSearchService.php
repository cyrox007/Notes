<?php

declare(strict_types=1);

namespace Core;

use DomainException;
use InvalidArgumentException;
use Throwable;

/** Общая выдача поверх явно зарегистрированных поисковых возможностей модулей. */
final class WorkspaceSearchService
{
    private const MAX_PROVIDERS = 16;
    private const MAX_PAGE = 20;
    private const MAX_PAGE_SIZE = 25;

    public function __construct(private readonly ModuleCapabilityRegistry $registry)
    {
    }

    /**
     * Окно ограничено 50 кандидатами на модуль; это не полный индекс.
     * Результат не содержит счётчиков или идентификаторов непроверенных кандидатов.
     * @return array{items:list<array{module:string,uid:string,title:string,href:string}>,has_more:bool,partial:bool}
     */
    public function search(
        int $actor,
        string $query,
        ?string $module = null,
        int $page = 1,
        int $size = 20,
        string $sort = 'module',
    ): array {
        if ($actor <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        $query = self::validateCriteria($query, $module, $page, $size, $sort);

        $items = [];
        $partial = false;
        $processed = 0;
        foreach ($this->registry->providers() as $capability => $moduleId) {
            if ($capability !== WorkspaceSearchProvider::CAPABILITY_PREFIX . $moduleId
                || ($module !== null && $module !== $moduleId)) {
                continue;
            }
            if (++$processed > self::MAX_PROVIDERS) {
                $partial = true;
                break;
            }
            try {
                $provider = $this->registry->require($capability, WorkspaceSearchProvider::class);
                $candidates = $provider->searchCandidateIds($actor, $query, WorkspaceSearchProvider::MAX_CANDIDATES);
                $ids = [];
                foreach (array_slice($candidates, 0, WorkspaceSearchProvider::MAX_CANDIDATES) as $uid) {
                    if (is_string($uid) && $uid !== '' && strlen($uid) <= 128) {
                        $ids[$uid] = $uid;
                    }
                }
                if ($ids === []) {
                    continue;
                }

                $resolved = $provider->resolveSearchResults($actor, array_values($ids), $query);
                foreach ($ids as $uid) {
                    $row = $resolved[$uid] ?? null;
                    if (!is_array($row) || ($row['uid'] ?? null) !== $uid
                        || !is_string($row['title'] ?? null)
                        || !mb_check_encoding($row['title'], 'UTF-8')
                        || !self::isLocalHref($row['href'] ?? null)) {
                        continue;
                    }
                    $items[] = ['module' => $moduleId, 'uid' => $uid, 'title' => $row['title'], 'href' => $row['href']];
                }
            } catch (DomainException $error) {
                if (!in_array($error->getCode(), [401, 403], true)) {
                    $partial = true;
                }
            } catch (Throwable) {
                // Не передаём наружу имя отказавшего поставщика, запрос, исключение или его аргументы.
                $partial = true;
            }
        }

        if ($sort === 'title') {
            usort($items, static function (array $a, array $b): int {
                return strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'))
                    ?: strcmp($a['module'], $b['module'])
                    ?: strcmp($a['uid'], $b['uid']);
            });
        }
        $offset = ($page - 1) * $size;
        return ['items' => array_slice($items, $offset, $size),
            'has_more' => $page < self::MAX_PAGE && count($items) > $offset + $size,
            'partial' => $partial];
    }

    /** Одна проверка критериев для пустой формы и запуска поиска. */
    public static function validateCriteria(
        string $query, ?string $module, int $page, int $size = 20, string $sort = 'module', bool $allowEmpty = false,
    ): string {
        if (!mb_check_encoding($query, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $query) === 1) {
            throw new InvalidArgumentException('Некорректные параметры поиска');
        }
        $query = trim($query);
        if ((!$allowEmpty && $query === '') || mb_strlen($query, 'UTF-8') > WorkspaceSearchProvider::MAX_QUERY_LENGTH
            || ($module !== null && preg_match('/^[a-z][a-z0-9_.-]{1,95}$/D', $module) !== 1)
            || $page < 1 || $page > self::MAX_PAGE || $size < 1 || $size > self::MAX_PAGE_SIZE
            || !in_array($sort, ['module', 'title'], true)) {
            throw new InvalidArgumentException('Некорректные параметры поиска');
        }
        return $query;
    }

    private static function isLocalHref(mixed $href): bool
    {
        return is_string($href) && str_starts_with($href, '/') && !str_starts_with($href, '//')
            && !str_contains($href, '\\') && preg_match('/[\x00-\x20\x7f]/', $href) === 0;
    }
}
