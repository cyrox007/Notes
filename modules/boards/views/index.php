<?php
declare(strict_types=1);
/** @var \Core\NativeViewRenderer $view */
ob_start();
?>
<section class="ui-form" data-visual-boards
         data-invitations-url="<?= $view->e($view->route('boards_invitations')) ?>"
         data-list-url="<?= $view->e($view->route('boards_list')) ?>"
         data-show-url="<?= $view->e($view->route('boards_show', ['uid'=>'BOARD_UID'])) ?>"
         data-command-url="<?= $view->e($view->route('boards_command', ['uid'=>'BOARD_UID'])) ?>">
    <header class="module-page-header"><h1>Визуальные доски</h1></header>
    <?= $view->csrfInput() ?>
    <noscript>Для работы с досками включите JavaScript.</noscript>
    <p role="status" aria-live="polite" data-board-feedback></p>
    <form data-board-create>
        <fieldset disabled>
            <legend>Новая личная доска</legend>
            <label>Название <input name="title" maxlength="160" required autocomplete="off"></label>
            <button type="submit" class="ui-button ui-button--primary">Создать</button>
        </fieldset>
    </form>
    <form data-board-filter>
        <fieldset disabled>
            <legend>Личные и общие доски</legend>
            <label>Состояние
                <select name="state">
                    <option value="active">Активные</option>
                    <option value="archived">Архив</option>
                    <option value="deleted">Корзина</option>
                </select>
            </label>
            <label>Поиск по названию <input name="q" maxlength="100" type="search" autocomplete="off"></label>
            <button type="submit" class="ui-button ui-button--secondary">Найти</button>
        </fieldset>
    </form>
    <p data-board-list-status></p>
    <ul data-board-list></ul>
    <button type="button" class="ui-button ui-button--secondary" data-board-previous hidden>Предыдущие</button>
    <button type="button" class="ui-button ui-button--secondary" data-board-next hidden>Следующие</button>
    <section aria-label="Приглашения на доски">
        <h2>Входящие приглашения</h2>
        <p>Ваш ID для приглашений: <?= (int) $viewer_id ?></p>
        <ul data-board-inbox></ul>
        <button type="button" class="ui-button ui-button--secondary" data-board-inbox-prev hidden>Предыдущие приглашения</button>
        <button type="button" class="ui-button ui-button--secondary" data-board-inbox-next hidden>Ещё приглашения</button>
    </section>
    <section data-board-detail hidden aria-labelledby="visualBoardTitle">
        <h2 id="visualBoardTitle" data-board-title></h2>
        <p data-board-state></p>
        <form data-board-edit>
            <fieldset disabled>
                <legend>Действия с доской</legend>
                <label data-board-rename>Новое название <input name="title" maxlength="160" autocomplete="off"></label>
                <button type="submit" name="action" value="rename" class="ui-button ui-button--primary">Переименовать</button>
                <button type="submit" name="action" value="duplicate" class="ui-button ui-button--secondary">Дублировать</button>
                <button type="submit" name="action" value="archive" class="ui-button ui-button--secondary">Архивировать</button>
                <button type="submit" name="action" value="restore" class="ui-button ui-button--primary">Восстановить</button>
                <button type="submit" name="action" value="delete" class="ui-button ui-button--danger">Переместить в корзину</button>
            </fieldset>
        </form>
        <section data-board-access hidden aria-label="Доступ к доске">
            <h3>Доступ к доске</h3>
            <form data-board-invite>
                <fieldset disabled>
                    <legend>Пригласить участника</legend>
                    <label>ID аккаунта <input type="number" name="subject" min="1" max="2147483647" required></label>
                    <label>Права
                        <select name="role">
                            <option value="viewer">Просмотр</option>
                            <option value="commenter">Просмотр и комментарии</option>
                            <option value="editor">Просмотр, комментарии и редактирование</option>
                        </select>
                    </label>
                    <button type="submit" class="ui-button ui-button--primary">Пригласить</button>
                </fieldset>
            </form>
            <h4>Участники</h4>
            <ul data-board-members></ul>
            <h4>Ожидают ответа</h4>
            <ul data-board-outgoing></ul>
        </section>
    </section>
</section>
<?php
$content = (string) ob_get_clean();
echo $view->layout('core/base', [
    'title'=>'Визуальные доски',
    'module_scripts'=>[$view->moduleAsset('boards', 'boards.js')],
], $content);
