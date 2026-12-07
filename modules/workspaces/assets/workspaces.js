window.wspace.page.register('modules/workspaces/assets/workspaces.js', (scope) => {
    'use strict';
    const root = document.querySelector('[data-workspaces]');
    if (!root) return;

    const create = root.querySelector('[data-workspace-create]');
    const open = root.querySelector('[data-workspace-open]');
    const member = root.querySelector('[data-workspace-member]');
    const ownership = root.querySelector('[data-workspace-ownership]');
    const archive = root.querySelector('[data-workspace-archive]');
    const leave = root.querySelector('[data-workspace-leave]');
    const detail = root.querySelector('[data-workspace-detail]');
    const linksPanel = root.querySelector('[data-workspace-links]');
    const linkItems = root.querySelector('[data-workspace-link-items]');
    const linkStatus = root.querySelector('[data-workspace-links-status]');
    const linkForm = root.querySelector('[data-workspace-link-form]');
    const linksPrev = root.querySelector('[data-workspace-links-prev]');
    const linksNext = root.querySelector('[data-workspace-links-next]');
    const linkLabels = Object.fromEntries(Array.from(linkForm.elements.type.options, (option) => [option.value, option.textContent]));
    const targetUid = /^[A-Za-z0-9._-]{1,64}$/;
    const inviteCreate = root.querySelector('[data-invitation-create]');
    const inviteOpen = root.querySelector('[data-invitation-open]');
    const inviteDetail = root.querySelector('[data-invitation-detail]');
    const inviteResponse = root.querySelector('[data-invitation-response]');
    const inviteHandoff = root.querySelector('[data-invitation-handoff]');
    const inviteActions = Array.from(inviteResponse.querySelectorAll('button[name="action"]'));
    const inviteStates = {pending: 'Ожидает принятия', accepted: 'Принято', revoked: 'Отозвано', expired: 'Срок истёк'};
    const feedback = root.querySelector('[data-workspace-feedback]');
    const csrf = root.querySelector('[name="csrf_token"]').value;
    const fieldsets = Array.from(root.querySelectorAll('fieldset'));
    const roles = {owner: 'Владелец', manager: 'Руководитель', member: 'Участник', viewer: 'Наблюдатель'};
    let current = null;
    let openedInvite = null;
    let pending = null;
    let linksPage = 1;
    let linksVersion = null;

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
        const response = await scope.fetch(url, {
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
            error.code = data?.error;
            throw error;
        }
        return data;
    }

    async function show(uid) {
        const previousUid = current?.uid;
        current = null;
        detail.hidden = true;
        resetResourceLinks();
        linksPanel.hidden = true;
        const result = await request(root.dataset.showUrl.replace('WORKSPACE_UID', uid));
        if (previousUid !== result.uid) {
            inviteCreate.reset();
            ownership.reset();
            archive.reset();
            leave.reset();
            linkForm.reset();
        }
        current = result;
        const deleted = current.state === 'deleted';
        root.querySelector('[data-workspace-name]').textContent = deleted ? 'Удалённое пространство' : current.name;
        root.querySelector('[data-workspace-uid]').textContent = current.uid;
        root.querySelector('[data-workspace-version]').textContent = current.version;
        root.querySelector('[data-workspace-role]').textContent = roles[current.role] || 'Нет данных';
        open.elements.uid.value = current.uid;
        const archived = current.state === 'archived';
        root.querySelector('[data-workspace-state]').textContent = deleted ? 'Удалено' : archived ? 'В архиве' : 'Активно';
        const owner = current.role === 'owner';
        ownership.hidden = !owner || deleted;
        archive.hidden = !owner;
        leave.hidden = !archived || owner;
        const archiveLabel = deleted ? 'Восстановить пространство' : archived ? 'Вернуть из архива' : 'Архивировать пространство';
        root.querySelector('[data-archive-title]').textContent = deleted ? archiveLabel : 'Состояние пространства';
        root.querySelector('[data-archive-submit]').textContent = archiveLabel;
        root.querySelector('[data-soft-delete-submit]').hidden = deleted;
        root.querySelector('[data-archive-hint]').textContent = deleted
            ? 'Пространство вернётся в прежнее состояние. Отозванный доступ и приглашения не восстановятся.'
            : archived
                ? 'Возврат из архива разрешит изменения. Мягкое удаление скроет пространство от участников, не удаляя исходные материалы.'
                : 'Архив сохранит чтение для участников. Мягкое удаление скроет пространство от них. Оба действия отзывают приглашения.';
        const memberHint = root.querySelector('[data-archived-member-hint]');
        memberHint.hidden = !archived && !deleted;
        memberHint.textContent = deleted ? 'В удалённом пространстве можно только отозвать доступ.'
            : 'В архиве можно понизить существующую роль или отозвать доступ.';
        member.hidden = !['owner', 'manager'].includes(current.role);
        const roleOptions = member.elements.role.options;
        for (const option of roleOptions) {
            option.disabled = option.value === 'manager' ? archived || deleted || !owner
                : deleted && ['member', 'viewer'].includes(option.value);
        }
        if (roleOptions[roleOptions.selectedIndex]?.disabled) member.elements.role.value = '';
        inviteCreate.hidden = member.hidden || archived || deleted;
        if (deleted) {
            inviteDetail.hidden = true;
            openedInvite = null;
        }
        inviteCreate.elements.role.querySelector('option[value="manager"]').disabled = current.role !== 'owner';
        detail.hidden = false;
        if (!deleted) {
            linksPanel.hidden = false;
            await loadResourceLinks(uid, 1);
        }
    }

    async function run(operation) {
        if (root.getAttribute('aria-busy') === 'true') return;
        const active = document.activeElement;
        const restoreFocus = active instanceof HTMLElement && fieldsets.includes(active.closest('fieldset'));
        root.setAttribute('aria-busy', 'true');
        fieldsets.forEach((fieldset) => { fieldset.disabled = true; });
        feedback.textContent = 'Загрузка…';
        try {
            feedback.textContent = await operation();
        } catch (error) {
            if (error.name !== 'AbortError') {
                feedback.textContent = error.status ? error.message : 'Нет связи с сервером. Повторите действие.';
            }
        } finally {
            fieldsets.forEach((fieldset) => { fieldset.disabled = false; });
            root.setAttribute('aria-busy', 'false');
            if (restoreFocus && root.isConnected && root.contains(active) && document.activeElement === document.body
                && !active.matches(':disabled') && !active.closest('[hidden]')) {
                active.focus({preventScroll: true});
            }
        }
    }

    function command(key, fields) {
        if (pending?.key !== key) {
            pending = {key, fields: {...fields(), command_id: randomId()}};
        }
        return pending.fields;
    }

    function resetResourceLinks(text = '') {
        linksVersion = null;
        linkItems.replaceChildren();
        linkStatus.textContent = text;
        linksPrev.hidden = true;
        linksNext.hidden = true;
        linkForm.hidden = true;
    }

    function safeResourceUrl(href) {
        if (typeof href !== 'string' || !href.startsWith('/') || href.startsWith('//')
            || /[\\\u0000-\u0020\u007f]/.test(href)) return null;
        const url = new URL(window.wspace.path(href), window.location.origin);
        return url.origin === window.location.origin && url.pathname.startsWith(window.wspace.path('/'))
            ? url.pathname + url.search + url.hash : null;
    }

    async function loadResourceLinks(uid, page) {
        resetResourceLinks('Загрузка связей…');
        const url = new URL(root.dataset.linksUrl.replace('WORKSPACE_UID', uid), window.location.origin);
        url.searchParams.set('page', String(page));
        try {
            const result = await request(url.pathname + url.search);
            if (current?.uid !== uid) return;
            linksPage = result.page;
            linksVersion = result.version;
            linkForm.hidden = !result.can_change;
            linksPrev.hidden = linksPage <= 1;
            linksNext.hidden = !result.has_more;
            linkStatus.textContent = result.items.length ? '' : 'На этой странице нет доступных связей.';
            for (const item of result.items) {
                const href = safeResourceUrl(item.href);
                if (!href || !linkLabels[item.type] || !targetUid.test(item.uid)) continue;
                const row = document.createElement('li');
                const link = document.createElement('a');
                link.href = href;
                if (item.type === 'file') link.setAttribute('download', '');
                link.textContent = linkLabels[item.type] + ': ' + item.title;
                row.append(link);
                if (result.can_change) {
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'ui-button ui-button--secondary';
                    remove.dataset.linkType = item.type;
                    remove.dataset.linkUid = item.uid;
                    remove.textContent = 'Снять связь';
                    remove.setAttribute('aria-label', 'Снять связь: ' + item.title);
                    row.append(' ', remove);
                }
                linkItems.append(row);
            }
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            if (current?.uid !== uid) return;
            if (error.status === 401 || error.status === 403 || error.status === 404) {
                current = null;
                detail.hidden = true;
            }
            resetResourceLinks('Не удалось показать связи. Откройте пространство снова.');
            throw error;
        }
    }

    function resourceUidFromInput(type, input) {
        const uidPattern = type === 'visual_board' ? /^[a-f0-9]{32}$/ : targetUid;
        if (uidPattern.test(input)) return input;
        if (!input.startsWith('/') && !/^https?:\/\//i.test(input)) return null;
        try {
            const url = new URL(input, window.location.origin);
            if (url.origin !== window.location.origin || url.username || url.password) return null;
            const path = url.pathname.replace(/\/$/, '');
            const notes = window.wspace.path('/notes/');
            let uid = null;
            if (type === 'note' && path.startsWith(notes)) {
                const match = /^([A-Za-z0-9._-]{1,64})\/edit$/.exec(path.slice(notes.length));
                uid = match?.[1];
            } else if (type === 'event' && path === window.wspace.path('/calendar')) {
                uid = url.searchParams.get('event');
            } else if (type === 'task' && path === window.wspace.path('/tasks')) {
                uid = url.searchParams.get('task');
            } else if (type === 'visual_board' && path === window.wspace.path('/boards')
                && url.searchParams.getAll('board').length === 1) {
                uid = url.searchParams.get('board');
            } else if (path === window.wspace.path('/tasks/boards')) {
                if (type === 'shared_task') uid = url.searchParams.get('task');
                if (type === 'task_board' && !url.searchParams.has('task')) uid = url.searchParams.get('board');
            }
            return typeof uid === 'string' && uidPattern.test(uid) ? uid : null;
        } catch { return null; }
    }

    function changeResourceLink(type, resourceUid, attach) {
        if (!current || linksVersion === null) return;
        const {uid} = current;
        const expectedVersion = linksVersion;
        run(async () => {
            const payload = command(JSON.stringify(['resource-link', uid, type, resourceUid, attach, expectedVersion]),
                () => ({type, resource_uid: resourceUid, attach, expected_version: expectedVersion}));
            try {
                await request(root.dataset.linkChangeUrl.replace('WORKSPACE_UID', uid), 'PATCH', payload);
            } catch (error) {
                if (![403, 404, 409].includes(error.status)) throw error;
                pending = null;
                await show(uid);
                return error.status === 409
                    ? 'Связи или права изменились. Проверьте обновлённые данные и подтвердите действие снова.'
                    : 'Ресурс не найден или недоступен. Проверьте тип, UID и права на исходный объект.';
            }
            pending = null;
            linkForm.reset();
            await show(uid);
            return attach ? 'Связь добавлена.' : 'Связь снята. Исходный ресурс не изменён.';
        });
    }

    scope.listen(linkForm, 'submit', (event) => {
        event.preventDefault();
        const type = linkForm.elements.type.value;
        const uid = resourceUidFromInput(type, linkForm.elements.target.value.trim());
        if (!uid) {
            feedback.textContent = 'Введите UID или внутреннюю ссылку, подходящую к выбранному типу ресурса.';
            return;
        }
        changeResourceLink(type, uid, event.submitter?.value !== 'detach');
    });
    scope.listen(linkItems, 'click', (event) => {
        const button = event.target.closest('button[data-link-uid]');
        if (button) changeResourceLink(button.dataset.linkType, button.dataset.linkUid, false);
    });
    scope.listen(linksPrev, 'click', () => {
        if (current && linksPage > 1) run(async () => { await loadResourceLinks(current.uid, linksPage - 1); return ''; });
    });
    scope.listen(linksNext, 'click', () => {
        if (current) run(async () => { await loadResourceLinks(current.uid, linksPage + 1); return ''; });
    });

    scope.listen(open, 'submit', (event) => {
        event.preventDefault();
        const uid = open.elements.uid.value;
        run(async () => {
            await show(uid);
            return 'Пространство открыто.';
        });
    });

    scope.listen(create, 'submit', (event) => {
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

    scope.listen(member, 'submit', (event) => {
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

    scope.listen(archive, 'submit', (event) => {
        event.preventDefault();
        if (current?.role !== 'owner' || !archive.elements.confirmed.checked) return;
        const {uid, version: expectedVersion, state} = current;
        const deleting = event.submitter?.hasAttribute('data-soft-delete-submit') === true;
        if (deleting && state === 'deleted') return;
        const action = deleting ? 'delete' : state === 'deleted' ? 'restoreDeleted' : state === 'archived' ? 'restoreArchive' : 'archive';
        const urls = {delete: root.dataset.softDeleteUrl, restoreDeleted: root.dataset.restoreDeletedUrl,
            restoreArchive: root.dataset.restoreArchiveUrl, archive: root.dataset.archiveUrl};
        const url = urls[action].replace('WORKSPACE_UID', uid);
        run(async () => {
            const payload = command(JSON.stringify([action, uid, state, expectedVersion]),
                () => ({expected_version: expectedVersion}));
            try {
                await request(url, 'POST', payload);
            } catch (error) {
                if (![403, 404, 409].includes(error.status)) throw error;
                pending = null;
                archive.reset();
                await show(uid);
                if (error.status !== 409) throw error;
                return 'Состояние изменилось. Проверьте его и подтвердите действие снова.';
            }

            pending = null;
            archive.reset();
            inviteDetail.hidden = true;
            openedInvite = null;
            const messages = {delete: 'Пространство удалено.', restoreDeleted: 'Пространство восстановлено.',
                restoreArchive: 'Пространство возвращено из архива.', archive: 'Пространство архивировано.'};
            const message = messages[action];
            try { await show(uid); }
            catch { return message + ' Не удалось обновить сведения пространства.'; }
            return message;
        });
    });

    scope.listen(leave, 'submit', (event) => {
        event.preventDefault();
        if (current?.state !== 'archived' || current.role === 'owner' || !leave.elements.confirmed.checked) return;
        const id = root.dataset.currentUserId;
        if (!/^[1-9][0-9]*$/.test(id)) return;
        const {uid, version: expectedVersion} = current;
        run(async () => {
            const payload = command(JSON.stringify(['leave', uid, id, expectedVersion]),
                () => ({role: null, expected_version: expectedVersion}));
            try {
                await request(root.dataset.memberUrl.replace('WORKSPACE_UID', uid).replace('MEMBER_ID', id), 'PATCH', payload);
            } catch (error) {
                if (error.status !== 409) throw error;
                pending = null;
                leave.reset();
                await show(uid);
                return 'Состав изменился. Проверьте данные и подтвердите действие снова.';
            }
            pending = null;
            current = null;
            detail.hidden = true;
            inviteDetail.hidden = true;
            openedInvite = null;
            leave.reset();
            return 'Вы вышли из пространства.';
        });
    });

    scope.listen(ownership, 'submit', (event) => {
        event.preventDefault();
        if (current?.role !== 'owner' || !ownership.elements.confirmed.checked) return;
        const {uid, version: expectedVersion} = current;
        const recipientId = Number(ownership.elements.recipient_id.value);
        if (!Number.isSafeInteger(recipientId) || recipientId < 1) return;
        run(async () => {
            const payload = command(JSON.stringify(['ownership', uid, recipientId, expectedVersion]),
                () => ({recipient_id: recipientId, expected_version: expectedVersion}));
            try {
                await request(root.dataset.ownershipUrl.replace('WORKSPACE_UID', uid), 'POST', payload);
            } catch (error) {
                if (![403, 404, 409].includes(error.status)) throw error;
                pending = null;
                ownership.elements.confirmed.checked = false;
                await show(uid);
                if (error.status !== 409) throw error;
                return 'Состав изменился. Проверьте нового владельца и подтвердите действие снова.';
            }

            // Не оставляем права владельца или прежний статус приглашения после ответа сервера.
            ownership.reset();
            inviteDetail.hidden = true;
            openedInvite = null;
            pending = null;
            try {
                await show(uid);
            } catch {
                return 'Владение передано. Не удалось обновить сведения пространства.';
            }
            return 'Владение передано.';
        });
    });

    function invitationUrl(template, workspace, uid) {
        return template.replace('WORKSPACE_UID', workspace).replace('INVITATION_UID', uid);
    }

    async function showInvitation(workspace, uid) {
        openedInvite = null;
        inviteDetail.hidden = true;
        const result = await request(invitationUrl(root.dataset.invitationShowUrl, workspace, uid));
        openedInvite = {workspace, ...result};
        inviteOpen.elements.code.value = workspace + '.' + uid;
        root.querySelector('[data-invitation-role]').textContent = roles[result.role] || 'Нет данных';
        root.querySelector('[data-invitation-state]').textContent = inviteStates[result.state] || 'Нет данных';

        const date = new Date(result.expires_at);
        const expiry = root.querySelector('[data-invitation-expiry]');
        expiry.dateTime = result.expires_at;
        expiry.textContent = Number.isNaN(date.getTime()) ? 'Нет данных' : date.toLocaleString('ru-RU');

        const pending = result.state === 'pending';
        for (const action of inviteActions) {
            action.hidden = !pending || result['can_' + action.value] !== true;
        }
        inviteResponse.hidden = inviteActions.every((action) => action.hidden);
        inviteHandoff.hidden = !pending || result.can_revoke !== true;
        root.querySelector('[data-invitation-code]').value = inviteOpen.elements.code.value;
        inviteDetail.hidden = false;
        return result;
    }

    scope.listen(inviteOpen, 'submit', (event) => {
        event.preventDefault();
        const code = inviteOpen.elements.code.value.trim();
        run(async () => {
            if (!/^[a-f0-9]{32}\.[a-f0-9]{32}$/.test(code)) return 'Проверьте код приглашения.';
            await showInvitation(...code.split('.'));
            return 'Приглашение открыто.';
        });
    });

    scope.listen(inviteCreate, 'submit', (event) => {
        event.preventDefault();
        if (!current) return;
        const workspace = current.uid;
        const expectedVersion = current.version;
        const recipientId = Number(inviteCreate.elements.recipient_id.value);
        const role = inviteCreate.elements.role.value;
        const ttl = Number(inviteCreate.elements.ttl.value);
        run(async () => {
            if (!Number.isInteger(recipientId) || recipientId < 1 || recipientId > 2147483647) {
                return 'Проверьте ID аккаунта адресата.';
            }
            const payload = command(JSON.stringify(['invite', workspace, recipientId, role, ttl, expectedVersion]),
                () => ({uid: randomId(), recipient_id: recipientId, role, expires_in_seconds: ttl, expected_version: expectedVersion}));
            try {
                await request(invitationUrl(root.dataset.invitationCreateUrl, workspace, ''), 'POST', payload);
            } catch (error) {
                if (error.code !== 'version_conflict') throw error;
                pending = null;
                await show(workspace);
                return 'Версия пространства обновлена. Проверьте приглашение и подтвердите снова.';
            }

            // При потере чтения предложения оставляем ту же команду и UID для повтора.
            await showInvitation(workspace, payload.uid);
            pending = null;
            inviteCreate.reset();
            try {
                await show(workspace);
            } catch {
                return 'Приглашение создано. Не удалось обновить сведения пространства.';
            }
            return 'Приглашение создано.';
        });
    });

    scope.listen(inviteResponse, 'submit', (event) => {
        event.preventDefault();
        const action = event.submitter?.value;
        const invite = openedInvite;
        if (!invite || !['accept', 'revoke'].includes(action) || invite['can_' + action] !== true) return;
        run(async () => {
            const template = action === 'accept' ? root.dataset.invitationAcceptUrl : root.dataset.invitationRevokeUrl;
            const key = JSON.stringify(['invite-response', action, invite.workspace, invite.uid, invite.version]);
            const payload = command(key, () => ({expected_version: invite.version}));
            try {
                await request(invitationUrl(template, invite.workspace, invite.uid), 'POST', payload);
            } catch (error) {
                if (error.status === 403 || error.status === 404) {
                    openedInvite = null;
                    inviteDetail.hidden = true;
                    pending = null;
                    throw error;
                }
                if (error.status !== 409) throw error;
                pending = null;
                const latest = await showInvitation(invite.workspace, invite.uid);
                return latest.state === 'pending'
                    ? 'Версия обновлена. Проверьте приглашение и подтвердите действие снова.'
                    : 'Приглашение больше не действует.';
            }

            pending = null;
            const message = action === 'accept' ? 'Приглашение принято.' : 'Приглашение отозвано.';
            try {
                await showInvitation(invite.workspace, invite.uid);
            } catch {
                // Не показываем устаревшие кнопки после успешного ответа команды.
                return message + ' Не удалось обновить сведения о приглашении.';
            }
            if (action === 'accept' || current?.uid === invite.workspace) {
                try {
                    await show(invite.workspace);
                } catch {
                    return message + ' Не удалось обновить сведения пространства.';
                }
            }
            return message;
        });
    });

    fieldsets.forEach((fieldset) => { fieldset.disabled = false; });
    const initialUid = root.dataset.workspaceInitial;
    if (/^[a-f0-9]{32}$/.test(initialUid || '')) {
        open.elements.uid.value = initialUid;
        open.requestSubmit();
    }
});
