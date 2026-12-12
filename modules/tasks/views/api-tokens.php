<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
$baseUrl = isset($base_url) ? rtrim((string) $base_url, '/') : '';
$tokensList = $view->route('tasks_api_token_list');
$tokensCreate = $view->route('tasks_api_token_create');
$tokensRevoke = $view->route('tasks_api_token_revoke', ['tokenId' => 1]);
$revokeRoot = preg_replace('~/1/revoke/?$~', '/', $tokensRevoke);
$revokeRoot = is_string($revokeRoot) ? rtrim($revokeRoot, '/') : '';
ob_start();
?>
<main class="tasks-keys" data-tasks-api-keys
      data-history-url="<?= $view->e($view->route('tasks_api_token_history')) ?>"
      data-list-url="<?= $view->e($tokensList) ?>"
      data-create-url="<?= $view->e($tokensCreate) ?>"
      data-revoke-root="<?= $view->e($revokeRoot) ?>">
    <header class="tasks-keys__heading">
        <div>
            <a href="<?= $view->e($view->route('tasks')) ?>" class="tasks-keys__back">← Вернуться к задачам</a>
            <h1>Ключи API</h1>
            <p>Подключайте свои приложения без передачи пароля. Каждый ключ можно отозвать отдельно.</p>
        </div>
    </header>

    <div class="tasks-keys__grid">
        <section class="tasks-keys__panel" aria-labelledby="tasks-keys-create-label">
            <h2 id="tasks-keys-create-label">Новый ключ</h2>
            <form data-token-create>
                <?= $view->csrfInput() ?>
                <label>Название подключения
                    <input type="text" name="name" maxlength="100" required autocomplete="off"
                           placeholder="Например, личный телефон">
                </label>
                <label>Разрешения
                    <select name="scope">
                        <option value="tasks.read">Только просмотр задач</option>
                        <option value="tasks.write">Просмотр, создание и изменение задач</option>
                        <?php if (!empty($can_issue_workspace_key)): ?>
                            <option value="workspaces.read">Только просмотр рабочих пространств</option>
                        <?php endif ?>
                        <?php if (!empty($can_issue_workspace_create_key)): ?>
                            <option value="workspaces.create">Создание своих рабочих пространств</option>
                        <?php endif; ?>
                        <?php if (!empty($can_issue_workspace_members_key)): ?>
                            <option value="workspaces.members.write">Управление участниками рабочих пространств</option>
                        <?php endif; ?>
                        <?php if (!empty($can_issue_workspace_restore_archive_key)): ?>
                            <option value="workspaces.restore_archive">Восстановление своих рабочих пространств из архива</option>
                        <?php endif; ?>
                        <?php if (!empty($can_issue_workspace_archive_key)): ?>
                            <option value="workspaces.archive">Архивирование своих рабочих пространств</option>
                        <?php endif; ?>
                        <?php if (!empty($can_issue_note_metadata_key)): ?>
                            <option value="notes.metadata.read">Только названия личных заметок</option>
                        <?php endif ?>
                        <?php if (!empty($can_issue_board_metadata_key)): ?>
                            <option value="boards.metadata.read">Только названия визуальных досок</option>
                        <?php endif ?>
                        <?php if (!empty($can_issue_file_metadata_key)): ?>
                            <option value="files.metadata.read">Только названия личных файлов</option>
                        <?php endif; ?>
                        <?php if (!empty($can_issue_auto_metadata_key)): ?>
                            <option value="auto.metadata.read">Только названия доступных машин</option>
                        <?php endif; ?>
                        <?php if (!empty($can_issue_calendar_metadata_key)): ?>
                            <option value="calendar.metadata.read">Только названия личных событий календаря</option>
                        <?php endif ?>
                    </select>
                </label>
                <label>Срок действия
                    <select name="days">
                        <option value="7">7 дней</option>
                        <option value="30" selected>30 дней</option>
                        <option value="90">90 дней</option>
                    </select>
                </label>
                <p class="tasks-keys__hint">Ключ не открывает данные, недоступные владельцу. Изменять права существующего ключа нельзя.</p>
                <button type="submit" class="btn-primary">Создать ключ</button>
            </form>
            <section data-token-secret class="tasks-keys__secret" hidden aria-label="Созданный ключ">
                <h3>Сохраните ключ сейчас</h3>
                <p>После закрытия он больше не отобразится. Не пересылайте ключ посторонним.</p>
                <div class="tasks-keys__copy-row">
                    <input data-token-secret-value type="text" readonly autocomplete="off" spellcheck="false"
                           aria-label="Секрет созданного ключа">
                    <button type="button" class="btn-secondary" data-token-copy>Копировать</button>
                </div>
                <button type="button" class="btn-secondary" data-token-hide>Скрыть секрет</button>
            </section>
        </section>

        <section class="tasks-keys__panel" aria-labelledby="tasks-keys-list-label">
            <div class="tasks-keys__list-heading">
                <h2 id="tasks-keys-list-label">Мои подключения</h2>
                <button type="button" class="btn-secondary" data-token-refresh>Обновить</button>
            </div>
            <p data-token-status role="status" aria-live="polite">Загружаем ключи…</p>
            <div data-token-list class="tasks-keys__list" aria-live="off"></div>
        </section>
    </div>
    <section class="tasks-keys__panel tasks-keys__audit" aria-labelledby="tasks-keys-audit-title">
        <div class="tasks-keys__list-heading">
            <div>
                <h2 id="tasks-keys-audit-title">История обращений</h2>
                <p class="tasks-keys__hint">Последние 50 операций ваших подключений. Секреты и содержимое задач не сохраняются.</p>
            </div>
            <button type="button" class="btn-secondary" data-audit-refresh>Обновить</button>
        </div>
        <p data-audit-status role="status" aria-live="polite">Загружаем историю…</p>
        <div data-audit-list class="tasks-keys__list"></div>
    </section>
</main>
<?php
$content = (string) ob_get_clean();
echo $view->layout('core/base', [
    'title' => 'Ключи доступа к задачам',
    'sitename' => $sitename ?? 'Notes',
    'version' => $version ?? '',
    'base_url' => $baseUrl,
    'base_path' => $base_path ?? '',
    'user' => $user ?? null,
    'workspaceAccess' => $workspaceAccess ?? [],
    'module_styles' => [
        $view->moduleAsset('tasks', 'api-tokens.css'),
    ],
    'module_scripts' => [
        $view->moduleAsset('tasks', 'api-tokens.js'),
    ],
], $content);
