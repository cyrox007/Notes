<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
$access = $workspaceAccess ?? [];
$baseUrl = $base_url ?? '';
$searchUrl = $view->route('workspace_search');
$labels = ['workspaces' => 'Рабочие пространства', 'boards' => 'Визуальные доски', 'notes' => 'Личные заметки', 'tasks' => 'Личные задачи', 'calendar' => 'Личные события календаря', 'auto' => 'Автомобили', 'files' => 'Личные файлы'];
$pageHref = static fn(int $page): string => $searchUrl . '?' . http_build_query([
    'q' => $search_query, 'module' => $search_module, 'sort' => $search_sort, 'page' => $page,
], '', '&', PHP_QUERY_RFC3986);

ob_start();
?>
<section class="workspace-home" aria-labelledby="workspace-search-title" data-workspace-search>
    <div class="workspace-home__section-heading">
        <h1 id="workspace-search-title">Поиск в Workspace</h1>
    </div>
    <section class="workspace-home__overview" aria-label="Поиск и результаты">
        <p>Поиск по названиям рабочих пространств, доступных досок, личных заметок, задач, событий календаря, автомобилей и личных файлов. Содержимое файлов, текст заметок и описания задач и событий не ищутся.</p>
        <form class="list-findability" role="search" action="<?= $view->e($searchUrl) ?>" method="get">
            <label class="list-findability__search">
                <span>Поисковый запрос</span>
                <input type="search" name="q" maxlength="100" required placeholder="Введите название"
                    value="<?= $view->e($search_query ?? '') ?>">
            </label>
            <label>
                Раздел
                <select name="module">
                    <option value="">Все подключённые</option>
                    <?php foreach ($labels as $moduleId => $label): ?>
                        <?php if (!empty($access[$moduleId])): ?>
                            <option value="<?= $view->e($moduleId) ?>"<?= $search_module === $moduleId ? ' selected' : '' ?>><?= $view->e($label) ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                Сортировка
                <select name="sort">
                    <option value="module">По разделу</option>
                    <option value="title"<?= $search_sort === 'title' ? ' selected' : '' ?>>По названию</option>
                </select>
            </label>
            <button type="submit" class="list-findability__submit">Найти</button>
            <?php if ($search_query !== '' || $search_error): ?>
                <a class="list-findability__clear" href="<?= $view->e($searchUrl) ?>">Сбросить</a>
            <?php endif; ?>
        </form>
        <?php if ($search_error): ?>
            <p role="alert">Некорректные параметры поиска. Введите название заново.</p>
        <?php elseif ($search_result !== null): ?>
            <p data-search-scope>Сортировка и страницы охватывают до <?= \Core\WorkspaceSearchProvider::MAX_CANDIDATES ?> результатов из каждого раздела. Если нужного результата нет, уточните запрос.</p>
            <?php if ($search_result['partial']): ?>
                <p role="status">Не все разделы ответили. Попробуйте повторить поиск позже.</p>
            <?php endif; ?>
            <?php if ($search_result['items'] === []): ?>
                <p data-search-empty><?= $search_result['partial'] ? 'В ответивших разделах ничего не найдено.' : 'Ничего не найдено.' ?></p>
            <?php else: ?>
                <div class="workspace-home__overview-grid" aria-label="Результаты поиска">
                    <?php foreach ($search_result['items'] as $item): ?>
                        <a class="workspace-home__overview-item" data-search-result href="<?= $view->e($baseUrl . $item['href']) ?>">
                            <span class="workspace-home__overview-value"><i class="fa fa-search" aria-hidden="true"></i></span>
                            <span><strong class="workspace-home__board-title"><?= $view->e($item['title']) ?></strong>
                                <small><?= $view->e($labels[$item['module']] ?? $item['module']) ?></small></span>
                            <i class="fa fa-angle-right" aria-hidden="true"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($search_page > 1 || $search_result['has_more']): ?>
                <nav class="list-pagination" aria-label="Страницы поиска">
                    <?php if ($search_page > 1): ?>
                        <a href="<?= $view->e($pageHref($search_page - 1)) ?>">Назад</a>
                    <?php endif; ?>
                    <span>Страница <?= $search_page ?></span>
                    <?php if ($search_result['has_more']): ?>
                        <a href="<?= $view->e($pageHref($search_page + 1)) ?>">Дальше</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</section>
<?php
echo $view->layout('core/base', [
    'title' => 'Поиск',
    'sitename' => $sitename ?? '',
    'version' => $version ?? '',
    'base_url' => $baseUrl,
    'base_path' => $base_path ?? '',
    'user' => $user ?? [],
    'workspaceAccess' => $access,
    'socket_ticket' => $socket_ticket ?? '',
    'socket_url' => $socket_url ?? '',
], (string) ob_get_clean());
