window.wspace.page.register('modules/boards/assets/boards.js', (scope) => {
    'use strict';
    const root = document.querySelector('[data-visual-boards]');
    if (!root) return;
    const find = (key) => root.querySelector('[data-board-' + key + ']');
    const create = find('create');
    const filter = find('filter');
    const edit = find('edit');
    const detail = find('detail');
    const list = find('list');
    const inviteForm = find('invite');
    const inbox = find('inbox');
    const access = find('access');
    const roles = {owner:'Владелец',viewer:'Просмотр',commenter:'Комментарии',editor:'Редактирование'};
    let inboxPage = 1;
    const feedback = find('feedback');
    const csrf = root.querySelector('[name="csrf_token"]').value;
    const fieldsets = root.querySelectorAll('fieldset');
    const labels = {active:'Активна',archived:'В архиве',deleted:'В корзине'};
    let selected = null;
    let query = {state:'active',q:''};
    let page = 1;
    let pending = null;
    let busy = false;

    const id = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),
        (byte) => byte.toString(16).padStart(2, '0')).join('');

    async function request(url, payload = null) {
        const headers = {Accept:'application/json'};
        if (payload) {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = csrf;
        }
        const response = await scope.fetch(url, {method:payload ? 'POST' : 'GET',headers,credentials:'same-origin',
            body:payload ? JSON.stringify(payload) : undefined});
        const data = await response.json().catch(() => null);
        if (!response.ok || !data) {
            const error = new Error(data?.message || ({
                401:'Сессия истекла.',403:'Операция недоступна.',404:'Доска не найдена или недоступна.',
                409:'Доска изменилась. Проверьте текущее состояние.',
            })[response.status] || 'Сервер не подтвердил операцию.');
            error.status = response.status;
            throw error;
        }
        return data;
    }

    async function run(operation) {
        if (busy) return;
        busy = true;
        root.setAttribute('aria-busy','true');
        fieldsets.forEach((fieldset) => { fieldset.disabled = true; });
        feedback.textContent = 'Загрузка…';
        try { feedback.textContent = await operation() || ''; }
        catch (error) {
            if (error.name !== 'AbortError') feedback.textContent = error.status ? error.message : 'Нет связи. Повторите действие.';
        } finally {
            busy = false;
            root.setAttribute('aria-busy','false');
            fieldsets.forEach((fieldset) => { fieldset.disabled = false; });
        }
    }

    async function loadList(nextPage = 1) {
        list.replaceChildren();
        find('list-status').textContent = 'Загрузка списка…';
        find('previous').hidden = true;
        find('next').hidden = true;
        const params = new URLSearchParams({...query,page:nextPage});
        const result = await request(root.dataset.listUrl + '?' + params);
        page = result.page;
        find('list-status').textContent = result.items.length ? '' : 'Досок не найдено.';
        find('previous').hidden = page <= 1;
        find('next').hidden = !result.has_more;
        for (const board of result.items) {
            const entry = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'ui-button ui-button--secondary';
            button.dataset.uid = board.uid;
            button.textContent = board.title;
            if (board.access_role !== 'owner') entry.append(document.createTextNode('Общая · ' + roles[board.access_role] + ' '));
            entry.append(button);
            list.append(entry);
        }
    }

    async function show(uid) {
        detail.hidden = true;
        selected = null;
        const board = await request(root.dataset.showUrl.replace('BOARD_UID', uid));
        selected = board;
        find('title').textContent = board.title;
        find('state').textContent = (labels[board.state] || '') + ' · версия ' + board.version;
        find('state').append(document.createTextNode(' · ' + roles[board.access_role]));
        const owner = board.access_role === 'owner';
        const rename = board.state === 'active' && (owner || board.access_role === 'editor');
        edit.elements.title.value = board.title;
        find('rename').hidden = !rename;
        for (const action of edit.querySelectorAll('button[name="action"]')) {
            action.hidden = !owner ? action.value !== 'rename' || !rename : !({active:['rename','duplicate','archive','delete'], archived:['restore','delete'], deleted:['restore']}[board.state] || []).includes(action.value);
        }
        access.hidden = !owner || board.state === 'deleted';
        inviteForm.hidden = board.state !== 'active';
        if (!access.hidden) {
            renderRoster(find('members'), board.members, 'revoke_member', 'Отозвать доступ');
            renderRoster(find('outgoing'), board.invitations, 'revoke_invitation', 'Отозвать приглашение');
        }
        detail.hidden = false;
    }

    function actionButton(caption, operation) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'ui-button ui-button--secondary';
        button.textContent = caption;
        scope.listen(button,'click',operation);
        return button;
    }

    function renderRoster(target, entries, action, caption) {
        target.replaceChildren();
        for (const entry of entries) {
            const row = document.createElement('li');
            const subject = Number(entry.user_id);
            row.append(document.createTextNode('ID ' + subject + ' · ' + roles[entry.role] + ' '),
                actionButton(caption, () => mutate(action, selected, null, {subject})));
            target.append(row);
        }
    }

    async function loadInbox(next = 1) {
        const result = await request(root.dataset.invitationsUrl + '?' + new URLSearchParams({page:next}));
        inboxPage = next;
        inbox.replaceChildren();
        for (const invite of result.items) {
            const row = document.createElement('li');
            row.append(document.createTextNode(invite.title + ' · ' + roles[invite.role] + ' '),
                actionButton('Принять приглашение', () => mutate('accept',
                    {uid:invite.uid,version:Number(invite.version)}, null, {invitation:invite.invite_uid})));
            inbox.append(row);
        }
        find('inbox-next').hidden = !result.has_more;
        find('inbox-prev').hidden = next <= 1;
    }

    function mutate(action, board, title = null, fields = {}) {
        run(async () => {
            const key = JSON.stringify([action,board?.uid,board?.version,title,fields]);
            if (pending?.key !== key) {
                const payload = {action,command_id:id(),...fields};
                if (board) payload.expected_version = board.version;
                if (title !== null) payload.title = title;
                if (action === 'duplicate') payload.copy_uid = id();
                pending = {key,uid:board?.uid || id(),payload};
            }
            let result;
            try {
                result = await request(root.dataset.commandUrl.replace('BOARD_UID', pending.uid), pending.payload);
            } catch (error) {
                if (![403,404,409,422].includes(error.status)) throw error;
                pending = null;
                if (error.status !== 422) {
                    selected = null;
                    detail.hidden = true;
                    await loadList();
                    await loadInbox();
                    if (board && action !== 'accept' && error.status === 409) await show(board.uid);
                }
                return error.message;
            }
            pending = null;
            if (action === 'create') create.reset();
            if (action === 'invite') inviteForm.reset();
            await loadInbox();
            filter.elements.state.value = result.state;
            query = {state:result.state,q:''};
            filter.elements.q.value = '';
            await loadList();
            await show(result.uid);
            return ({create:'Доска создана.',rename:'Название сохранено.',duplicate:'Копия создана.',
                invite:'Приглашение создано.',accept:'Приглашение принято.',revoke_member:'Доступ отозван.',
                revoke_invitation:'Приглашение отозвано.',archive:'Доска в архиве.',restore:'Доска восстановлена.',delete:'Доска в корзине.'})[action];
        });
    }

    scope.listen(create,'submit',(event) => {
        event.preventDefault();
        mutate('create',null,create.elements.title.value.trim());
    });
    scope.listen(filter,'submit',(event) => {
        event.preventDefault();
        selected = null;
        detail.hidden = true;
        query = {state:filter.elements.state.value,q:filter.elements.q.value.trim()};
        run(async () => { await loadList(); await loadInbox(); });
    });
    scope.listen(list,'click',(event) => {
        const button = event.target.closest('button[data-uid]');
        if (button) run(() => show(button.dataset.uid));
    });
    scope.listen(edit,'submit',(event) => {
        event.preventDefault();
        const action = event.submitter?.value;
        if (selected && action) mutate(action,selected,action === 'rename' ? edit.elements.title.value.trim() : null);
    });
    scope.listen(find('previous'),'click',() => run(() => loadList(page - 1)));
    scope.listen(find('next'),'click',() => run(() => loadList(page + 1)));
    scope.listen(inviteForm,'submit',(event) => {
        event.preventDefault();
        if (selected) mutate('invite', selected, null, {
            subject:Number(inviteForm.elements.subject.value),role:inviteForm.elements.role.value,
        });
    });
    scope.listen(find('inbox-prev'),'click',() => run(() => loadInbox(inboxPage - 1)));
    scope.listen(find('inbox-next'),'click',() => run(() => loadInbox(inboxPage + 1)));
    run(async () => { await loadList(); await loadInbox(); });
});
