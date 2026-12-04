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
    async function show(uid, before = 0) {
        const n = ++sequence;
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
        } catch (error) {
            if (n !== sequence) return;
            if (error.status === 403 || error.status === 404) {
                selected = null; detail.hidden = true;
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
        busy = true;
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
            busy = false;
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
    scope.listen(archive, 'change', () => void load().catch(e => notify(e.message)));
    scope.listen(more, 'click', () => void load(true).catch(e => notify(e.message)));
    find('create').querySelector('fieldset').disabled = false;
    notify('Загружаем машины…');
    void load().then(() => notify('')).catch(e => notify(e.message));
});
