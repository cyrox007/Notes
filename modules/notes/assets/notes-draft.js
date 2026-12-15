window.wspace.page.register('modules/notes/assets/notes-draft.js', (pageScope) => {
(function bootstrapNoteDraft() {
    pageScope.onInit( () => {
        const form = document.querySelector('form.note__edit');
        if (!(form instanceof HTMLFormElement)) return;

        const title = form.querySelector('input[name="notename"]');
        const content = form.querySelector('textarea[name="content"]');
        if (!(title instanceof HTMLInputElement) || !(content instanceof HTMLTextAreaElement)) return;

        // Черновик остаётся в открытом редакторе, а не в постоянном хранилище браузера.
        let initial = { title: title.value, content: content.value };
        let dirty = false;
        let awaitingSave = false;
        let unconfirmedSave = false;
        let local = false, localPending = false, locked = false, localState = 'pending';

        const status = document.createElement('div');
        status.className = 'note-draft-status';
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');
        const submit = form.querySelector('.note__submit');
        const saveRow = form.querySelector('.note-editor-013__save-row');
        if (saveRow && submit) {
            submit.insertAdjacentElement('afterend', status);
        } else {
            (submit || form).appendChild(status);
        }

        let statusMessage = '';

        function renderStatus() {
            const message = (navigator.onLine === false ? 'Нет подключения. ' : '') + statusMessage;
            if (status.textContent !== message) status.textContent = message;
        }

        function setStatus(message, isDirty) {
            statusMessage = message;
            renderStatus();
            status.classList.toggle('is-dirty', Boolean(isDirty));
        }

        function updateDirty() {
            dirty = title.value !== initial.title || content.value !== initial.content;
            if (locked) {
                setStatus('Локальная копия заблокирована. Откройте автономное хранилище или обновите страницу.', false);
            } else if (awaitingSave) {
                setStatus('Сохраняем…', dirty || unconfirmedSave);
            } else if (unconfirmedSave) {
                setStatus('Не удалось подтвердить сохранение. Черновик только в открытом редакторе', true);
            } else if (local) {
                const labels = { pending:'Сохранено локально. Ожидает отправки', sending:'Результат отправки не подтверждён',
                    conflict:'Конфликт. Откройте автономное хранилище', invalid_command:'Правка отклонена. Откройте автономное хранилище',
                    changed:'Серверная версия отличается. Откройте автономную копию заново', missing:'Локальная копия удалена',
                    saved:'Локальная копия актуальна' };
                setStatus(dirty ? 'Есть несохранённые изменения' : labels[localState] || 'Локальная копия актуальна', dirty);
            } else {
                setStatus(dirty ? 'Есть несохранённые изменения (только в открытом редакторе)' : 'Все изменения сохранены на сервере', dirty);
            }
        }

        function savedStateFromEvent(event) {
            const detail = event instanceof CustomEvent && event.detail && typeof event.detail === 'object'
                ? event.detail
                : {};
            const saved = detail.saved && typeof detail.saved === 'object' ? detail.saved : {};
            return {
                title: typeof saved.title === 'string' ? saved.title : title.value,
                content: typeof saved.content === 'string' ? saved.content : content.value,
            };
        }

        function markServerSaved(event) {
            initial = savedStateFromEvent(event);
            local = localPending = false;
            awaitingSave = unconfirmedSave = false;
            updateDirty();
        }

        function markServerSaveFailed() {
            awaitingSave = false;
            // После обрыва сервер мог сохранить отправленное. Совпадение с прежним
            // текстом не подтверждает, что эта версия осталась на сервере.
            unconfirmedSave = true;
            updateDirty();
        }

        title.addEventListener('input', updateDirty);
        content.addEventListener('input', updateDirty);
        form.addEventListener('submit', () => {
            awaitingSave = true;
            updateDirty();
        });
        form.addEventListener('notes:server-saved', markServerSaved);
        form.addEventListener('notes:local-saved', event => {
            initial = savedStateFromEvent(event);
            local = true; localPending = Boolean(event.detail?.pending);
            localState = localPending ? 'pending' : 'saved';
            awaitingSave = unconfirmedSave = false; updateDirty();
        });
        form.addEventListener('notes:local-saving', () => { awaitingSave = true; updateDirty(); });
        form.addEventListener('notes:local-state', event => { localState = event.detail?.state || 'pending'; updateDirty(); });
        form.addEventListener('notes:local-locked', () => {
            locked = true; initial = {title:'',content:''};
            awaitingSave = unconfirmedSave = false; updateDirty();
        });
        form.addEventListener('notes:server-save-failed', markServerSaveFailed);
        // Изменение сети меняет подпись, но не отправляет черновик и не скрывает ошибку.
        pageScope.listen(window, 'offline', renderStatus);
        pageScope.listen(window, 'online', renderStatus);
        pageScope.listen(window, 'beforeunload', (event) => {
            if (!dirty && !awaitingSave && !unconfirmedSave) return;
            event.preventDefault();
            event.returnValue = '';
        });

        setStatus('Все изменения сохранены на сервере', false);
        // Серверное состояние — единственный источник при повторном открытии.
    });
})();
});
