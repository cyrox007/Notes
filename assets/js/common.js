(function bootstrapWorkspaceRuntime(global) {
    'use strict';

    const wspace = global.wspace = global.wspace || {};
    const runtimeConfig = global.wspaceRuntime && typeof global.wspaceRuntime === 'object'
        ? global.wspaceRuntime
        : {};
    const socketTicket = typeof runtimeConfig.socketTicket === 'string' ? runtimeConfig.socketTicket : '';
    const socketUrl = typeof runtimeConfig.socketUrl === 'string' ? runtimeConfig.socketUrl : '';
    const appBasePath = typeof runtimeConfig.basePath === 'string' ? runtimeConfig.basePath : '';

    wspace.socketConfig = {
        ticket: socketTicket,
        url: socketUrl
    };

    function clearLegacyPrivateStorage() {
        // Старые версии сохраняли открытые черновики и метаданные чатов.
        // Не читаем их содержимое: удаляем только известные ключи Notes.
        try {
            const storage = global.localStorage;
            const prefix = 'workspace.note.draft:' + appBasePath + '/';
            for (let index = storage.length - 1; index >= 0; index--) {
                const key = storage.key(index);
                if (key?.startsWith(prefix)) storage.removeItem(key);
            }
        } catch (_) { /* Хранилище может быть отключено. */ }
        try {
            const storage = global.sessionStorage;
            for (let index = storage.length - 1; index >= 0; index--) {
                const key = storage.key(index);
                if (key?.startsWith('wspace:messenger-dialogs:v1:') || key?.startsWith('wspace:messenger-active:v1:')) {
                    storage.removeItem(key);
                }
            }
        } catch (_) { /* Хранилище может быть отключено. */ }
    }

    clearLegacyPrivateStorage();
    // Выход через штатную форму не должен оставлять старые приватные копии.
    document.addEventListener('submit', (event) => {
        if (event.target instanceof HTMLFormElement && event.target.matches('.navbar__logout-form')) {
            clearLegacyPrivateStorage();
        }
    }, true);

    wspace.basePath = appBasePath;
    wspace.path = function appPath(value = '/') {
        const raw = String(value || '/');
        if (/^[a-z][a-z0-9+.-]*:/i.test(raw) || raw.startsWith('//') || raw.startsWith('#')) {
            return raw;
        }

        const normalized = '/' + raw.replace(/^\/+/, '');
        if (!appBasePath) {
            return normalized;
        }
        if (normalized === appBasePath || normalized.startsWith(appBasePath + '/')) {
            return normalized;
        }
        return appBasePath + normalized;
    };

    // Локальное наблюдение в текущей вкладке; события не отправляются на сервер.
    function enableMobileHttpObservation() {
        try {
            if (sessionStorage.getItem('notes.mobileHttpDiagnostics') !== '1' || !window.crypto?.getRandomValues) return null;
        } catch (_) { return null; }

        const failed = new Map();
        const allowedMethods = new Set(['GET', 'POST', 'PUT', 'DELETE', 'PATCH']);
        const base = appBasePath.replace(/\/$/, '');

        return {
            begin(rawUrl, method) {
                if (!allowedMethods.has(method)) return null;
                let url;
                try { url = new URL(rawUrl, location.href); } catch (_) { return null; }
                if (url.origin !== location.origin || (base && !url.pathname.startsWith(base + '/'))) return null;
                const path = url.pathname.slice(base.length).replace(/\/+$/, '');
                const module = path === '/calendar' || /^\/api\/calendar\/(events|planning)(\/|$)/.test(path) ? 'calendar'
                    : (path === '/files' || (path.startsWith('/files/') && !/^\/files\/shared(\/|$)/.test(path))) ? 'files' : null;
                if (!module) return null;
                const bytes = window.crypto.getRandomValues(new Uint8Array(16));
                const id = Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
                return { id, module, method, started: performance.now() };
            },
            headers(entry, status, echoed) {
                console.info('[Notes mobile HTTP] ' + JSON.stringify({
                    request_id: entry.id, module: entry.module, method: entry.method, phase: 'headers',
                    status, echoed, duration_ms: Math.round(performance.now() - entry.started),
                }));
            },
            finish(entry, outcome, status = null, echoed = false) {
                if (entry.finished) return;
                entry.finished = true;
                const end = performance.now();
                const failedAt = failed.get(entry.module);
                const recovered = outcome === 'http_ok' && failedAt !== undefined && entry.started >= failedAt;
                if (recovered) failed.delete(entry.module);
                if (['network_error', 'body_error', 'timeout'].includes(outcome)) failed.set(entry.module, end);
                console.info('[Notes mobile HTTP] ' + JSON.stringify({
                    request_id: entry.id, module: entry.module, method: entry.method, phase: 'complete', outcome, status, echoed, recovered,
                    duration_ms: Math.round(end - entry.started),
                }));
            },
            observeResponse(entry, response, signal) {
                const echoed = response.headers.get('X-Notes-Request-ID') === entry.id;
                const status = response.status;
                this.headers(entry, status, echoed);
                const finish = outcome => this.finish(entry, outcome, status, echoed);
                // Наблюдаем только реальные методы чтения; не клонируем и не буферизуем поток.
                // Для загрузок с body.getReader()/pipeTo остаётся фаза заголовков, не ложный успех.
                if (!response.body) {
                    finish(response.ok ? 'http_ok' : 'http_error');
                    return response;
                }
                for (const name of ['json', 'text', 'blob', 'arrayBuffer', 'formData', 'bytes']) {
                    const read = response[name];
                    if (typeof read !== 'function') continue;
                    Object.defineProperty(response, name, { configurable: true, writable: true,
                        value: (...args) => {
                            const wasUsed = response.bodyUsed;
                            return read.apply(response, args).then(value => {
                                if (!wasUsed) finish(response.ok ? 'http_ok' : 'http_error');
                                return value;
                            }, error => {
                                if (!wasUsed) {
                                    const failure = this.failed(error, signal);
                                    finish(failure !== 'network_error' ? failure
                                        : error?.name === 'SyntaxError' ? 'invalid_body' : 'body_error');
                                }
                                throw error;
                            });
                        }
                    });
                }
                return response;
            },
            failed(error, signal) {
                if (error?.name === 'TimeoutError' || signal?.reason?.name === 'TimeoutError') return 'timeout';
                if (error?.name === 'AbortError' || signal?.aborted) return 'client_abort';
                return 'network_error';
            },
        };
    }

    (function bootstrapSecurity() {
        const mobileHttp = enableMobileHttpObservation();
        const unsafeMethods = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
        const template = document.getElementById('csrf-token-template');
        const tokenInput = template && template.content
            ? template.content.querySelector('input[name="csrf_token"]')
            : null;
        let csrfToken = tokenInput ? tokenInput.value : '';

        function isSameOrigin(url) {
            try {
                return new URL(url, window.location.href).origin === window.location.origin;
            } catch (e) {
                return false;
            }
        }

        function prefixAppPath(url) {
            return typeof url === 'string' && url.startsWith('/') && !url.startsWith('//')
                ? wspace.path(url)
                : url;
        }

        wspace.security = {
            csrfToken,
            refreshToken(value) {
                csrfToken = String(value || '');
                this.csrfToken = csrfToken;
            },
            getCSRFToken() {
                return csrfToken;
            }
        };

        if (typeof window.fetch === 'function') {
            const nativeFetch = window.fetch.bind(window);
            window.fetch = function securedFetch(input, init = {}) {
                let securedInput = input;
                if (typeof input === 'string') {
                    securedInput = prefixAppPath(input);
                }

                const requestMethod = String(
                    init.method || (typeof Request !== 'undefined' && input instanceof Request ? input.method : 'GET')
                ).toUpperCase();
                const requestUrl = typeof Request !== 'undefined' && input instanceof Request ? input.url : String(securedInput);

                if (csrfToken && unsafeMethods.has(requestMethod) && isSameOrigin(requestUrl)) {
                    const headers = new Headers(
                        init.headers || (typeof Request !== 'undefined' && input instanceof Request ? input.headers : undefined)
                    );
                    if (!headers.has('X-CSRF-Token')) {
                        headers.set('X-CSRF-Token', csrfToken);
                    }
                    init = Object.assign({}, init, { headers });
                }

                const trace = mobileHttp?.begin(requestUrl, requestMethod);
                if (!trace) return nativeFetch(securedInput, init);

                const request = typeof Request !== 'undefined' && input instanceof Request ? input : null;
                const headers = new Headers(init.headers || request?.headers);
                headers.set('X-Notes-Request-ID', trace.id);
                return nativeFetch(securedInput, { ...init, headers }).then(response => {
                    return mobileHttp.observeResponse(trace, response, init.signal || request?.signal);
                }, error => {
                    mobileHttp.finish(trace, mobileHttp.failed(error, init.signal || request?.signal));
                    throw error;
                });
            };
        }

        if (typeof XMLHttpRequest !== 'undefined') {
            const nativeOpen = XMLHttpRequest.prototype.open;
            const nativeSend = XMLHttpRequest.prototype.send;

            XMLHttpRequest.prototype.open = function securedOpen(method, url, ...args) {
                const securedUrl = prefixAppPath(url);
                this.__wspaceMethod = String(method || 'GET').toUpperCase();
                this.__wspaceUrl = String(securedUrl || '');
                return nativeOpen.call(this, method, securedUrl, ...args);
            };

            XMLHttpRequest.prototype.send = function securedSend(body) {
                if (
                    csrfToken
                    && unsafeMethods.has(this.__wspaceMethod || 'GET')
                    && isSameOrigin(this.__wspaceUrl || window.location.href)
                ) {
                    this.setRequestHeader('X-CSRF-Token', csrfToken);
                }
                const trace = mobileHttp?.begin(this.__wspaceUrl, this.__wspaceMethod);
                if (!trace) return nativeSend.call(this, body);

                this.setRequestHeader('X-Notes-Request-ID', trace.id);
                const hooks = new AbortController();
                let outcome = null;
                for (const [type, result] of [['abort', 'client_abort'], ['timeout', 'timeout'], ['error', 'network_error']]) {
                    this.addEventListener(type, () => { outcome = result; }, { signal: hooks.signal });
                }
                this.addEventListener('readystatechange', () => {
                    if (this.readyState === XMLHttpRequest.HEADERS_RECEIVED) {
                        mobileHttp.headers(trace, this.status, this.getResponseHeader('X-Notes-Request-ID') === trace.id);
                    }
                }, { signal: hooks.signal });
                this.addEventListener('loadend', () => {
                    hooks.abort();
                    // JSON null может быть корректным JSON или ошибкой встроенного декодера XHR.
                    // Не выдаём неопределённый результат за успешный разбор.
                    const result = outcome || (this.status >= 200 && this.status < 300
                        ? (this.responseType === 'json' && this.response === null ? 'body_unverified' : 'http_ok')
                        : 'http_error');
                    mobileHttp.finish(trace, result,
                        this.status || null, this.getResponseHeader('X-Notes-Request-ID') === trace.id);
                }, { once: true, signal: hooks.signal });
                try {
                    return nativeSend.call(this, body);
                } catch (error) {
                    hooks.abort();
                    mobileHttp.finish(trace, mobileHttp.failed(error));
                    throw error;
                }
            };
        }

        document.addEventListener('submit', function addCsrfToForm(event) {
            const form = event.target;
            if (!(form instanceof HTMLFormElement)) {
                return;
            }

            const method = String(form.method || 'GET').toUpperCase();
            if (!csrfToken || !unsafeMethods.has(method) || !isSameOrigin(form.action || window.location.href)) {
                return;
            }

            if (!form.querySelector('input[name="csrf_token"]')) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'csrf_token';
                input.value = csrfToken;
                form.appendChild(input);
            }
        }, true);
    })();

    (function bootstrapWorkspaceShell() {
        const MOBILE_BREAKPOINT = 900;
        const STORAGE_KEY = 'workspace.sidebar.collapsed';

        function normalizePath(path) {
            const normalized = String(path || '/').replace(/\/+$/, '');
            return normalized === '' ? '/' : normalized;
        }

        function setupActiveNavigation() {
            const currentPath = normalizePath(window.location.pathname);
            const links = document.querySelectorAll('.sidebar__menu-link[href], .sidebar__utility[href]');
            let best = null;
            let bestLength = -1;

            links.forEach((link) => {
                let path;
                try {
                    path = normalizePath(new URL(link.href, window.location.href).pathname);
                } catch (e) {
                    return;
                }

                const matches = currentPath === path || (path !== '/' && currentPath.startsWith(path + '/'));
                if (matches && path.length > bestLength) {
                    best = link;
                    bestLength = path.length;
                }
            });

            if (best) {
                links.forEach(link => link.removeAttribute('aria-current'));
                best.setAttribute('aria-current', 'page');
                document.body.dataset.workspaceSection = best.dataset.navKey || '';
            }
        }

        function setupSidebar() {
            const controls = [...document.querySelectorAll('[data-sidebar-toggle]')];
            const sidebar = document.getElementById('workspaceSidebar') || document.querySelector('.sidebar');
            if (!controls.length || !sidebar) return;

            let backdrop = document.querySelector('.sidebar-backdrop');
            if (!backdrop) {
                backdrop = document.createElement('button');
                backdrop.type = 'button';
                backdrop.className = 'sidebar-backdrop';
                backdrop.setAttribute('aria-label', 'Закрыть меню');
                document.body.appendChild(backdrop);
            }
            // Закрытая панель за пределами viewport не должна получать Tab.
            backdrop.tabIndex = -1;
            const html = document.documentElement;
            const media = window.matchMedia(`(max-width: ${MOBILE_BREAKPOINT}px)`);
            const isMobile = () => media.matches;
            const mobileNav = document.querySelector('[data-mobile-bottom-nav]');
            const more = mobileNav?.querySelector('[data-sidebar-toggle]');
            const mobileItems = new Map();
            const primaryKeys = ['home', 'notes', 'tasks', 'calendar'];
            const content = document.querySelector('.wrapper__content');
            const closeControl = sidebar.querySelector('.sidebar__collapse');
            let opener = null;
            let unreadLabel = '';

            // ACL и URL принадлежат серверному сайдбару. Копируем только
            // представление каждой существующей ссылки; data-nav-key остаётся
            // уникальным для AJAX-сверки прав и канонического маршрута.
            if (more) {
                primaryKeys.forEach(key => {
                    const source = sidebar.querySelector(`.sidebar__menu-link[data-nav-key="${key}"]`);
                    if (!source) return;
                    const link = document.createElement('a');
                    link.className = 'workspace-mobile-nav__item';
                    link.href = source.href;
                    link.dataset.mobileNavKey = key;
                    const icon = source.querySelector('.sidebar__menu-icon')?.cloneNode(true);
                    const label = source.querySelector('.sidebar__menu-label')?.cloneNode(true);
                    if (icon) {
                        icon.className = 'workspace-mobile-nav__icon';
                        link.append(icon);
                    }
                    if (label) {
                        label.className = 'workspace-mobile-nav__label';
                        link.append(label);
                    }
                    mobileNav.insertBefore(link, more);
                    mobileItems.set(key, {source, link});
                });
                html.classList.add('workspace-mobile-nav-ready');
            }

            function syncMobileNavigation() {
                if (!more) return;
                let mainCurrent = false;
                mobileItems.forEach(({source, link}) => {
                    link.href = source.href;
                    if (source.getAttribute('aria-current') === 'page') {
                        link.setAttribute('aria-current', 'page');
                        mainCurrent = true;
                    } else link.removeAttribute('aria-current');
                });
                const current = sidebar.querySelector('[data-nav-key][aria-current="page"]');
                const label = current?.querySelector('.sidebar__menu-label')?.textContent?.trim() || '';
                const otherCurrent = !!current && !mainCurrent;
                if (otherCurrent) more.setAttribute('aria-current', 'true');
                else more.removeAttribute('aria-current');
                more.setAttribute('aria-label', ['Ещё', otherCurrent && label ? 'Текущий раздел: ' + label : '', unreadLabel]
                    .filter(Boolean).join('. '));
            }
            if (more) {
                // Единый источник — уже обновляемый Messenger badge. Центр
                // уведомлений остаётся в шапке; не суммируем пересекающиеся
                // события и не запускаем новые сетевые запросы.
                const badge = sidebar.querySelector('#messenger-unread-badge');
                const mobileBadge = mobileNav.querySelector('[data-mobile-nav-unread]');
                const syncUnread = () => {
                    if (!mobileBadge) return;
                    mobileBadge.hidden = !badge || badge.hidden;
                    mobileBadge.textContent = mobileBadge.hidden ? '' : badge.textContent;
                    unreadLabel = mobileBadge.hidden ? '' : badge.getAttribute('aria-label') || '';
                    syncMobileNavigation();
                };
                if (badge && typeof MutationObserver !== 'undefined') {
                    new MutationObserver(syncUnread).observe(badge, {
                        attributes: true, attributeFilter: ['hidden', 'aria-label'], childList: true, characterData: true, subtree: true
                    });
                }
                syncUnread();
                document.addEventListener('wspace:page-loaded', syncMobileNavigation);
                window.addEventListener('pageshow', syncMobileNavigation);
            }

            function setExpanded(expanded) {
                controls.forEach(control => {
                    control.setAttribute('aria-expanded', expanded ? 'true' : 'false');
                    const icon = control.querySelector('.fa-angle-double-left, .fa-angle-double-right');
                    if (icon && !isMobile()) {
                        icon.classList.toggle('fa-angle-double-left', expanded);
                        icon.classList.toggle('fa-angle-double-right', !expanded);
                    }
                });
            }

            function restoreBackground() {
                if (content) content.inert = false;
                if (mobileNav) mobileNav.inert = false;
                sidebar.removeAttribute('role');
                sidebar.removeAttribute('aria-modal');
            }

            function closeMobile(restoreFocus = false) {
                const wasOpen = sidebar.classList.contains('sidebar--open');
                const sidebarHadFocus = sidebar.contains(document.activeElement);
                sidebar.classList.remove('sidebar--open');
                backdrop.classList.remove('is-visible');
                document.body.classList.remove('sidebar-mobile-open');
                document.body.classList.remove('sidebar-is-collapsed');
                restoreBackground();
                sidebar.inert = true;
                setExpanded(false);
                if (restoreFocus && (wasOpen || sidebarHadFocus)) {
                    const fallback = more && more.getClientRects().length ? more : controls[0];
                    const target = opener?.isConnected && opener.getClientRects().length ? opener : fallback;
                    target?.focus({preventScroll:true});
                }
                opener = null;
            }

            function focusableItems() {
                return [...sidebar.querySelectorAll('a[href],button:not([disabled]),[tabindex]:not([tabindex="-1"])')]
                    .filter(element => !!element.getClientRects().length);
            }

            function openMobile(control) {
                opener = control;
                sidebar.inert = false;
                sidebar.classList.remove('sidebar--collapsed');
                sidebar.classList.add('sidebar--open');
                backdrop.classList.add('is-visible');
                document.body.classList.add('sidebar-mobile-open');
                document.body.classList.remove('sidebar-is-collapsed');
                sidebar.setAttribute('role', 'dialog');
                sidebar.setAttribute('aria-modal', 'true');
                setExpanded(true);
                const focusable = focusableItems();
                (focusable.find(element => element.getAttribute('aria-current') === 'page') || focusable[0])?.focus({preventScroll:true});
                if (content) content.inert = true;
                if (mobileNav) mobileNav.inert = true;
            }

            function readCollapsed() {
                try { return window.localStorage.getItem(STORAGE_KEY) === '1'; }
                catch (e) { return false; }
            }

            function applyDesktopState() {
                sidebar.inert = false;
                sidebar.classList.remove('sidebar--open');
                backdrop.classList.remove('is-visible');
                document.body.classList.remove('sidebar-mobile-open');
                restoreBackground();
                opener = null;
                const collapsed = readCollapsed();
                sidebar.classList.toggle('sidebar--collapsed', collapsed);
                document.body.classList.toggle('sidebar-is-collapsed', collapsed);
                setExpanded(!collapsed);
            }

            controls.forEach(control => control.addEventListener('click', event => {
                event.preventDefault();
                if (isMobile()) {
                    if (sidebar.classList.contains('sidebar--open')) closeMobile(true);
                    else openMobile(control);
                    return;
                }
                const collapsed = sidebar.classList.toggle('sidebar--collapsed');
                document.body.classList.toggle('sidebar-is-collapsed', collapsed);
                setExpanded(!collapsed);
                try { window.localStorage.setItem(STORAGE_KEY, collapsed ? '1' : '0'); }
                catch (e) { /* Storage may be unavailable. */ }
            }));

            backdrop.addEventListener('click', () => closeMobile(true));
            sidebar.addEventListener('click', event => {
                if (isMobile() && event.target.closest('a')) closeMobile(true);
            });

            const syncLayout = (event) => {
                const label = closeControl?.querySelector('.sidebar__menu-label');
                if (label) label.textContent = isMobile() ? 'Закрыть' : 'Свернуть';
                if (closeControl) closeControl.title = isMobile() ? 'Закрыть меню' : 'Свернуть меню';
                if (media.matches) {
                    sidebar.classList.remove('sidebar--collapsed');
                    document.body.classList.remove('sidebar-is-collapsed');
                    closeMobile(event?.type === 'change');
                } else applyDesktopState();
            };
            document.addEventListener('wspace:sidebar-sync', syncLayout);
            if (typeof media.addEventListener === 'function') media.addEventListener('change', syncLayout);
            else if (typeof media.addListener === 'function') media.addListener(syncLayout);
            syncLayout();

            document.addEventListener('keydown', event => {
                if (!isMobile() || !sidebar.classList.contains('sidebar--open')) return;
                if (event.key === 'Escape') {
                    event.preventDefault();
                    closeMobile(true);
                } else if (event.key === 'Tab') {
                    const items = focusableItems();
                    const first = items[0], last = items[items.length - 1];
                    if (event.shiftKey && (document.activeElement === first || !sidebar.contains(document.activeElement))) {
                        event.preventDefault(); last?.focus();
                    } else if (!event.shiftKey && (document.activeElement === last || !sidebar.contains(document.activeElement))) {
                        event.preventDefault(); first?.focus();
                    }
                }
            });

            if (more) {
                // visualViewport отслеживает экранную клавиатуру, в том числе
                // Android/PWA, где layout viewport может не изменить размер.
                // Обычный focus и масштабирование не скрывают панель.
                let width = window.innerWidth, referenceHeight = window.innerHeight;
                const syncKeyboard = () => {
                    if (width !== window.innerWidth) {
                        width = window.innerWidth;
                        referenceHeight = window.innerHeight;
                    }
                    const viewport = window.visualViewport;
                    const height = viewport?.height ?? window.innerHeight;
                    const focus = document.activeElement;
                    const editable = focus?.matches('textarea:not([readonly]),input:not([readonly]):not([type="checkbox"]):not([type="radio"]):not([type="button"]):not([type="submit"]):not([type="file"]),[contenteditable]:not([contenteditable="false"])');
                    if (!editable) referenceHeight = Math.max(referenceHeight, window.innerHeight);
                    const keyboard = !!(isMobile() && editable && (!viewport || viewport.scale === 1)
                        && Math.max(referenceHeight, window.innerHeight) - height > 120);
                    html.classList.toggle('workspace-mobile-keyboard', keyboard);
                    if (keyboard) html.style.setProperty('--workspace-mobile-viewport-height', Math.floor(height) + 'px');
                    else html.style.removeProperty('--workspace-mobile-viewport-height');
                };
                window.addEventListener('resize', syncKeyboard);
                window.visualViewport?.addEventListener('resize', syncKeyboard);
                document.addEventListener('focusin', syncKeyboard);
                document.addEventListener('focusout', () => requestAnimationFrame(syncKeyboard));
                document.addEventListener('wspace:page-loaded', syncKeyboard);
                syncKeyboard();
            }
        }

        function setupCommandPalette() {
            const palette = document.querySelector('[data-command-palette]');
            const openers = [...document.querySelectorAll('[data-command-open]')];
            if (!palette || !openers.length) {
                return;
            }

            const input = palette.querySelector('[data-command-input]');
            const items = [...palette.querySelectorAll('[data-command-item]')];
            const empty = palette.querySelector('[data-command-empty]');
            const closers = [...palette.querySelectorAll('[data-command-close]')];
            let restoreFocus = null;
            let motion = [];
            let motionVersion = 0;
            let closing = false;
            const surface = palette.querySelector('.workspace-command-palette__surface');
            const backdrop = palette.querySelector('.workspace-command-palette__backdrop');
            function animatePalette(open) {
                motion.forEach(animation => animation.cancel());
                motion = [];
                if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
                const options = {duration: open ? 220 : 160, easing: open ? 'cubic-bezier(.2,.8,.2,1)' : 'ease-in', fill: 'both'};
                if (surface) motion.push(surface.animate(open
                    ? [{opacity:0,transform:'translateY(8px) scale(.985)'},{opacity:1,transform:'translateY(0) scale(1)'}]
                    : [{opacity:1,transform:'translateY(0) scale(1)'},{opacity:0,transform:'translateY(6px) scale(.985)'}],options));
                if (backdrop) motion.push(backdrop.animate(open ? [{opacity:0},{opacity:1}] : [{opacity:1},{opacity:0}],options));
            }

            function filterItems() {
                const query = String(input?.value || '').trim().toLocaleLowerCase('ru');
                let visible = 0;
                items.forEach((item) => {
                    const haystack = String(item.dataset.commandText || item.textContent || '').toLocaleLowerCase('ru');
                    const matches = query === '' || haystack.includes(query);
                    item.hidden = !matches;
                    if (matches) visible += 1;
                });
                if (empty) empty.hidden = visible !== 0;
            }

            function openPalette(source) {
                restoreFocus = source instanceof HTMLElement ? source : document.activeElement;
                motionVersion += 1;
                closing = false;
                palette.hidden = false;
                palette.inert = false;
                animatePalette(true);
                document.body.classList.add('command-palette-open');
                if (input) {
                    input.value = '';
                    filterItems();
                    requestAnimationFrame(() => input.focus());
                }
            }

            function closePalette() {
                if (palette.hidden || closing) return;
                closing = true;
                palette.inert = true;
                const version = ++motionVersion;
                animatePalette(false);
                const finish = () => {
                    if (version !== motionVersion) return;
                    palette.hidden = true;
                    palette.inert = false;
                    closing = false;
                    motion.forEach(animation => animation.cancel());
                    motion = [];
                    document.body.classList.remove('command-palette-open');
                    if (restoreFocus && typeof restoreFocus.focus === 'function') restoreFocus.focus();
                };
                if (motion.length) Promise.allSettled(motion.map(animation => animation.finished)).then(finish);
                else finish();
            }

            openers.forEach((opener) => opener.addEventListener('click', () => openPalette(opener)));
            closers.forEach((closer) => closer.addEventListener('click', closePalette));
            input?.addEventListener('input', filterItems);

            document.addEventListener('keydown', (event) => {
                const key = event.key.toLowerCase();
                if ((event.ctrlKey || event.metaKey) && key === 'k') {
                    event.preventDefault();
                    if (palette.hidden) openPalette(document.activeElement);
                    else closePalette();
                    return;
                }

                if (event.key === 'Escape' && !palette.hidden) {
                    event.preventDefault();
                    closePalette();
                    return;
                }

                if (event.key === 'ArrowDown' && !palette.hidden && document.activeElement === input) {
                    const firstVisible = items.find((item) => !item.hidden);
                    if (firstVisible) {
                        event.preventDefault();
                        firstVisible.focus();
                    }
                }
            });

            items.forEach((item, index) => {
                item.addEventListener('keydown', (event) => {
                    if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
                    const visible = items.filter((candidate) => !candidate.hidden);
                    const current = visible.indexOf(item);
                    if (current < 0) return;
                    event.preventDefault();
                    const next = event.key === 'ArrowDown'
                        ? visible[(current + 1) % visible.length]
                        : visible[(current - 1 + visible.length) % visible.length];
                    next?.focus();
                });
            });
        }

        document.addEventListener('DOMContentLoaded', () => {
            setupActiveNavigation();
            setupSidebar();
            setupCommandPalette();
        });
    })();
})(window);
