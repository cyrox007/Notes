import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { writeFile, mkdir } from 'node:fs/promises';

const { chromium } = createRequire(import.meta.url)('playwright');
const origin = process.env.E2E_ORIGIN || 'http://127.0.0.1:18093';
const basePath = process.env.E2E_BASE_PATH ?? '/workspace';
assert.equal(process.env.CI, 'true', 'Только одноразовый стенд CI');
assert.equal(origin, 'http://127.0.0.1:18093');
assert.equal(basePath, '/workspace');
assert.ok(['', 'test_'].includes(process.env.DBPREFIX ?? ''));
assert.ok(process.env.E2E_PASSWORD, 'Нет пароля одноразовой учётной записи');
const base = origin + basePath;
const user = 's08-menu-ci';
const control = (step, input) => execFileSync('php', ['tests/support/mobile_module_availability_fixture.php', step], {
    input, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'],
});
const rows = [];
const failures = [];
const notesRoute = [];
let reportNotesRoute;
let current = {step: 'initial', phase: 'fixture-setup'};
let browser;
let original;
let limitedLicense = false;
const phase = name => { current = {...current, phase: name}; };
const failure = error => {
    const cause = error?.cause ?? error;
    const type = cause?.name === 'TimeoutError' ? 'timeout'
        : cause?.code === 'ERR_ASSERTION' ? 'assertion'
        : typeof cause?.status === 'number' ? 'fixture-command' : 'error';
    const entry = {...current, type};
    failures.push(entry);
    // В журнал попадают только имена известных этапов и числовые/логические наблюдения.
    // Сообщения исключений, полное тело ответа, cookies и заголовки не сохраняем.
    console.error('::error::S08_MODULE_MENU ' + JSON.stringify(entry));
};
try {
    original = control('setup');
    phase('browser-start');
    browser = await chromium.launch({headless: true});
    const context = await browser.newContext({
        hasTouch: true, isMobile: true, viewport: {width: 390, height: 844}, deviceScaleFactor: 2,
    });
    const page = await context.newPage();
    phase('login');
    await page.goto(base + '/auth/login/');
    await page.locator('#login').fill(user);
    await page.locator('#password').fill(process.env.E2E_PASSWORD);
    await Promise.all([
        page.waitForURL(url => !url.pathname.includes('/auth/login')),
        page.getByRole('button', {name: 'Войти', exact: true}).click(),
    ]);

    const sidebar = page.locator('#workspaceSidebar');
    const toggle = page.locator('.workspace-mobile-nav__more');
    const mobilePrimary = key => page.locator(`[data-mobile-nav-key="${key}"]`);
    const link = key => sidebar.locator(`[data-nav-key="${key}"]`);
    const notesHref = await link('notes').getAttribute('href');
    assert.ok(notesHref, 'На исходной странице нет ссылки Заметок');
    const notesUrl = new URL(notesHref, page.url());
    assert.equal(notesUrl.origin, origin);
    assert.equal(notesUrl.pathname.replace(/\/$/, ''), basePath + '/notes');
    // Одинаковая авторизованная ссылка до и после смены лицензии. Проверка
    // отдельно от переходов меню: 404 или redirect не маскирует результат.
    reportNotesRoute = async stage => {
        let status = null;
        try {
            const response = await context.request.get(notesUrl.href, {maxRedirects: 0, timeout: 5000});
            status = response.status();
            await response.dispose();
        } catch { /* Нет HTTP-ответа; в отчёте остаётся null. */ }
        notesRoute.push({route: 'notes', stage, status});
    };
    const status = () => page.evaluate(() => ['boards', 'auto'].map(key =>
        !!document.querySelector(`#workspaceSidebar [data-nav-key="${key}"]`)));
    const workerUrl = base + '/service-worker.js';
    const waitForWorker = () => page.waitForFunction(
        url => navigator.serviceWorker.controller?.scriptURL === url, workerUrl, {timeout: 20000});
    const openSidebar = async () => {
        await toggle.waitFor({state: 'visible'});
        if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
        await page.waitForFunction(() => document.getElementById('workspaceSidebar')?.classList.contains('sidebar--open'));
    };
    const assertLiveMenu = async (label, expected) => {
        const menuPhase = current.phase;
        phase(menuPhase + '-visibility');
        current.expected = expected;
        await page.waitForFunction(wanted => ['boards', 'auto'].every((key, index) =>
            !!document.querySelector(`#workspaceSidebar [data-nav-key="${key}"]`) === wanted[index]),
        expected, {timeout: 10000}).catch(async error => {
            current.liveMenu = await status().catch(() => null);
            throw error;
        });
        phase(menuPhase + '-open');
        await openSidebar();
        for (const [i, key] of ['boards', 'auto'].entries()) {
            assert.equal(await link(key).count(), expected[i] ? 1 : 0, label + ': ' + key);
            if (expected[i]) {
                await link(key).waitFor({state: 'visible'});
                assert.equal(new URL(await link(key).getAttribute('href'), page.url()).pathname.replace(/\/$/, ''),
                    basePath + '/' + key, label + ': маршрут ' + key);
            }
        }
        phase(menuPhase + '-close');
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => !document.getElementById('workspaceSidebar')?.classList.contains('sidebar--open'));
        phase(menuPhase + '-worker');
        await waitForWorker();
        const sw = await page.evaluate(async () => ({
            active: navigator.serviceWorker.controller?.state === 'activated',
            cacheCount: (await caches.keys()).length,
        }));
        current.worker = sw;
        assert.deepEqual(sw, {active: true, cacheCount: 0}, label + ': не должно быть кеша приватного меню');
    };
    const freshServerMenu = async (url, label, expected) => {
        const response = await context.request.get(url);
        current.serverStatus = response.status();
        assert.equal(response.status(), 200, label);
        assert.match(response.headers()['cache-control'] ?? '', /\bno-store\b/i, label);
        const html = await response.text();
        const actual = ['boards', 'auto'].map(key => html.includes(`data-nav-key="${key}"`));
        current.serverMenu = actual;
        console.log('S08_MODULE_SERVER ' + JSON.stringify({step: label, expected, actual}));
        assert.deepEqual(actual, expected, label + ': меню свежего серверного ответа');
    };
    const navigate = async (key, label) => {
        // Первичный login/reload может завершить смену URL раньше загрузки
        // defer-скриптов. Не выдаём нативный переход до запуска за вызов AJAX.
        phase('ajax-bootstrap');
        await page.waitForFunction(() => typeof window.wspace?.navigation?.visit === 'function'
            && typeof window.wspace?.page?.mayLeave === 'function', null, {timeout: 15000});
        const primary = mobilePrimary(key);
        const target = await primary.count() ? primary : link(key);
        if (await primary.count()) {
            if (await toggle.getAttribute('aria-expanded') === 'true') await page.keyboard.press('Escape');
            await primary.waitFor({state: 'visible'});
        } else await openSidebar();
        const href = await target.getAttribute('href');
        const url = new URL(href, page.url());
        const received = [];
        phase('ajax-response');
        current.ajax = received;
        const onResponse = item => {
            if (new URL(item.url()).pathname.replace(/\/$/, '') === url.pathname.replace(/\/$/, '')) {
                if (received.length < 6) received.push([item.request().resourceType(), item.status()]);
            }
        };
        page.on('response', onResponse);
        try {
            const response = page.waitForResponse(item =>
                ['xhr', 'fetch'].includes(item.request().resourceType())
                && new URL(item.url()).pathname.replace(/\/$/, '') === url.pathname.replace(/\/$/, ''),
            {timeout: 15000});
            const [ajax] = await Promise.all([response, target.click()]);
            assert.equal(ajax.status(), 200, label + ': AJAX HTTP');
        } catch (error) {
            throw new Error(label + ': мобильный переход ' + key + ', ответы ' + JSON.stringify(received), {cause: error});
        } finally {
            page.off('response', onResponse);
        }
        phase('ajax-url');
        await page.waitForURL(value => value.pathname.replace(/\/$/, '') === url.pathname.replace(/\/$/, ''));
        return url.href;
    };
    const both = [true, true];
    const none = [false, false];
    phase('initial-menu');
    await assertLiveMenu('исходное состояние', both);
    phase('bottom-nav-permissions');
    const dock = page.locator('[data-mobile-bottom-nav]');
    assert.deepEqual(await dock.locator('[data-mobile-nav-key]').evaluateAll(links => links.map(link => link.dataset.mobileNavKey)),
        ['home','notes','tasks'], 'Нижнее меню использует разрешения ограниченной роли; календарь скрыт');
    assert.equal(await dock.locator('[data-mobile-nav-unread]').isVisible(), false);
    const marker = await page.evaluate(() => window.__s08BottomNavDocument = crypto.randomUUID());
    const active = async key => page.waitForFunction(key =>
        document.querySelector('[data-mobile-bottom-nav] [aria-current="page"]')?.dataset.mobileNavKey === key, key);
    await navigate('notes','bottom-nav-notes');await active('notes');
    await navigate('tasks','bottom-nav-tasks');await active('tasks');
    await page.goBack();await active('notes');
    await page.goForward();await active('tasks');
    assert.equal(await page.evaluate(() => window.__s08BottomNavDocument), marker);
    await navigate('home','bottom-nav-home');await active('home');
    const geometry = await dock.boundingBox();
    assert.ok(geometry && geometry.x>=0 && geometry.x+geometry.width<=391 && geometry.y+geometry.height<=845);
    if (process.env.E2E_S08_BOTTOM_ARTIFACTS) {
        await mkdir(process.env.E2E_S08_BOTTOM_ARTIFACTS, {recursive:true});
        await page.screenshot({path: process.env.E2E_S08_BOTTOM_ARTIFACTS+'/installed-bottom-nav-390.png'});
        await openSidebar();
        await page.screenshot({path: process.env.E2E_S08_BOTTOM_ARTIFACTS+'/installed-more-390.png'});
        await page.keyboard.press('Escape');
    }
    console.log('S08_BOTTOM_NAV installed 390px role hidden modules, AJAX/back/forward PASS');

    await reportNotesRoute('before-revoke');

    const steps = [
        ['license-revoke', none], ['license-restore', both],
        ['modules-disable', none], ['modules-enable', both],
        ['acl-revoke', none], ['acl-restore', both],
    ];
    let previous = both;
    for (const [step, expected] of steps) {
        // При повторном запросе в той же сессии проверяем действительно новое решение.
        current = {step, phase: 'fixture-transition', expected};
        if (step === 'license-revoke') limitedLicense = true;
        console.log('S08_MODULE_STAGE ' + step);
        const observed = control(step);
        if (step.startsWith('acl-')) console.log('S08_MODULE_ACL ' + observed);
        if (step.startsWith('license-')) {
            current.license = JSON.parse(observed);
            assert.deepEqual(current.license, {licenseValid: true, notes: true, tasks: true,
                boards: expected[0], auto: expected[1]});
        }
        if (step === 'license-revoke') await reportNotesRoute('after-revoke');
        if (step === 'license-restore') {
            limitedLicense = false;
            await reportNotesRoute('after-restore');
        }
        phase('before-navigation');
        current.liveMenu = await status();
        assert.deepEqual(current.liveMenu, previous, step + ': исходный DOM до следующего запроса');
        // Следующий документ должен быть доступен при любом из шести
        // изменений лицензии, состояния модулей или grants в этой проверке.
        const home = new URL(await link('home').getAttribute('href'), page.url());
        const currentPath = new URL(page.url()).pathname.replace(/\/$/, '');
        const key = currentPath === home.pathname.replace(/\/$/, '') ? 'search' : 'home';
        const url = await navigate(key, step);
        phase('fresh-server');
        await freshServerMenu(url, step, expected);
        phase('mobile-menu');
        await assertLiveMenu(step, expected);
        // Новый документ в том же контролируемом PWA-контексте не должен
        // получить ни старый приватный HTML, ни устаревшие пункты меню.
        phase('pwa-reload');
        await page.reload({waitUntil: 'domcontentloaded'});
        phase('pwa-menu');
        await assertLiveMenu(step + '/PWA reload', expected);
        rows.push({step, mobileAjax: true, freshServer: true, workerControlledReload: true,
            boards: expected[0], auto: expected[1]});
        previous = expected;
    }
    phase('unchanged-notes-route');
    assert.deepEqual(notesRoute.map(item => item.status), [200, 200, 200],
        'Смена разрешений Досок и Авто не должна скрывать Заметки');
} catch (error) {
    failure(error);
} finally {
    phase('license-cleanup');
    try {
        if (limitedLicense) {
            control('license-restore');
            await reportNotesRoute?.('after-cleanup-restore');
        }
    } catch (error) {
        failure(error);
    }
    phase('browser-close');
    try {
        await browser?.close();
    } catch (error) {
        failure(error);
    }
    phase('fixture-cleanup');
    try {
        if (original !== undefined) control('cleanup', original);
    } catch (error) {
        failure(error);
    }
}
const report = {status: failures.length ? 'failed' : 'ok',
    profile: 'Chromium 390×844, touch', browser: browser?.version() ?? null,
    dbprefix: process.env.DBPREFIX ?? '', pwa: 'реальный Service Worker, не нативная установка',
    rows, notesRoute, failures};
if (process.env.E2E_S08_MODULE_RESULT) {
    try {
        await writeFile(process.env.E2E_S08_MODULE_RESULT, JSON.stringify(report, null, 2) + '\n');
    } catch {
        process.exitCode = 1;
        console.error('::error::S08_MODULE_MENU не удалось записать диагностический JSON');
    }
}
console.log('S08_MODULE_MENU ' + JSON.stringify(report));
if (failures.length) process.exitCode = 1;
