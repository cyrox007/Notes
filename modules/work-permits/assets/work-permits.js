window.wspace.page.register('modules/work-permits/assets/work-permits.js', (pageScope) => {
    pageScope.onInit(() => {
        const root = document.querySelector('[data-work-permits]');
        if (!root) return;

        // В некоторых старых оболочках боковая панель удерживает отступ
        // даже после перехода на узкую ширину. Сбрасываем только для модуля.
        const container = root.closest('.wrapper__content');
        const syncMobileContent = () => {
            if (!container) return;
            if (window.matchMedia('(max-width:900px)').matches) {
                container.style.setProperty('margin-left', '0', 'important');
                container.style.setProperty('width', '100%', 'important');
                return;
            }
            container.style.removeProperty('margin-left');
            container.style.removeProperty('width');
        };
        syncMobileContent();
        pageScope.listen(window, 'resize', syncMobileContent);

        const api = (root.dataset.baseUrl || '') + '/api/work-permits';
        const form = root.querySelector('[data-wp-form]');
        const feedback = root.querySelector('[data-wp-feedback]');
        const list = root.querySelector('[data-wp-list]');
        const more = root.querySelector('[data-wp-more]');
        const personalState = root.querySelector('[data-wp-personal-state]');
        const save = root.querySelector('[data-wp-submit]');
        const csrf = root.querySelector('[name="csrf_token"]');
        const state = { cursor: null, busy: false, command: null, sequence: 0 };

        const node = (name, text) => {
            const element = document.createElement(name);
            if (name === 'button') element.className = 'ui-button ui-button--secondary';
            element.textContent = String(text);
            return element;
        };

        const notify = (message, error = false) => {
            feedback.hidden = !message;
            feedback.textContent = message;
            feedback.dataset.state = error ? 'error' : 'success';
        };

        const request = async (suffix = '/', body) => {
            const options = { credentials: 'same-origin', headers: { Accept: 'application/json' } };
            if (body !== undefined) {
                options.method = 'POST';
                options.headers['X-CSRF-Token'] = csrf?.value || '';
                if (body instanceof FormData) options.body = body;
                else {
                    options.headers['Content-Type'] = 'application/json';
                    options.body = JSON.stringify(body);
                }
            }
            const response = await pageScope.fetch(api + suffix, options);
            const result = await response.json().catch(() => null);
            if (!response.ok || result?.status !== 'ok') {
                throw new Error(result?.message || 'Не удалось обратиться к журналу документов');
            }
            return result;
        };

        pageScope.listen(root, 'click', async event => {
            const link = event.target.closest('a[data-wp-pdf]');
            if (!link || root.dataset.backgroundJobs !== '1') return;
            event.preventDefault();
            if (link.dataset.pending === '1') return;
            link.dataset.pending = '1';
            try {
                const route = '/' + Number(link.dataset.wpPdf) + '/pdf-jobs';
                const layout = link.dataset.wpLayout === 'form' ? 'form' : 'report';
                const { job_id: job } = await request(route + '?layout=' + layout, {});
                const statusRoute = route + '/' + encodeURIComponent(job);
                const deadline = Date.now() + 90000;
                notify('PDF поставлен в очередь');
                while (root.isConnected && Date.now() < deadline) {
                    const status = await request(statusRoute);
                    if (status.state === 'ready') {
                        window.location.assign(api + statusRoute + '?download=1');
                        notify('');
                        return;
                    }
                    if (status.state !== 'queued') throw new Error('Не удалось сформировать PDF');
                    await new Promise(resolve => setTimeout(resolve, 2000));
                }
                if (root.isConnected) throw new Error('PDF ещё готовится');
            } catch (error) {
                if (root.isConnected) notify(error.message, true);
            } finally {
                delete link.dataset.pending;
            }
        });

        const render = (item) => {
            const section = node('article', '');
            section.className = 'wp-journal__row';
            section.dataset.state = String(item.state || 'draft');
            const kind = item.kind === 'permit' ? 'Наряд-допуск' : 'Распоряжение';
            const number = node('strong', kind + ' №' + item.id);
            const facility = node('span', item.facility);
            const state = node('small', (item.state === 'draft' ? 'Черновик' : item.state === 'issued' ? 'Выдан' : 'Закрыт') + ' · ' + item.created_at);
            const work = node('p', item.work_description);
            section.append(number, facility, state, work);
            if (item.kind === 'permit' && item.state !== 'draft') {
                const exportLink = node('a', 'Скачать PDF');
                exportLink.dataset.wpPdf = String(item.id);
                exportLink.href = api + '/' + Number(item.id) + '/pdf';
                exportLink.setAttribute('download', 'naryad-' + Number(item.id) + '.pdf');
                section.append(exportLink);
                const previewLink = node('a', 'Макет бланка для сверки');
                previewLink.dataset.wpPdf = String(item.id);
                previewLink.dataset.wpLayout = 'form';
                previewLink.href = api + '/' + Number(item.id) + '/pdf?layout=form';
                section.append(previewLink);
            }
            if (item.state === 'issued' || item.state === 'closed') {
                const copy = node('button', 'Копировать в новый черновик');
                copy.type = 'button';
                copy.dataset.wpCopyDraft = String(item.id);
                copy.dataset.version = String(item.version);
                section.append(copy);
            }
            if (item.state === 'draft') {
                const edit = node('button', 'Открыть и изменить');
                edit.type = 'button';
                edit.addEventListener('click', () => void openDraft(item.id));
                section.append(edit);
            }
            if (root.dataset.wpCanManage === '1') {
                const action = item.state === 'draft' ? 'issue' : item.state === 'issued' && item.kind === 'permit' ? 'admit' : null;
                if (action) {
                    const button = node('button', action === 'issue' ? 'Выдать документ' : 'Оформить первый допуск');
                    button.type = 'button';
                    button.addEventListener('click', () => root.dispatchEvent(new CustomEvent(
                        'wp:lifecycle-open', { detail: { id: Number(item.id), action } }
                    )));
                    section.append(button);
                }
            }
            return section;
        };

        const load = async (reset = false) => {
            if (state.busy) return;
            const generation = ++state.sequence;
            state.busy = true;
            more.disabled = true;
            list.setAttribute('aria-busy', 'true');
            try {
                const query = new URLSearchParams({ limit: '20', state: personalState?.value || 'active' });
                if (!reset && state.cursor) query.set('before_id', String(state.cursor));
                const result = await request('/?' + query);
                if (generation !== state.sequence) return;
                if (reset) list.replaceChildren();
                for (const item of result.items || []) list.appendChild(render(item));
                state.cursor = result.next_cursor || null;
                more.hidden = !state.cursor;
                if (!list.children.length) list.appendChild(node('p', 'За выбранный период документов нет.'));
            } catch (error) {
                if (list.getAttribute('aria-busy') === 'true' && !list.querySelector('article')) {
                    list.replaceChildren(node('p', 'Не удалось загрузить документы. Обновите страницу.'));
                }
                notify(error instanceof Error ? error.message : 'Ошибка загрузки журнала', true);
            } finally {
                state.busy = false;
                more.disabled = false;
                list.removeAttribute('aria-busy');
            }
        };

        pageScope.listen(more, 'click', () => void load(false));
        if (personalState) pageScope.listen(personalState, 'change', () => void load(true));
        const planCard = target => ({
            organization_time_zone: target.elements.namedItem('organization_id').selectedOptions[0]?.dataset.timeZone
                || 'UTC',
        });
        const changePlanZone = target => {
            const hint = target.querySelector('[data-wp-plan-zone]');
            const zone = window.WorkPermitTime.zoneFor(planCard(target));
            if (hint.dataset.zone && hint.dataset.zone !== zone) {
                for (const name of ['planned_start','planned_finish']) {
                    window.WorkPermitTime.fill(target.elements.namedItem(name), null, planCard(target));
                }
                notify('Часовой пояс изменился. Уточните сроки работы.');
            }
            hint.dataset.zone = zone;
            hint.textContent = 'Время организации: ' + zone;
        };
        const crewPayload = (values) => ({
            roles: Object.fromEntries(['issuer','responsible_manager','admitter','producer','observer']
                .map(role => [role, values.get('role_' + role) || ''])),
            member_ids: values.getAll('member_ids'),
        });
        const updateCrewKind = (target, kind, existing = []) => {
            window.WorkPermitPlan.label(target, kind);
            target.querySelector('[data-wp-issuer-label]').textContent = kind === 'permit'
                ? 'Выдающий наряд' : 'Выдающий распоряжение';
            for (const label of target.querySelectorAll('[data-wp-permit-role]')) {
                const select = label.querySelector('select');
                label.hidden = kind === 'order' && !existing.some(person => 'role_' + person.role === select.name);
                if (label.hidden) select.value = '';
                select.disabled = label.hidden || target.querySelector('[data-wp-members]').disabled;
            }
        };
        pageScope.listen(form, 'input', () => { state.command = null; });
        pageScope.listen(form, 'change', () => { state.command = null; });
        pageScope.listen(form, 'submit', async (event) => {
            event.preventDefault();
            if (state.busy || newCatalogLoading) return;
            state.busy = true;
            save.disabled = true;
            form.setAttribute('aria-busy', 'true');
            notify('Сохраняем черновик…');
            try {
                if (!state.command) {
                    const bytes = new Uint8Array(16);
                    crypto.getRandomValues(bytes);
                    state.command = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
                }
                const values = new FormData(form);
                const data = Object.fromEntries(['kind','organization_id','department_id','facility_id','work_description']
                    .map(name => [name, values.get(name)]));
                const draft_plan = window.WorkPermitPlan.collect(form, planCard(form));
                const result = await request('/', { ...data, ...crewPayload(values), draft_plan, command_id: state.command });
                state.command = null;
                form.reset();
                window.WorkPermitPlan.restore(form, null, planCard(form), pageScope, notify);
                form.querySelector('[data-wp-plan-zone]').dataset.zone = '';
                updateCrewKind(form, form.elements.namedItem('kind').value);
                await loadDependentChoices();
                notify('Черновик №' + result.document.number + ' сохранён.');
                state.busy = false;
                await load(true);
            } catch (error) {
                notify(error instanceof Error ? error.message : 'Не удалось сохранить черновик', true);
            } finally {
                state.busy = false;
                save.disabled = false;
                form.removeAttribute('aria-busy');
            }
        });


        const organization = root.querySelector('[data-wp-organization]');
        const department = root.querySelector('[data-wp-department]');
        const facility = root.querySelector('[data-wp-facility]');
        const admin = root.querySelector('[data-wp-admin]');
        const referenceForm = root.querySelector('[data-wp-reference-form]');
        const referenceList = root.querySelector('[data-wp-reference-list]');
        const referenceMore = root.querySelector('[data-wp-reference-more]');
        const referenceKind = root.querySelector('[data-wp-kind]');
        const adminOrg = root.querySelector('[data-wp-admin-org]');
        const adminDept = root.querySelector('[data-wp-admin-dept]');
        const showArchive = root.querySelector('[data-wp-show-archive]');
        const refState = { cursor: null, editing: false };

        const referenceRows = async (kind, orgId = '', archived = false, before = '') => {
            const query = new URLSearchParams({ limit: '100' });
            if (orgId) query.set('organization_id', orgId);
            if (archived) query.set('archived', '1');
            if (before) query.set('before_id', String(before));
            return request('/references/' + encodeURIComponent(kind) + '?' + query);
        };

        const choices = (select, rows, empty) => {
            const old = select.value;
            select.replaceChildren(new Option(empty, ''));
            for (const row of rows) {
                const option = new Option(row.name, String(row.id));
                if (row.time_zone) option.dataset.timeZone = row.time_zone;
                select.add(option);
            }
            if ([...select.options].some(option => option.value === old)) select.value = old;
        };

        const loadOrgChoices = async () => {
            const rows = (await referenceRows('organizations')).items || [];
            choices(organization, rows, 'Выберите организацию');
            if (adminOrg) choices(adminOrg, rows, 'Выберите организацию');
            await loadDependentChoices();
        };

        let newCrewSequence = 0;
        let newCatalogLoading = false;
        const loadDependentChoices = async () => {
            const orgId = organization.value;
            const sequence = ++newCrewSequence;
            const selects = [...form.querySelectorAll('[data-wp-role]')];
            const members = form.querySelector('[data-wp-members]');
            for (const select of [...selects, members]) select.disabled = true;
            for (const select of selects) choices(select, [], select.options[0]?.textContent || 'Не назначен');
            members.replaceChildren();
            newCatalogLoading = Boolean(orgId);
            department.disabled = !orgId;
            facility.disabled = !orgId;
            if (!orgId) {
                choices(department, [], 'Не выбрано');
                choices(facility, [], 'Выберите организацию');
                return;
            }
            try {
                const [departments, facilities, employees] = await Promise.all([
                    referenceRows('departments', orgId),
                    referenceRows('facilities', orgId),
                    readCompleteCatalog('employees', orgId),
                ]);
                if (sequence !== newCrewSequence || organization.value !== orgId) return;
                choices(department, departments.items || [], 'Не выбрано');
                choices(facility, facilities.items || [], 'Выберите объект');
                fillCrew(form, employees);
                updateCrewKind(form, form.elements.namedItem('kind').value);
            } finally {
                if (sequence === newCrewSequence) newCatalogLoading = false;
            }
        };

        pageScope.listen(organization, 'change', () => {
            changePlanZone(form);
            choices(department, [], 'Не выбрано');
            choices(facility, [], 'Загрузка объектов…');
            void loadDependentChoices().catch(error => notify(error.message, true));
        });

        const loadAdminDept = async () => {
            if (!adminDept) return;
            const orgId = adminOrg?.value || '';
            const rows = orgId ? (await referenceRows('departments', orgId)).items : [];
            choices(adminDept, rows || [], 'Без подразделения');
        };

        const adminFields = async () => {
            if (!admin) return;
            const kind = referenceKind.value;
            root.querySelector('[data-wp-parent-field]').hidden = kind === 'organizations';
            root.querySelector('[data-wp-employee-field]').hidden = kind !== 'employees';
            root.querySelector('[data-wp-group-field]').hidden = kind !== 'employees';
            root.querySelector('[data-wp-time-zone-field]').hidden = kind !== 'organizations';
            referenceForm.elements.namedItem('time_zone').disabled = kind !== 'organizations';
            await loadAdminDept();
            await loadReferenceList(true);
        };

        const referenceRow = (item) => {
            const line = document.createElement('div');
            line.className = 'wp-journal__row wp-journal__reference';
            const heading = node('strong', '№' + item.id + ' · версия ' + item.version
                + (Number(item.is_archived) ? ' · архив' : ''));
            const field = document.createElement('input');
            field.value = item.name;
            field.maxLength = 180;
            field.setAttribute('aria-label', 'Название записи №' + item.id);
            const rename = node('button', 'Переименовать');
            rename.type = 'button';
            const toggle = node('button', Number(item.is_archived) ? 'Восстановить' : 'В архив');
            const timezone = referenceKind.value === 'organizations' ? document.createElement('input') : null;
            const saveZone = timezone ? node('button', 'Сохранить часовой пояс') : null;
            if (timezone) {
                timezone.value = item.time_zone || 'UTC';
                timezone.maxLength = 64;
                timezone.setAttribute('aria-label', 'Часовой пояс организации №' + item.id);
                saveZone.type = 'button';
            }
            toggle.type = 'button';
            const change = async (action) => {
                if (refState.editing) return;
                refState.editing = true;
                rename.disabled = true;
                toggle.disabled = true;
                if (saveZone) saveZone.disabled = true;
                try {
                    const payload = { action, version: Number(item.version) };
                    if (action === 'rename') payload.name = field.value;
                    if (action === 'set_time_zone' && timezone) payload.time_zone = timezone.value;
                    await request('/references/' + referenceKind.value + '/' + item.id + '/change', payload);
                    notify('Справочник обновлён.');
                    await loadReferenceList(true);
                    await loadOrgChoices();
                } catch (error) {
                    notify(error.message, true);
                } finally {
                    refState.editing = false;
                    rename.disabled = false;
                    toggle.disabled = false;
                    if (saveZone) saveZone.disabled = false;
                }
            };
            pageScope.listen(rename, 'click', () => void change('rename'));
            pageScope.listen(toggle, 'click', () => void change(Number(item.is_archived) ? 'restore' : 'archive'));
            line.append(heading, field, rename, toggle);
            if (saveZone) {
                pageScope.listen(saveZone, 'click', () => void change('set_time_zone'));
                line.append(timezone, saveZone);
            }
            return line;
        };

        const loadReferenceList = async (reset = false) => {
            if (!admin) return;
            const kind = referenceKind.value;
            const cursor = reset ? '' : refState.cursor;
            const result = await referenceRows(kind, '', showArchive.checked, cursor);
            if (kind !== referenceKind.value) return;
            if (reset) referenceList.replaceChildren();
            for (const item of result.items || []) referenceList.append(referenceRow(item));
            refState.cursor = result.next_cursor || null;
            referenceMore.hidden = !refState.cursor;
            if (!referenceList.children.length) {
                referenceList.append(node('p', 'Справочник пока пуст.'));
            }
        };

        if (admin) {
            pageScope.listen(referenceKind, 'change', () => void adminFields().catch(e => notify(e.message, true)));
            pageScope.listen(adminOrg, 'change', () => void loadAdminDept().catch(e => notify(e.message, true)));
            pageScope.listen(showArchive, 'change', () => void loadReferenceList(true).catch(e => notify(e.message, true)));
            pageScope.listen(referenceMore, 'click', () => void loadReferenceList(false).catch(e => notify(e.message, true)));
            pageScope.listen(referenceForm, 'submit', async (event) => {
                event.preventDefault();
                if (refState.editing) return;
                refState.editing = true;
                const button = referenceForm.querySelector('[type="submit"]');
                button.disabled = true;
                try {
                    const payload = Object.fromEntries(new FormData(referenceForm));
                    const kind = payload.kind;
                    if (kind === 'organizations') delete payload.organization_id;
                    else delete payload.time_zone;
                    if (kind !== 'employees') {
                        delete payload.department_id;
                        delete payload.electrical_group;
                    }
                    await request('/references/' + kind, payload);
                    referenceForm.elements.namedItem('name').value = '';
                    notify('Запись добавлена.');
                    await loadReferenceList(true);
                    await loadOrgChoices();
                    if (kind === 'departments') await loadAdminDept();
                } catch (error) {
                    notify(error.message, true);
                } finally {
                    refState.editing = false;
                    button.disabled = false;
                }
            });
        }

        const importForm = root.querySelector('[data-wp-reference-import]');
        if (importForm) {
            const file = importForm.elements.namedItem('file');
            const preview = importForm.querySelector('[data-wp-import-preview]');
            const apply = importForm.querySelector('[data-wp-import-apply]');
            const inspect = importForm.querySelector('[type="submit"]');
            let hash = null;
            const clear = () => {
                hash = null;
                apply.disabled = true;
                preview.replaceChildren();
            };
            pageScope.listen(file, 'change', clear);
            pageScope.listen(importForm, 'submit', async event => {
                event.preventDefault();
                if (inspect.disabled) return;
                clear();
                const data = new FormData(importForm);
                inspect.disabled = file.disabled = true;
                notify('Проверяем файл…');
                try {
                    const {preview: result} = await request('/reference-import/preview', data);
                    const errors = result.errors || [];
                    const lines = errors.length ? errors : result.rows.map(row =>
                        'Строка ' + row.line + ': ' + row.fields.join(' · '));
                    const list = node('ol', '');
                    for (const line of lines) list.append(node('li', line));
                    preview.append(list);
                    if (errors.length) notify('Исправьте ошибки перед импортом.', true);
                    else {
                        notify('Проверьте записи. Справочник ещё не изменён.');
                        hash = result.hash;
                        apply.disabled = false;
                    }
                } catch (error) {
                    notify(error.message, true);
                } finally {
                    inspect.disabled = file.disabled = false;
                }
            });
            pageScope.listen(apply, 'click', async () => {
                if (!hash || apply.disabled) return;
                const data = new FormData(importForm);
                data.set('expected_hash', hash);
                apply.disabled = inspect.disabled = file.disabled = true;
                notify('Импорт выполняется…');
                try {
                    const {import: result} = await request('/reference-import/apply', data);
                    importForm.reset();
                    clear();
                    notify('Создано: ' + result.created + '. Уже было: ' + result.existing + '.');
                    await loadReferenceList(true);
                    await loadOrgChoices();
                    await loadAdminDept();
                } catch (error) {
                    notify(error.message, true);
                } finally {
                    inspect.disabled = file.disabled = false;
                    apply.disabled = !hash;
                }
            });
        }

        void loadOrgChoices().then(() => {
            if (admin) return adminFields();
        }).catch(error => notify(error.message, true));


        const editor = root.querySelector('[data-wp-editor]');
        const editForm = root.querySelector('[data-wp-edit-form]');
        const editOrg = root.querySelector('[data-wp-edit-org]');
        const editDept = root.querySelector('[data-wp-edit-dept]');
        const editFacility = root.querySelector('[data-wp-edit-facility]');
        const editRoles = [...editForm.querySelectorAll('[data-wp-role]')];
        const editMembers = editForm.querySelector('[data-wp-members]');
        const editSave = root.querySelector('[data-wp-edit-submit]');
        const editCancel = root.querySelector('[data-wp-edit-cancel]');
        const editState = { id: null, version: null, command: null, busy: false, sequence: 0 };

        const randomCommand = () => {
            const bytes = new Uint8Array(16);
            crypto.getRandomValues(bytes);
            return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
        };

        const readCompleteCatalog = async (kind, orgId = '') => {
            const items = [];
            let cursor = '';
            for (let page = 0; page < 5; page += 1) {
                const result = await referenceRows(kind, orgId, false, cursor);
                items.push(...(result.items || []));
                if (!result.next_cursor) return items;
                cursor = result.next_cursor;
            }
            throw new Error('В справочнике больше 500 записей. Обратитесь к администратору для уточнения выбора.');
        };

        const fillCrew = (target, employees) => {
            const rows = employees.map(person => ({...person,
                name: person.name + ' (' + (person.electrical_group || 'группа не указана') + ')'}));
            for (const select of target.querySelectorAll('[data-wp-role]')) {
                choices(select, rows, select.options[0]?.textContent || 'Не назначен');
                select.disabled = false;
            }
            const members = target.querySelector('[data-wp-members]');
            choices(members, rows, '');
            members.options[0]?.remove();
            members.disabled = false;
        };
        pageScope.listen(form.elements.namedItem('kind'), 'change', () =>
            updateCrewKind(form, form.elements.namedItem('kind').value));
        const editOrgChanged = async () => {
            const orgId = editOrg.value;
            const sequence = ++editState.sequence;
            editDept.disabled = !orgId;
            editFacility.disabled = !orgId;
            for (const select of [...editRoles, editMembers]) select.disabled = !orgId;
            choices(editDept, [], 'Не выбрано');
            choices(editFacility, [], 'Выберите объект');
            for (const select of editRoles) choices(select, [], select.options[0]?.textContent || 'Не назначен');
            editMembers.replaceChildren();
            if (!orgId) return;
            const [departments, facilities, employees] = await Promise.all([
                readCompleteCatalog('departments', orgId),
                readCompleteCatalog('facilities', orgId),
                readCompleteCatalog('employees', orgId),
            ]);
            if (sequence !== editState.sequence || editOrg.value !== orgId) return;
            choices(editDept, departments, 'Не выбрано');
            choices(editFacility, facilities, 'Выберите объект');
            fillCrew(editForm, employees);
            for (const select of editRoles) select.disabled = select.closest('[data-wp-permit-role]')?.hidden === true;
        };

        const openDraft = async (id, fromCopy = false) => {
            if (editState.busy) return;
            editState.busy = true;
            notify('Загружаем черновик…');
            try {
                const detail = (await request('/' + id)).document;
                if (detail.state !== 'draft') throw new Error('Документ уже выдан или закрыт');
                editState.id = Number(detail.id);
                editState.version = Number(detail.version);
                editState.command = null;
                editForm.reset();
                const orgs = await readCompleteCatalog('organizations');
                choices(editOrg, orgs, 'Выберите организацию');
                editOrg.value = detail.organization_id ? String(detail.organization_id) : '';
                await editOrgChanged();
                editDept.value = detail.department_id ? String(detail.department_id) : '';
                editFacility.value = detail.facility_id ? String(detail.facility_id) : '';
                editForm.elements.namedItem('work_description').value = detail.work_description;
                window.WorkPermitPlan.restore(editForm, detail.draft_plan, detail, pageScope, notify);
                editForm.querySelector('[data-wp-plan-zone]').dataset.zone =
                    detail.draft_plan?.time_zone || window.WorkPermitTime.zoneFor(detail);
                changePlanZone(editForm);
                let missingStaff = false;
                for (const person of detail.crew || []) {
                    const select = person.role === 'member' ? editMembers
                        : editForm.elements.namedItem('role_' + person.role);
                    if (!select) continue;
                    let option = [...select.options].find(x => x.value === String(person.employee_id));
                    if (!option) {
                        missingStaff = true;
                        option = new Option(person.employee_name + ' (недоступен — замените)',
                            String(person.employee_id));
                        select.add(option);
                    }
                    option.selected = true;
                }
                updateCrewKind(editForm, detail.kind, detail.crew || []);
                root.querySelector('[data-wp-edit-title]').textContent =
                    (detail.kind === 'permit' ? 'Наряд-допуск ' : 'Распоряжение ') + '№' + id
                    + ' · черновик, версия ' + editState.version;
                editor.toggleAttribute('data-wp-from-copy', fromCopy);
                editor.hidden = false;
                root.dispatchEvent(new CustomEvent('wp:draft-opened', { detail: { id: Number(detail.id) } }));
                editor.scrollIntoView({ block: 'start', behavior: 'smooth' });
                notify(missingStaff ? 'В документе есть недоступные или архивные сотрудники. Замените их перед сохранением.' : '',
                    missingStaff);
            } catch (error) {
                notify(error instanceof Error ? error.message : 'Не удалось загрузить карточку', true);
            } finally {
                editState.busy = false;
            }
        };

        const pendingCopies = new Map();
        let copyBusy = false;
        pageScope.listen(root, 'click', async event => {
            const button = event.target.closest('button[data-wp-copy-draft]');
            if (!button || copyBusy || button.disabled || editState.busy) return;
            if (!editor.hidden) {
                notify('Сначала завершите или закройте редактирование открытого черновика.', true);
                return;
            }
            const id = Number(button.dataset.wpCopyDraft);
            const version = Number(button.dataset.version);
            if (!Number.isSafeInteger(id) || !Number.isSafeInteger(version) || id < 1 || version < 1) return;
            const key = id + ':' + version;
            if (!pendingCopies.has(key)) pendingCopies.set(key, randomCommand());
            copyBusy = true;
            button.disabled = true;
            notify('Копируем план в новый черновик…');
            try {
                const { document: draft } = await request('/' + id + '/copy-draft', {
                    version, command_id: pendingCopies.get(key)
                });
                pendingCopies.delete(key);
                await openDraft(Number(draft.id), true);
                if (!editor.hidden && Number(editState.id) === Number(draft.id)) {
                    const facts = root.querySelector('[data-wp-daily-panel]');
                    if (facts && !facts.hidden) facts.querySelector('[data-wp-period-close]').click();
                    root.querySelector('[data-wp-edit-title]').focus({ preventScroll: true });
                    notify('Новый черновик №' + Number(draft.id) + '. Проверьте план и заполните даты и состав бригады.');
                }
                root.dispatchEvent(new CustomEvent('wp:lifecycle-recorded'));
            } catch (error) {
                button.disabled = false;
                notify(error.message, true);
            } finally {
                copyBusy = false;
            }
        });

        pageScope.listen(editOrg, 'change', () => {
            editState.command = null;
            changePlanZone(editForm);
            void editOrgChanged().catch(error => notify(error.message, true));
        });
        pageScope.listen(editForm, 'input', () => { editState.command = null; });
        pageScope.listen(editForm, 'change', () => { editState.command = null; });
        pageScope.listen(editCancel, 'click', () => {
            editor.hidden = true;
            editor.removeAttribute('data-wp-from-copy');
            editState.id = null;
            editState.command = null;
            notify('');
        });
        pageScope.listen(editForm, 'submit', async (event) => {
            event.preventDefault();
            if (editState.busy || editState.id === null || editMembers.disabled) return;
            editState.busy = true;
            editSave.disabled = true;
            editForm.setAttribute('aria-busy', 'true');
            notify('Сохраняем документ и состав бригады…');
            try {
                if (!editState.command) editState.command = randomCommand();
                const values = new FormData(editForm);
                const payload = {
                    version: editState.version,
                    command_id: editState.command,
                    organization_id: values.get('organization_id'),
                    department_id: values.get('department_id') || null,
                    facility_id: values.get('facility_id'),
                    work_description: values.get('work_description'),
                    ...crewPayload(values),
                    draft_plan: window.WorkPermitPlan.collect(editForm, planCard(editForm)),
                };
                const result = await request('/' + editState.id + '/edit', payload);
                editState.version = Number(result.document.version);
                editState.command = null;
                editor.hidden = true;
                editState.id = null;
                notify('Изменения сохранены, версия ' + result.document.version + '.');
                await load(true);
            } catch (error) {
                notify(error instanceof Error ? error.message : 'Не удалось сохранить документ', true);
            } finally {
                editState.busy = false;
                editSave.disabled = false;
                editForm.removeAttribute('aria-busy');
            }
        });

        pageScope.listen(root, 'wp:lifecycle-recorded', () => void load(true));
        void load(true);
    });
});
