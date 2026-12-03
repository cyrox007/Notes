(() => {
    'use strict';
    const root = document.querySelector('[data-workspaces]');
    if (!root) return;

    const create = root.querySelector('[data-workspace-create]');
    const open = root.querySelector('[data-workspace-open]');
    const member = root.querySelector('[data-workspace-member]');
    const detail = root.querySelector('[data-workspace-detail]');
    const feedback = root.querySelector('[data-workspace-feedback]');
    const csrf = root.querySelector('[name="csrf_token"]').value;
    const fieldsets = Array.from(root.querySelectorAll('fieldset'));
    const roles = {owner: 'Владелец', manager: 'Руководитель', member: 'Участник', viewer: 'Наблюдатель'};
    let current = null;
    let pending = null;

    function randomId() {
        return Array.from(crypto.getRandomValues(new Uint8Array(16)),
            (byte) => byte.toString(16).padStart(2, '0')).join('');
    }

    async function request(url, method = 'GET', payload = null) {
        const headers = {Accept: 'application/json'};
        if (payload) {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = csrf;
        }
        const response = await fetch(url, {
            method, headers, credentials: 'same-origin',
            body: payload ? JSON.stringify(payload) : undefined,
        });
        const data = await response.json().catch(() => null);
        if (!response.ok || !data) {
            const messages = {
                401: 'Сессия истекла. Войдите снова.',
                403: 'Операция недоступна. Проверьте права или обновите страницу.',
                404: 'Пространство не найдено или недоступно.',
                409: 'Данные изменились. Проверьте актуальную версию.',
                422: 'Проверьте введённые данные.',
            };
            const error = new Error(messages[response.status] || 'Сервер не подтвердил операцию.');
            error.status = response.status;
            throw error;
        }
        return data;
    }

    async function show(uid) {
        current = null;
        detail.hidden = true;
        const result = await request(root.dataset.showUrl.replace('WORKSPACE_UID', uid));
        current = result;
        root.querySelector('[data-workspace-name]').textContent = current.name;
        root.querySelector('[data-workspace-uid]').textContent = current.uid;
        root.querySelector('[data-workspace-version]').textContent = current.version;
        root.querySelector('[data-workspace-role]').textContent = roles[current.role] || 'Нет данных';
        open.elements.uid.value = current.uid;
        member.hidden = !['owner', 'manager'].includes(current.role);
        member.elements.role.options.namedItem('workspaceManager').disabled = current.role !== 'owner';
        detail.hidden = false;
    }

    async function run(operation) {
        if (root.getAttribute('aria-busy') === 'true') return;
        root.setAttribute('aria-busy', 'true');
        fieldsets.forEach((fieldset) => { fieldset.disabled = true; });
        feedback.textContent = 'Загрузка…';
        try {
            feedback.textContent = await operation();
        } catch (error) {
            feedback.textContent = error.status ? error.message : 'Нет связи с сервером. Повторите действие.';
        } finally {
            fieldsets.forEach((fieldset) => { fieldset.disabled = false; });
            root.setAttribute('aria-busy', 'false');
        }
    }

    function command(key, fields) {
        if (pending?.key !== key) {
            pending = {key, fields: {...fields(), command_id: randomId()}};
        }
        return pending.fields;
    }

    open.addEventListener('submit', (event) => {
        event.preventDefault();
        const uid = open.elements.uid.value;
        run(async () => {
            await show(uid);
            return 'Пространство открыто.';
        });
    });

    create.addEventListener('submit', (event) => {
        event.preventDefault();
        const name = create.elements.name.value.trim();
        run(async () => {
            const payload = command(JSON.stringify(['create', name]), () => ({name, uid: randomId()}));
            await request(root.dataset.createUrl, 'POST', payload);
            await show(payload.uid);
            pending = null;
            create.reset();
            return 'Пространство создано.';
        });
    });

    member.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!current) return;
        const uid = current.uid;
        const expectedVersion = current.version;
        const id = member.elements.user_id.value;
        const action = member.elements.role.value;
        run(async () => {
            const payload = command(JSON.stringify(['member', uid, id, action, expectedVersion]),
                () => ({role: action === 'remove' ? null : action, expected_version: expectedVersion}));
            const url = root.dataset.memberUrl.replace('WORKSPACE_UID', uid).replace('MEMBER_ID', id);
            try {
                await request(url, 'PATCH', payload);
            } catch (error) {
                if (error.status !== 409) throw error;
                pending = null;
                await show(uid);
                return 'Состав уже изменился. Версия обновлена; проверьте действие и подтвердите его снова.';
            }

            // Не прячем форму до повторной авторизации, чтобы можно было
            // повторить ту же команду, если чтение ответа временно недоступно.
            try {
                await show(uid);
            } catch (error) {
                if (error.status !== 404 && error.status !== 403) {
                    current = {uid, version: expectedVersion};
                    detail.hidden = false;
                    throw error;
                }
                pending = null;
                member.reset();
                return 'Состав изменён. Пространство больше недоступно.';
            }
            pending = null;
            member.reset();
            return 'Состав изменён.';
        });
    });

    fieldsets.forEach((fieldset) => { fieldset.disabled = false; });
})();
