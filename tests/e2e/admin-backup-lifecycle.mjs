import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');

const base = process.env.E2E_ORIGIN + process.env.E2E_BASE_PATH;
assert.equal(process.env.CI, 'true');
assert.equal(base, 'http://127.0.0.1:18093/workspace');
const password = process.env.E2E_PASSWORD;
assert.ok(password);
const state = (mode = 'state') => JSON.parse(execFileSync('php',
    ['tests/e2e/admin-backup-fixture.php', mode], { encoding: 'utf8' }));
const initial = state('seed');
assert.equal(initial.firstname, 'До восстановления');
assert.equal(initial.file, 'Исходный файл');
assert.deepEqual(initial.backups, []);
const browser = await chromium.launch({ headless: true });
const errors = [];

async function login(username) {
    const page = await browser.newPage();
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(base + '/auth/login/');
    await page.locator('#login').fill(username);
    await page.locator('#password').fill(password);
    await Promise.all([
        page.waitForURL(url => !url.pathname.includes('/auth/login')),
        page.getByRole('button', { name: 'Войти', exact: true }).click(),
    ]);
    return page;
}

async function withSessionContender(page, operation) {
    if (process.env.E2E_BACKUP_SESSION_PROBE !== '1') return operation();
    const ready = '/tmp/workspace-ajax-browser/updates/.backup-session-probe-ready';
    rmSync(ready, { force: true });
    const contender = page.request.get(base + '/__e2e/backup-session-probe', { timeout: 35000 })
        .then(response => ({ response }), error => ({ error }));
    try {
        const deadline = Date.now() + 5000;
        while (!existsSync(ready)) {
            assert.ok(Date.now() < deadline, 'Параллельный запрос не получил общий барьер');
            await new Promise(resolve => setTimeout(resolve, 25));
        }
        await operation();
        const result = await contender;
        if (result.error) throw result.error;
        assert.equal(result.response.status(), 200, 'Параллельный запрос не прочитал сессию');
        assert.deepEqual(await result.response.json(), { sessionRead: true });
        console.log('Параллельный запрос с той же сессией завершён без взаимной блокировки.');
    } finally {
        await contender;
        rmSync(ready, { force: true });
    }
}

async function submit(page, form, message, type) {
    // Ожидаем ответ сервера и состояние DOM, независимо от AJAX.
    const action = await form.evaluate(el => el.action);
    assert.ok(action.startsWith(base + '/admin/backups/'));
    const response = page.waitForResponse(r => r.url() === action && r.request().method() === 'POST', { timeout: 90000 });
    await form.locator('button[type="submit"]').click();
    assert.ok((await response).status() < 400, 'Ошибка отправки формы резервирования');
    try {
        const expected = page.locator('.admin-page__flash--' + type).filter({ hasText: message });
        // Не ждём ещё 90 секунд после уже показанного отказа операции.
        const failed = page.locator('.admin-page__flash--error').filter({
            hasText: /Создание резервной копии не завершено|Восстановление не завершено/
        });
        if (type === 'success') {
            await expected.or(failed).first().waitFor({ state: 'visible', timeout: 90000 });
            assert.ok(await expected.isVisible(), 'Сервер уже отклонил операторскую операцию');
        } else {
            await expected.waitFor({ state: 'visible', timeout: 90000 });
        }
    } catch (error) {
        // Только фиксированные сообщения интерфейса, без HTML, токенов,
        // содержимого резервной копии или произвольного текста исключения PHP.
        const flags = await page.locator('.admin-page__flash--error').evaluateAll(elements => ({
            creationFailed: elements.some(el => el.textContent.includes('Создание резервной копии не завершено')),
            reauthenticationFailed: elements.some(el => el.textContent.includes('Неверный текущий пароль')),
            verificationFailed: elements.some(el => el.textContent.includes('Резервная копия повреждена')),
        }));
        console.error('Диагностика формы резервирования:', JSON.stringify(flags));
        throw error;
    }
}

// Сервер получает настоящий POST; браузер теряет только его ответ.
async function loseOperatorResponse(page, form) {
    const action = await form.evaluate(el => el.action);
    const token = await form.locator('[name=operation_token]').inputValue();
    assert.match(token, /^[a-f0-9]{64}$/);
    let attempts = 0, status = 0;
    const handler = async route => {
        if (route.request().method() !== 'POST') return route.continue();
        attempts++;
        const response = await route.fetch({ maxRedirects: 0, maxRetries: 0, timeout: 90000 });
        status = response.status();
        await route.abort('connectionreset');
    };
    await page.route(action, handler);
    try {
        const failed = page.waitForEvent('requestfailed', {
            predicate: r => r.method() === 'POST' && r.url() === action,
            timeout: 90000
        });
        await form.locator('button[type="submit"]').click();
        await failed;
        await form.locator('[data-operator-review]').waitFor({ state: 'visible' });
        assert.ok([302, 303].includes(status), 'Сервер не завершил POST штатным перенаправлением');
        assert.equal(await form.locator('button[type="submit"]').isDisabled(), true);
        assert.equal(await form.locator('[name=current_password]').inputValue(), '');
        if (await form.locator('[name=confirmation]').count()) {
            assert.equal(await form.locator('[name=confirmation]').inputValue(), '');
        }
        assert.equal(await page.locator('.admin-page__flash--success').count(), 0);
        assert.equal(await form.evaluate(el => window.wspace.navigation.submit(el)), false);
        assert.equal(attempts, 1);
        return { action, token };
    } finally {
        await page.unroute(action, handler);
    }
}

async function rejectReplay(page, operation, extra, expected) {
    const csrf = await page.locator('#csrf-token-template').evaluate(el =>
        el.content.querySelector('input[name="csrf_token"]')?.value);
    assert.ok(csrf);
    const response = await page.request.post(operation.action, {
        form: { csrf_token: csrf, current_password: password, operation_token: operation.token, ...extra },
        maxRedirects: 0, timeout: 90000
    });
    assert.ok([302, 303].includes(response.status()));
    assert.equal(await page.evaluate(url => window.wspace.navigation.visit(url), base + '/admin/backups'), true);
    await page.locator('.admin-page__flash--error').filter({ hasText: 'Запрос уже использован или устарел' }).waitFor();
    assert.deepEqual(state(), expected, 'Повтор старой формы изменил БД, файл или состав копий');
}

try {
    const page = await login(process.env.E2E_USER);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(base + '/admin/settings');
    const link = page.getByRole('navigation', { name: 'Разделы админпанели' })
        .getByRole('link', { name: 'Резервные копии', exact: true });
    assert.ok((await link.getAttribute('href')).startsWith('/workspace/admin/backups'));
    await link.click();
    await page.getByRole('heading', { name: 'Резервные копии и восстановление' }).waitFor();
    await page.getByText('Завершённых резервных копий пока нет.', { exact: true }).waitFor();
    const create = page.locator('form[action$="/backups/create/"], form[action$="/backups/create"]');
    await create.locator('[name=current_password]').fill('неверный пароль');
    await submit(page, create, 'Неверный текущий пароль', 'error');
    assert.deepEqual(state().backups, []);
    await create.locator('[name=current_password]').fill(password);
    let createOperation;
    await withSessionContender(page, async () => { createOperation = await loseOperatorResponse(page, create); });
    const copied = state();
    await create.locator('[data-operator-review] a').click();
    await page.locator('.admin-page__flash--success').filter({ hasText: 'Резервная копия создана и проверена' }).waitFor();
    await rejectReplay(page, createOperation, {}, copied);
    assert.equal(copied.backups.length, 1);
    const id = copied.backups[0];
    assert.match(id, /^operator-\d{8}-\d{6}-[a-f0-9]{16}$/);
    const entry = () => page.locator('.admin-backups__entry').filter({ hasText: id });
    const verify = () => entry().locator('form[action$="/backups/verify/"], form[action$="/backups/verify"]');
    await submit(page, verify(), 'Контроль целостности копии пройден', 'success');

    // Каждая роль отправляет собственный CSRF, а не токен суперпользователя.
    for (const username of [process.env.E2E_TARGET_USER, 'backup-regular-admin']) {
        const denied = await login(username);
        const token = await denied.locator('#csrf-token-template').evaluate(el =>
            el.content.querySelector('input[name="csrf_token"]')?.value);
        assert.ok(token, 'Нет CSRF-токена собственной сессии');
        const get = await denied.request.get(base + '/admin/backups', { maxRedirects: 0 });
        assert.ok([302, 303, 403].includes(get.status()), 'Недопустимый доступ к списку');
        for (const action of ['create', 'verify', 'restore']) {
            const response = await denied.request.post(base + '/admin/backups/' + action, {
                form: { csrf_token: token, backup_id: id, current_password: password, confirmation: 'ВОССТАНОВИТЬ' },
                maxRedirects: 0,
            });
            assert.ok([302, 303, 403].includes(response.status()), 'Недопустимый доступ к операции');
            assert.deepEqual(state().backups, [id]);
        }
        await denied.context().close();
    }

    const changed = state('mutate');
    assert.equal(changed.firstname, 'После копирования');
    assert.equal(changed.file, null);
    const copyFile = '/tmp/workspace-ajax-browser/admin-backups/' + id + '/private/backup-browser-probe.txt';
    const original = readFileSync(copyFile);
    try {
        writeFileSync(copyFile, 'Повреждённая копия');
        await submit(page, verify(), 'Резервная копия повреждена', 'error');
        assert.deepEqual(state(), changed);
    } finally {
        writeFileSync(copyFile, original);
    }

    const restore = () => entry().locator('form[action$="/backups/restore/"], form[action$="/backups/restore"]');
    await entry().locator('summary').click();
    await restore().locator('[name=current_password]').fill(password);
    await restore().locator('[name=confirmation]').fill('ВОССТАНОВИТЬ');
    let restoreOperation;
    await withSessionContender(page, async () => { restoreOperation = await loseOperatorResponse(page, restore()); });
    const restored = state();
    await restore().locator('[data-operator-review] a').click();
    await page.locator('.admin-page__flash--success').filter({ hasText: 'Данные восстановлены. Защитная копия' }).waitFor();
    await rejectReplay(page, restoreOperation, { backup_id: id, confirmation: 'ВОССТАНОВИТЬ' }, restored);
    assert.equal(restored.firstname, initial.firstname);
    assert.equal(restored.file, initial.file);
    assert.equal(restored.version, initial.version);
    assert.equal(restored.version_hash, initial.version_hash);
    assert.equal(restored.backups.length, 2);
    const safety = restored.backups.find(name => name.startsWith('safety-'));
    assert.ok(safety);
    await page.locator('.admin-backups__entry').filter({ hasText: safety }).getByText('Защитная копия', { exact: true }).waitFor();
    assert.deepEqual(errors, []);
    console.log('Резервирование через браузер: создание, проверка, две запрещённые роли, повреждение, восстановление БД и файла, защитная копия, неизменная версия, потеря ответа и запрет повторной записи.');
} finally {
    await browser.close();
}
