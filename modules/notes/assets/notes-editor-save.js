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
            form.dispatchEvent(new CustomEvent('notes:server-saved', { detail: { note: selected, saved } }));
            feedback?.toast?.('В редакторе открыта версия с сервера', 'info');
            nameInput.focus();
        });

        async function saveNote() {
            if (saving || current !== null) return;

            const submitted = submittedState();
            const formData = new FormData(form);
            setBusy(true);

            try {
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
            }
        }

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            if (saving) return;
            void saveNote();
        });
    }

    if (document.readyState === 'loading') pageScope.onInit( boot);
    else boot();
})();
});
