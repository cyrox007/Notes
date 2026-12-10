import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { writeFile } from 'node:fs/promises';

const { chromium } = createRequire(import.meta.url)('playwright');
const base = (process.env.E2E_ORIGIN || 'http://127.0.0.1:18093') + (process.env.E2E_BASE_PATH || '/workspace');
const marker = 'Messenger-12-' + Date.now();
const channel = process.env.E2E_BROWSER_CHANNEL;
const executablePath = process.env.E2E_CHROMIUM_PATH;
const textOnly = process.env.E2E_MESSENGER_TEXT_ONLY === '1';
const brand = process.env.E2E_MESSENGER_BRAND;
assert.ok(!(channel && executablePath), 'Укажите либо канал, либо исполняемый файл');
const browser = await chromium.launch({ headless: true, ...(channel ? { channel } : {}), ...(executablePath ? { executablePath } : {}) });
const contexts = [await browser.newContext(), await browser.newContext()];
const pages = await Promise.all(contexts.map(context => context.newPage()));
const errors = [];

async function signIn(page, username) {
    page.on('pageerror', error => { errors.push(error.message); console.log('[Ошибка страницы]', error.message); });
    page.on('framenavigated', frame => { if (frame === page.mainFrame()) console.log('[Переход страницы]', frame.url()); });
    // Не выводим диагностические URL с подписанными WebSocket-билетами.
    page.on('console', message => { if (message.type() === 'warning' || message.type() === 'error') console.log('[Консоль]', message.type(), message.text().replace(/([?&]ticket=)[^\s'"&]+/g, '$1[скрыто]').slice(0, 500)); });
    page.on('response', async response => {
        if (!response.url().includes('/messenger/realtime/action')) return;
        const action = new URLSearchParams(response.request().postData() || '').get('action') || '?';
        let result = {};
        try { result = await response.json(); } catch (_) { /* Необязательный ответ. */ }
        const codes = (result.events || []).map(event => event.action || '?');
        console.log('Действие Messenger:', action, 'HTTP', response.status(),
            'результат', result.status || '?', 'события', codes.join(','));
    });
    await page.goto(base + '/auth/login/');
    await page.locator('#login').fill(username);
    await page.locator('#password').fill(process.env.E2E_PASSWORD);
    await Promise.all([
        page.waitForURL(url => !url.pathname.includes('/auth/login')),
        page.getByRole('button', { name: 'Войти', exact: true }).click(),
    ]);
    await page.goto(base + '/messenger/');
    await page.locator('#messenger-app').waitFor();
    await page.waitForFunction(() => document.querySelector('#new-chat-button')?.disabled === false);
}

async function displayed(page, text) {
    await page.locator('#message-list').getByText(text, { exact: false })
        .first().waitFor({ timeout: 30000 });
}

async function assertSearchMenuDuringResize(page) {
    const original = page.viewportSize();
    try {
        await page.setViewportSize({ width: 1440, height: 900 });
        const result = await page.locator('.messenger-chat__header').evaluate(async header => {
            const toggle = header.querySelector('.messenger-chat-actions-toggle');
            const panel = document.getElementById(toggle.getAttribute('aria-controls'));
            const nextLayout = () => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            const originalWidth = header.style.width;
            try {
                header.style.width = '900px';
                await nextLayout();
                const startsWide = toggle.getClientRects().length === 0;
                // Activate in the same frame as the width change, ahead of the observer.
                header.style.width = '390px';
                const becomesCompact = toggle.getClientRects().length > 0;
                toggle.click();
                await nextLayout();
                return {
                    startsWide,
                    becomesCompact,
                    expanded: toggle.getAttribute('aria-expanded'),
                    inert: panel.inert,
                };
            } finally {
                header.style.width = originalWidth;
                await nextLayout();
            }
        });
        assert.deepEqual(result, { startsWide: true, becomesCompact: true, expanded: 'true', inert: false },
            'Меню чата должно оставаться открытым после сужения панели');
    } finally {
        await page.setViewportSize(original);
    }
    console.log('[OK] Меню чата остаётся доступным при открытии сразу после сужения панели');
}

async function assertKeyboardSearch(page) {
    const original = page.viewportSize();
    const menu = page.getByRole('button', { name: 'Действия с чатом', exact: true });
    const opener = page.getByRole('button', { name: 'Поиск сообщений', exact: true });
    const dialog = page.getByRole('dialog', { name: 'Поиск сообщений', exact: true });
    const input = dialog.getByRole('searchbox', { name: 'Поисковый запрос' });
    const scope = dialog.getByRole('group', { name: 'Область поиска' });
    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        const compact = width === 390;
        await menu.waitFor({ state: compact ? 'visible' : 'hidden' });
        if (compact) await menu.press('Enter');
        await opener.press('Enter');
        await input.waitFor();
        assert.equal(await input.evaluate(el => el === document.activeElement), true);
        await scope.getByRole('button', { name: 'В этом чате', pressed: true }).waitFor();
        await scope.getByRole('button', { name: 'Во всех чатах', pressed: false }).press('Space');
        await scope.getByRole('button', { name: 'Во всех чатах', pressed: true }).waitFor();
        if (compact) await page.keyboard.press('Escape');
        else await dialog.getByRole('button', { name: 'Закрыть поиск', exact: true }).press('Enter');
        await dialog.waitFor({ state: 'hidden' });
        const restoreLabel = compact ? 'Действия с чатом' : 'Поиск сообщений';
        await page.waitForFunction(label => document.activeElement?.getAttribute('aria-label') === label, restoreLabel);
    }
    await page.setViewportSize(original);
    console.log('[OK] Поиск Messenger: имя окна, выбор области и возврат фокуса на 390/1440 px');
}

async function assertEmptyDialogSearch(page) {
    const search = page.locator('#dialog-search');
    const active = page.locator('.messenger-dialog-item--active');
    await active.waitFor();
    await page.evaluate(() => { window.messengerDialogSearchDocument = true; });
    await search.fill(marker + '-без-совпадений');
    await page.locator('#dialog-list-empty').getByText('Чаты не найдены', { exact: true }).waitFor();
    assert.equal(await search.evaluate(element => document.activeElement === element), true);
    assert.equal(await page.locator('#dialog-list-retry').isVisible(), false);
    await search.fill('');
    await active.waitFor();
    await page.locator('#dialog-list-empty').waitFor({ state: 'hidden' });
    assert.equal(await search.evaluate(element => document.activeElement === element), true);
    assert.equal(await page.evaluate(() => window.messengerDialogSearchDocument), true);
    console.log('[OK] Пустой поиск чатов: понятное сообщение, восстановление списка без перезагрузки и потери фокуса');
}

async function assertInitialHistoryRetry(page, message) {
    const original = page.viewportSize();
    const uid = new URL(page.url()).searchParams.get('dialog');
    assert.ok(uid);
    const list = page.locator('#message-list');
    const retry = page.getByRole('button', { name: 'Повторить загрузку сообщений', exact: true });
    const recovery = page.locator('#message-history-recovery');
    const card = page.locator('.messenger-dialog-item').filter({ hasText: message });
    const endpoint = url => url.pathname.endsWith('/messenger/realtime/action');
    let attempts = 0;
    let fail;
    const failure = new Promise(resolve => { fail = resolve; });
    const intercept = async route => {
        const form = new URLSearchParams(route.request().postData() || '');
        const action = form.get('action');
        const data = action === 'MessangerSocket:load' ? JSON.parse(form.get('data') || '{}') : {};
        if (data.dialog_uid === uid && !data.before_id && ++attempts === 1) {
            await failure;
            return route.abort('failed');
        }
        return route.continue();
    };
    await page.route(endpoint, intercept);
    try {
        await page.setViewportSize({ width: 390, height: 900 });
        await page.evaluate(() => { window.messengerHistoryRetryDocument = true; });
        await page.getByRole('button', { name: 'Назад к диалогам' }).press('Enter');
        await card.press('Enter');
        await page.waitForFunction(() => document.querySelector('#message-list')?.getAttribute('aria-busy') === 'true');
        fail();
        await recovery.getByText('Не удалось загрузить сообщения', { exact: true }).waitFor();
        assert.equal(await list.getAttribute('aria-busy'), 'false');
        assert.equal(await list.getAttribute('data-loading'), null);
        const input = page.locator('#message-input');
        await input.fill('Неотправленный черновик');
        await retry.press('Enter');
        await displayed(page, message);
        await recovery.waitFor({ state: 'hidden' });
        assert.equal(await list.getAttribute('aria-busy'), 'false');
        assert.equal(await list.evaluate(element => document.activeElement === element), true);
        assert.equal(await input.inputValue(), 'Неотправленный черновик');
        await input.fill('');
        assert.equal(await page.evaluate(() => window.messengerHistoryRetryDocument), true);
        assert.equal(attempts, 2);
    } finally {
        fail();
        await page.unroute(endpoint, intercept);
        await page.setViewportSize(original);
    }
    console.log('[OK] История Messenger: ошибка HTTP, повтор клавишей Enter, фокус и черновик без перезагрузки');
}

async function reloadAndVerifyHistory(selected, messages) {
    // Match the database browser test: reload each real session and wait for
    // app state, not for incidental assets across two concurrent reloads.
    for (const [index, page] of pages.entries()) {
        await page.evaluate(() => { window.messengerHistoryBeforeReload = true; });
        const response = await page.reload({waitUntil:'domcontentloaded',timeout:30000});
        assert.equal(response?.status(),200,'Не удалось повторно открыть страницу диалога');
        assert.equal(new URL(page.url()).searchParams.get('dialog'),selected[index],'После перезагрузки открыт другой диалог');
        assert.equal(await page.evaluate(() => window.messengerHistoryBeforeReload),undefined,'Документ не перезагрузился');
        for (const message of messages) await displayed(page,message);
    }
}

try {
    const [alice, bob] = pages;
    await Promise.all([
        signIn(alice, process.env.E2E_USER),
        signIn(bob, process.env.E2E_TARGET_USER),
    ]);
    if (textOnly) {
        // Как в release-browser-evidence: chrome/msedge запускаются только
        // через официальные каналы Playwright. HeadlessChrome — нормальный UA.
        if (brand === 'chrome' || brand === 'msedge') {
            assert.equal(channel, brand, 'Запущен неверный официальный канал');
        } else {
            const signatures = { opera: /\bOPR\//, yandex: /\bYaBrowser\// };
            assert.ok(executablePath && signatures[brand], 'Не указан поддерживаемый штатный браузер');
            for (const page of pages) {
                assert.match(await page.evaluate(() => navigator.userAgent), signatures[brand]);
            }
        }
        assert.ok(browser.version(), 'Версия штатного браузера отсутствует');
        const sessions = await Promise.all(contexts.map(async context =>
            (await context.cookies(base + '/')).find(cookie => cookie.name === 'PHPSESSID')?.value));
        assert.ok(sessions.every(Boolean) && sessions[0] !== sessions[1], 'Нет двух независимых сессий');
    }
    await alice.locator('#new-chat-button').click();
    await alice.locator('#new-chat-dialog .messenger-contact')
        .filter({ hasText: '@' + process.env.E2E_TARGET_USER })
        .locator('input[type="checkbox"]').check();
    await alice.locator('#create-chat-button').click();
    await alice.waitForFunction(() => document.querySelector('#chat-active')?.hidden === false, null, { timeout: 30000 });
    await alice.waitForFunction(() => document.querySelector('#message-list')?.getAttribute('aria-busy') === 'false', null, { timeout: 30000 });

    const first = marker + '-отправитель';
    // Набор через реальную клавиатуру проверяет пользовательский путь,
    // в отличие от мгновенной установки значения поля автоматизатором.
    await alice.locator('#message-input').click();
    await alice.locator('#message-input').pressSequentially(first, { delay: 2 });
    assert.equal(await alice.locator('#message-input').inputValue(), first, 'Набранный текст исчез до нажатия кнопки');
    console.log('[Перед отправкой]', await alice.evaluate(() => ({
        visible: !document.querySelector('#chat-active')?.hidden,
        draftLength: document.querySelector('#message-input')?.value.length,
        sendDisabled: document.querySelector('#message-send-button')?.disabled,
        selectedChat: document.querySelector('.messenger-dialog-item--active')?.textContent?.trim().slice(0, 80)
    })));
    await alice.locator('#message-send-button').click();
    await alice.waitForTimeout(800);
    console.log('[После отправки]', await alice.evaluate(() => ({
        draftLength: document.querySelector('#message-input')?.value.length,
        sendDisabled: document.querySelector('#message-send-button')?.disabled,
        html: document.querySelector('#message-list')?.textContent?.slice(0, 150),
        notifications: document.body.innerText.slice(-500)
    })));
    if (errors.length > 0) console.log('[Ошибки]', errors);
    await displayed(alice, first);
    assert.equal(await alice.locator('#message-input').inputValue(), '',
        'После подтверждённого сохранения черновик не очищен');
    console.log('[OK] Первый участник получил подтверждение сохранённого сообщения');

    const incoming = textOnly
        ? bob.locator('.messenger-dialog-item').filter({ hasText: first })
        : bob.locator('.messenger-dialog-item').first();
    await incoming.waitFor({ timeout: 30000 });
    await incoming.click();
    await bob.waitForFunction(() => document.querySelector('#message-list')?.getAttribute('aria-busy') === 'false', null, { timeout: 30000 });
    await displayed(bob, first);
    console.log('[OK] Второй участник получил первое сообщение');

    const second = marker + '-адресат';
    await bob.locator('#message-input').click();
    await bob.locator('#message-input').pressSequentially(second, { delay: 2 });
    assert.equal(await bob.locator('#message-input').inputValue(), second, 'Черновик адресата исчез до отправки');
    await bob.locator('#message-send-button').click();
    await displayed(bob, second);
    await displayed(alice, second);
    console.log('[OK] Двусторонний обмен подтверждён');
    await assertSearchMenuDuringResize(alice);
    await assertKeyboardSearch(alice);
    await assertEmptyDialogSearch(alice);
    await assertInitialHistoryRetry(alice, second);

    if (textOnly) {
        const selected = [alice, bob].map(page => new URL(page.url()).searchParams.get('dialog'));
        assert.ok(selected[0] && selected[0] === selected[1], 'Открыт другой диалог');
        await reloadAndVerifyHistory(selected,[first,second]);
        assert.deepEqual(errors, [], 'Ошибка JavaScript в штатном браузере');
        console.log('Messenger: ' + brand + ' ' + browser.version() + '; две сессии, двусторонняя доставка, история после перезагрузки — OK');
    } else {
        const fileCaption = marker + '-вложение';
        await alice.locator('#message-input').click();
        await alice.locator('#message-input').pressSequentially(fileCaption, { delay: 2 });
        assert.equal(await alice.locator('#message-input').inputValue(), fileCaption,
            'Черновик подписи вложения исчез до отправки');
        await alice.locator('#message-file-input').setInputFiles({
            name: 'проверка-messenger.txt',
            mimeType: 'text/plain',
            buffer: Buffer.from('Контрольное вложение для проверки сохранения', 'utf8'),
        });
        await displayed(alice, fileCaption);
        await displayed(bob, fileCaption);
        assert.equal(await alice.locator('#message-input').inputValue(), '',
            'После подтверждённой записи вложения подпись не очищена');
        console.log('[OK] Вложение отправлено и доставлено после подтверждённой записи');

        const selected = [alice, bob].map(page => new URL(page.url()).searchParams.get('dialog'));
        assert.ok(selected[0] && selected[0] === selected[1], 'Открытый диалог не закреплён в адресе');
        await Promise.all([alice.reload(), bob.reload()]);
        // История восстанавливается после свежей авторизации, без локального кэша.
        await displayed(alice, first);
        await displayed(alice, second);
        await displayed(alice, fileCaption);
        await displayed(bob, first);
        await displayed(bob, second);
        await displayed(bob, fileCaption);
        assert.deepEqual(errors, [], 'Ошибка JavaScript в настоящем браузере');

        await writeFile('/tmp/notes-messenger-12-marker', marker, { mode: 0o600 });
        console.log('[OK] Оба сообщения сохранились после повторного открытия страницы');
    }
} finally {
    await Promise.all(contexts.map(context => context.close()));
    await browser.close();
}
