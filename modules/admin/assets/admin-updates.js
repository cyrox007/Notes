window.wspace.page.register('modules/admin/assets/admin-updates.js', (pageScope) => {
(() => {
    'use strict';

    function progressElements(form) {
        const page = form.closest('.admin-page');
        const progress = page?.querySelector('[data-update-progress]') || null;

        return {
            progress,
            title: progress?.querySelector('[data-update-progress-title]') || null,
            message: progress?.querySelector('[data-update-progress-message]') || null,
            bar: progress?.querySelector('[data-update-progress-bar]') || null,
            review: progress?.querySelector('[data-update-review]') || null,
        };
    }

    function showInstallProgress(form) {
        const elements = progressElements(form);
        if (!elements.progress) {
            return elements;
        }

        elements.progress.hidden = false;
        elements.progress.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

        form.querySelectorAll('button, input[type="submit"]').forEach((control) => {
            control.disabled = true;
            control.setAttribute('aria-disabled', 'true');
        });

        const button = form.querySelector('button[type="submit"], input[type="submit"]');
        if (button instanceof HTMLButtonElement) {
            button.dataset.originalLabel = button.textContent || '';
            button.textContent = 'Установка выполняется…';
        }

        return elements;
    }

    function updateProgress(elements, result) {
        // Завершённый откат не является успешной установкой.
        if (result?.status === 'recovered') return;
        const progress = Math.max(0, Math.min(100, Number(result?.progress || 0)));
        const message = String(result?.message || 'Выполняется безопасное обновление…');

        if (elements.bar instanceof HTMLProgressElement) {
            elements.bar.value = progress;
        }
        if (elements.message) {
            elements.message.textContent = message;
        }
        if (elements.title) {
            elements.title.textContent = result?.status === 'committed'
                ? 'Установка завершена'
                : `Установка выполняется — ${progress}%`;
        }
    }

    function failProgress(elements, message) {
        if (elements.title) {
            elements.title.textContent = 'Обновление требует повторной проверки';
        }
        if (elements.message) {
            elements.message.textContent = message;
        }
    }

    function showUnconfirmedProgress(form, elements, detail) {
        const button = form.querySelector('button[type="submit"], input[type="submit"]');
        if (button instanceof HTMLButtonElement) button.textContent = 'Требуется повторная проверка';
        if (elements.title) elements.title.textContent = 'Результат установки не подтверждён';
        if (elements.message) {
            elements.message.textContent = 'Не запускайте установку повторно. Проверьте локальное состояние установки.'
                + (detail ? ` Подробности: ${detail}` : '');
        }
        if (elements.review) elements.review.hidden = false;
    }

    async function runWebUpdate(form) {
        if (form.dataset.updateRunning === 'true') return;
        form.dataset.updateRunning = 'true';
        const confirmMessage = String(form.dataset.updateWebConfirm || '');
        if (confirmMessage && !window.confirm(confirmMessage)) {
            delete form.dataset.updateRunning;
            return;
        }

        const elements = showInstallProgress(form);
        const runner = window.wspace?.updateWebRunner;
        if (!runner || typeof runner.run !== 'function') {
            showUnconfirmedProgress(form, elements, 'Не загружен безопасный web-updater.');
            return;
        }

        try {
            const result = await runner.run(form, (state) => updateProgress(elements, state));

            if (String(result.status || '') === 'committed') {
                updateProgress(elements, Object.assign({}, result, {
                    progress: 100,
                    message: 'Обновление установлено. Перезагружаем интерфейс…',
                }));
                pageScope.setTimeout(() => pageScope.refresh(), 700);
                return;
            }

            if (String(result.status || '') === 'recovered') {
                const diagnosticCode = String(result.diagnostic_code || '').trim();
                const recoveredMessage = String(
                    result.message
                        || 'Обновление не установлено. Предыдущая версия автоматически восстановлена.'
                );
                failProgress(
                    elements,
                    diagnosticCode
                        ? `${recoveredMessage} Код диагностики: ${diagnosticCode}.`
                        : recoveredMessage
                );
                pageScope.setTimeout(() => pageScope.refresh(), 1400);
                return;
            }

            throw new Error('Updater завершился в неизвестном состоянии.');
        } catch (error) {
            const detail = error instanceof Error && !(error instanceof TypeError) && error.name !== 'AbortError'
                ? error.message : '';
            showUnconfirmedProgress(form, elements, detail);
        }
    }

    function boot() {
        pageScope.listen(document, 'submit', (event) => {
            const form = event.target instanceof HTMLFormElement
                ? event.target.closest('[data-update-install-form]')
                : null;
            if (!form) {
                return;
            }

            if (form.dataset.updateWebMode === 'true') {
                event.preventDefault();
                void runWebUpdate(form);
                return;
            }

            queueMicrotask(() => {
                if (event.defaultPrevented) {
                    return;
                }
                document.dispatchEvent(new CustomEvent('wspace:update-install-start'));
                showInstallProgress(form);
            });
        });
    }

    if (document.readyState === 'loading') {
        pageScope.onInit( boot, { once: true });
    } else {
        boot();
    }
})();
});
