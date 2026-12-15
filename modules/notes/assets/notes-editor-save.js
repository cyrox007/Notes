window.wspace.page.register('modules/notes/assets/notes-editor-save.js', (pageScope) => {
(() => {
    function boot() {
        const root = document.querySelector('[data-note-editor-013]');
        if (!(root instanceof HTMLElement)) return;

        const form = root.querySelector('form.note__edit');
        if (!(form instanceof HTMLFormElement)) return;

        const nameInput = form.querySelector('input[name="notename"]');
        const contentInput = form.querySelector('textarea[name="content"]');
        if (!(nameInput instanceof HTMLInputElement) || !(contentInput instanceof HTMLTextAreaElement)) return;

        const revision = form.querySelector('input[name="revision"]');
        const conflict = form.querySelector('[data-note-conflict]');
        const serverTitle = conflict?.querySelector('[data-note-server-title]');
        const serverContent = conflict?.querySelector('[data-note-server-content]');
        const keepDraft = conflict?.querySelector('[data-note-keep-draft]');
        const keepServer = conflict?.querySelector('[data-note-keep-server]');
        if (!revision || !conflict || !serverTitle || !serverContent || !keepDraft || !keepServer) return;

        const feedback = window.wspace?.feedback;
        const submit = form.querySelector('button[type="submit"]');
        let saving = false;
        let current = null;
        let localSaved = false;
        let baseline = { notename: nameInput.value, content: contentInput.value };
        const localButton = form.querySelector('[data-offline-save]');

        async function parseJson(response) {
            const data = await response.json().catch(() => ({}));
            if (response.status === 409 && data.code === 'version_conflict' && validSnapshot(data.current)) return data;
            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Не удалось сохранить заметку');
            }
            return data;
        }

        function setBusy(value) {
            saving = value;
            form.toggleAttribute('aria-busy', value);
            if (submit instanceof HTMLButtonElement) submit.disabled = value || current !== null;
            keepDraft.disabled = value;
            keepServer.disabled = value;
            if (localButton) localButton.disabled = value || current !== null || form.hasAttribute('data-offline-locked');
            if (form.hasAttribute('data-offline-locked') && submit) submit.disabled = true;
        }

        function applyServerState(note, submitted) {
            if (!note || typeof note !== 'object') return;

            const name = typeof note.notename === 'string' ? note.notename : submitted.title;
            const updatedAt = typeof note.updated_note === 'string' ? note.updated_note : '';
            const heading = root.querySelector('.note-editor-013__title-group h1');
            const meta = root.querySelectorAll('.note-editor-013__meta span');

            if (nameInput.value === submitted.title) nameInput.value = name;
            if (name && heading) heading.textContent = name;
            if (updatedAt && meta.length >= 3) meta[2].textContent = `Изменено: ${updatedAt}`;
        }

        function submittedState() {
            return {
                title: nameInput.value,
                content: contentInput.value,
            };
        }

        function validRevision(value) {
            return typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
        }

        function validSnapshot(note) {
            return note && validRevision(note.revision)
                && typeof note.notename === 'string' && typeof note.content === 'string';
        }

        function hideConflict() {
            current = null;
            conflict.hidden = true;
            serverTitle.textContent = '';
            serverContent.value = '';
            form.querySelector(':scope > .wspace-inline-feedback')?.remove();
            setBusy(false);
        }

        keepDraft.addEventListener('click', () => {
            if (saving || current === null) return;
            revision.value = current.revision;
            hideConflict();
            submit?.focus();
            form.requestSubmit();
        });

        keepServer.addEventListener('click', () => {
            if (saving || current === null) return;
            const selected = current;
            const saved = { title: selected.notename, content: selected.content };
            revision.value = selected.revision;
            nameInput.value = saved.title;
            contentInput.value = saved.content;
            applyServerState(selected, saved);
            hideConflict();
            baseline = { notename: saved.title, content: saved.content };
            form.dispatchEvent(new CustomEvent('notes:server-saved', { detail: { note: selected, saved } }));
            feedback?.toast?.('В редакторе открыта версия с сервера', 'info');
            nameInput.focus();
        });

        async function saveNote(local = false) {
            if (saving || current !== null || form.hasAttribute('data-offline-locked')) return;
            if (localSaved && !local) {
                feedback?.toast?.('Эта правка ведётся локально. Используйте локальное сохранение или синхронизацию.', 'info');
                return;
            }

            const submitted = submittedState();
            const formData = new FormData(form);
            setBusy(true);
            if (local) form.dispatchEvent(new CustomEvent('notes:local-saving'));

            try {
                if (local) {
                    const ui = window.wspace?.offlineUI;
                    if (!ui) throw new Error('Автономное хранилище недоступно');
                    const next = { notename: submitted.title, content: submitted.content };
                    const result = await ui.saveEditor('notes', root.dataset.offlineUid, revision.value, baseline, next);
                    if (pageScope.disposed || form.hasAttribute('data-offline-locked')) return;
                    localSaved = true;
                    baseline = { notename: result.snapshot.notename, content: result.snapshot.content };
                    if (nameInput.value === submitted.title) nameInput.value = baseline.notename;
                    if (contentInput.value === submitted.content) contentInput.value = baseline.content;
                    form.dispatchEvent(new CustomEvent('notes:local-saved', { detail: { saved: {title:baseline.notename,content:baseline.content}, pending: result.pending } }));
                    feedback?.toast?.(result.pending ? 'Сохранено локально. Ожидает отправки.' : 'Локальная копия актуальна.', 'info');
                    return;
                }
                const response = await pageScope.fetch(form.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: formData,
                });
                const result = await parseJson(response);
                const serverSnapshot = result.code === 'version_conflict' ? result.current : null;
                // После потери ответа сервер может уже хранить именно отправленный текст.
                const alreadySaved = serverSnapshot !== null
                    && serverSnapshot.notename === submitted.title
                    && serverSnapshot.content === submitted.content;
                if (serverSnapshot !== null && !alreadySaved) {
                    current = serverSnapshot;
                    serverTitle.textContent = current.notename;
                    serverContent.value = current.content;
                    conflict.hidden = false;
                    form.dispatchEvent(new CustomEvent('notes:server-save-failed', { detail: { message: result.error } }));
                    feedback?.inline?.(form, result.error, 'error');
                    conflict.querySelector('h2')?.focus();
                    return;
                }
                const note = alreadySaved ? serverSnapshot : result.note;
                if (!validRevision(note?.revision)) {
                    throw new Error('Сервер не подтвердил версию заметки. Ваша правка осталась в редакторе.');
                }
                revision.value = note.revision;
                form.querySelector(':scope > .wspace-inline-feedback')?.remove();
                const saved = {
                    title: typeof note.notename === 'string' ? note.notename : submitted.title,
                    content: submitted.content,
                };
                const hasNewerChanges = nameInput.value !== submitted.title || contentInput.value !== submitted.content;

                applyServerState(note, submitted);
                baseline = { notename: saved.title, content: saved.content };
                form.dispatchEvent(new CustomEvent('notes:server-saved', {
                    detail: { note, saved },
                }));
                feedback?.toast?.(
                    hasNewerChanges
                        ? 'Отправленная версия сохранена. Новые изменения ещё не сохранены.'
                        : (alreadySaved ? 'Эта версия уже сохранена на сервере' : 'Заметка сохранена'),
                    'success'
                );
            } catch (error) {
                const message = error instanceof TypeError
                    ? 'Не удалось связаться с сервером. Ваша правка осталась в редакторе.'
                    : (error instanceof Error ? error.message : 'Не удалось сохранить заметку');
                form.dispatchEvent(new CustomEvent('notes:server-save-failed', {
                    detail: { message },
                }));
                feedback?.inline?.(form, message, 'error');
                feedback?.toast?.(message, 'error');
            } finally {
                setBusy(false);
                if (localSaved) void refreshLocalState();
            }
        }

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            if (saving) return;
            // Потеря сети сама по себе не включает автономное редактирование.
            void saveNote(localSaved);
        });
        localButton?.addEventListener('click', () => { void saveNote(true); });
        let stateCheck = 0;
        async function refreshLocalState() {
            if (!localSaved || saving || form.hasAttribute('data-offline-locked')) return;
            const check = ++stateCheck;
            try {
                const result = await window.wspace.offlineUI.editorState('notes',root.dataset.offlineUid,baseline);
                if (pageScope.disposed || check !== stateCheck || !localSaved || saving || form.hasAttribute('data-offline-locked')) return;
                if (result.state === 'saved') {
                    revision.value = result.version;
                    applyServerState({notename:baseline.notename},{title:baseline.notename});
                    localSaved = false;
                    form.dispatchEvent(new CustomEvent('notes:server-saved',{detail:{saved:{title:baseline.notename,content:baseline.content}}}));
                } else form.dispatchEvent(new CustomEvent('notes:local-state',{detail:{state:result.state}}));
            } catch (_) { /* Событие блокировки очистит локальную форму. */ }
        }
        pageScope.listen(window, 'notes:offline-vault', event => {
            if (!localSaved) return;
            if (!['locked','cleared','access_revoked','cleanup_required'].includes(event.detail?.state)) {
                if (['changed','sync_finished'].includes(event.detail?.state)) void refreshLocalState();
                return;
            }
            ++stateCheck;
            if (nameInput.value !== baseline.notename || contentInput.value !== baseline.content)
                feedback?.toast?.('Хранилище заблокировано. Последние несохранённые изменения открытого редактора отброшены.', 'error');
            form.setAttribute('data-offline-locked', '');
            nameInput.value = contentInput.value = '';
            baseline = { notename: '', content: '' };
            nameInput.disabled = contentInput.disabled = true;
            form.dispatchEvent(new CustomEvent('notes:local-locked'));
            setBusy(false);
        });
        pageScope.listen(window,'focus',()=>void refreshLocalState());
    }

    if (document.readyState === 'loading') pageScope.onInit( boot);
    else boot();
})();
});
