window.wspace.page.register('modules/admin/assets/notification-settings.js', (pageScope) => {
    pageScope.onInit(() => {
        const page = document.querySelector('[data-notification-administration]');
        if (!page) return;
        const feedback = page.querySelector('[data-notification-feedback]');
        page.querySelectorAll('[data-notification-ajax-form]').forEach((form) => {
            pageScope.listen(form, 'submit', async (event) => {
                event.preventDefault();
                const button = form.querySelector('[type="submit"]');
                if (!button || button.disabled) return;
                const wasFocused = document.activeElement === button;
                button.disabled = true;
                form.setAttribute('aria-busy', 'true');
                feedback.hidden = false;
                feedback.textContent = 'Отправка запроса…';
                feedback.dataset.state = 'loading';
                try {
                    const data = new FormData(form);
                    const response = await pageScope.fetch(form.action, {
                        method: 'POST',
                        body: data,
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                    });
                    const result = await response.json();
                    if (result?.status === 'error') {
                        feedback.dataset.state = 'error';
                        feedback.textContent = typeof result.message === 'string' && result.message
                            ? result.message : 'Операцию отклонил сервер.';
                        return;
                    }
                    if (!response.ok || result?.status !== 'ok') {
                        throw new Error('Unconfirmed operation');
                    }
                    feedback.textContent = result.message || 'Операция выполнена.';
                    if (result.job_id) {
                        feedback.textContent += ' Номер задания: ' + result.job_id
                            + '; состояние: ' + result.state
                            + '; код: ' + (result.last_result_code || 'пока нет') + '.';
                        if (typeof result.guidance === 'string' && result.guidance !== '') {
                            feedback.textContent += ' ' + result.guidance;
                        }
                    }
                    // HTTP 200 подтверждает запись пробного события, но не
                    // означает успешную передачу письма внешнему серверу.
                    let indication = 'success';
                    if (result.job_id && result.state === 'failed') {
                        indication = 'error';
                    } else if (result.job_id && result.state !== 'sent') {
                        indication = 'warning';
                    }
                    feedback.dataset.state = indication;
                    const password = form.querySelector('[name="current_password"]');
                    if (password) password.value = '';
                } catch {
                    // Без ответа неизвестно, успел ли сервер выполнить POST.
                    feedback.dataset.state = 'error';
                    feedback.textContent = 'Не удалось получить подтверждение. Запрос мог выполниться. Перед повтором проверьте результат операции.';
                } finally {
                    button.disabled = false;
                    form.removeAttribute('aria-busy');
                    if (wasFocused && button.isConnected && document.activeElement === document.body) {
                        button.focus({ preventScroll: true });
                    }
                }
            });
        });
    });
});
