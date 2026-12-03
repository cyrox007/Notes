window.wspace.page.register('modules/files/assets/spaces.js', (pageScope) => {
(() => {
    'use strict';

    function boot() {
        const root = document.querySelector('.file-spaces-page');
        if (!root || root.dataset.actionsReady === '1') return;
        root.dataset.actionsReady = '1';

        const motions = new Map();
        const moveDialog = (dialog, closing = false) => {
            if (!dialog || (closing && !dialog.open)) return;
            motions.get(dialog)?.cancel();
            if (!closing && !dialog.open) dialog.showModal();
            const finish = () => { if (closing) dialog.close(); motions.delete(dialog); };
            if (matchMedia('(prefers-reduced-motion: reduce)').matches) { finish(); return; }
            const frames = [{opacity:0, transform:'translateY(14px) scale(.98)'}, {opacity:1, transform:'translateY(0) scale(1)'}];
            const animation = dialog.animate(closing ? [...frames].reverse() : frames, {duration:220, easing:'cubic-bezier(.22,1,.36,1)', fill:'both'});
            motions.set(dialog, animation);
            animation.onfinish = () => { finish(); animation.cancel(); };
        };
        root.querySelectorAll('.filespace-properties').forEach(dialog => {
            pageScope.listen(dialog, 'cancel', event => { event.preventDefault(); moveDialog(dialog, true); });
        });
        pageScope.onDispose(() => { motions.forEach((animation, dialog) => { animation.cancel(); dialog.close(); }); motions.clear(); });
        pageScope.listen(root, 'click', event => {
            const trigger = event.target.closest('[data-filespace-properties]');
            if (trigger) moveDialog(document.getElementById(trigger.dataset.filespaceProperties));
            const close = event.target.closest('[data-filespace-close]');
            if (close) moveDialog(close.closest('dialog'), true);
        });

        const newCommandId = () => 'files:web:' + (
            globalThis.crypto?.randomUUID?.()
            || Date.now().toString(36) + Math.random().toString(36).slice(2)
        );

        function syncSubject(form) {
            const type = form.querySelector('[data-filespace-subject-type]')?.value || 'everyone';
            const select = form.querySelector('[data-filespace-subject-id]');
            if (!select) return;
            let first = null;
            [...select.options].forEach(option => {
                const available = option.dataset.for === type;
                option.disabled = !available;
                option.hidden = !available;
                if (available && first === null) first = option;
            });
            if (first) select.value = first.value;
        }

        root.querySelectorAll('[data-filespace-subject-type]').forEach(select => {
            syncSubject(select.form);
            select.addEventListener('change', () => syncSubject(select.form));
        });

        root.querySelectorAll('[data-filespace-bulk-type]').forEach(type => {
            const select = type.form?.querySelector('[data-filespace-bulk-ids]');
            if (!select) return;
            const sync = () => {
                [...select.options].forEach(option => {
                    const visible = option.dataset.for === type.value;
                    option.disabled = !visible;
                    option.hidden = !visible;
                    if (!visible) option.selected = false;
                });
            };
            type.addEventListener('change', sync);
            sync();
        });

        root.querySelectorAll('[data-filespace-destination]').forEach(select => {
            const apply = () => {
                const versionInput = select.form?.querySelector('[name="expected_destination_version"]');
                if (versionInput) versionInput.value = select.selectedOptions[0]?.dataset.version || '';
            };
            select.addEventListener('change', apply);
            apply();
        });

        root.addEventListener('submit', async event => {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !form.matches('[data-filespace-action]')) return;
            event.preventDefault();
            if (form.dataset.filespaceConfirm && !window.confirm(form.dataset.filespaceConfirm)) return;
            if (form.dataset.submitting === '1') return;
            form.dataset.submitting = '1';
            const button = form.querySelector('[type="submit"]');
            if (button) button.disabled = true;

            const progress = form.querySelector('[data-filespace-upload-progress]');
            try {
                const body = new FormData(form);
                let uploadResult;
                if (progress) {
                    const upload = window.wspace.fileUpload;
                    progress.hidden = false;
                    uploadResult = await upload.send(pageScope, form.action, body,
                        (stage, percent) => upload.render(progress, stage, percent));
                } else {
                    const response = await pageScope.fetch(form.action, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body,
                    });
                    uploadResult = { status: response.status, ok: response.ok, result: await response.json().catch(() => ({})) };
                }
                const { status, ok, result } = uploadResult;
                if (!ok || result.success !== true) {
                    if (status === 409 && result.error === 'version_conflict') {
                        pageScope.refresh();
                    }
                    throw new Error(result.message || ('Ошибка HTTP ' + status));
                }
                if (status === 202 && result.job_id) {
                    const path = form.action.replace(/\/bulk\/?$/, '/bulk-jobs/') + encodeURIComponent(result.job_id);
                    const deadline = Date.now() + 90000;
                    let done = false;
                    while (form.isConnected && Date.now() < deadline) {
                        const poll = await pageScope.fetch(path, { headers: { Accept: 'application/json' } });
                        const job = await poll.json();
                        if (!poll.ok || job.state === 'failed') throw new Error('Не удалось применить правила');
                        if (job.state === 'ready') {
                            if (job.result?.error === 'version_conflict') pageScope.refresh();
                            if (job.result?.success !== true) throw new Error('Правила не сохранены. Обновите страницу.');
                            done = true;
                            break;
                        }
                        await new Promise(resolve => setTimeout(resolve, 2000));
                    }
                    if (!form.isConnected) return;
                    if (!done) throw new Error('Изменение прав ещё в очереди');
                }
                form.querySelector('[name="command_id"]').value = newCommandId();
                if (progress) progress.querySelector('[data-upload-status]').textContent = 'Файл сохранён';
                await pageScope.refresh();
            } catch (error) {
                if (error?.name === 'AbortError') return;
                const message = error?.message || 'Не удалось сохранить изменения';
                if (window.wspace?.feedback?.toast) window.wspace.feedback.toast(message, 'error');
                else window.alert(message);
            } finally {
                if (progress) progress.hidden = true;
                delete form.dataset.submitting;
                if (button) button.disabled = false;
            }
        }, true);
    }

    if (document.readyState === 'loading') pageScope.onInit(boot);
    else boot();
})();
});
