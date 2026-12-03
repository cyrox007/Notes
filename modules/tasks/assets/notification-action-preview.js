(() => {
    'use strict';

    function start() {
        const root = document.querySelector('[data-notification-action-preview]');
        if (!root) return;

        const button = root.querySelector('[data-notification-action-confirm]');
        const feedback = root.querySelector('[data-notification-action-feedback]');
        const choice = root.querySelector('[data-notification-action-choice]');
        const actionSelect = root.querySelector('[data-notification-action-select]');
        const dateGroup = root.querySelector('[data-notification-action-date-group]');
        const dueDate = root.querySelector('[data-notification-action-date]');
        let submitted = false;
        let allowedActions = ['complete_task'];
        const params = new URLSearchParams(window.location.hash.slice(1));
        const token = params.get('token') || '';
        // Сразу удаляем секрет из истории и адресной строки браузера.
        if (window.location.hash) {
            window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
        }

        if (!/^[a-f0-9]{64}$/.test(token)) {
            feedback.textContent = 'Разрешение на изменение недоступно. Задачу можно открыть без него.';
            return;
        }

        const csrf = document.querySelector('#csrf-token-template input[name="csrf_token"]')?.value;
        if (!csrf) {
            feedback.textContent = 'Сессия устарела. Обновите страницу.';
            return;
        }

        const check = async () => {
            const body = new URLSearchParams({ action_token: token, csrf_token: csrf });
            const response = await fetch(root.dataset.inspectUrl, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body.toString()
            });
            const result = await response.json();
            if (!response.ok || result.success !== true) {
                throw new Error(result.message || 'Ссылка уже не действует.');
            }
            return Array.isArray(result.actions) ? result.actions : ['complete_task'];
        };

        const selectedAction = () => allowedActions.includes('accept_board_task')
            ? 'accept_board_task'
            : (allowedActions.includes('postpone_task') && actionSelect.value === 'postpone_task'
                ? 'postpone_task' : 'complete_task');
        const updateChoice = () => {
            const action = selectedAction();
            const postpone = action === 'postpone_task';
            dateGroup.hidden = !postpone;
            dueDate.disabled = !postpone || submitted;
            dueDate.required = postpone;
            button.textContent = action === 'accept_board_task' ? 'Взять задачу в работу'
                : (postpone ? 'Подтвердить перенос' : 'Подтвердить выполнение');
        };
        actionSelect.addEventListener('change', updateChoice);

        void check().then((actions) => {
            allowedActions = actions;
            const canPostpone = allowedActions.includes('postpone_task');
            choice.hidden = !canPostpone;
            actionSelect.disabled = !canPostpone;
            updateChoice();
            feedback.textContent = allowedActions.includes('accept_board_task')
                ? 'Ссылка действительна. Подтвердите принятие назначенной задачи.'
                : (canPostpone ? 'Ссылка действительна. Выберите и подтвердите действие.'
                    : 'Ссылка действительна. Подтвердите выполнение задачи.');
            button.disabled = false;
        }).catch((error) => {
            feedback.textContent = error instanceof Error ? error.message : 'Ссылка недоступна.';
        });

        button.addEventListener('click', async () => {
            if (submitted || button.disabled) return;
            const action = selectedAction();
            if (action === 'postpone_task' && !dueDate.reportValidity()) return;
            const body = new URLSearchParams({ action_token: token, csrf_token: csrf, action });
            if (action === 'postpone_task') body.set('due_date', dueDate.value);
            submitted = true;
            button.disabled = true;
            actionSelect.disabled = true;
            dueDate.disabled = true;
            feedback.textContent = 'Проверяем разрешение и сохраняем…';
            try {
                const response = await fetch(root.dataset.confirmUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    redirect: 'error',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString()
                });
                const result = await response.json();
                if (!response.ok || result.success !== true) {
                    throw new Error(result.message || 'Подтверждение не удалось.');
                }
                feedback.textContent = action === 'accept_board_task'
                    ? 'Задача принята в работу. Ссылка больше не действует.'
                    : (action === 'postpone_task' ? 'Срок задачи перенесён. Ссылка больше не действует.'
                        : 'Задача отмечена выполненной. Ссылка больше не действует.');
            } catch (error) {
                feedback.textContent = error instanceof Error
                    ? error.message : 'Не удалось подтвердить действие.';
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
})();
