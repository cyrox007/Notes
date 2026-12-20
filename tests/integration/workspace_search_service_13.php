<?php

declare(strict_types=1);

use Core\ModuleCapabilityRegistry;
use Core\WorkspaceSearchProvider;
use Core\WorkspaceSearchService;

$root = dirname(__DIR__, 2);
require_once $root . '/core/RuntimeAutoloader.php';
Core\RuntimeAutoloader::register($root);

function searchAssert(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function result(string $uid, string $title, string $href = '/notes/x'): array
{
    return ['uid' => $uid, 'title' => $title, 'href' => $href, 'content' => 'Не выдавать'];
}

final class FixtureSearchProvider implements WorkspaceSearchProvider
{
    public array $calls = [];
    public ?Throwable $fault = null;

    public function __construct(private readonly array $candidates, public array $results)
    {
    }

    public function searchCandidateIds(int $actor, string $query, int $limit): array
    {
        $this->calls[] = [$actor, $query, $limit];
        if ($this->fault !== null) throw $this->fault;
        return $this->candidates;
    }

    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array
    {
        $this->calls[] = [$actor, $uids, $searchQuery];
        return $this->results;
    }
}

$boards = new FixtureSearchProvider(['x', 'stale', 'x', 'external', 'bad', 'spaces', 'slash'], [
    'x' => result('x', 'Янтарь', '/boards/?board=x'),
    'external' => result('external', 'Скрыть', '//example.invalid/a'),
    'bad' => result('other', 'Подменённый ключ'),
    'spaces' => result('spaces', 'Скрыть', "/\texample.invalid"),
    'slash' => result('slash', 'Скрыть', '/\\example.invalid'),
    'not_candidate' => result('not_candidate', 'Не найдено'),
]);
$tasks = new FixtureSearchProvider(['x'], ['x' => result('x', 'Абрикос', '/tasks/?task=x')]);
$fault = new FixtureSearchProvider([], []);
$fault->fault = new LogicException('Не выдавать внутреннюю ошибку');
$hidden = new FixtureSearchProvider([], []);
$hidden->fault = new DomainException('Закрытый модуль', 403);
$unregistered = new FixtureSearchProvider(['x'], ['x' => result('x', 'Не подключено')]);

$registry = new ModuleCapabilityRegistry();
foreach (['tasks' => $tasks, 'boards' => $boards, 'broken' => $fault, 'denied' => $hidden] as $id => $provider) {
    $registry->register($id, WorkspaceSearchProvider::CAPABILITY_PREFIX . $id, $provider);
}
$registry->register('wrong', 'workspace.search.mismatch', $unregistered);
$registry->register('notes', 'workspace.notes.calendar-links', $unregistered);
$registry->seal();

$service = new WorkspaceSearchService($registry);
$items = $service->search(7, '  запрос  ', page: 1, size: 1);
searchAssert($items === ['items' => [['module' => 'boards', 'uid' => 'x', 'title' => 'Янтарь',
    'href' => '/boards/?board=x']], 'has_more' => true, 'partial' => true],
    'Первая страница не изолировала поставщиков или непроверенные результаты');
searchAssert($boards->calls === [[7, 'запрос', 50], [7, ['x','stale','external','bad','spaces','slash'], 'запрос']]
    && $unregistered->calls === [], 'Повторный UID, неявное подключение или дополнительные обращения');
$sorted = $service->search(7,'запрос',size:1,sort:'title');
searchAssert($sorted['items'][0]['module'] === 'tasks' && $sorted['has_more'], 'Нет стабильной сортировки названий');
$last = $service->search(7,'запрос',page:2,size:1,sort:'title');
searchAssert($last['items'][0]['module'] === 'boards' && !$last['has_more'], 'Неверная граница страницы');
$boards->results = [];
searchAssert($service->search(7,'запрос','boards',size:1) === ['items'=>[],'has_more'=>false,'partial'=>false],
    'Старые кандидаты вернулись в выдачу или индикатор следующей страницы');
searchAssert($service->search(7,'запрос','denied') === ['items'=>[],'has_more'=>false,'partial'=>false],
    'Отказ в праве раскрыл наличие закрытого модуля');

// The store now has a different title after the candidate query.
$renamed = new class implements WorkspaceSearchProvider {
    public function searchCandidateIds(int $actor, string $query, int $limit): array
    {
        return ['n1'];
    }

    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array
    {
        $currentTitle = 'Новое название %_';
        if ($searchQuery !== null && !str_contains($currentTitle, $searchQuery)) return [];
        return ['n1' => result('n1', $currentTitle)];
    }
};
$renameRegistry = new ModuleCapabilityRegistry();
$renameRegistry->register('notes', 'workspace.search.notes', $renamed);
$renameRegistry->seal();
$renameService = new WorkspaceSearchService($renameRegistry);
searchAssert($renameService->search(7, 'Старое название') === ['items'=>[],'has_more'=>false,'partial'=>false],
    'После переименования в выдачу попал результат, не соответствующий запросу');
searchAssert($renameService->search(7, ' %_ ')['items'][0]['title'] === 'Новое название %_',
    'Повторное разрешение должно учитывать тот же буквальный запрос');

$oversized = new FixtureSearchProvider(array_map('strval', range(1, 60)), []);
$limitRegistry = new ModuleCapabilityRegistry();
$limitRegistry->register('large', 'workspace.search.large', $oversized);
$limitRegistry->seal();
(new WorkspaceSearchService($limitRegistry))->search(7, 'запрос');
searchAssert(count($oversized->calls[1][1]) === 50 && $oversized->calls[1][1][49] === '50',
    'Поставщик вышел за пределы пакета проверки');
foreach ([
    fn () => $service->search(0, 'запрос'),
    fn () => $service->search(7, ''),
    fn () => $service->search(7, str_repeat('я', 101)),
    fn () => $service->search(7, "а\x00б"),
    fn () => $service->search(7, 'запрос', page: 21),
    fn () => $service->search(7, 'запрос', size: 26),
    fn () => $service->search(7, 'запрос', sort: 'debug'),
] as $invalid) {
    try {
        $invalid();
        throw new RuntimeException('Недопустимый вызов поиска принят');
    } catch (InvalidArgumentException | DomainException) {
        // Rejected before a provider can see the request.
    }
}
// Проверяем тот же Request и контроллер, которые принимает GET /search/,
// не поднимая production-сессию и не создавая данные модулей.
Core\ModuleRuntimeLoader::boot(Core\ModuleRegistry::discover($root . '/modules', '1.3.0'), []);
session_start();
$_SESSION['user_id'] = 7;
$controller = new class extends App\Controllers\MainController {
    public array $view = [];

    public function __construct() {}
    public function __destruct() {}

    protected function render_template(string $template, ?array $data = null): void
    {
        searchAssert($template === 'core/search', 'Неожиданное представление поиска');
        $this->view = $data ?? [];
    }
};
foreach ([
    ['q' => 'Запись', 'sort' => 'title order'],
    ['q' => '', 'module' => 'bad module'],
    ['q' => '', 'page' => '21'],
    ['q' => '', 'sort' => 'unknown'],
    ['q' => "\xFF"],
    ['q' => "Файл\t"],
    ['q' => "Файл\x00"],
    ['q' => ['Запись']],
] as $input) {
    $_GET = $input;
    http_response_code(200);
    $controller->search(new Core\Request());
    searchAssert(http_response_code() === 422 && $controller->view['search_error']
        && $controller->view['search_result'] === null && $controller->view['search_query'] === '',
        'Неверные параметры поиска скрыты или заменены значениями по умолчанию');
}
foreach ([[], ['q' => '   ', 'module' => 'notes', 'sort' => 'title']] as $initial) {
    $_GET = $initial;
    http_response_code(200);
    $controller->search(new Core\Request());
    searchAssert(http_response_code() === 200 && !$controller->view['search_error']
        && $controller->view['search_result'] === null && $controller->view['search_query'] === '',
        'Пустая форма не должна запускать поиск или показывать ошибку');
}
$literal = 'Запись «Осень» & "Копия" <часть> %_ &amp;';
$_GET = ['q' => ' ' . $literal . ' ', 'module' => 'notes', 'sort' => 'title', 'page' => '2'];
http_response_code(200);
$controller->search(new Core\Request());
searchAssert(http_response_code() === 200 && !$controller->view['search_error']
    && $controller->view['search_query'] === $literal && $controller->view['search_module'] === 'notes'
    && $controller->view['search_sort'] === 'title' && $controller->view['search_page'] === 2,
    'Буквальный запрос или состояние формы изменились при разборе GET');
echo "Workspace search: filtered, fresh, bounded, stable and resilient\n";
