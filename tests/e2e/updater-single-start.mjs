import { createRequire } from 'node:module';
import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const browser = await chromium.launch({ headless: true,
    ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH ? { executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH } : {}) });
try {
    const page = await browser.newPage();
    let starts = 0, steps = 0, confirmations = 0, statusReads = 0;
    let loseStartResponse = false;
    let stepMode = 'committed', scenarioSteps = 0;
    page.on('dialog', async dialog => { confirmations++; await dialog.accept(); });
    await page.route('http://updater.test/**', async route => {
        const pathname = new URL(route.request().url()).pathname;
        if (pathname === '/admin/updates') {
            assert.equal(route.request().method(), 'GET');
            statusReads++;
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body: '<h1>Локальное состояние</h1>' });
        }
        if (pathname === '/start') {
            assert.equal(route.request().method(), 'POST');
            starts++;
            await new Promise(resolve => setTimeout(resolve, 100));
            if (loseStartResponse) return route.abort('failed');
            return route.fulfill({ json: { success: true, result: { status: 'in_progress', progress: 20,
                transaction_id: 'browser-test-transaction', continuation_token: 'test-only',
                continuation_url: '/step' } } });
        }
        if (pathname === '/step') {
            steps++;
            scenarioSteps++;
            assert.equal(route.request().method(), 'POST');
            assert.equal(route.request().headers()['x-workspace-update-transaction'], 'browser-test-transaction');
            assert.equal(route.request().headers()['x-workspace-update-token'], 'test-only');
            if (stepMode === 'step_lost' && scenarioSteps === 1
                || stepMode === 'final_lost' && scenarioSteps === 2) {
                return route.abort('failed');
            }
            if (stepMode === 'final_lost' && scenarioSteps === 3) {
                return route.fulfill({ status: 403, json: { success: false,
                    error: 'continuation_invalid', retryable: false } });
            }
            if (stepMode === 'step_lost' && scenarioSteps === 2
                || stepMode === 'final_lost' && scenarioSteps === 1) {
                return route.fulfill({ json: { success: true, result: { status: 'in_progress', progress: 75 } } });
            }
            return route.fulfill({ json: { success: true, result: {
                status: stepMode === 'recovered' ? 'recovered' : 'committed', progress: 100
            } } });
        }
        return route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<main class="admin-page">
            <div data-update-progress hidden><strong data-update-progress-title></strong>
            <p data-update-progress-message></p><progress data-update-progress-bar max="100"></progress>
            <p data-update-review hidden><a href="/admin/updates">Проверить состояние установки</a></p></div>
            <form data-update-install-form data-update-web-mode="true" data-update-web-confirm="Install?"
                data-update-start-url="/start" data-update-step-url="/step">
                <button type="submit">Install</button></form></main>` });
    });
    async function openFixture() {
        scenarioSteps = 0;
        await page.goto('http://updater.test/');
        await page.evaluate(() => {
            // Фиксируем каждое изменение заголовка, включая синхронные промежуточные.
            window.updateProgressTitles = [];
            const title = document.querySelector('[data-update-progress-title]');
            const descriptor = Object.getOwnPropertyDescriptor(Node.prototype, 'textContent');
            Object.defineProperty(title, 'textContent', {
                get() { return descriptor.get.call(this); },
                set(value) {
                    window.updateProgressTitles.push(String(value));
                    descriptor.set.call(this, value);
                }
            });
            window.wspace = { page: { register(_key, initialize) {
                const scope = { listen: (target, name, callback) => target.addEventListener(name, callback),
                    onInit: callback => callback(), setTimeout: () => {}, refresh: () => {} };
                initialize(scope); initialize(scope);
            } } };
        });
        await page.addScriptTag({ path: path.join(root, 'assets/js/update-web-runner.js') });
        await page.addScriptTag({ path: path.join(root, 'modules/admin/assets/admin-updates.js') });
    }
    await openFixture();
    await page.evaluate(() => {
        const form = document.querySelector('form');
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    });
    await page.waitForFunction(() => document.querySelector('[data-update-progress-title]').textContent === 'Установка завершена');
    assert.equal(starts, 1); assert.equal(steps, 1); assert.equal(confirmations, 1);
    await page.evaluate(async () => {
        const form = document.querySelector('form');
        await Promise.all([window.wspace.updateWebRunner.run(form), window.wspace.updateWebRunner.run(form)]);
    });
    assert.equal(starts, 2); assert.equal(steps, 2);
    assert.equal(await page.getByRole('link', { name: 'Проверить состояние установки' }).count(), 0);
    console.log('PASS: duplicate handlers and submissions start once; concurrent runners share one transaction');

    loseStartResponse = true;
    await page.setViewportSize({ width: 320, height: 720 });
    await openFixture();
    await page.getByRole('button', { name: 'Install' }).click();
    await page.waitForFunction(() => document.querySelector('[data-update-progress-title]').textContent
        === 'Результат установки не подтверждён', null, { timeout: 5000 });
    const review = page.getByRole('link', { name: 'Проверить состояние установки' });
    assert.equal(await review.isVisible(), true);
    assert.match(await page.locator('[data-update-progress-message]').textContent(), /Не запускайте установку повторно/);
    assert.equal(await page.getByRole('button', { name: 'Требуется повторная проверка' }).isDisabled(), true);
    assert.equal(starts, 3); assert.equal(steps, 2); assert.equal(statusReads, 0);
    await page.evaluate(() => document.querySelector('form').dispatchEvent(
        new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(starts, 3); assert.equal(confirmations, 2);
    await Promise.all([page.waitForURL('**/admin/updates'), review.press('Enter')]);
    assert.equal(statusReads, 1); assert.equal(starts, 3); assert.equal(steps, 2);
    console.log('PASS: ambiguous start outcome offers one read, no repeat POST');

    loseStartResponse = false;
    stepMode = 'step_lost';
    await openFixture();
    await page.getByRole('button', { name: 'Install' }).click();
    await page.waitForFunction(() => document.querySelector('[data-update-progress-title]').textContent
        === 'Установка завершена', null, { timeout: 8000 });
    assert.equal(starts, 4);
    assert.equal(scenarioSteps, 3);
    assert.ok((await page.evaluate(() => window.updateProgressTitles)).includes('Установка выполняется — 75%'));
    console.log('PASS: interrupted step resumes the same transaction, no second start');

    stepMode = 'final_lost';
    await openFixture();
    await page.getByRole('button', { name: 'Install' }).click();
    await page.waitForFunction(() => document.querySelector('[data-update-progress-title]').textContent
        === 'Результат установки не подтверждён', null, { timeout: 8000 });
    assert.equal(starts, 5);
    assert.equal(scenarioSteps, 3);
    assert.equal(await page.locator('[data-update-progress-bar]').evaluate(el => el.value), 75);
    assert.ok(!(await page.evaluate(() => window.updateProgressTitles)).includes('Установка завершена'));
    assert.equal(await page.getByRole('button', { name: 'Требуется повторная проверка' }).isDisabled(), true);
    await page.evaluate(() => document.querySelector('form').dispatchEvent(
        new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(starts, 5);
    await Promise.all([page.waitForURL('**/admin/updates'), page.getByRole('link', {
        name: 'Проверить состояние установки'
    }).press('Enter')]);
    assert.equal(statusReads, 2);
    assert.equal(starts, 5);
    console.log('PASS: lost final response preserves progress and offers read-only review');

    stepMode = 'recovered';
    await openFixture();
    await page.getByRole('button', { name: 'Install' }).click();
    await page.waitForFunction(() => document.querySelector('[data-update-progress-title]').textContent
        === 'Обновление требует повторной проверки');
    assert.equal(starts, 6);
    assert.equal(scenarioSteps, 1);
    assert.ok(!(await page.evaluate(() => window.updateProgressTitles)).includes('Установка завершена'));
    console.log('PASS: rollback at 100% is never announced as a successful installation');
} finally { await browser.close(); }
