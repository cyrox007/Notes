<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
ob_start();
?>
<section class="ui-form" data-workspaces
         data-workspace-initial="<?= $view->e($initial_workspace_uid ?? '') ?>"
         data-create-url="<?= $view->e($view->route('workspace_create')) ?>"
         data-show-url="<?= $view->e($view->route('workspace_show', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-links-url="<?= $view->e($view->route('workspace_resource_links', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-link-change-url="<?= $view->e($view->route('workspace_resource_link_change', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-current-user-id="<?= $view->e($user['id'] ?? '') ?>"
         data-archive-url="<?= $view->e($view->route('workspace_archive', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-restore-archive-url="<?= $view->e($view->route('workspace_restore_archive', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-soft-delete-url="<?= $view->e($view->route('workspace_soft_delete', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-restore-deleted-url="<?= $view->e($view->route('workspace_restore_deleted', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-ownership-url="<?= $view->e($view->route('workspace_ownership_transfer', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-member-url="<?= $view->e($view->route('workspace_member_change', ['uid' => 'WORKSPACE_UID', 'userId' => 'MEMBER_ID'])) ?>"
         data-invitation-create-url="<?= $view->e($view->route('workspace_invitation_create', ['uid' => 'WORKSPACE_UID'])) ?>"
         data-invitation-show-url="<?= $view->e($view->route('workspace_invitation_show', ['uid' => 'WORKSPACE_UID', 'invite' => 'INVITATION_UID'])) ?>"
         data-invitation-accept-url="<?= $view->e($view->route('workspace_invitation_accept', ['uid' => 'WORKSPACE_UID', 'invite' => 'INVITATION_UID'])) ?>"
         data-invitation-revoke-url="<?= $view->e($view->route('workspace_invitation_revoke', ['uid' => 'WORKSPACE_UID', 'invite' => 'INVITATION_UID'])) ?>">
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

    <form data-invitation-open>
        <fieldset disabled>
            <legend>Открыть приглашение</legend>
            <label>Код приглашения
                <input name="code" required pattern="[a-f0-9]{32}\.[a-f0-9]{32}" maxlength="65" autocomplete="off" spellcheck="false">
            </label>
            <button type="submit" class="ui-button ui-button--secondary">Проверить приглашение</button>
        </fieldset>
    </form>

    <section data-invitation-detail hidden aria-labelledby="invitationDetailHeading">
        <h2 id="invitationDetailHeading">Приглашение</h2>
        <dl>
            <dt>Роль</dt><dd data-invitation-role></dd>
            <dt>Состояние</dt><dd data-invitation-state></dd>
            <dt>Срок (местное время)</dt><dd><time data-invitation-expiry></time></dd>
        </dl>
        <p data-invitation-handoff hidden>
            <label>Код для адресата <input data-invitation-code readonly aria-describedby="invitationHandoffHint"></label>
            <span id="invitationHandoffHint">Notes не отправляет этот код автоматически. Принять приглашение может только назначенный аккаунт.</span>
        </p>
        <form data-invitation-response hidden>
            <fieldset disabled>
                <legend>Действие с приглашением</legend>
                <button type="submit" name="action" value="accept" class="ui-button ui-button--primary">Принять приглашение</button>
                <button type="submit" name="action" value="revoke" class="ui-button ui-button--secondary">Отозвать приглашение</button>
            </fieldset>
        </form>
    </section>

    <section data-workspace-detail hidden aria-labelledby="workspaceDetailName">
        <h2 id="workspaceDetailName" data-workspace-name></h2>
        <dl>
            <dt>UID</dt><dd data-workspace-uid></dd>
            <dt>Версия</dt><dd data-workspace-version></dd>
            <dt>Ваша роль</dt><dd data-workspace-role></dd>
            <dt>Состояние</dt><dd data-workspace-state></dd>
        </dl>
        <section data-workspace-links hidden aria-labelledby="workspaceLinksTitle">
            <h3 id="workspaceLinksTitle">Связанные ресурсы</h3>
            <p data-workspace-links-status role="status" aria-live="polite"></p>
            <ul data-workspace-link-items></ul>
            <button type="button" class="ui-button ui-button--secondary" data-workspace-links-prev hidden>Предыдущие</button>
            <button type="button" class="ui-button ui-button--secondary" data-workspace-links-next hidden>Следующие</button>
            <form data-workspace-link-form hidden>
                <fieldset disabled>
                    <legend>Изменить связи</legend>
                    <label>Тип ресурса
                        <select name="type" required>
                            <option value="">Выберите тип</option>
                            <option value="file">Файл</option>
                            <option value="task">Личная задача</option>
                            <option value="shared_task">Задача общей доски</option>
                            <option value="task_board">Общая доска Tasks</option>
                            <option value="visual_board">Визуальная доска</option>
                            <option value="note">Заметка</option>
                            <option value="event">Событие календаря</option>
                        </select>
                    </label>
                    <label>UID или внутренняя ссылка
                        <input name="target" required maxlength="512" autocomplete="off" spellcheck="false"
                               aria-describedby="workspaceLinkHint">
                    </label>
                    <p id="workspaceLinkHint">Выберите тип и вставьте UID ресурса. Для заметки, задачи, доски или события подойдёт и ссылка на этот объект в данной установке Notes. Ссылка не выдаёт доступ другим участникам. Снять недоступную связь можно по известному UID.</p>
                    <button type="submit" name="action" value="attach" class="ui-button ui-button--primary">Связать</button>
                    <button type="submit" name="action" value="detach" class="ui-button ui-button--secondary">Снять связь</button>
                </fieldset>
            </form>
        </section>
        <form data-invitation-create hidden>
            <fieldset disabled>
                <legend>Пригласить участника</legend>
                <label>ID аккаунта адресата
                    <input name="recipient_id" required inputmode="numeric" pattern="[1-9][0-9]*" maxlength="10">
                </label>
                <label>Предлагаемая роль
                    <select name="role" required>
                        <option value="">Выберите роль</option>
                        <option value="manager">Руководитель</option>
                        <option value="member">Участник</option>
                        <option value="viewer">Наблюдатель</option>
                    </select>
                </label>
                <label>Действует
                    <select name="ttl">
                        <option value="3600">1 час</option>
                        <option value="86400" selected>1 сутки</option>
                        <option value="604800">7 суток</option>
                    </select>
                </label>
                <button type="submit" class="ui-button ui-button--primary">Создать приглашение</button>
            </fieldset>
        </form>
        <form data-workspace-archive hidden>
            <fieldset disabled>
                <legend data-archive-title></legend>
                <p data-archive-hint></p>
                <label><input name="confirmed" type="checkbox" required> Подтверждаю действие</label>
                <button type="submit" class="ui-button ui-button--secondary" data-archive-submit></button>
                <button type="submit" class="ui-button ui-button--danger" data-soft-delete-submit hidden>Мягко удалить</button>
            </fieldset>
        </form>
        <form data-workspace-leave hidden>
            <fieldset disabled>
                <legend>Выйти из архивного пространства</legend>
                <label><input name="confirmed" type="checkbox" required> Подтверждаю выход</label>
                <button type="submit" class="ui-button ui-button--secondary">Выйти</button>
            </fieldset>
        </form>
        <form data-workspace-ownership hidden>
            <fieldset disabled>
                <legend>Передать владение</legend>
                <p>Новый владелец должен быть участником пространства. Вы останетесь руководителем; действующие приглашения будут отозваны.</p>
                <label>ID участника <input name="recipient_id" type="number" min="1" step="1" required></label>
                <label><input name="confirmed" type="checkbox" required> Подтверждаю передачу владения</label>
                <button type="submit" class="ui-button ui-button--danger">Передать владение</button>
            </fieldset>
        </form>

        <form data-workspace-member hidden>
            <fieldset disabled>
                <legend>Управление участником</legend>
                <p data-archived-member-hint hidden>В архиве можно понизить существующую роль или отозвать доступ.</p>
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
