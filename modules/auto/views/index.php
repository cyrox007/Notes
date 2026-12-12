<?php
declare(strict_types=1);
/** @var \Core\NativeViewRenderer $view */
ob_start();
?>
<section class="ui-form" data-auto-vehicles
         data-list-url="<?= $view->e($view->route('auto_vehicles_list')) ?>"
         data-show-url="<?= $view->e($view->route('auto_vehicle_show', ['uid'=>'VEHICLE_UID'])) ?>"
         data-import-url="<?= $view->e($view->route('auto_vehicle_import')) ?>"
         data-export-url="<?= $view->e($view->route('auto_vehicle_export', ['uid'=>'VEHICLE_UID'])) ?>"
         data-odometer-url="<?= $view->e($view->route('auto_odometer_history', ['uid'=>'VEHICLE_UID'])) ?>"
         data-fuel-url="<?= $view->e($view->route('auto_fuel_list', ['uid'=>'VEHICLE_UID'])) ?>"
         data-maintenance-url="<?= $view->e($view->route('auto_maintenance_list', ['uid'=>'VEHICLE_UID'])) ?>"
         data-report-url="<?= $view->e($view->route('auto_vehicle_report', ['uid'=>'VEHICLE_UID'])) ?>"
         data-refuel-links-url="<?= $view->e($view->route('auto_refuel_links', ['uid'=>'VEHICLE_UID','entry'=>'ENTRY_UID'])) ?>"
         data-maintenance-links-url="<?= $view->e($view->route('auto_maintenance_links', ['uid'=>'VEHICLE_UID','entry'=>'ENTRY_UID'])) ?>"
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
    <details>
        <summary>Перенос своего журнала</summary>
        <p>Проверенный JSON создаст новую машину. Назначения, ссылки Files и Calendar не переносятся.</p>
        <form data-auto-transfer-form>
            <label>JSON-файл до 500 КБ <input name="file" type="file" accept=".json,application/json" required></label>
            <button type="submit" class="ui-button ui-button--secondary">Проверить файл</button>
            <p data-auto-transfer-status role="status"></p>
            <button type="button" class="ui-button ui-button--primary" data-auto-transfer-apply hidden>Импортировать новую машину</button>
        </form>
    </details>
    <label><input type="checkbox" data-auto-archive> Показать архив</label>
    <p data-auto-list-status role="status" aria-live="polite"></p>
    <button type="button" class="ui-button ui-button--secondary" data-auto-list-retry hidden>Повторить загрузку списка</button>
    <div data-auto-list aria-live="polite" tabindex="-1"></div>
    <button type="button" class="ui-button ui-button--secondary" data-auto-more hidden>Показать ещё</button>
    <section data-auto-detail hidden>
        <h2 data-auto-title></h2>
        <p data-auto-role></p>
        <form data-auto-edit hidden>
            <label>Название <input name="title" maxlength="120" required></label>
            <button type="submit" class="ui-button ui-button--primary">Сохранить</button>
        </form>
        <button type="button" class="ui-button ui-button--secondary" data-auto-change-state hidden></button>
        <button type="button" class="ui-button ui-button--secondary" data-auto-transfer-export hidden>Скачать свой журнал JSON</button>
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
        <section>
            <h3>Общий одометр</h3>
            <button type="button" class="ui-button ui-button--secondary" data-auto-replace-odometer hidden>Зарегистрировать замену счётчика</button>
            <form data-auto-odometer-form hidden>
                <fieldset>
                    <legend data-auto-odometer-title>Исправление показания</legend>
                    <label data-auto-odometer-at hidden>Дата и время замены <input type="datetime-local" name="at" disabled></label>
                    <label data-auto-odometer-old hidden>Старое показание, км <input name="old_odometer_km" inputmode="decimal" disabled></label>
                    <label>Новое показание, км <input name="odometer_km" inputmode="decimal" required></label>
                    <label>Причина <input name="reason" maxlength="240" required></label>
                    <button class="ui-button ui-button--primary" type="submit">Сохранить изменение</button>
                    <button class="ui-button ui-button--secondary" type="button" data-auto-odometer-cancel>Отменить</button>
                </fieldset>
            </form>
            <details data-auto-odometer-history>
                <summary>История исправлений и замен</summary>
                <p data-auto-odometer-status role="status"></p>
                <ul data-auto-odometer-events></ul>
                <button type="button" class="ui-button ui-button--secondary" data-auto-odometer-more hidden>Ещё изменения</button>
            </details>
        </section>
        <section data-auto-fuel>
            <h3>Заправки</h3>
            <p data-auto-fuel-info></p>
            <form data-auto-fuel-preference hidden>
                <fieldset>
                    <legend>Основное и дополнительное топливо</legend>
                    <label>Основное <select name="primary_uid"></select></label>
                    <label>Дополнительное <select name="secondary_uid"></select></label>
                    <p>Выбор влияет на порядок показа, а не на расчёт расхода. Журналы остаются отдельными.</p>
                    <button class="ui-button ui-button--secondary" type="submit">Сохранить выбор топлива</button>
                </fieldset>
            </form>
            <form data-auto-add-fuel hidden>
                <fieldset>
                    <legend>Добавить топливную систему</legend>
                    <label>Название <input name="title" maxlength="80" required></label>
                    <label>Топливо <select name="fuel_type">
                        <option value="gasoline">Бензин</option><option value="lpg">Пропан (LPG)</option><option value="cng">Метан (CNG)</option>
                    </select></label>
                    <label>Единица <select name="fuel_unit"><option value="l">л</option><option value="kg">кг</option><option value="m3">м³</option></select></label>
                    <label>Начало использования <input name="at" type="datetime-local" required></label>
                    <button class="ui-button ui-button--secondary" type="submit">Добавить систему</button>
                </fieldset>
            </form>
            <label>Топливная система <select data-auto-fuel-system></select></label>
            <form data-auto-retire-fuel hidden>
                <label>Дата снятия <input name="at" type="datetime-local" required></label>
                <button class="ui-button ui-button--secondary" type="submit">Закрыть контур</button>
            </form>
            <form data-auto-refuel hidden>
                <fieldset>
                    <legend>Новая заправка</legend>
                    <label>Дата и время <input name="at" type="datetime-local" required></label>
                    <label>Количество <input name="quantity" inputmode="decimal" required></label>
                    <label>Стоимость <input name="cost" inputmode="decimal"></label>
                    <label>Общий одометр, км <input name="odometer_km" inputmode="decimal" required></label>
                    <label>Пробег на топливе или показание счётчика до сброса, км <input name="trip_km" inputmode="decimal"></label>
                    <label>Основание <select name="distance_basis" aria-describedby="auto-distance-basis-help">
                        <option value="unknown">Не знаю</option>
                        <option value="fuel_only">Участок целиком на этом топливе</option>
                        <option value="known_fuel">Отдельно известны километры на этом топливе</option>
                        <option value="mostly_fuel">Преимущественно на этом топливе, смешанный пробег</option>
                    </select></label>
                    <p id="auto-distance-basis-help">Если при запуске, прогреве или переключении двигатель работал на бензине, а отдельный пробег на LPG неизвестен, выберите «смешанный пробег», если участок был преимущественно на газу. Расход по общему одометру будет приблизительным. Для метана такой оценки нет: укажите участок целиком на метане или известные километры на нём. Расход считается между двумя полными заправками в одной единице.</p>
                    <label><input name="reset_confirmed" type="checkbox"> Счётчик был сброшен после предыдущей заправки этого контура</label>
                    <label><input name="is_full" type="checkbox"> Заправка до полного</label>
                    <button class="ui-button ui-button--primary" type="submit">Записать заправку</button>
                </fieldset>
            </form>
            <p data-auto-cycle aria-live="polite"></p>
            <section data-auto-forecast hidden>
                <h4>Ориентировочный запас хода</h4>
                <p data-auto-forecast-summary aria-live="polite"></p>
                <form data-auto-forecast-form hidden>
                    <fieldset>
                        <legend>Данные для прогноза</legend>
                        <label>Полезная ёмкость, л <input name="capacity_l" inputmode="decimal"></label>
                        <p>Укажите известную полезную ёмкость, не паспортный объём баллона. Чтобы отключить прогноз, очистите все поля и сохраните.</p>
                        <label>Ручная оценка расхода от, л/100 км <input name="rate_low" inputmode="decimal"></label>
                        <label>Ручная оценка расхода до, л/100 км <input name="rate_high" inputmode="decimal"></label>
                        <label>Заправка, после которой оценён остаток <select name="refuel_uid"></select></label>
                        <label>Остаток после неё от, л <input name="level_low_l" inputmode="decimal"></label>
                        <label>Остаток после неё до, л <input name="level_high_l" inputmode="decimal"></label>
                        <button class="ui-button ui-button--secondary" type="submit">Сохранить данные прогноза</button>
                    </fieldset>
                </form>
            </section>
            <ul data-auto-refuels aria-live="polite"></ul>
            <button type="button" class="ui-button ui-button--secondary" data-auto-refuels-more hidden>Ещё заправки</button>
        </section>
        <section>
            <h3>ТО, ремонты и расходы</h3>
            <p data-auto-maintenance-info aria-live="polite"></p>
            <form data-auto-maintenance-form hidden>
                <fieldset>
                    <legend>Новая запись</legend>
                    <label>Категория <select name="kind">
                        <option value="service">ТО</option><option value="repair">Ремонт</option>
                        <option value="part">Запчасти</option><option value="expense">Другие расходы</option>
                        <option value="lpg_install">Установка ГБО</option><option value="lpg_tune">Настройка ГБО</option>
                        <option value="lpg_service">Обслуживание ГБО</option><option value="lpg_repair">Ремонт ГБО</option>
                        <option value="lpg_inspection">Освидетельствование ГБО</option>
                    </select></label>
                    <label>Название <input name="title" maxlength="160" required></label>
                    <label>Дата и время по машине <input name="at" type="datetime-local" required></label>
                    <label>Общий одометр, км <input name="odometer_km" inputmode="decimal" required></label>
                    <label>Стоимость <input name="cost" inputmode="decimal"></label>
                    <label>Следующий срок по дате <input name="due_on" type="date"></label>
                    <label>Следующий срок по одометру, км <input name="due_odometer_km" inputmode="decimal"></label>
                    <button class="ui-button ui-button--primary" type="submit">Записать работу или расход</button>
                </fieldset>
            </form>
            <ul data-auto-maintenance-rows aria-live="polite"></ul>
            <button type="button" class="ui-button ui-button--secondary" data-auto-maintenance-more hidden>Ещё записи</button>
            <section data-auto-maintenance-links hidden>
                <h4 data-auto-maintenance-links-title tabindex="-1">Связи записи</h4>
                <p data-auto-maintenance-links-info role="status"></p>
                <ul data-auto-maintenance-links-list></ul>
                <form data-auto-maintenance-link-search hidden>
                    <label>Источник <select name="kind"></select></label>
                    <label>Название <input name="q" maxlength="190"></label>
                    <button class="ui-button ui-button--secondary" type="submit">Найти</button>
                </form>
                <ul data-auto-maintenance-link-results></ul>
            </section>
        </section>
        <section>
            <h3>Отчёт по автомобилю</h3>
            <form data-auto-report-form>
                <label>С <input name="from" type="date"></label>
                <label>По <input name="to" type="date"></label>
                <button class="ui-button ui-button--secondary" type="submit">Показать отчёт</button>
            </form>
            <p data-auto-report-status role="status"></p>
            <div data-auto-report-result></div>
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
