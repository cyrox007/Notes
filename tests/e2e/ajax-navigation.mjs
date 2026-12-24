import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import assert from 'node:assert/strict';
const { chromium } = createRequire(import.meta.url)('playwright');
const sections = ['home', 'notes', 'tasks', 'calendar', 'files', 'profile', 'admin', 'messenger'];
let version = 0;
let mutations = 0;
let csrf = '';
const traceRequests = [];
const moduleCode = `window.wspace.page.register('fixture-module',scope=>{
 window.initializations=(window.initializations||0)+1;
 scope.listen(document,'fixture-action',()=>window.actions=(window.actions||0)+1);
 scope.onDispose(()=>window.disposals=(window.disposals||0)+1);
});`;
const server = createServer(async (request, response) => {
    const url = new URL(request.url, 'http://localhost');
    if (url.pathname === '/favicon.ico') { response.writeHead(204); response.end(); return; }
    if (url.pathname.includes('/attachment/') || url.pathname === '/files/published/test' || url.pathname === '/messenger/media/test') {
        response.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Disposition': 'attachment; filename="fixture.txt"' });
        response.end('download fixture'); return;
    }
    if (url.pathname.startsWith('/assets/js/')) {
        response.setHeader('Content-Type', 'application/javascript');
        response.end(readFileSync(resolve('.' + url.pathname))); return;
    }
    if (url.pathname === '/module.js') {
        response.setHeader('Content-Type', 'application/javascript'); response.end(moduleCode); return;
    }
    if (url.pathname === '/late.js') {
        response.setHeader('Content-Type', 'application/javascript');
        setTimeout(() => response.end("window.wspace.page.register('late-module',scope=>{const button=document.querySelector('#late-button');if(button)button.addEventListener('click',()=>window.lateClicks=(window.lateClicks||0)+1);});"), 400);
        return;
    }
    if (url.pathname === '/module.css') {
        response.setHeader('Content-Type', 'text/css'); response.end('main{min-height:150px;width:120px}'); return;
    }
    if (url.pathname === '/layout.css') {
        response.setHeader('Content-Type', 'text/css');
        setTimeout(() => response.end('main{width:auto}'), 200); return;
    }
    if (url.pathname === '/api/calendar/events' || url.pathname === '/files/quota') {
        const id = request.headers['x-notes-request-id'] || '';
        traceRequests.push({ module: url.pathname === '/files/quota' ? 'files' : 'calendar', id });
        const mode = url.searchParams.get('mode');
        const status = mode === 'server' ? 503 : 200;
        if (['broken-body', 'slow-body'].includes(mode)) {
            response.writeHead(200, { 'Content-Type': 'application/json', 'X-Notes-Request-ID': id,
                'Content-Length': 1024 });
            response.write('{"partial":');
            setTimeout(() => {
                if (response.destroyed) return;
                if (mode === 'broken-body') response.destroy();
                else response.end('true}');
            }, 170);
            return;
        }
        const send = () => {
            if (response.destroyed) return;
            response.writeHead(status, { 'Content-Type': 'application/json', 'X-Notes-Request-ID': id });
            response.end(mode === 'invalid' ? '{invalid' : '{"secret":"body-not-for-diagnostics"}');
        };
        if (url.searchParams.get('mode') === 'slow') setTimeout(send, 170);
        else send();
        return;
    }
    if (url.pathname === '/tasks/create') {
        let body = ''; for await (const chunk of request) body += chunk;
        if (!body.includes(csrf) || request.headers['x-csrf-token'] !== csrf) { console.error('Fixture CSRF mismatch', csrf, request.headers['x-csrf-token'], body.slice(0, 400)); response.writeHead(403); response.end('CSRF failed'); return; }
        mutations++; response.writeHead(303, { Location: '/tasks/' }); response.end(); return;
    }
    if (url.pathname === '/redirect-messenger/') { response.writeHead(302,{Location:'/messenger/'}); response.end(); return; }
    const section = url.pathname.split('/')[1] || 'home';
    const nonce = 'server-nonce-' + (++version);
    csrf = 'csrf-' + version;
    response.setHeader('Content-Type', 'text/html; charset=utf-8');
    response.setHeader('Content-Security-Policy', `default-src 'self'; script-src 'self' 'nonce-${nonce}'${section==='messenger'?" 'wasm-unsafe-eval'":''}; style-src 'self' 'nonce-${nonce}'; connect-src 'self'`);
    response.end(`<!doctype html><title>${section}</title>
      <link rel="stylesheet" data-workspace-module-style href="/module.css?section=${section}">
      <template id="csrf-token-template"><input name="csrf_token" value="${csrf}"></template>
      <script data-workspace-runtime nonce="${nonce}">window.wspaceRuntime={basePath:''};window.wspace=window.wspace||{};window.instance=window.instance||crypto.randomUUID();</script>
      <script src="/assets/js/page-runtime.js"></script>
      <script src="/assets/js/common.js" defer></script>
      <script src="/assets/js/feedback.js" defer></script>
      <script src="/assets/js/navigation.js" defer></script>
      <link data-workspace-module-style rel="stylesheet" href="/layout.css?section=${section}">
      <script data-workspace-module-script src="/module.js" defer></script>
      ${section === 'notes' ? '<script data-workspace-module-script src="/late.js" defer></script>' : ''}
      <body data-workspace-section="${section}"><header id="header">Оболочка</header><button data-sidebar-toggle>Меню</button><nav id="workspaceSidebar" class="sidebar">${sections.map(name => `<a href="/${name}/" data-nav-key="${name}" class="${section === name ? 'active' : ''}">${name}</a>`).join('')}</nav>
      <main id="main-content" tabindex="-1"><h1>${section}</h1><p id="mutations">${mutations}</p>${section === 'notes' ? '<button id="late-button">Действие модуля</button>' : ''}
      <form action="/tasks/create" method="post"><input name="title" required value="Тест"><button name="action" value="create">Создать</button></form>
      <script nonce="${nonce}">window.wspace.page.register('fixture-inline',scope=>{window.inlineRuns=(window.inlineRuns||0)+1;});</script>
      <script>window.untrustedScriptExecuted=true;</script></main></body>`);
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ headless: true, ...(process.env.E2E_CHROMIUM_PATH ? { executablePath: process.env.E2E_CHROMIUM_PATH } : {}) });
try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => { if (message.type() === 'error') console.error(message.text()); });
    await page.goto(origin + '/home/');
    const instance = await page.evaluate(() => window.instance);
    await page.locator('[data-sidebar-toggle]').click();
    assert.equal(await page.locator('body').evaluate(body => body.classList.contains('sidebar-is-collapsed')), true);
    await page.evaluate(() => {
        window.narrowFrames = 0;
        const measure = () => {
            if (document.querySelector('main').getBoundingClientRect().width < 500) window.narrowFrames++;
            window.layoutFrame = requestAnimationFrame(measure);
        };
        window.layoutFrame = requestAnimationFrame(measure);
    });
    let visits = 1;
    for (const section of [...sections.slice(1).filter(section => section !== 'messenger'), 'tasks', 'notes', 'tasks']) {
        await page.locator(`a[data-nav-key="${section}"]`).click();
        if (section === 'notes') {
            await page.waitForURL(url => url.pathname === '/notes/');
            assert.equal(await page.locator('#main-content').evaluate(main => main.inert), false, 'The editor URL became current before its controls were ready');
            const previous = await page.evaluate(() => window.lateClicks || 0);
            await page.locator('#late-button').click();
            assert.equal(await page.evaluate(() => window.lateClicks), previous + 1, 'Click was lost while a module script was loading');
        }
        await page.waitForFunction(section => document.body.dataset.workspaceSection === section && !document.documentElement.classList.contains('workspace-navigating'), section);
        visits++;
        assert.equal(await page.evaluate(() => window.instance), instance);
        assert.equal(await page.locator('h1').innerText(), section);
        assert.equal(await page.locator('body').evaluate(body => body.classList.contains('sidebar-is-collapsed')), true, 'AJAX navigation lost the collapsed sidebar offset');
        assert.equal(await page.locator('#workspaceSidebar').evaluate(sidebar => sidebar.classList.contains('sidebar--collapsed')), true);
        assert.equal(await page.evaluate(() => window.initializations), visits);
        assert.equal(await page.evaluate(() => window.inlineRuns), visits);
        assert.equal(await page.locator('link[data-workspace-module-style]').count(), 2);
        await page.evaluate(() => document.dispatchEvent(new Event('fixture-action')));
        assert.equal(await page.evaluate(() => window.actions), visits - 1);
    }
    await page.getByRole('button', { name: 'Создать' }).evaluate(button => { button.click(); button.click(); });
    await page.waitForFunction(() => document.querySelector('#mutations')?.textContent === '1');
    assert.equal(await page.evaluate(() => window.instance), instance);
    assert.equal(mutations, 1);
    assert.equal(await page.evaluate(() => window.untrustedScriptExecuted), undefined);
    assert.equal(await page.evaluate(() => window.narrowFrames), 0, 'The page shrank while only part of its styles had loaded');
    for (const path of ['/notes/attachment/test', '/notes/published/test/attachment/test', '/notes/shared/test/attachment/test', '/files/published/test', '/messenger/media/test']) {
        await page.evaluate(path => { const link = document.createElement('a'); link.id = 'fixture-download'; link.href = path; link.textContent = 'Вложение'; document.querySelector('main').append(link); }, path);
        const download = page.waitForEvent('download');
        await page.locator('#fixture-download').click();
        assert.equal((await download).suggestedFilename(), 'fixture.txt');
        assert.equal(await page.evaluate(() => window.instance), instance);
        await page.locator('#fixture-download').evaluate(link => link.remove());
    }
    const beforeHistory = version;
    await page.goBack();
    await page.waitForFunction(() => document.body.dataset.workspaceSection === 'notes');
    assert.ok(version > beforeHistory, 'История не запросила актуальную страницу у сервера');
    await page.goForward();
    await page.waitForFunction(() => document.body.dataset.workspaceSection === 'tasks');
    assert.equal(await page.evaluate(() => window.instance), instance);
    assert.equal(await page.locator('body').evaluate(body => body.classList.contains('sidebar-is-collapsed')), true, 'History navigation lost the collapsed sidebar offset');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.waitForFunction(() => !document.body.classList.contains('sidebar-is-collapsed'));
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.waitForFunction(() => document.body.classList.contains('sidebar-is-collapsed'));
    await page.locator('[data-sidebar-toggle]').click();
    await page.locator('a[data-nav-key="calendar"]').click();
    await page.waitForURL('**/calendar/');
    assert.equal(await page.locator('body').evaluate(body => body.classList.contains('sidebar-is-collapsed')), false, 'Expanded sidebar state was not preserved');
    const calendarUrl = page.url();
    const failingLink = page.locator('a[data-nav-key="tasks"]');
    const failingPath = url => url.pathname === '/tasks/';
    const failRequest = route => route.abort('failed');
    await page.route(failingPath, failRequest);
    try {
        await failingLink.press('Enter');
        const alert = page.getByRole('alert').getByText('Не удалось связаться с сервером. Проверьте подключение к сети.');
        await alert.waitFor();
        await page.waitForFunction(() => !document.querySelector('#main-content').hasAttribute('aria-busy'));
        assert.equal(page.url(), calendarUrl);
        assert.equal(await page.locator('h1').innerText(), 'calendar');
        assert.equal(await page.evaluate(() => window.instance), instance);
        assert.equal(await failingLink.evaluate(link => document.activeElement === link), true);
    } finally { await page.unroute(failingPath, failRequest); }
    await failingLink.press('Enter');
    await page.waitForURL('**/tasks/');
    assert.equal(await page.evaluate(() => window.instance), instance);
    assert.deepEqual(errors, []);

    // Отдельная политика документа Messenger: проверяем новый document в обе
    // стороны, обычный AJAX остаётся обязательным для прочих разделов.
    async function crossBoundary(action, section, previous) {
        const [response] = await Promise.all([
            page.waitForResponse(r => r.request().isNavigationRequest() && new URL(r.url()).pathname === `/${section}/`),
            action(),
        ]);
        assert.equal(response.status(),200);
        await page.waitForFunction(section => document.body?.dataset.workspaceSection===section && Boolean(window.wspace?.navigation),section);
        const current = await page.evaluate(() => window.instance);
        assert.notEqual(current,previous,'Messenger boundary retained the previous document');
        const policy = response.headers()['content-security-policy'] || '';
        assert.equal(policy.includes(" 'wasm-unsafe-eval'"),section==='messenger');
        assert.equal(policy.includes(" 'unsafe-eval'"),false);
        return current;
    }
    let documentInstance=await crossBoundary(()=>page.locator('a[data-nav-key="messenger"]').click(),'messenger',instance);
    documentInstance=await crossBoundary(()=>page.locator('a[data-nav-key="tasks"]').click(),'tasks',documentInstance);
    await page.locator('a[data-nav-key="calendar"]').click();
    await page.waitForURL('**/calendar/');
    assert.equal(await page.evaluate(()=>window.instance),documentInstance,'Other module lost AJAX after leaving Messenger');
    // Серверный редирект также не должен подменять политику текущего документа.
    await page.evaluate(()=>{const link=document.createElement('a');link.id='fixture-messenger-redirect';link.href='/redirect-messenger/';link.textContent='Messenger';document.querySelector('main').append(link);});
    documentInstance=await crossBoundary(()=>page.locator('#fixture-messenger-redirect').click(),'messenger',documentInstance);
    documentInstance=await crossBoundary(()=>page.locator('a[data-nav-key="home"]').click(),'home',documentInstance);
    assert.deepEqual(errors,[]);

    // Тот же транспорт работает без наблюдения по умолчанию.
    await page.evaluate(() => fetch('/api/calendar/events'));
    assert.equal(traceRequests.at(-1).id, '');

    for (const width of [390, 1440]) {
    const diagnosticPage = await browser.newPage({ viewport: { width, height: 844 } });
    const trace = [];
    diagnosticPage.on('console', message => {
        const line = message.text();
        if (line.startsWith('[Notes mobile HTTP] ')) trace.push(JSON.parse(line.slice('[Notes mobile HTTP] '.length)));
    });
    await diagnosticPage.addInitScript(() => sessionStorage.setItem('notes.mobileHttpDiagnostics', '1'));
    await diagnosticPage.goto(origin + '/home/');
    const endpoint = '/api/calendar/events?private=event-title-not-for-diagnostics';
    const filesTimeoutLog = diagnosticPage.waitForEvent('console', {
        predicate: message => message.text().startsWith('[Notes mobile HTTP] ')
            && message.text().includes('"module":"files"') && message.text().includes('"outcome":"timeout"'),
    });
    await diagnosticPage.evaluate(async endpoint => {
        await (await fetch(endpoint + '&mode=server')).json();
        const controller = new AbortController();
        const read = fetch(endpoint + '&mode=slow', { signal: controller.signal }).catch(() => undefined);
        setTimeout(() => controller.abort('private-cancel-reason'), 25);
        await read;
        await new Promise(resolve => {
            const xhr = new XMLHttpRequest();
            xhr.open('GET', '/files/quota?mode=slow&private=file-title-not-for-diagnostics');
            xhr.timeout = 20;
            xhr.addEventListener('loadend', resolve, { once: true });
            xhr.send();
        });
    }, endpoint);
    // В браузере await в пользовательском loadend может возобновиться до обработчика диагностики.
    await filesTimeoutLog;
    await diagnosticPage.evaluate(async () => (await fetch('/files/quota')).json());
    const failed = route => route.abort('failed');
    const failedUrl = url => url.searchParams.has('offline');
    await diagnosticPage.route(failedUrl, failed);
    await diagnosticPage.evaluate(endpoint => fetch(endpoint + '&offline=1').catch(() => undefined), endpoint);
    await diagnosticPage.unroute(failedUrl, failed);
    const recoveryLog = diagnosticPage.waitForEvent('console', {
        predicate: message => message.text().startsWith('[Notes mobile HTTP] ')
            && message.text().includes('"module":"calendar"') && message.text().includes('"recovered":true'),
    });
    await diagnosticPage.evaluate(async endpoint => (await fetch(endpoint)).json(), endpoint);
    await recoveryLog;

    await diagnosticPage.evaluate(async endpoint => {
        const consume = async (mode, signal) => {
            try { await (await fetch(endpoint + '&mode=' + mode, {signal})).json(); } catch (_) {}
        };
        await consume('broken-body');
        await consume('invalid');
        const controller = new AbortController();
        const response = await fetch(endpoint + '&mode=slow-body', {signal: controller.signal});
        const reading = response.json().catch(() => undefined);
        controller.abort();
        await reading;
        await consume('slow-body', AbortSignal.timeout(60));
        await consume('success');
        const preview = await fetch('/files/quota');
        await preview.text();
        const untouched = await fetch('/files/quota');
        const reader = untouched.body.getReader();
        while (!(await reader.read()).done) {} // поток не заменяется диагностикой
    }, endpoint);
    const terminal = trace.filter(entry => entry.phase === 'complete');
    assert.deepEqual(terminal.map(entry => [entry.module, entry.outcome, entry.status, entry.recovered]), [
        ['calendar', 'http_error', 503, false],
        ['calendar', 'client_abort', null, false],
        ['files', 'timeout', null, false],
        ['files', 'http_ok', 200, true],
        ['calendar', 'network_error', null, false],
        ['calendar', 'http_ok', 200, true],
        ['calendar', 'body_error', 200, false],
        ['calendar', 'invalid_body', 200, false],
        ['calendar', 'client_abort', 200, false],
        ['calendar', 'timeout', 200, false],
        ['calendar', 'http_ok', 200, true],
        ['files', 'http_ok', 200, false],
    ]);
    const seen = new Set(traceRequests.map(entry => entry.id));
    assert.ok(trace.every(entry => /^[0-9a-f]{32}$/.test(entry.request_id) && entry.duration_ms >= 0));
    assert.equal(new Set(terminal.map(entry => entry.request_id)).size, terminal.length);
    assert.ok(terminal.filter(entry => entry.status === 200).every(entry =>
        trace.findIndex(item => item.phase === 'headers' && item.request_id === entry.request_id) < trace.indexOf(entry)));
    const streamed = traceRequests.at(-1).id;
    assert.ok(trace.some(entry => entry.request_id === streamed && entry.phase === 'headers'));
    assert.ok(!terminal.some(entry => entry.request_id === streamed));
    assert.ok(trace.filter(entry => entry.status !== null).every(entry => entry.echoed && seen.has(entry.request_id)));
    assert.ok(!JSON.stringify(trace).match(/not-for-diagnostics|private-cancel-reason|\/api\/calendar|\/files\/quota/));
    await diagnosticPage.close();
    }
    console.log('AJAX: all module navigation, lifecycle cleanup, HTML forms, CSRF rotation, CSP, back/forward passed');
} finally {
    await browser.close();
    await new Promise(resolve => server.close(resolve));
}
