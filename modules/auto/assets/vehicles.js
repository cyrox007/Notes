window.wspace.page.register('modules/auto/assets/vehicles.js', (scope) => {
    'use strict';
    const root = document.querySelector('[data-auto-vehicles]');
    if (!root) return;
    const find = name => root.querySelector('[data-auto-' + name + ']');
    const csrf = root.querySelector('[name=csrf_token]').value;
    const list = find('list'), detail = find('detail'), edit = find('edit'), assign = find('assign');
    const archive = find('archive'), stateButton = find('change-state'), more = find('more'), historyMore = find('history-more');
    const roles = {owner:'Владелец', family:'Член семьи', manager:'Управляющий', driver:'Водитель'};
    const events = {created:'Машина добавлена', renamed:'Название изменено', assigned:'Доступ назначен',
        revoked:'Доступ отозван', archived:'Машина в архиве', restored:'Машина восстановлена'};
    const id = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),
        byte => byte.toString(16).padStart(2, '0')).join('');
    const notify = text => { find('feedback').textContent = text; };
    const element = (tag, text) => {
        const node = document.createElement(tag); node.textContent = text;
        if (tag === 'button') { node.type = 'button'; node.className = 'ui-button ui-button--secondary'; }
        return node;
    };
    let selected = null, cursor = null, historyCursor = null, pending = null, busy = false, sequence = 0, listingSequence = 0;
    async function request(url, payload) {
        const headers = {Accept:'application/json'};
        if (payload) {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = csrf;
        }
        const res = await scope.fetch(url, {method:payload ? 'POST' : 'GET', headers, credentials:'same-origin',
            body:payload ? JSON.stringify(payload) : undefined});
        const data = await res.json().catch(() => null);
        if (!res.ok || !data || data.status !== 'ok') {
            const error = new Error(data?.message || 'Не удалось получить данные');
            error.status = res.status; throw error;
        }
        return data;
    }
    const route = (key, uid) => root.dataset[key].replace('VEHICLE_UID', uid);
    function renderHistory(data, append) {
        const h = find('history');
        if (!append) h.replaceChildren();
        for (const event of data.history) {
            h.append(element('li', (events[event.event_type] || '') + ' · ' + event.created_at));
        }
        historyCursor = data.next_history_cursor;
        historyMore.hidden = !historyCursor;
    }
    const odometerForm = find('odometer-form'), odometerHistory = find('odometer-history'),
        odometerEvents = find('odometer-events'), odometerStatus = find('odometer-status'),
        replaceOdometer = find('replace-odometer'), odometerMore = find('odometer-more');
    let odometerAction = null, odometerEntry = null, odometerCursor = null, odometerSequence = 0;
    const odometerLabels = {replaced:'Счётчик заменён', refuel_corrected:'Исправлена заправка',
        maintenance_corrected:'Исправлено обслуживание'};
    function closeOdometerForm() {
        odometerForm.reset(); odometerForm.hidden = true; odometerAction = odometerEntry = null;
    }
    function openOdometerForm(action, row = null) {
        if (busy || !selected || selected.vehicle.archived) return;
        closeOdometerForm();
        odometerAction = action; odometerEntry = row?.uid || null;
        const replace = action === 'replace_odometer';
        find('odometer-title').textContent = replace ? 'Замена общего одометра'
            : 'Исправление показания: было ' + Number(row.odometer_m)/1000 + ' км';
        for (const [label, name] of [['odometer-at','at'],['odometer-old','old_odometer_km']]) {
            find(label).hidden = !replace;
            odometerForm.elements[name].disabled = !replace;
            odometerForm.elements[name].required = replace;
        }
        odometerForm.hidden = false;
        (replace ? odometerForm.elements.at : odometerForm.elements.odometer_km).focus();
    }
    function odometerCorrectionButton(action, row) {
        const button = element('button','Исправить одометр');
        scope.listen(button,'click',() => openOdometerForm(action,row));
        return button;
    }
    function clearOdometer(switchingVehicle) {
        ++odometerSequence;
        closeOdometerForm();
        odometerEvents.replaceChildren(); odometerStatus.textContent = '';
        odometerMore.hidden = replaceOdometer.hidden = true; odometerCursor = null;
        if (switchingVehicle) odometerHistory.open = false;
    }
    async function loadOdometerHistory(append = false) {
        const uid = selected?.vehicle.uid;
        if (!uid || !odometerHistory.open) return;
        const n = ++odometerSequence;
        odometerStatus.textContent = 'Загружаем историю…';
        try {
            const data = await request(route('odometerUrl',uid) + '?before=' + (append ? odometerCursor || 0 : 0));
            if (n !== odometerSequence || selected?.vehicle.uid !== uid || !odometerHistory.open) return;
            if (!append) odometerEvents.replaceChildren();
            for (const event of data.items) {
                odometerEvents.append(element('li', odometerLabels[event.event_type] + ' · '
                    + Number(event.old_odometer_m)/1000 + ' → ' + Number(event.new_odometer_m)/1000 + ' км'
                    + ' · показание от ' + reportDate(event.occurred_at,data.time_zone)
                    + ' · изменение записано ' + reportDate(event.created_at,data.time_zone)
                    + (event.actor_user_id ? ' · автор #' + event.actor_user_id : '')
                    + (event.reason ? ' · причина: ' + event.reason : '')));
            }
            odometerCursor = data.next_cursor;
            odometerMore.hidden = !odometerCursor;
            odometerStatus.textContent = odometerEvents.children.length ? '' : 'Изменений одометра пока нет.';
        } catch (error) {
            if (n !== odometerSequence || selected?.vehicle.uid !== uid) return;
            odometerStatus.textContent = error.message;
            if ([403,404].includes(error.status)) {
                clearOdometer(true);
                await show(uid).catch(() => {});
            }
        }
    }
    scope.listen(replaceOdometer,'click',() => openOdometerForm('replace_odometer'));
    scope.listen(find('odometer-cancel'),'click',closeOdometerForm);
    scope.listen(odometerHistory,'toggle',() => {
        if (odometerHistory.open) void loadOdometerHistory();
        else ++odometerSequence;
    });
    scope.listen(odometerMore,'click',() => void loadOdometerHistory(true));
    scope.listen(odometerForm,'submit', event => {
        event.preventDefault();
        if (!odometerAction || !selected) return;
        const fields = Object.fromEntries(new FormData(odometerForm));
        if (odometerEntry) fields.entry_uid = odometerEntry;
        void command(odometerAction,fields);
    });
    const fuel = find('fuel'), fuelSystem = find('fuel-system'), fuelRows = find('refuels'),
        fuelMore = find('refuels-more'), addFuel = find('add-fuel'), retireFuel = find('retire-fuel'), refuel = find('refuel');
    const fuelPreferenceForm = find('fuel-preference');
    let fuelPreferenceVersion = 0;
    function renderFuelPreference(systems, preference, canManage) {
        const choices = systems.filter(item => item.can_prefer);
        fuelPreferenceForm.hidden = !canManage || choices.length === 0;
        fuelPreferenceVersion = preference?.version || 0;
        if (fuelPreferenceForm.hidden) return;
        for (const [field,current] of [['primary_uid',preference?.primary_uid],['secondary_uid',preference?.secondary_uid]]) {
            const control = fuelPreferenceForm.elements[field];
            control.replaceChildren(new Option('Не выбрано',''));
            for (const item of choices) control.add(new Option(item.title + ' · ' + fuelNames[item.fuel_type],item.uid));
            control.value = current || '';
        }
    }
    const fuelNames = {gasoline:'Бензин', lpg:'Пропан (LPG)', cng:'Метан (CNG)'};
    const fuelUnits = {l:'л', kg:'кг', m3:'м³'};
    const cycleRate = cycle => cycle?.rate_per_100km != null && fuelUnits[cycle.rate_unit]
        ? cycle.rate_per_100km + ' ' + fuelUnits[cycle.rate_unit] + '/100 км'
        : (cycle?.rate_l_100km != null ? cycle.rate_l_100km + ' л/100 км' : null);
    const forecastSection = find('forecast'), forecastForm = find('forecast-form'),
        forecastSummary = find('forecast-summary'), forecastReference = forecastForm.elements.refuel_uid;
    const litres = value => value == null ? '' : String(Number(value)/1000);
    let forecastVersion = 0;
    function appendForecastReferences(rows, zone) {
        for (const row of rows || []) {
            if (![...forecastReference.options].some(option => option.value === row.uid)) {
                forecastReference.add(new Option(reportDate(row.occurred_at,zone) + ' · ' + litres(row.quantity_milli) + ' л',row.uid));
            }
        }
    }
    function renderForecast(data, canManage) {
        forecastSection.hidden = !data.forecast;
        forecastForm.hidden = !data.forecast_settings || !canManage;
        const f = data.forecast;
        forecastSummary.textContent = !f ? '' : f.lower_km == null ? f.reason
            : 'На ' + reportDate(f.as_of,data.time_zone) + ': примерно ' + f.lower_km + '–' + f.upper_km
                + ' км (одометр ' + f.odometer_from_km + '–' + f.odometer_to_km + ' км). '
                + (f.source === 'manual_rate' ? 'Расход задан вручную. ' : 'По диапазону измеренных циклов. ') + f.reason;
        const settings = data.forecast_settings;
        forecastVersion = settings?.version || 0;
        forecastReference.replaceChildren(new Option('Без ручной оценки остатка',''));
        if (!settings || !canManage) return;
        forecastForm.elements.capacity_l.value = litres(settings.capacity_milli);
        forecastForm.elements.rate_low.value = litres(settings.rate?.low);
        forecastForm.elements.rate_high.value = litres(settings.rate?.high);
        forecastForm.elements.level_low_l.value = litres(settings.level?.low);
        forecastForm.elements.level_high_l.value = litres(settings.level?.high);
        appendForecastReferences(data.refuels,data.time_zone);
        if (settings.level) {
            if (![...forecastReference.options].some(option=>option.value === settings.level.uid)) {
                forecastReference.add(new Option(reportDate(settings.level_at,data.time_zone) + ' · сохранённая опора',settings.level.uid));
            }
            forecastReference.value = settings.level.uid;
        }
    }
    let fuelCar = null, fuelCursor = null, fuelSequence = 0, pendingFuel = null;
    const validUnit = () => {
        const cng = addFuel.elements.fuel_type.value === 'cng';
        for (const option of addFuel.elements.fuel_unit.options) option.hidden = cng === (option.value === 'l');
        if (addFuel.elements.fuel_unit.selectedOptions[0]?.hidden) addFuel.elements.fuel_unit.value = cng ? 'kg' : 'l';
    };
    scope.listen(addFuel.elements.fuel_type, 'change', validUnit);
    async function loadFuel(uid, systemUid = '', append = false) {
        const n = ++fuelSequence;
        if (!append && selectedEntry?.journal === 'refuel') clearLinks();
        if (!append) forecastSection.hidden = forecastForm.hidden = fuelPreferenceForm.hidden = true;
        if (fuelCar !== uid) {
            fuelCar = uid; fuelSystem.replaceChildren(); fuelRows.replaceChildren();
            find('cycle').textContent = ''; find('fuel-info').textContent = '';
            fuelMore.hidden = true; refuel.hidden = retireFuel.hidden = addFuel.hidden = true;
        }
        const params = new URLSearchParams();
        if (systemUid) params.set('system', systemUid);
        if (append && fuelCursor) params.set('before', fuelCursor);
        try {
            const data = await request(route('fuelUrl', uid) + '?' + params);
            if (n !== fuelSequence || fuelCar !== uid) return;
            const canManage = !data.archived && ['owner','manager'].includes(data.role);
            addFuel.hidden = !canManage;
            find('fuel-info').textContent = 'Часовой пояс машины: ' + data.time_zone + ' · Валюта: ' + data.currency_code;
            const preference = data.fuel_preference;
            if (!append) renderFuelPreference(data.systems,preference,canManage);
            const first = preference?.primary_uid || preference?.secondary_uid;
            const rank = item => item.uid === preference?.primary_uid ? 0
                : item.uid === preference?.secondary_uid ? 1 : item.can_prefer ? 2 : 3;
            const ordered = [...data.systems].sort((a,b) => rank(a)-rank(b));
            fuelSystem.replaceChildren(new Option('Выберите контур', ''));
            for (const item of ordered) {
                const state = item.effective_state === 'ended' ? ' · закрыт' : item.effective_state === 'planned' ? ' · запланирован' : '';
                const label = item.uid === preference?.primary_uid ? ' · основное'
                    : item.uid === preference?.secondary_uid ? ' · дополнительное' : '';
                fuelSystem.add(new Option(item.title + ' · ' + fuelNames[item.fuel_type] + label + state,item.uid));
            }
            if (!systemUid && ordered.length) return loadFuel(uid, first || ordered[0].uid);
            const current = data.systems.find(item => item.uid === systemUid);
            fuelSystem.value = current?.uid || '';
            refuel.hidden = !current || data.archived;
            retireFuel.hidden = !current || !canManage || Boolean(current.ended_at);
            if (!append) fuelRows.replaceChildren();
            fuelCursor = data.next_cursor;
            fuelMore.hidden = !fuelCursor;
            if (!append) {
                renderForecast(data,canManage);
                const c = data.cycle;
                const rate = cycleRate(c);
                find('cycle').textContent = rate != null
                    ? (c.quality === 'estimate' ? 'Примерно ' : '') + rate + ' · ' + c.reason
                        + (c.open_cycle ? ' · Текущий цикл ещё открыт' : '')
                    : (c?.reason || '');
            }
            if (append && !forecastForm.hidden) appendForecastReferences(data.refuels,data.time_zone);
            for (const row of data.refuels || []) {
                const amount = (Number(row.quantity_milli) / 1000) + ' ' + fuelUnits[row.fuel_unit];
                const when = new Date(row.occurred_at.replace(' ','T') + 'Z').toLocaleString('ru-RU', {timeZone:data.time_zone});
                const money = row.cost_amount != null ? ' · ' + row.cost_amount + ' ' + row.currency_code : '';
                const trip = row.trip_m != null ? ' · интервал ' + (Number(row.trip_m) / 1000) + ' км' : '';
                const line = element('li', when + ' · ' + amount + ' · ' + (Number(row.is_full) ? 'до полного' : 'частично')
                    + ' · одометр ' + (Number(row.odometer_m) / 1000) + ' км' + trip + money);
                if (data.can_view_finance) {
                    const receipts = element('button','Чеки');
                    scope.listen(receipts,'click',() => openLinks('refuel',uid,row.uid,'Чеки: заправка от ' + when));
                    line.append(' ',receipts);
                }
                if (row.can_correct_odometer) line.append(' ',odometerCorrectionButton('correct_refuel',row));
                fuelRows.append(line);
            }
            if (!fuelRows.children.length) fuelRows.append(element('li','Заправок пока нет.'));
        } catch (error) {
            if (n !== fuelSequence) return;
            if ([403,404].includes(error.status)) {
                fuelRows.replaceChildren(); find('cycle').textContent = ''; fuelSystem.replaceChildren();
                addFuel.hidden = refuel.hidden = retireFuel.hidden = fuelMore.hidden = true;
                forecastSection.hidden = forecastForm.hidden = fuelPreferenceForm.hidden = true;
            }
            throw error;
        }
    }
    async function changeFuel(action, form) {
        if (busy || !selected || selected.vehicle.uid !== fuelCar) return;
        const requestVehicle = fuelCar, requestSystem = fuelSystem.value;
        const data = Object.fromEntries(new FormData(form));
        if (action === 'set_forecast') data.expected_version = forecastVersion;
        if (action === 'set_preferences') data.expected_version = fuelPreferenceVersion;
        if (action === 'refuel') {
            data.system_uid = requestSystem;
            data.is_full = form.elements.is_full.checked;
            data.reset_confirmed = form.elements.reset_confirmed.checked;
        }
        const key = JSON.stringify([requestVehicle,requestSystem,action,data]);
        if (pendingFuel?.key !== key) {
            pendingFuel = {key,body:{...data,action,uid:action === 'set_preferences' ? requestVehicle
                    : ['retire_system','set_forecast'].includes(action) ? requestSystem : id(),command_id:id()}};
        }
        busy = true;
        const submitters = [addFuel,refuel,retireFuel,forecastForm,fuelPreferenceForm].map(form => form.querySelector('[type=submit]'));
        submitters.forEach(button => { button.disabled = true; });
        notify(action === 'set_forecast' ? 'Сохраняем данные прогноза…'
            : action === 'set_preferences' ? 'Сохраняем выбор топлива…' : 'Сохраняем заправки…');
        try {
            const saved = await request(route('fuelUrl',requestVehicle),pendingFuel.body);
            pendingFuel = null;
            if (selected?.vehicle.uid !== requestVehicle || fuelSystem.value !== requestSystem) return;
            form.reset(); validUnit();
            notify(action === 'set_forecast' ? 'Данные прогноза сохранены.'
                : action === 'set_preferences' ? 'Выбор топлива сохранён.' : 'Журнал сохранён.');
            await loadFuel(requestVehicle,action === 'add_system' ? saved.uid : action === 'set_preferences' ? '' : requestSystem);
            if (action === 'refuel' && selected?.vehicle.uid === requestVehicle) await loadMaintenance(requestVehicle);
        } catch (error) {
            if (error.status && error.status < 500) pendingFuel = null;
            if ([403,404,409].includes(error.status) && selected?.vehicle.uid === requestVehicle && fuelSystem.value === requestSystem) {
                await loadFuel(requestVehicle,requestSystem).catch(() => {});
            }
            notify(error.message);
        } finally {
            busy = false;
            submitters.forEach(button => { button.disabled = false; });
        }
    }
    scope.listen(fuelSystem, 'change', () => void loadFuel(fuelCar, fuelSystem.value).catch(e=>notify(e.message)));
    scope.listen(fuelMore, 'click', () => void loadFuel(fuelCar, fuelSystem.value, true).catch(e=>notify(e.message)));
    for (const [action,form] of [['add_system',addFuel],['retire_system',retireFuel],['refuel',refuel],['set_forecast',forecastForm],['set_preferences',fuelPreferenceForm]]) {
        scope.listen(form, 'submit', event => {event.preventDefault(); void changeFuel(action,form);});
    }
    validUnit();
    const maintenanceForm = find('maintenance-form'), maintenanceRows = find('maintenance-rows'),
        maintenanceMore = find('maintenance-more'), maintenanceInfo = find('maintenance-info');
    let maintenanceCar = null, maintenanceCursor = null, maintenanceSequence = 0, pendingMaintenance = null;
    const maintenanceLabels = Object.fromEntries([...maintenanceForm.elements.kind.options].map(o => [o.value, o.textContent]));
    const linkPanel = find('maintenance-links'), linkStatus = find('maintenance-links-info'),
        linkList = find('maintenance-links-list'), linkSearch = find('maintenance-link-search'),
        linkResults = find('maintenance-link-results');
    const linkKind = {file:'Файл', event:'Событие календаря'};
    let selectedEntry = null, linkSequence = 0, pendingLink = null;
    const linkRoute = entry => route(entry.journal === 'refuel' ? 'refuelLinksUrl' : 'maintenanceLinksUrl',entry.vehicle)
        .replace('ENTRY_UID',entry.uid);
    const isCurrentLink = entry => selectedEntry === entry && selected?.vehicle.uid === entry.vehicle;
    const basePath = root.dataset.maintenanceUrl.split('/api/auto/')[0];
    function clearLinks() {
        selectedEntry = null; linkSequence++;
        linkPanel.hidden = linkSearch.hidden = true;
        linkStatus.textContent = '';
        linkList.replaceChildren(); linkResults.replaceChildren(); linkSearch.reset();
    }
    function openLinks(journal, vehicle, uid, title) {
        if (selected?.vehicle.uid !== vehicle) return;
        clearLinks();
        selectedEntry = {journal,vehicle,uid};
        (journal === 'refuel' ? fuelMore : maintenanceMore).after(linkPanel);
        linkPanel.hidden = false;
        const heading = find('maintenance-links-title');
        heading.textContent = title;
        heading.focus();
        void loadLinks(selectedEntry);
    }
    function linkRow(item, action) {
        const row = element('li', linkKind[item.kind] + ' · ');
        const anchor = element('a', item.title);
        anchor.href = basePath + item.href;
        row.append(anchor);
        if (action) {
            const button = element('button', action === 'add' ? 'Привязать' : 'Убрать связь');
            scope.listen(button, 'click', () => void changeLink(action, item));
            row.append(' ', button);
        }
        return row;
    }
    async function loadLinks(entry, search = null) {
        const n = ++linkSequence;
        const params = search ? '?' + new URLSearchParams(search) : '';
        linkStatus.textContent = 'Загружаем связи…';
        try {
            const data = await request(linkRoute(entry) + params);
            if (n !== linkSequence || !isCurrentLink(entry)) return;
            linkStatus.textContent = '';
            if (search) {
                linkResults.replaceChildren(...data.items.map(item => linkRow(item, 'add')));
                if (!linkResults.children.length) linkResults.append(element('li','Доступные результаты не найдены.'));
                return;
            }
            linkList.replaceChildren(...data.items.map(item => linkRow(item,data.can_edit ? 'remove' : null)));
            if (!linkList.children.length) linkList.append(element('li','Доступных связей пока нет.'));
            linkSearch.elements.kind.replaceChildren(...data.kinds.map(kind => new Option(linkKind[kind],kind)));
            linkSearch.hidden = !data.can_edit || !data.kinds.length;
        } catch (error) {
            if (n !== linkSequence) return;
            linkResults.replaceChildren();
            if ([403,404].includes(error.status)) {
                linkList.replaceChildren();
                linkSearch.hidden = true;
            }
            linkStatus.textContent = error.message;
        }
    }
    async function changeLink(action, item) {
        const entry = selectedEntry;
        if (!entry || busy || !isCurrentLink(entry)) return;
        const key = JSON.stringify([entry.vehicle,entry.journal,entry.uid,action,item.kind,item.uid]);
        if (pendingLink?.key !== key) pendingLink = {key,body:{action,kind:item.kind,target_uid:item.uid,command_id:id()}};
        busy = true;
        try {
            await request(linkRoute(entry),pendingLink.body);
            pendingLink = null;
            if (isCurrentLink(entry)) {
                linkResults.replaceChildren();
                await loadLinks(entry);
            }
        } catch (error) {
            if (error.status && error.status < 500) pendingLink = null;
            if (isCurrentLink(entry)) linkStatus.textContent = error.message;
        } finally { busy = false; }
    }
    scope.listen(linkSearch, 'submit', event => {
        event.preventDefault();
        if (selectedEntry && isCurrentLink(selectedEntry)) {
            void loadLinks(selectedEntry,Object.fromEntries(new FormData(linkSearch)));
        }
    });
    function clearMaintenance(uid = null) {
        maintenanceCar = uid;
        maintenanceCursor = null;
        maintenanceSequence++;
        maintenanceForm.hidden = maintenanceMore.hidden = true;
        maintenanceRows.replaceChildren();
        maintenanceInfo.textContent = '';
        maintenanceForm.reset();
        if (selectedEntry?.journal === 'maintenance') clearLinks();
    }
    async function loadMaintenance(uid, append = false) {
        if (maintenanceCar !== uid) clearMaintenance(uid);
        else if (!append && selectedEntry?.journal === 'maintenance') clearLinks();
        const n = ++maintenanceSequence;
        if (!append) maintenanceInfo.textContent = 'Загружаем записи…';
        try {
            const data = await request(route('maintenanceUrl', uid) + '?before=' + (append ? maintenanceCursor || 0 : 0));
            if (n !== maintenanceSequence || selected?.vehicle.uid !== uid) return;
            if (!append) maintenanceRows.replaceChildren();
            maintenanceForm.hidden = data.archived;
            maintenanceInfo.textContent = 'Часовой пояс машины: ' + data.time_zone;
            maintenanceCursor = data.next_cursor;
            maintenanceMore.hidden = !maintenanceCursor;
            for (const row of data.entries) {
                const when = new Date(row.occurred_at.replace(' ', 'T') + 'Z').toLocaleString('ru-RU', {timeZone:data.time_zone});
                const money = row.cost_amount != null ? ' · ' + row.cost_amount + ' ' + row.currency_code : '';
                const date = row.due_on ? ' · срок ' + row.due_on + (row.due_by_date ? ' (наступил)' : '') : '';
                const distance = row.due_odometer_m != null
                    ? ' · срок на ' + Number(row.due_odometer_m) / 1000 + ' км'
                        + (row.due_by_distance ? ' (наступил)' : row.due_distance_previous_odometer ? ' (на прежнем счётчике)' : '')
                    : '';
                const author = row.actor_user_id ? ' · автор #' + row.actor_user_id : '';
                const line = element('li', when + ' · ' + maintenanceLabels[row.kind] + ' · ' + row.title
                    + ' · одометр ' + Number(row.odometer_m) / 1000 + ' км' + money + date + distance + author);
                const button = element('button', 'Связи');
                scope.listen(button, 'click', () => openLinks('maintenance',uid,row.uid,'Связи: ' + row.title));
                line.append(' ',button);
                if (row.can_correct_odometer) line.append(' ',odometerCorrectionButton('correct_maintenance',row));
                maintenanceRows.append(line);
            }
            if (!maintenanceRows.children.length) maintenanceRows.append(element('li', 'Работ и расходов пока нет.'));
        } catch (error) {
            if (n !== maintenanceSequence) return;
            clearMaintenance(uid);
            maintenanceInfo.textContent = error.message;
            throw error;
        }
    }
    async function changeMaintenance() {
        const uid = selected?.vehicle.uid;
        if (busy || !uid || uid !== maintenanceCar) return;
        const data = Object.fromEntries(new FormData(maintenanceForm)), key = JSON.stringify([uid, data]);
        if (pendingMaintenance?.key !== key) pendingMaintenance = {key, body:{...data, uid:id(), command_id:id()}};
        const button = maintenanceForm.querySelector('[type=submit]');
        const restoreFocus = document.activeElement === button;
        busy = button.disabled = true;
        notify('Сохраняем работу или расход…');
        try {
            await request(route('maintenanceUrl', uid), pendingMaintenance.body);
            pendingMaintenance = null;
            if (selected?.vehicle.uid === uid) {
                maintenanceForm.reset();
                await loadMaintenance(uid);
            }
            notify('Запись сохранена.');
        } catch (error) {
            if (error.status && error.status < 500) pendingMaintenance = null;
            if ([403,404].includes(error.status) && selected?.vehicle.uid === uid) clearMaintenance(uid);
            notify(error.message);
        } finally {
            busy = button.disabled = false;
            if (restoreFocus && root.isConnected && selected?.vehicle.uid === uid
                && document.activeElement === document.body && !button.closest('[hidden]')) {
                button.focus({preventScroll: true});
            }
        }
    }
    scope.listen(maintenanceForm, 'submit', event => { event.preventDefault(); void changeMaintenance(); });
    scope.listen(maintenanceMore, 'click', () => void loadMaintenance(maintenanceCar, true).catch(e => notify(e.message)));
    const reportForm = find('report-form'), reportResult = find('report-result'), reportStatus = find('report-status');
    let reportSequence = 0;
    function clearReport(reset = false) {
        reportSequence++;
        reportResult.replaceChildren();
        reportStatus.textContent = '';
        if (reset) reportForm.reset();
    }
    const reportMoney = (summary, currency) => (
        summary.known_total == null ? 'суммы не указаны' : summary.known_total + ' ' + currency
    ) + (summary.missing ? ' · без суммы: ' + summary.missing : '');
    function reportDate(value, zone) {
        return new Date(value.replace(' ', 'T') + 'Z').toLocaleString('ru-RU', {timeZone:zone});
    }
    async function loadReport() {
        const uid = selected?.vehicle.uid;
        if (!uid) return;
        const n = ++reportSequence;
        reportResult.replaceChildren();
        reportStatus.textContent = 'Готовим отчёт…';
        try {
            const data = await request(route('reportUrl',uid) + '?' + new URLSearchParams(new FormData(reportForm)));
            if (n !== reportSequence || selected?.vehicle.uid !== uid) return;
            reportForm.elements.from.value = data.from;
            reportForm.elements.to.value = data.to;
            reportForm.elements.from.max = reportForm.elements.to.max = data.today;
            reportStatus.textContent = data.from + ' — ' + data.to + ' · ' + data.time_zone;
            const o = data.odometer;
            const km = meters => (Number(meters)/1000).toLocaleString('ru-RU', {maximumFractionDigits:3}) + ' км';
            const vehicleDistance = o.distance_m == null
                ? (!o.consistent ? 'Показания одометра противоречат друг другу'
                    : o.odometer_replaced ? 'За период менялся одометр, общего пробега нет' : 'Недостаточно показаний одометра')
                : km(o.distance_m) + ' между показаниями ' + reportDate(o.first_at,data.time_zone)
                    + ' и ' + reportDate(o.last_at,data.time_zone);
            reportResult.append(element('p','Общий пробег: ' + vehicleDistance + '. Показаний: ' + o.samples + '.'));
            const fuelSummary = element('ul','');
            for (const fuel of data.fuels) {
                const c = fuel.cycle, text = fuel.title + ' · ' + fuelNames[fuel.fuel_type] + ' · '
                    + (fuel.filled_milli == null ? 'несовместимые единицы' : 'заправлено '
                        + Number(fuel.filled_milli)/1000 + ' ' + fuelUnits[fuel.fuel_unit])
                    + ' · записей: ' + fuel.refuels;
                const line = element('li',text);
                const rate = cycleRate(c);
                const cycle = rate == null ? c.reason : (c.quality === 'estimate' ? 'Оценка: ' : 'Измерено: ')
                    + rate + ' · ' + c.reason
                    + (c.open_cycle ? ' · текущий цикл не закрыт' : '');
                line.append(element('p',cycle));
                if (fuel.expenses && data.finance) {
                    line.append(element('p','Оплачено: ' + reportMoney(fuel.expenses,data.finance.currency)));
                    if (fuel.measured_cycle_cost_per_100km != null) {
                        line.append(element('p','Учтённая стоимость топлива в измеренном цикле: '
                            + fuel.measured_cycle_cost_per_100km + ' ' + data.finance.currency + '/100 км'));
                    }
                }
                fuelSummary.append(line);
            }
            reportResult.append(fuelSummary.children.length ? fuelSummary : element('p','Заправок за период нет.'));
            if (data.finance) {
                const f = data.finance;
                reportResult.append(
                    element('h4','Учтённые расходы'),
                    element('p','Всего: ' + reportMoney(f.total,f.currency)),
                    element('p','Заправки: ' + reportMoney(f.fuel,f.currency)),
                    element('p','Обслуживание: ' + reportMoney(f.maintenance,f.currency)),
                    element('p','Учтённые расходы на километр: ' + (f.recorded_cost_per_km == null
                        ? 'недостаточно показаний или сумм' : f.recorded_cost_per_km + ' ' + f.currency + '/км')
                        + '. Не полная себестоимость поездок.')
                );
                const categories = element('ul','');
                for (const [kind, amounts] of Object.entries(f.maintenance_by_kind)) {
                    categories.append(element('li',(maintenanceLabels[kind] || 'Другие расходы') + ': '
                        + reportMoney(amounts,f.currency)));
                }
                if (categories.children.length) reportResult.append(categories);
            }
        } catch (error) {
            if (n !== reportSequence) return;
            reportResult.replaceChildren();
            reportStatus.textContent = error.message;
        }
    }
    scope.listen(reportForm,'submit', event => {event.preventDefault(); void loadReport();});
    const transferForm = find('transfer-form'), transferStatus = find('transfer-status'),
        transferApply = find('transfer-apply'), transferExport = find('transfer-export');
    let transferPreview = null, transferSequence = 0;
    function resetTransfer() {
        transferSequence++;
        transferPreview = null;
        transferApply.hidden = true;
        transferStatus.textContent = '';
    }
    scope.listen(transferForm.elements.file, 'change', resetTransfer);
    scope.listen(transferForm, 'submit', event => {
        event.preventDefault();
        void previewTransfer();
    });
    scope.listen(transferApply, 'click', () => void applyTransfer());
    scope.listen(transferExport, 'click', () => void exportTransfer());
    async function previewTransfer() {
        resetTransfer();
        const file = transferForm.elements.file.files[0];
        if (!file || file.size > 500000) {
            transferStatus.textContent = 'Выберите JSON-файл не более 500 КБ.';
            return;
        }
        const n = transferSequence;
        transferStatus.textContent = 'Проверяем файл…';
        try {
            const contents = await file.text();
            if (n !== transferSequence) return;
            const report = await request(root.dataset.importUrl,{mode:'preview',contents});
            if (n !== transferSequence) return;
            transferPreview = {contents,sha256:report.sha256};
            transferStatus.textContent = 'Новая машина: ' + report.title + ' · контуров: ' + report.systems
                + ' · заправок: ' + report.refuels + ' · записей ТО: ' + report.maintenance + '.';
            transferApply.hidden = false;
        } catch (error) {
            if (n === transferSequence) transferStatus.textContent = error.message;
        }
    }
    async function applyTransfer() {
        if (busy || !transferPreview) return;
        const n = transferSequence, preview = transferPreview;
        busy = transferApply.disabled = true;
        transferStatus.textContent = 'Импортируем журнал…';
        try {
            const data = await request(root.dataset.importUrl,{mode:'apply',...preview});
            if (n !== transferSequence) return;
            resetTransfer();
            transferForm.reset();
            transferStatus.textContent = data.replayed ? 'Этот журнал уже был импортирован.' : 'Новая машина добавлена.';
            await load();
            await show(data.uid);
        } catch (error) {
            if (n === transferSequence) transferStatus.textContent = error.message;
        } finally {busy = transferApply.disabled = false;}
    }
    async function exportTransfer() {
        const uid = selected?.vehicle.uid;
        if (!uid || selected.role !== 'owner' || busy) return;
        const n = sequence;
        busy = transferExport.disabled = true;
        try {
            const data = await request(route('exportUrl',uid));
            if (n !== sequence || selected?.vehicle.uid !== uid) return;
            const blob = new Blob([JSON.stringify(data.bundle)],{type:'application/json'});
            const href = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = href; anchor.download = 'notes-auto.json';
            anchor.click();
            setTimeout(() => URL.revokeObjectURL(href),1000);
            notify('Файл журнала подготовлен.');
        } catch (error) {
            if (n === sequence) {
                if ([403,404].includes(error.status)) transferExport.hidden = true;
                notify(error.message);
            }
        } finally {busy = transferExport.disabled = false;}
    }
    async function show(uid, before = 0) {
        const n = ++sequence;
        if (!before) {
            clearReport(selected?.vehicle.uid !== uid);
            clearOdometer(selected?.vehicle.uid !== uid);
            clearLinks();
            transferExport.hidden = true;
        }
        try {
            const data = await request(route('showUrl', uid) + '?before=' + before);
            if (n !== sequence) return;
            selected = data;
            const car = data.vehicle;
            const owner = data.role === 'owner';
            detail.hidden = false;
            find('title').textContent = car.title;
            find('role').textContent = roles[data.role] + (car.archived ? ' · В архиве' : '');
            edit.hidden = car.archived || !['owner','manager'].includes(data.role);
            edit.elements.title.value = car.title;
            stateButton.hidden = !owner;
            transferExport.hidden = !owner;
            replaceOdometer.hidden = car.archived || !['owner','manager'].includes(data.role);
            stateButton.textContent = car.archived ? 'Вернуть из архива' : 'Архивировать';
            find('access').hidden = !owner && data.role !== 'manager';
            assign.elements.can_view_finance.disabled = !data.can_grant_finance;
            if (!data.can_grant_finance) assign.elements.can_view_finance.checked = false;
            assign.hidden = car.archived;
            for (const option of assign.elements.role.options) {
                option.hidden = data.role === 'manager' ? option.value !== 'driver'
                    : (car.usage_mode === 'personal' ? option.value !== 'family' : option.value === 'family');
            }
            if (assign.elements.role.selectedOptions[0]?.hidden) {
                assign.elements.role.value = car.usage_mode === 'personal' ? 'family' : 'driver';
            }
            const members = find('members'); members.replaceChildren();
            for (const member of data.assignments || []) {
                const row = element('li', roles[member.role] + ' · #' + member.user_id + ' ');
                const revoke = element('button', 'Отозвать');
                revoke.dataset.revoke = member.user_id;
                row.append(revoke);
                members.append(row);
            }
            renderHistory(data, Boolean(before));
            if (!before) await Promise.all([
                loadFuel(uid, fuelCar === uid ? fuelSystem.value : ''),
                loadMaintenance(uid),
                loadOdometerHistory(),
            ]);
        } catch (error) {
            if (n !== sequence) return;
            if (error.status === 403 || error.status === 404) {
                selected = null; detail.hidden = true; fuelCar = null; fuelSequence++;
                fuelRows.replaceChildren(); find('cycle').textContent = '';
                clearMaintenance();
                clearReport(true);
                clearOdometer(true);
                transferExport.hidden = true;
                find('title').textContent = ''; find('history').replaceChildren(); find('members').replaceChildren();
            }
            throw error;
        }
    }
    async function load(append = false) {
        const n = ++listingSequence;
        const params = new URLSearchParams({archived:archive.checked ? '1' : '0',before:append ? cursor || 0 : 0});
        const res = await request(root.dataset.listUrl + '?' + params);
        if (n !== listingSequence) return;
        if (!append) list.replaceChildren();
        for (const car of res.items) {
            const button = element('button', car.title); button.dataset.uid = car.uid; list.append(button);
        }
        if (!list.children.length) list.append(element('p', archive.checked ? 'Архив пуст.' : 'Нет активных машин.'));
        cursor = res.next_cursor; more.hidden = !cursor;
    }
    async function command(action, fields = {}, create = false) {
        if (busy || (!create && !selected)) return;
        const key = JSON.stringify([action, fields, create ? null : selected.vehicle.uid]);
        if (!pending || pending.key !== key) {
            pending = {key, uid:create ? id() : selected.vehicle.uid,
                body:{...fields, action, expected_version:create ? 0 : selected.vehicle.version, command_id:id()}};
        }
        const uidBefore = selected?.vehicle.uid;
        const restoreFocus = document.activeElement === stateButton;
        busy = stateButton.disabled = true;
        notify('Сохраняем…');
        try {
            const {uid} = await request(route('commandUrl', pending.uid), pending.body);
            pending = null;
            if (create) find('create').reset();
            notify('Изменения сохранены.');
            await load();
            await show(uid);
        } catch (error) {
            if (error.status && error.status < 500) pending = null;
            if ([403,404,409].includes(error.status)) {
                if (selected) await show(selected.vehicle.uid).catch(() => {});
                await load().catch(() => {});
            }
            notify(error.message);
        } finally {
            busy = stateButton.disabled = false;
            if (restoreFocus && root.isConnected && selected?.vehicle.uid === uidBefore
                && document.activeElement === document.body && !stateButton.closest('[hidden]')) {
                stateButton.focus({preventScroll: true});
            }
        }
    }

    scope.listen(find('create'), 'submit', event => {
        event.preventDefault(); void command('create', Object.fromEntries(new FormData(event.currentTarget)), true);
    });
    scope.listen(list, 'click', event => {
        const uid = event.target.closest('[data-uid]')?.dataset.uid;
        if (uid) void show(uid).catch(e => notify(e.message));
    });
    scope.listen(edit, 'submit', event => {
        event.preventDefault(); void command('rename', {title:edit.elements.title.value});
    });
    scope.listen(assign, 'submit', event => {
        event.preventDefault();
        void command('assign', {user_id:Number(assign.elements.user_id.value), role:assign.elements.role.value,
            can_view_finance:assign.elements.can_view_finance.checked});
    });
    scope.listen(find('members'), 'click', event => {
        const user = event.target.closest('[data-revoke]')?.dataset.revoke;
        if (user) void command('revoke', {user_id:Number(user)});
    });
    scope.listen(stateButton, 'click', () => void command(selected?.vehicle.archived ? 'restore' : 'archive'));
    scope.listen(historyMore, 'click', () => {
        if (selected && historyCursor) void show(selected.vehicle.uid, historyCursor).catch(e => notify(e.message));
    });
    const listStatus = find('list-status'), retryList = find('list-retry');
    const fromReminder = new URLSearchParams(location.search).get('vehicle') || '';
    let reminderVehicle = /^[a-f0-9]{32}$/.test(fromReminder) ? fromReminder : '';
    let refreshingList = false;

    async function refreshList() {
        if (refreshingList) return;
        const restoreFocus = document.activeElement === retryList;
        refreshingList = archive.disabled = retryList.disabled = true;
        list.setAttribute('aria-busy','true');
        listStatus.textContent = 'Загружаем машины…';
        try {
            await load();
            if (scope.disposed) return;
            listStatus.textContent = '';
            retryList.hidden = true;
        } catch (error) {
            if (scope.disposed || error.name === 'AbortError') return;
            listStatus.textContent = 'Не удалось загрузить список машин.';
            retryList.hidden = false;
            return;
        } finally {
            refreshingList = archive.disabled = retryList.disabled = false;
            list.setAttribute('aria-busy','false');
            if (restoreFocus && root.isConnected && !scope.disposed
                && (document.activeElement === document.body || document.activeElement === retryList)) {
                (retryList.hidden ? list : retryList).focus({preventScroll: true});
            }
        }
        if (reminderVehicle) {
            const uid = reminderVehicle;
            reminderVehicle = '';
            await show(uid).catch(e => { if (!scope.disposed) notify(e.message); });
        }
    }

    scope.listen(archive, 'change', () => {
        reminderVehicle = '';
        list.replaceChildren();
        more.hidden = true;
        void refreshList();
    });
    scope.listen(retryList, 'click', () => void refreshList());
    scope.listen(more, 'click', () => void load(true).catch(e => notify(e.message)));
    find('create').querySelector('fieldset').disabled = false;
    void refreshList();
});
