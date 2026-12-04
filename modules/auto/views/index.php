<?php
declare(strict_types=1);
/** @var \Core\NativeViewRenderer $view */
ob_start();
?>
<section class="ui-form" data-auto-vehicles
         data-list-url="<?= $view->e($view->route('auto_vehicles_list')) ?>"
         data-show-url="<?= $view->e($view->route('auto_vehicle_show', ['uid'=>'VEHICLE_UID'])) ?>"
         data-command-url="<?= $view->e($view->route('auto_vehicle_command', ['uid'=>'VEHICLE_UID'])) ?>">
    <header class="module-page-header"><h1>Авто</h1></header>
    <?= $view->csrfInput() ?>
    <noscript>Для работы с автомобильным журналом включите JavaScript.</noscript>
    <p role="status" aria-live="polite" data-auto-feedback></p>
    <form data-auto-create>
        <fieldset disabled>
            <legend>Добавить автомобиль</legend>
            <label>Название <input name="title" maxlength="120" required></label>
            <label>Журнал <select name="usage_mode"><option value="personal">Личный или семейный</option><option value="fleet">Автопарк</option></select></label>
            <label>Часовой пояс <input name="time_zone" value="UTC" maxlength="64" required></label>
            <label>Код валюты <input name="currency_code" value="RUB" pattern="[A-Z]{3}" maxlength="3" required></label>
            <button type="submit" class="ui-button ui-button--primary">Добавить машину</button>
        </fieldset>
    </form>
    <label><input type="checkbox" data-auto-archive> Показать архив</label>
    <div data-auto-list aria-live="polite"></div>
    <button type="button" class="ui-button ui-button--secondary" data-auto-more hidden>Показать ещё</button>
    <section data-auto-detail hidden>
        <h2 data-auto-title></h2>
        <p data-auto-role></p>
        <form data-auto-edit hidden>
            <label>Название <input name="title" maxlength="120" required></label>
            <button type="submit" class="ui-button ui-button--primary">Сохранить</button>
        </form>
        <button type="button" class="ui-button ui-button--secondary" data-auto-change-state hidden></button>
        <section data-auto-access hidden>
            <h3>Доступ к машине</h3>
            <form data-auto-assign>
                <label>ID аккаунта <input type="number" name="user_id" min="1" max="2147483647" required></label>
                <label>Роль <select name="role">
                    <option value="family">Член семьи</option>
                    <option value="driver">Водитель</option>
                    <option value="manager">Управляющий</option>
                </select></label>
                <label><input type="checkbox" name="can_view_finance"> Разрешить просмотр расходов и документов</label>
                <button type="submit" class="ui-button ui-button--primary">Назначить</button>
            </form>
            <ul data-auto-members></ul>
        </section>
        <h3>История машины</h3>
        <ul data-auto-history aria-live="polite"></ul>
        <button type="button" class="ui-button ui-button--secondary" data-auto-history-more hidden>Ещё события</button>
    </section>
</section>
<?php
$content = (string) ob_get_clean();
echo $view->layout('core/base', [
    'title'=>'Авто', 'module_scripts'=>[$view->moduleAsset('auto', 'vehicles.js')],
], $content);
