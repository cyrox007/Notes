(function () {
    'use strict';
    const wspace = window.wspace = window.wspace || {};

    wspace.fileUpload = {
        send(pageScope, url, formData, update) {
            return new Promise((resolve, reject) => {
                const xhr = pageScope.xhr();
                xhr.upload.addEventListener('progress', event => {
                    const percent = event.lengthComputable && event.total > 0
                        ? Math.max(0, Math.min(99, Math.floor(100 * event.loaded / event.total)))
                        : null;
                    update('uploading', percent);
                });
                xhr.upload.addEventListener('load', () => update('saving', 100));
                // pageScope считает XHR активным до loadend; не начинаем
                // обновление раздела, пока его навигация ещё заблокирована.
                xhr.addEventListener('loadend', () => {
                    if (xhr.status === 0) return;
                    let result;
                    try {
                        result = JSON.parse(xhr.responseText || '{}') || {};
                    } catch {
                        reject(new Error('Сервер вернул некорректный ответ'));
                        return;
                    }
                    resolve({ status: xhr.status, ok: xhr.status >= 200 && xhr.status < 300, result });
                });
                xhr.addEventListener('error', () => reject(new Error('Ошибка сети при загрузке')));
                xhr.addEventListener('abort', () => reject(new DOMException('Загрузка прервана', 'AbortError')));
                xhr.open('POST', url, true);
                xhr.setRequestHeader('Accept', 'application/json');
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                update('uploading', 0);
                xhr.send(formData);
            });
        },

        render(root, stage, percent) {
            const bar = root?.querySelector('[data-upload-bar]');
            if (bar) {
                if (percent === null) bar.removeAttribute('value');
                else bar.value = percent;
            }
            const value = root?.querySelector('[data-upload-percent]');
            if (value) value.textContent = percent === null ? '' : `${percent}%`;
            const status = root?.querySelector('[data-upload-status]');
            const label = stage === 'saving' ? 'Файл передан. Сервер сохраняет…' : 'Передача файла…';
            if (status && status.textContent !== label) status.textContent = label;
        },
    };
})();
