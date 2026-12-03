<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
ob_start();
?>
<section class="ui-form" data-workspaces
         data-create-url="<?= $view->e($view->route('workspace_create')) ?>"
         data-show-url="<?= $view->e($view->route('workspace_show', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-member-url="<?= $view->e($view->route('workspace_member_change', ['uid' => 'WORKSPACE_UID', 'userId' => 'MEMBER_ID'])) ?>">
    <header class="module-page-header">
        <h1>Рабочие пространства</h1>
    </header>
    <?= $view->csrfInput() ?>
    <noscript>Для работы с пространствами включите JavaScript.</noscript>
    <p data-workspace-feedback role="status" aria-live="polite"></p>

    <form data-workspace-create>
        <fieldset disabled>
            <legend>Новое пространство</legend>
            <label>Название <input name="name" required maxlength="160" autocomplete="off"></label>
            <button type="submit" class="ui-button ui-button--primary">Создать</button>
        </fieldset>
    </form>

    <form data-workspace-open>
        <fieldset disabled>
            <legend>Открыть пространство</legend>
            <label>UID пространства <input name="uid" required pattern="[a-f0-9]{32}" maxlength="32" spellcheck="false"></label>
            <button type="submit" class="ui-button ui-button--secondary">Открыть</button>
        </fieldset>
    </form>

    <section data-workspace-detail hidden aria-labelledby="workspaceDetailName">
        <h2 id="workspaceDetailName" data-workspace-name></h2>
        <dl>
            <dt>UID</dt><dd data-workspace-uid></dd>
            <dt>Версия</dt><dd data-workspace-version></dd>
            <dt>Ваша роль</dt><dd data-workspace-role></dd>
        </dl>
        <form data-workspace-member hidden>
            <fieldset disabled>
                <legend>Управление участником</legend>
                <label>ID пользователя <input name="user_id" required inputmode="numeric" pattern="[1-9][0-9]*" maxlength="19"></label>
                <label>Действие
                    <select name="role" required>
                        <option value="">Выберите действие</option>
                        <option id="workspaceManager" value="manager">Руководитель</option>
                        <option value="member">Участник</option>
                        <option value="viewer">Наблюдатель</option>
                        <option value="remove">Отозвать доступ</option>
                    </select>
                </label>
                <button type="submit" class="ui-button ui-button--primary">Сохранить</button>
            </fieldset>
        </form>
    </section>
</section>
<?php
$content = (string) ob_get_clean();
echo $view->layout('core/base', [
    'title' => 'Рабочие пространства',
    'sitename' => $sitename ?? '',
    'version' => $version ?? '',
    'base_url' => $base_url ?? '',
    'base_path' => $base_path ?? '',
    'user' => $user ?? [],
    'workspaceAccess' => $workspaceAccess ?? [],
    'licenseRuntime' => $licenseRuntime ?? [],
    'module_scripts' => [$view->moduleAsset('workspaces', 'workspaces.js')],
    'socket_url' => $socket_url ?? '',
], $content);
