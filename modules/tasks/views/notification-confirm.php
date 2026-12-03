<?php
declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
$baseUrl = isset($base_url) ? rtrim((string) $base_url, '/') : '';
$notificationId = max(1, (int) ($notificationId ?? 0));
ob_start();
?>
<section class="module-page-header module-page-header--tasks">
    <div>
        <h1>Подтверждение действия</h1>
        <p>Выберите действие и подтвердите изменение задачи. Открытие ссылки ничего не изменяет.</p>
    </div>
</section>
<section class="tasks" data-notification-action-preview
         data-confirm-url="<?= $view->e($view->route('task_notification_confirm', ['notificationId' => $notificationId])) ?>"
         data-inspect-url="<?= $view->e($view->route('task_notification_inspect', ['notificationId' => $notificationId])) ?>">
    <div class="tasks__controls" style="max-width:600px">
        <h2>Действие с задачей</h2>
        <p>Действие применяется только к вашей личной или назначенной командной задаче. После подтверждения вернуть одноразовую ссылку в рабочее состояние нельзя.</p>
        <p data-notification-action-feedback role="status" aria-live="polite">Проверяем ссылку…</p>
        <div data-notification-action-choice hidden>
            <label>
                Действие
                <select data-notification-action-select disabled>
                    <option value="complete_task">Завершить задачу</option>
                    <option value="postpone_task">Отложить задачу</option>
                </select>
            </label>
            <div data-notification-action-date-group hidden>
                <label>
                    Новый срок
                    <input type="datetime-local" data-notification-action-date disabled>
                </label>
                <p>Укажите срок позже текущего. Часовой пояс установки: <?= $view->e(date_default_timezone_get()) ?>.</p>
            </div>
        </div>
        <button class="filter-btn" type="button" data-notification-action-confirm disabled>Подтвердить действие</button>
        <a class="filter-btn" href="<?= $view->e($view->route('task_notification_preview', ['notificationId' => $notificationId]) . '?open=1') ?>">Открыть задачу</a>
    </div>
</section>
<?php
$content = (string) ob_get_clean();
echo $view->layout('core/base', [
    'title' => 'Подтверждение действия с задачей',
    'sitename' => $sitename ?? 'Workspace Organizer',
    'version' => $version ?? '',
    'base_url' => $baseUrl,
    'base_path' => $base_path ?? '',
    'user' => $user ?? [],
    'workspaceAccess' => $workspaceAccess ?? [],
    'module_styles' => [$view->moduleAsset('tasks', 'style.css')],
    'module_scripts' => [$view->moduleAsset('tasks', 'notification-action-preview.js')],
], $content);
