/* Фоновый обработчик Notes. Приватные HTML/API-ответы не кэшируются. */
'use strict';

function trace(name, details = {}) {
    console.info('[Notes SW]', name, {
        scope: self.registration.scope,
        ...details,
    });
}

function traceError(name, error, details = {}) {
    const message = error instanceof Error ? error.message : String(error);
    console.error('[Notes SW]', name, {
        scope: self.registration.scope,
        ...details,
        error: message,
    });
}

function pathOf(value) {
    try {
        return new URL(value, self.location.origin).pathname;
    } catch (_) {
        return '';
    }
}

self.addEventListener('install', (event) => {
    trace('install');
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    trace('activate');
    event.waitUntil(self.clients.claim().then(() => trace('clients.claimed')));
});

function destination(value) {
    const scope = new URL(self.registration.scope);
    const fallback = scope.href;
    if (typeof value !== 'string' || value.length > 1000
        || value.startsWith('//') || /[\\\x00-\x1f\x7f]/.test(value)) {
        return fallback;
    }
    let target;
    try {
        target = new URL(value, self.location.origin);
    } catch (_) {
        return fallback;
    }
    // Повторно проверяем адрес при нажатии. В data.url хранится абсолютный
    // адрес; ссылка не должна уходить за пределы установки Notes.
    if (target.origin !== self.location.origin || target.username || target.password
        || !target.pathname.startsWith(scope.pathname)) {
        return fallback;
    }
    return target.href;
}

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (error) {
        traceError('push.invalid_payload', error);
    }
    const id = Number.isSafeInteger(data.id) && data.id > 0 ? data.id : 0;
    const url = destination(data.path);
    trace('push.received', { notification_id: id, target_path: pathOf(url) });

    const display = self.registration.showNotification('Notes', {
        body: 'Поступило новое уведомление. Откройте приложение для подробностей.',
        tag: 'notes-notification-' + id,
        icon: new URL('assets/img/workspace-brand-mark.svg', self.registration.scope).href,
        badge: new URL('assets/img/workspace-brand-mark.svg', self.registration.scope).href,
        data: { url },
        renotify: false,
    });
    event.waitUntil(display.then(() => {
        trace('push.notification_shown', { notification_id: id });
    }).catch((error) => {
        traceError('push.notification_failed', error, { notification_id: id });
        throw error;
    }));
});

self.addEventListener('notificationclick', (event) => {
    try {
        event.notification.close();
    } catch (error) {
        traceError('notification.close_failed', error);
    }

    const url = destination(event.notification.data?.url);
    const targetPath = pathOf(url);
    event.waitUntil((async () => {
        trace('notificationclick.received', {
            target_path: targetPath,
            action: event.action || '',
        });

        let tabs = [];
        try {
            // Без includeUncontrolled: другая установка Notes на том же origin
            // не должна перехватывать переход этой установки.
            tabs = await self.clients.matchAll({ type: 'window' });
            trace('notificationclick.clients_found', { count: tabs.length });
        } catch (error) {
            traceError('notificationclick.match_all_failed', error);
        }

        const scope = new URL(self.registration.scope);
        for (const tab of tabs) {
            let current;
            try {
                current = new URL(tab.url);
            } catch (error) {
                traceError('notificationclick.invalid_client_url', error);
                continue;
            }
            if (current.origin !== self.location.origin
                || !current.pathname.startsWith(scope.pathname)) {
                continue;
            }

            let navigated;
            try {
                navigated = await tab.navigate(url);
            } catch (error) {
                traceError('notificationclick.navigate_failed', error, {
                    current_path: current.pathname,
                });
                continue;
            }
            if (!navigated) {
                trace('notificationclick.navigate_returned_null', {
                    current_path: current.pathname,
                });
                continue;
            }
            trace('notificationclick.navigated', { target_path: targetPath });

            try {
                await navigated.focus();
                trace('notificationclick.focused', { target_path: targetPath });
                return navigated;
            } catch (error) {
                traceError('notificationclick.focus_failed', error, {
                    target_path: targetPath,
                });
            }
        }

        try {
            const opened = await self.clients.openWindow(url);
            if (!opened) {
                trace('notificationclick.open_window_returned_null', {
                    target_path: targetPath,
                });
                return null;
            }
            trace('notificationclick.window_opened', { target_path: targetPath });
            return opened;
        } catch (error) {
            traceError('notificationclick.open_window_failed', error, {
                target_path: targetPath,
            });
            return null;
        }
    })());
});

self.addEventListener('pushsubscriptionchange', (event) => {
    // Не регистрируем автоматически отозванную подписку без авторизованного пользователя.
    // Интерфейс предложит привязать устройство повторно.
    event.waitUntil(Promise.resolve());
});
