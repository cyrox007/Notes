<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
$taskRow = isset($task) && is_array($task) ? $task : [];
$availableCategories = isset($categories) && is_array($categories) ? $categories : [];
$uid = (string) ($taskRow['uid'] ?? '');
$status = (string) ($taskRow['status'] ?? 'pending');
$priority = (string) ($taskRow['priority'] ?? 'medium');
$priorityLabels = ['low' => 'Низкий', 'medium' => 'Средний', 'high' => 'Высокий', 'urgent' => 'Срочный'];
$title = (string) ($taskRow['title'] ?? '');
$description = (string) ($taskRow['description'] ?? '');
$version = max(1, (int) ($taskRow['version'] ?? 1));
$taskCategories = isset($taskRow['categories']) && is_array($taskRow['categories']) ? $taskRow['categories'] : [];
$subtasks = isset($taskRow['subtasks']) && is_array($taskRow['subtasks']) ? $taskRow['subtasks'] : [];
$completion = max(0, min(100, (int) ($taskRow['completion_percentage'] ?? 0)));
$isOverdue = !empty($taskRow['is_overdue']);
$commandId = static fn (string $action): string => $action . '-' . bin2hex(random_bytes(12));

$formatDate = static function (mixed $value, string $format): string {
    $raw = trim((string) $value);
    if ($raw === '') return '';
    $timestamp = strtotime($raw);
    return $timestamp === false ? $raw : date($format, $timestamp);
};
$displayDescription = $description;
if (mb_strlen($displayDescription) > 200) {
    $displayDescription = rtrim(mb_substr($displayDescription, 0, 197)) . '...';
}
$dueDate = $formatDate($taskRow['due_date'] ?? '', 'd.m.Y H:i');
$dueInput = $formatDate($taskRow['due_date'] ?? '', 'Y-m-d\TH:i');
$createdAt = $formatDate($taskRow['created_at'] ?? '', 'd.m.Y H:i');
$editorId = 'task-editor-' . $uid;
?>
<div class="task-item task-priority-<?= $view->e($priority) ?>" data-task-id="<?= $view->e($uid) ?>" data-status="<?= $view->e($status) ?>" data-version="<?= $version ?>">
    <div class="task-header">
        <div class="task-title-section">
            <input type="checkbox" class="task-complete-toggle" <?= !empty($taskRow['archived_at']) ? 'disabled' : '' ?> <?= $status === 'completed' ? 'checked' : '' ?> data-task-id="<?= $view->e($uid) ?>" title="Отметить как выполненную">
            <h3 class="task-title<?= $status === 'completed' ? ' completed' : '' ?>"><?= $view->e($title) ?></h3>
            <span class="task-priority-badge"><?= $view->e($priorityLabels[$priority] ?? 'Не указан') ?></span>
        </div>

        <div class="task-actions">
            <?php if (!empty($dayQueueEnabled)): ?>
                <div class="task-day-order-controls" aria-label="Порядок задачи">
                    <button type="button" class="btn-icon" data-day-move="up"
                        aria-label="Переместить выше: <?= $view->e($title) ?>"
                        title="Переместить выше"><i class="fa fa-arrow-up" aria-hidden="true"></i></button>
                    <button type="button" class="btn-icon" data-day-move="down"
                        aria-label="Переместить ниже: <?= $view->e($title) ?>"
                        title="Переместить ниже"><i class="fa fa-arrow-down" aria-hidden="true"></i></button>
                </div>
            <?php endif; ?>
            <form action="<?= $view->e($view->route('update_task', ['uid' => $uid])) ?>" method="post" class="task-archive-form">
                <?= $view->csrfInput() ?>
                <input type="hidden" name="expected_version" value="<?= $version ?>">
                <input type="hidden" name="command_id" value="<?= $view->e($commandId('task-archive')) ?>">
                <input type="hidden" name="archived" value="<?= empty($taskRow['archived_at']) ? '1' : '0' ?>">
                <button type="submit" class="btn-icon" title="<?= empty($taskRow['archived_at']) ? 'В архив' : 'Восстановить' ?>" aria-label="<?= empty($taskRow['archived_at']) ? 'В архив' : 'Восстановить' ?>"><i class="fa <?= empty($taskRow['archived_at']) ? 'fa-archive' : 'fa-undo' ?>" aria-hidden="true"></i></button>
            </form>
            <select class="task-status-toggle" <?= !empty($taskRow['archived_at']) ? 'disabled' : '' ?> data-task-id="<?= $view->e($uid) ?>" aria-label="Статус задачи">
                <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Запланировано</option>
                <option value="studying" <?= $status === 'studying' ? 'selected' : '' ?>>Изучение</option>
                <option value="in_progress" <?= $status === 'in_progress' ? 'selected' : '' ?>>В работе</option>
                <option value="review" <?= $status === 'review' ? 'selected' : '' ?>>Проверка</option>
                <option value="completed" <?= $status === 'completed' ? 'selected' : '' ?>>Завершено</option>
            </select>
            <button type="button" class="btn-icon edit-task" data-task-id="<?= $view->e($uid) ?>" title="Редактировать"
                aria-expanded="false" aria-controls="<?= $view->e($editorId) ?>"><i class="fa fa-edit" aria-hidden="true"></i></button>
            <form action="<?= $view->e($view->route('delete_task', ['uid' => $uid])) ?>" method="post" class="task-delete-form" data-confirm-message="Вы уверены, что хотите удалить эту задачу?" data-confirm-title="Удаление задачи" data-confirm-text="Удалить">
                <?= $view->csrfInput() ?>
                <input type="hidden" name="expected_version" value="<?= $version ?>">
                <input type="hidden" name="command_id" value="<?= $view->e($commandId('task-delete')) ?>">
                <button type="submit" class="btn-icon delete-task" title="Удалить"><i class="fa fa-trash" aria-hidden="true"></i></button>
            </form>
        </div>
    </div>

    <?php if ($description !== ''): ?>
        <div class="task-description"><p><?= $view->e($displayDescription) ?></p></div>
    <?php endif; ?>

    <div class="task-meta">
        <?php if ($dueDate !== ''): ?>
            <div class="task-due-date<?= $isOverdue ? ' overdue' : '' ?>">
                <i class="fa fa-calendar" aria-hidden="true"></i>
                <span><?= $isOverdue ? 'Просрочено:' : 'Срок:' ?> <?= $view->e($dueDate) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($taskCategories !== []): ?>
            <div class="task-categories">
                <?php foreach ($taskCategories as $category): ?>
                    <?php
                        if (!is_array($category)) { continue; }
                        $categoryColor = strtolower((string) ($category['color'] ?? '#3498db'));
                        if (preg_match('/^#[0-9a-f]{6}$/', $categoryColor) !== 1) { $categoryColor = '#3498db'; }
                        $categoryIcon = strtolower((string) ($category['icon'] ?? 'fa-folder'));
                        if (preg_match('/^fa-[a-z0-9-]{1,48}$/', $categoryIcon) !== 1) { $categoryIcon = 'fa-folder'; }
                    ?>
                    <span class="category-badge">
                        <svg class="category-color-dot" viewBox="0 0 10 10" width="10" height="10" aria-hidden="true" focusable="false"><circle cx="5" cy="5" r="5" fill="<?= $view->e($categoryColor) ?>"></circle></svg>
                        <i class="fa <?= $view->e($categoryIcon) ?>" aria-hidden="true"></i>
                        <?= $view->e($category['name'] ?? '') ?>
                        <button type="button" class="detach-category-btn" data-task-id="<?= $view->e($uid) ?>" data-category-id="<?= $view->e($category['id'] ?? '') ?>" title="Убрать категорию" aria-label="Убрать категорию">×</button>
                    </span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="task-info">
            <span class="task-created">Создано: <?= $view->e($createdAt) ?></span>
            <span class="task-status-label"><?= $view->e($taskRow['status_label'] ?? '') ?></span>
        </div>
    </div>

    <div class="task-category-attach">
        <label>Категория задачи<select class="task-category-select" data-task-id="<?= $view->e($uid) ?>" aria-label="Категория задачи">
            <option value="">Выберите категорию</option>
            <?php foreach ($availableCategories as $category): ?>
                <?php if (!is_array($category)) { continue; } ?>
                <option value="<?= $view->e($category['id'] ?? '') ?>"><?= $view->e($category['name'] ?? '') ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="button" class="btn-sm attach-category-btn" disabled data-task-id="<?= $view->e($uid) ?>">Назначить</button>
        <a class="task-category-create-link" href="#task-category-create" data-category-create-open>Создать новую категорию</a>
    </div>

    <div class="task-subtasks" data-subtask-total="<?= count($subtasks) ?>">
        <div class="subtasks-header">
            <span class="task-subtasks__label">Подзадачи (<span class="task-subtasks__percent"><?= $completion ?></span>%)</span>
            <button type="button" class="btn-sm add-subtask-btn" data-task-id="<?= $view->e($uid) ?>">+ Добавить</button>
        </div>
        <progress class="task-subtasks__progress" max="100" value="<?= $completion ?>" aria-label="Прогресс подзадач"><?= $completion ?>%</progress>
        <ul class="subtasks-list">
            <?php foreach ($subtasks as $subtask): ?>
                <?php if (!is_array($subtask)) { continue; } $subtaskDone = (int) ($subtask['is_completed'] ?? 0) === 1; ?>
                <li class="subtask-item<?= $subtaskDone ? ' completed' : '' ?>" data-subtask-id="<?= $view->e($subtask['id'] ?? '') ?>">
                    <input type="checkbox" class="subtask-toggle" <?= $subtaskDone ? 'checked' : '' ?> data-subtask-id="<?= $view->e($subtask['id'] ?? '') ?>" aria-label="Статус подзадачи">
                    <span class="subtask-title"><?= $view->e($subtask['title'] ?? '') ?></span>
                    <button type="button" class="btn-icon delete-subtask" data-subtask-id="<?= $view->e($subtask['id'] ?? '') ?>" title="Удалить подзадачу"><i class="fa fa-times" aria-hidden="true"></i></button>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>

    <div id="<?= $view->e($editorId) ?>" class="task-edit-panel" data-task-edit-panel="<?= $view->e($uid) ?>" hidden>
        <form action="<?= $view->e($view->route('update_task', ['uid' => $uid])) ?>" method="post" class="task-edit-form">
            <?= $view->csrfInput() ?>
            <input type="hidden" name="expected_version" value="<?= $version ?>">
            <input type="hidden" name="command_id" value="<?= $view->e($commandId('task-edit')) ?>">
            <div class="form-group"><label for="<?= $view->e($editorId) ?>-title">Название</label><input id="<?= $view->e($editorId) ?>-title" type="text" name="title" maxlength="255" required value="<?= $view->e($title) ?>"></div>
            <div class="form-group"><label>Описание</label><textarea name="description" rows="4" maxlength="10000"><?= $view->e($description) ?></textarea></div>
            <div class="form-row">
                <div class="form-group">
                    <label>Статус</label>
                    <select name="status" <?= !empty($taskRow['archived_at']) ? 'disabled' : '' ?>>
                        <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Запланировано</option>
                        <option value="studying" <?= $status === 'studying' ? 'selected' : '' ?>>Изучение</option>
                        <option value="in_progress" <?= $status === 'in_progress' ? 'selected' : '' ?>>В работе</option>
                        <option value="review" <?= $status === 'review' ? 'selected' : '' ?>>Проверка</option>
                        <option value="completed" <?= $status === 'completed' ? 'selected' : '' ?>>Завершено</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Приоритет</label>
                    <select name="priority">
                        <?php foreach ($priorityLabels as $value => $label): ?>
                            <option value="<?= $view->e($value) ?>" <?= $priority === $value ? 'selected' : '' ?>><?= $view->e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group"><label>Срок выполнения</label><input type="datetime-local" name="due_date" value="<?= $view->e($dueInput) ?>"></div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn-primary">Сохранить</button>
                <?php if (empty($taskRow['archived_at'])): ?>
                    <button type="button" class="btn-secondary" data-offline-select="tasks" data-offline-uid="<?= $view->e($uid) ?>">Автономная копия</button>
                    <button type="button" class="btn-secondary" data-offline-save>Сохранить локально</button>
                <?php endif; ?>
                <button type="button" class="btn-secondary close-task-edit" data-task-id="<?= $view->e($uid) ?>">Отмена</button>
            </div>
            <span class="workspace-offline__editor-status" data-offline-editor-status role="status" aria-live="polite"></span>
        </form>
    </div>
</div>
