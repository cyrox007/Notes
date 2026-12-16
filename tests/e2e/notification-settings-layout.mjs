import { createServer } from 'node:http';
import { readFileSync, mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import assert from 'node:assert/strict';
const { chromium } = createRequire(import.meta.url)('playwright');
const readFixture = mode => JSON.parse(execFileSync(process.env.E2E_PHP_BINARY || 'php', ['tests/fixtures/admin-notification-layout.php', mode], { encoding: 'utf8' }));
const fixture = readFixture('notifications');
const auditFixture = readFixture('audit');
const emptyAuditFixture = readFixture('audit-empty');
const shellStyles = {
    '/shell/common.css': 'app/views/core/common.css',
    '/shell/header.css': 'app/views/^shared/header/style.css',
    '/shell/sidebar.css': 'app/views/^shared/sidebar/style.css',
};
let writes = 0;
const server = createServer((request, response) => {
    const url = new URL(request.url, 'http://localhost');
    if (request.method !== 'GET') { writes++; response.writeHead(405); response.end(); return; }
    if (url.pathname === '/favicon.ico') { response.writeHead(204); response.end(); return; }
    const asset = shellStyles[url.pathname] || (/^\/(?:assets|modules)\/[a-zA-Z0-9/.-]+\.(css|js)$/.test(url.pathname) && !url.pathname.includes('..') ? '.' + url.pathname : null);
    if (asset) {
        response.setHeader('Content-Type', asset.endsWith('.css') ? 'text/css' : 'application/javascript');
        response.end(readFileSync(resolve(asset))); return;
    }
    const notificationPage = url.pathname === '/admin/notifications';
    const auditPage = url.pathname === '/admin/audit';
    const current = notificationPage ? fixture : auditPage ? (url.searchParams.has('empty') ? emptyAuditFixture : auditFixture) : null;
    const styles = current?.styles || ['/modules/admin/assets/style.css'];
    response.setHeader('Content-Type', 'text/html; charset=utf-8');
    response.end(`<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Admin</title>
      ${Object.keys(shellStyles).map(href => `<link rel="stylesheet" href="${href}">`).join('')}
      ${styles.map(href => `<link rel="stylesheet" data-workspace-module-style href="${href}">`).join('')}
      <link rel="stylesheet" href="/assets/css/workspace.css">
      <script>window.wspaceRuntime={basePath:''};</script><script src="/assets/js/page-runtime.js"></script>
      <script src="/assets/js/common.js" defer></script><script src="/assets/js/navigation.js" defer></script></head>
      <body data-workspace-section="admin"><div class="wrapper"><aside class="sidebar" id="workspaceSidebar">
      <nav class="sidebar__menu"><a data-nav-key="admin" href="/admin/modules">Модули</a><a href="/admin/notifications" id="notifications-link">Каналы уведомлений</a></nav></aside>
      <div class="wrapper__content"><header class="navbar">Workspace<button data-sidebar-toggle>Меню</button></header>
      <main id="main-content" class="content-wrapper" tabindex="-1">${current?.content || '<section><h1>Модули</h1></section>'}</main></div></div></body></html>`);
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ headless: true, ...(process.env.E2E_CHROMIUM_PATH ? { executablePath: process.env.E2E_CHROMIUM_PATH } : {}) });
async function checkMobileTables(page) {
    const result = await page.locator('.admin-users-table').evaluateAll(tables => {
        const bounds = element => element.getBoundingClientRect();
        return tables.map(table => {
            const headings = [...table.querySelectorAll('thead th')].map(th => th.textContent.trim());
            const rows = [...table.querySelectorAll('tbody tr')];
            return {
                labels: rows.every(row => {
                    const cells = [...row.cells];
                    return cells.length === 1 && cells[0].hasAttribute('colspan')
                        || cells.length === headings.length && cells.every((cell, i) => cell.dataset.label === headings[i]);
                }),
                childrenFit: [...table.querySelectorAll('td[data-label]')].every(cell => {
                    const left = bounds(cell).left + 110;
                    return [...cell.children].filter(child => child.tagName !== 'BR').every(child =>
                        bounds(child).left >= left - 1 && bounds(child).right <= bounds(cell).right + 1);
                }),
                emptyFullWidth: [...table.querySelectorAll('td[colspan]')].every(cell =>
                    getComputedStyle(cell).display === 'block' && getComputedStyle(cell, '::before').content === 'none'),
                noInternalOverflow: table.parentElement.scrollWidth <= table.parentElement.clientWidth + 1,
            };
        });
    });
    assert.ok(result.length > 0);
    for (const table of result) assert.deepEqual(table, {
        labels: true, childrenFit: true, emptyFullWidth: true, noInternalOverflow: true
    });
}
try {
    // Мобильная экономия места в заголовке не скрывает действия PWA в настройках устройства.
    for (const width of [320, 390, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
          <style>${readFileSync('assets/css/notification-center.css', 'utf8')}</style>
          <header class="workspace-notification-center__header">
            <button class="workspace-notification-center__text-action">Прочитать всё</button>
          </header>
          <section data-push-devices>
            <button class="workspace-notification-center__text-action">Включить Push</button>
            <button class="workspace-notification-center__text-action" hidden>Установить Notes</button>
          </section>`);
        const push = page.getByRole('button', { name: 'Включить Push', exact: true });
        const install = page.locator('[data-push-devices] button').last();
        assert.equal(await push.isVisible(), true, `Push action unavailable at ${width}px`);
        assert.equal(await install.isVisible(), false, 'Install stays hidden before the browser offers it');
        await install.evaluate(button => { button.hidden = false; });
        assert.equal(await install.isVisible(), true, `Install action unavailable at ${width}px`);
        assert.equal(await page.getByRole('button', { name: 'Прочитать всё' }).isVisible(), width > 620);
        await page.close();
    }
    for (const theme of ['light', 'dark']) for (const [width, columns, panels] of [[1440, 3, 2], [1024, 2, 1], [390, 1, 1]]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(origin + '/admin/notifications');
        await page.evaluate(theme => document.documentElement.dataset.theme = theme, theme);
        async function checkLayout() {
            const layout = await page.evaluate(() => {
                const root = document.querySelector('[data-notification-administration]');
                const fields = root.querySelector('.admin-notification-fields');
                const main = document.querySelector('main').getBoundingClientRect();
                return {
                    fields: getComputedStyle(fields).gridTemplateColumns.split(' ').length,
                    panels: getComputedStyle(root).gridTemplateColumns.split(' ').length,
                    overflow: document.documentElement.scrollWidth > innerWidth + 1,
                    clippedInputs: [...root.querySelectorAll('input:not([type="hidden"]),select')].some(input => {
                        const rect = input.getBoundingClientRect();
                        return rect.left < main.left - 1 || rect.right > main.right + 1;
                    }),
                };
            });
            assert.deepEqual(layout, { fields: columns, panels, overflow: false, clippedInputs: false }, `${theme} ${width}px`);
        }
        await checkLayout();
        if (width <= 700) await checkMobileTables(page);
        const smsForm = page.locator('form.custom-fields-form').filter({ has: page.locator('input[name="channel"][value="sms"]') });
        assert.equal(await smsForm.locator('[name="url"],[name="secret_ref"]').count(), 0, 'Local Headwind must not request an external gateway');
        const phone = smsForm.locator('[name="phone"]');
        await phone.fill('+79990000000');
        assert.equal(await phone.evaluate(element => element.checkValidity()), true, 'E.164 number rejected by the form');
        await phone.fill('89990000000');
        assert.equal(await phone.evaluate(element => element.checkValidity()), false, 'Non-E.164 number accepted');
        await page.evaluate(() => scrollTo(0, 1500));
        await page.waitForFunction(() => scrollY > 1000);
        assert.equal(await page.locator('.navbar').evaluate(element => Math.round(element.getBoundingClientRect().top)), 0, 'Header moved while scrolling');
        if (width > 900) assert.equal(await page.locator('.sidebar').evaluate(element => Math.round(element.getBoundingClientRect().top)), 0, 'Sidebar moved while scrolling');
        await page.goto(origin + '/admin/modules');
        await page.evaluate(theme => document.documentElement.dataset.theme = theme, theme);
        if (width <= 900) await page.locator('[data-sidebar-toggle]').click();
        await page.locator('#notifications-link').click();
        await page.waitForURL('**/admin/notifications');
        assert.equal(await page.locator('link[data-workspace-module-style]').count(), 2);
        await checkLayout();
        await page.goBack();
        await page.waitForURL('**/admin/modules');
        await page.waitForFunction(() => document.querySelector('h1')?.textContent === 'Модули' && !document.documentElement.classList.contains('workspace-navigating'));
        assert.equal(await page.locator('link[data-workspace-module-style]').count(), 1);
        await page.goForward();
        await page.waitForURL('**/admin/notifications');
        await page.waitForFunction(() => !!document.querySelector('[data-notification-administration]') && !document.documentElement.classList.contains('workspace-navigating'));
        await checkLayout();
        if (theme === 'light' && (width === 390 || width === 1440)) {
            await page.addScriptTag({ url: origin + '/modules/admin/assets/notification-settings.js' });
            const button = page.getByRole('button', { name: 'Отправить пробное письмо' });
            const form = page.locator('[data-notification-ajax-form]').filter({ has: button });
            const feedback = page.locator('[data-notification-feedback]');
            const other = page.locator('input[name="host"]');
            const action = await form.evaluate(element => element.action);
            const unknownMessage = 'Не удалось получить подтверждение. Запрос мог выполниться. Перед повтором проверьте результат операции.';
            const rejectedMessage = 'Операцию отклонил сервер.';
            const successMessage = 'Тестовый ответ, отправки не было.';
            const scenarios = [
                { kind: 'network', message: unknownMessage },
                { kind: 'network', message: unknownMessage, moved: true },
                { kind: 'html', message: unknownMessage },
                { kind: 'rejected', message: rejectedMessage },
                { kind: 'success', message: successMessage },
            ];
            let documentRequests = 0;
            page.on('request', request => { if (request.resourceType() === 'document') documentRequests++; });
            let requests = 0;
            for (const [index, scenario] of scenarios.entries()) {
                let allowResponse;
                const hold = new Promise(resolve => { allowResponse = resolve; });
                let observed;
                const received = new Promise(resolve => { observed = resolve; });
                await page.route(action, async route => {
                    requests++;
                    observed();
                    await hold;
                    if (scenario.kind === 'network') {
                        await route.abort('failed');
                    } else if (scenario.kind === 'html') {
                        await route.fulfill({ status: 502, contentType: 'text/html', body: '<html>Gateway error</html>' });
                    } else if (scenario.kind === 'rejected') {
                        await route.fulfill({ status: 422, json: { status: 'error', message: rejectedMessage } });
                    } else {
                        await route.fulfill({ json: { status: 'ok', message: successMessage } });
                    }
                }, { times: 1 });
                await button.focus();
                await page.keyboard.press('Enter');
                await received;
                try {
                    assert.equal(await button.isDisabled(), true);
                    assert.equal(await form.getAttribute('aria-busy'), 'true');
                    assert.equal(await feedback.getAttribute('data-state'), 'loading');
                    await form.evaluate(element => element.requestSubmit());
                    assert.equal(requests, index + 1);
                    if (scenario.moved) await other.focus();
                } finally {
                    allowResponse();
                }
                await page.waitForFunction(() => {
                    const state = document.querySelector('[data-notification-feedback]')?.dataset.state;
                    return state === 'success' || state === 'error';
                });
                assert.equal(await feedback.getAttribute('data-state'), scenario.kind === 'success' ? 'success' : 'error');
                assert.equal(await feedback.textContent(), scenario.message, `${scenario.kind} at ${width}px`);
                assert.equal(await button.isEnabled(), true);
                assert.equal(await form.getAttribute('aria-busy'), null);
                const expectedFocus = scenario.moved ? other : button;
                assert.equal(await expectedFocus.evaluate(element => element === document.activeElement), true,
                    `Keyboard focus after ${scenario.kind} at ${width}px`);
            }
            assert.equal(requests, scenarios.length);
            assert.equal(documentRequests, 0, 'Notification actions must not reload the document');
        }
        if (process.env.E2E_SCREENSHOT_DIR) {
            mkdirSync(process.env.E2E_SCREENSHOT_DIR, { recursive: true });
            await page.screenshot({ path: resolve(process.env.E2E_SCREENSHOT_DIR, `notifications-${theme}-${width}.png`), fullPage: true });
        }
        assert.deepEqual(errors, []);
        await page.close();
    }
    // Журнал: реальные представления с длинными значениями, пустым результатом и ошибкой фильтра.
    for (const width of [320, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 844 } });
        for (const suffix of ['', '?empty=1']) {
            await page.goto(origin + '/admin/audit' + suffix);
            await checkMobileTables(page);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), true);
            const filterFits = await page.locator('.admin-audit-toolbar').evaluate(form => {
                const b = form.getBoundingClientRect();
                return [...form.querySelectorAll('input:not([type="hidden"]),select,button')].every(el => {
                    const r = el.getBoundingClientRect();
                    return r.width > 0 && r.left >= b.left - 1 && r.right <= b.right + 1;
                });
            });
            assert.equal(filterFits, true);
            assert.equal(await page.locator('#audit-q').inputValue(), 'fixture');
            assert.equal(await page.locator('#audit-outcome').inputValue(), 'failure');
            if (suffix) {
                assert.equal(await page.getByRole('alert').filter({hasText:'Проверка ошибки фильтра'}).isVisible(), true);
                assert.equal(await page.getByText('Записей по выбранным фильтрам нет.').isVisible(), true);
            }
        }
        await page.close();
    }
    assert.equal(writes, 0);
    console.log('Notification layout: desktop/tablet/mobile, light/dark, pinned shell, direct/AJAX/history navigation, contained fields and notification POST feedback passed');
} finally {
    await browser.close();
    await new Promise(resolve => server.close(resolve));
}
