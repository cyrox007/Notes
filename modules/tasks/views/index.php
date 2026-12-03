<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
$currentUser = isset($user) && is_array($user) ? $user : [];
$access = isset($workspaceAccess) && is_array($workspaceAccess) ? $workspaceAccess : [];
$taskRows = isset($tasks) && is_array($tasks) ? $tasks : [];
$categoryRows = isset($categories) && is_array($categories) ? $categories : [];
$statsData = isset($stats) && is_array($stats) ? $stats : [];
$pager = isset($pagination) && is_array($pagination) ? $pagination : [];
$filter = isset($currentFilter) ? (string) $currentFilter : 'all';
$sort = isset($currentSort) ? (string) $currentSort : 'created_at';
$direction = isset($currentDirection) && strtolower((string) $currentDirection) === 'asc' ? 'asc' : 'desc';
$siteName = isset($sitename) ? (string) $sitename : 'Workspace Organizer';
$workspaceVersion = isset($version) ? (string) $version : '';
$baseUrl = isset($base_url) ? rtrim((string) $base_url, '/') : '';
$tasksRoute = $view->route('tasks');
$manualOrder = !empty($dayQueueActive);
$queueVersion = max(1, (int) ($dayQueueVersion ?? 1));
$dayLabel = in_array($filter, ['today', 'tomorrow'], true) ? $filter : '';
$quickFilters = [
    'all' => 'Мои задачи',
    'today' => 'Сегодня',
    'tomorrow' => 'Завтра',
    'overdue' => 'Просрочено',
];
$quickCounts = [
    'today' => (int) ($statsData['today'] ?? 0),
    'tomorrow' => (int) ($statsData['tomorrow'] ?? 0),
    'overdue' => (int) ($statsData['overdue'] ?? 0),
];
$filterLabels = [
    'week' => 'Неделя',
    'pending' => 'Запланировано',
    'studying' => 'Изучение',
    'in_progress' => 'В работе',
    'review' => 'Проверка',
    'completed' => 'Завершены',
    'archive' => 'Архив',
];

ob_start();
?>
<section class="module-page-header module-page-header--tasks">
    <div><h1>Мои задачи</h1></div>
</section>

<section class="tasks-assignee" data-assignee-queue
         data-queue-url="<?= $view->e($view->route('tasks_assignee_queue')) ?>"
         data-timezone-url="<?= $view->e($view->route('tasks_assignee_timezone')) ?>"
         data-personal-url="<?= $view->e($tasksRoute) ?>"
         data-boards-url="<?= $view->e($view->route('task_boards')) ?>">
    <div class="tasks-assignee__heading">
        <div>
            <h2>Моя рабочая очередь</h2>
            <p>Личные и назначенные командные задачи в одном месте.</p>
        </div>
        <button type="button" class="btn-secondary" data-queue-refresh>Обновить</button>
    </div>
    <form data-queue-timezone-form class="tasks-assignee__timezone-form">
        <?= $view->csrfInput() ?>
        <label for="tasks-user-timezone">Мой часовой пояс</label>
        <input id="tasks-user-timezone" name="timezone" type="text" list="tasks-timezones"
               maxlength="64" autocomplete="off" placeholder="Europe/Moscow" required>
        <datalist id="tasks-timezones">
            <option value="Europe/Moscow">
            <option value="Europe/Amsterdam">
            <option value="Europe/Kaliningrad">
            <option value="Asia/Yekaterinburg">
            <option value="Asia/Novosibirsk">
            <option value="Asia/Vladivostok">
            <option value="UTC">
        </datalist>
        <label><input type="checkbox" name="morning_digest_enabled" value="1"> Получать утреннюю сводку задач через уведомления</label>
        <label for="tasks-repeat-interval">Повторять напоминания о просроченных задачах
            <select id="tasks-repeat-interval" name="repeat_interval_days">
                <option value="0">Не повторять</option>
                <option value="1">Каждый день</option>
                <option value="3">Каждые 3 дня</option>
                <option value="7">Каждые 7 дней</option>
            </select>
        </label>
        <p class="tasks-assignee__hint">Повторы личных и назначенных командных задач приходят в 09:00 по вашему часовому поясу. Первый повтор — на следующий день после срока. Настройка действует независимо от утренней сводки.</p>
        <button type="submit" class="btn-secondary">Сохранить настройки</button>
    </form>
    <p data-queue-status role="status" aria-live="polite">Загружаем рабочую очередь…</p>
    <p data-queue-summary class="tasks-assignee__summary"></p>
    <div data-queue-groups class="tasks-assignee__groups"></div>
</section>

<section class="tasks" data-archive="<?= $filter === 'archive' ? '1' : '0' ?>"
         data-day-queue="<?= $view->e($dayLabel) ?>"
         data-day-order-enabled="<?= $manualOrder ? '1' : '0' ?>"
         data-day-queue-version="<?= $queueVersion ?>"
         data-day-order-url="<?= $view->e($view->route('task_day_order')) ?>">
    <nav class="tasks__filters tasks__day-shortcuts" aria-label="Личная рабочая очередь">
        <?php foreach ($quickFilters as $code => $label): ?>
            <a href="<?= $view->e($tasksRoute . '?filter=' . rawurlencode($code)) ?>"
               class="filter-btn<?= $filter === $code ? ' active' : '' ?>"
               <?= $filter === $code ? 'aria-current="page"' : '' ?>>
                <?= $view->e($label) ?>
                <?php if (isset($quickCounts[$code])): ?>
                    <span class="tasks__quick-count">(<?= $quickCounts[$code] ?>)</span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <div class="tasks__controls">
        <details class="tasks__filter-panel"<?= $filter !== 'all' ? ' open' : '' ?>>
            <summary><i class="fa fa-filter" aria-hidden="true"></i> Фильтры и сортировка</summary>
        <div class="tasks__filters">
            <?php foreach ($filterLabels as $code => $label): ?>
                <a href="<?= $view->e($tasksRoute . '?filter=' . rawurlencode($code)) ?>" class="filter-btn<?= $filter === $code ? ' active' : '' ?>"><?= $view->e($label) ?></a>
            <?php endforeach; ?>
        </div>

        <form method="get" action="<?= $view->e($tasksRoute) ?>" class="tasks__sort-form">
            <input type="hidden" name="filter" value="<?= $view->e($filter) ?>">
            <label>
                Сортировка
                <select name="sort">
                    <?php if ($dayLabel !== ''): ?>
                        <option value="manual" <?= $sort === 'manual' ? 'selected' : '' ?>>Мой порядок</option>
                    <?php endif; ?>
                    <option value="created_at" <?= $sort === 'created_at' ? 'selected' : '' ?>>По созданию</option>
                    <option value="updated_at" <?= $sort === 'updated_at' ? 'selected' : '' ?>>По изменению</option>
                    <option value="due_date" <?= $sort === 'due_date' ? 'selected' : '' ?>>По сроку</option>
                    <option value="priority" <?= $sort === 'priority' ? 'selected' : '' ?>>По приоритету</option>
                    <option value="status" <?= $sort === 'status' ? 'selected' : '' ?>>По статусу</option>
                    <option value="title" <?= $sort === 'title' ? 'selected' : '' ?>>По названию</option>
                </select>
            </label>
            <select name="direction" aria-label="Направление сортировки">
                <option value="desc" <?= $direction === 'desc' ? 'selected' : '' ?>>↓</option>
                <option value="asc" <?= $direction === 'asc' ? 'selected' : '' ?>>↑</option>
            </select>
            <button type="submit" class="btn-secondary">Применить</button>
        </form>

        </details>
        <a class="btn-secondary tasks__archive-link" href="<?= $view->e($tasksRoute . ($filter === 'archive' ? '?filter=all' : '?filter=archive')) ?>"><i class="fa <?= $filter === 'archive' ? 'fa-columns' : 'fa-archive' ?>" aria-hidden="true"></i> <?= $filter === 'archive' ? 'К задачам' : 'Архив задач' ?></a>
        <a class="btn-secondary" href="<?= $view->e($view->route('tasks_api_token_manage')) ?>"><i class="fa fa-key" aria-hidden="true"></i> Ключи API</a>
        <a class="btn-secondary tasks__shared-boards-link" data-shared-task-boards-link href="<?= $view->e($view->route('task_boards')) ?>"><i class="fa fa-users" aria-hidden="true"></i> Общие доски</a>
        <button class="btn-primary" id="open-create-task" type="button"><i class="fa fa-plus" aria-hidden="true"></i> Новая задача</button>
    </div>

    <div class="tasks__search-row" data-findability-slot></div>
    <div class="tasks__stats">
        <div class="stat-card stat-pending"><span class="stat-value"><?= (int) ($statsData['pending'] ?? 0) ?></span><span class="stat-label">Запланировано</span></div>
        <div class="stat-card stat-in_progress"><span class="stat-value"><?= (int) ($statsData['in_progress'] ?? 0) ?></span><span class="stat-label">В работе</span></div>
        <div class="stat-card stat-studying"><span class="stat-value"><?= (int) ($statsData['studying'] ?? 0) ?></span><span class="stat-label">Изучение</span></div>
        <div class="stat-card stat-review"><span class="stat-value"><?= (int) ($statsData['review'] ?? 0) ?></span><span class="stat-label">Проверка</span></div>
        <div class="stat-card stat-completed"><span class="stat-value"><?= (int) ($statsData['completed'] ?? 0) ?></span><span class="stat-label">Завершено</span></div>
        <div class="stat-card stat-overdue"><span class="stat-value"><?= (int) ($statsData['overdue'] ?? 0) ?></span><span class="stat-label">Просрочено</span></div>
    </div>

    <details class="tasks__category-create" id="task-category-create">
        <summary><i class="fa fa-tags" aria-hidden="true"></i> Создать новую категорию</summary>
        <p class="task-category-help">Категории — метки для группировки задач, например «Работа» или «Личное». Создайте категорию, затем выберите её в карточке задачи и нажмите «Назначить». Одну категорию можно назначить нескольким задачам, а задаче — несколько категорий.</p>
        <form action="<?= $view->e($view->route('create_category')) ?>" method="post" class="category-create-form">
            <?= $view->csrfInput() ?>
            <input type="hidden" name="command_id" value="<?= $view->e('task:category:' . bin2hex(random_bytes(16))) ?>">
            <label>Новая категория<input type="text" name="name" maxlength="120" required placeholder="Например: Проект"></label>
            <label>Цвет<input type="color" name="color" value="#3498db"></label>
            <label>
                Иконка
                <select name="icon">
                    <option value="fa-folder">Папка</option>
                    <option value="fa-briefcase">Работа</option>
                    <option value="fa-star">Важное</option>
                    <option value="fa-users">Команда</option>
                    <option value="fa-calendar">Сроки</option>
                    <option value="fa-check">Контроль</option>
                </select>
            </label>
            <button type="submit" class="btn-secondary">Создать категорию</button>
        </form>
    </details>

    <div id="create-task-modal" class="modal" hidden>
        <div class="modal-content">
            <button class="modal-close-button" type="button" data-task-modal-close aria-label="Закрыть">&times;</button>
            <h2>Новая задача</h2>
            <form action="<?= $view->e($view->route('task_create')) ?>" method="post" class="task-form">
                <?= $view->csrfInput() ?>
                <div class="form-group"><label for="title">Название *</label><input type="text" id="title" name="title" maxlength="255" required placeholder="Введите название задачи"></div>
                <div class="form-group"><label for="description">Описание</label><textarea id="description" name="description" rows="4" maxlength="10000" placeholder="Описание задачи (необязательно)"></textarea></div>
                <div class="form-row">
                    <div class="form-group">
                        <label for="priority">Приоритет</label>
                        <select id="priority" name="priority"><option value="low">Низкий</option><option value="medium" selected>Средний</option><option value="high">Высокий</option><option value="urgent">Срочный</option></select>
                    </div>
                    <div class="form-group"><label for="due_date">Срок выполнения</label><input type="datetime-local" id="due_date" name="due_date"></div>
                </div>
                <div class="form-actions"><button type="button" class="btn-secondary" data-task-modal-close>Отмена</button><button type="submit" class="btn-primary">Создать задачу</button></div>
            </form>
        </div>
    </div>

    <?php if ($manualOrder): ?>
        <p class="tasks__order-status" data-day-order-status role="status" aria-live="polite">
            Используйте стрелки на карточке, чтобы изменить порядок задач на <?= $filter === 'today' ? 'сегодня' : 'завтра' ?>.
        </p>
    <?php endif; ?>
    <?php if (!empty($focusedTask)): ?>
        <p><a class="btn-secondary" href="<?= $view->e($tasksRoute) ?>">Показать все задачи</a></p>
    <?php endif; ?>
    <div class="tasks__list">
        <?php if ($taskRows !== []): ?>
            <?php foreach ($taskRows as $taskRow): ?>
                <?php if (!is_array($taskRow)) { continue; } ?>
                <?= $view->partial('@tasks/elements/task_item/index', ['task' => $taskRow, 'user' => $currentUser, 'categories' => $categoryRows,
                    'dayQueueEnabled' => $manualOrder]) ?>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="tasks__empty"><p><?= $filter === 'archive' ? 'В архиве пока нет задач. Задачу можно убрать сюда кнопкой «В архив» на её карточке.' : 'Здесь пока нет задач. Создайте первую задачу!' ?></p></div>
        <?php endif; ?>
    </div>
</section>
<?php
$content = (string) ob_get_clean();
echo $view->layout('core/base', [
    'title' => 'Задачи',
    'sitename' => $siteName,
    'version' => $workspaceVersion,
    'base_url' => $baseUrl,
    'base_path' => $base_path ?? '',
    'user' => $currentUser,
    'workspaceAccess' => $access,
    'pagination' => $pager,
    'socket_ticket' => $socket_ticket ?? '',
    'socket_url' => $socket_url ?? '',
    'module_styles' => [
        $view->moduleAsset('tasks', 'style.css'),
        $view->moduleAsset('tasks', 'hardening.css'),
        $view->moduleAsset('tasks', 'kanban.css'),
        $view->moduleAsset('tasks', 'kanban-handle.css'),
        $view->moduleAsset('tasks', 'assignee-queue.css'),
    ],
    'module_scripts' => [
        $view->moduleAsset('tasks', 'tasks-page.js'),
        $view->moduleAsset('tasks', 'tasks-versioned-mutations.js'),
        $view->moduleAsset('tasks', 'tasks-day-order.js'),
        $view->moduleAsset('tasks', 'tasks-kanban.js'),
        $view->moduleAsset('tasks', 'task-boards-nav.js'),
        $view->moduleAsset('tasks', 'assignee-queue.js'),
    ],
], $content);
