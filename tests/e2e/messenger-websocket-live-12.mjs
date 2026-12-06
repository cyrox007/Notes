import assert from 'node:assert/strict';
import { readFile, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';

const { chromium } = createRequire(import.meta.url)('playwright');
const base = (process.env.E2E_ORIGIN || 'http://127.0.0.1:18093')
    + (process.env.E2E_BASE_PATH || '/workspace');
const marker = (await readFile('/tmp/notes-messenger-12-marker', 'utf8')).trim();
assert.ok(marker.startsWith('Messenger-12-'), 'Нет маркера исходной браузерной проверки');
const wsText = marker + '-websocket';
const browser = await chromium.launch({ headless: true });
const contexts = await Promise.all([0, 1, 2].map(() => browser.newContext()));
const [alice, bob, outsider] = await Promise.all(contexts.map(context => context.newPage()));

async function enterMessenger(page, username) {
    await page.goto(base + '/auth/login/');
    await page.locator('#login').fill(username);
    await page.locator('#password').fill(process.env.E2E_PASSWORD);
    await Promise.all([
        page.waitForURL(url => !url.pathname.includes('/auth/login')),
        page.getByRole('button', { name: 'Войти', exact: true }).click()
    ]);
    await page.goto(base + '/messenger/');
    await page.locator('#messenger-app').waitFor();
    await page.waitForFunction(() => document.querySelector('#new-chat-button')?.disabled === false);
}

async function openAuditSocket(page, port) {
    await page.evaluate((port) => {
        const root = document.querySelector('#messenger-app');
        const url = root?.dataset.socketUrl || '';
        const ticket = root?.dataset.socketTicket || '';
        if (!url.startsWith('ws://') || ticket.length < 20) {
            throw new Error('Браузер не получил адрес WebSocket и подписанный билет');
        }
        const endpoint = new URL(url);
        if (port) endpoint.port = port;
        endpoint.searchParams.set('ticket', ticket);
        const socket = new WebSocket(endpoint);
        const audit = { socket, events: [], closed: false };
        window.__wsAudit = audit;
        socket.addEventListener('message', event => {
            const data = JSON.parse(event.data);
            audit.events.push(data);
            if (data.action === 'Ping' && socket.readyState === WebSocket.OPEN) {
                socket.send(JSON.stringify({ action: 'PingSocket:index', data: { ping: 'Pong' } }));
            }
        });
        socket.addEventListener('close', () => { audit.closed = true; });
        socket.addEventListener('error', () => { audit.connectionError = true; });
    }, port);
    await page.waitForFunction(() => window.__wsAudit?.events
        .some(event => event.action === 'Authorized'), null, { timeout: 20000 });
    assert.equal(await page.evaluate(() => window.__wsAudit.connectionError || false), false,
        'Веб-сокет сообщил об ошибке соединения');
}

async function sendAndWait(page, action, data, expectedAction) {
    const before = await page.evaluate(({ action, data }) => {
        const audit = window.__wsAudit;
        if (!audit || audit.socket.readyState !== WebSocket.OPEN) {
            throw new Error('WebSocket не подключён');
        }
        const index = audit.events.length;
        audit.socket.send(JSON.stringify({ action, data }));
        return index;
    }, { action, data });
    const event = await page.waitForFunction(({ index, expectedAction }) =>
        window.__wsAudit?.events.slice(index).find(item => item.action === expectedAction) || null,
    { index: before, expectedAction }, { timeout: 20000 });
    return event.jsonValue();
}

async function receivedAfter(page, offset, action) {
    const event = await page.waitForFunction(({ offset, action }) =>
        window.__wsAudit?.events.slice(offset).find(item => item.action === action) || null,
    { offset, action }, { timeout: 20000 });
    return event.jsonValue();
}

try {
    await Promise.all([
        enterMessenger(alice, process.env.E2E_USER),
        enterMessenger(bob, process.env.E2E_TARGET_USER),
        enterMessenger(outsider, process.env.E2E_OUTSIDER_USER)
    ]);
    await Promise.all([openAuditSocket(alice), openAuditSocket(bob), openAuditSocket(outsider)]);
    console.log('[OK] Три независимых браузера авторизованы на настоящем WebSocket');

    const aliceDialogs = await sendAndWait(alice, 'MessangerSocket:get_dialogs', {}, 'get_dialogs');
    assert.equal(aliceDialogs.dialogs.length, 1, 'У отправителя отсутствует проверочный диалог');
    const dialogUid = aliceDialogs.dialogs[0].uid;
    const outsiderDialogs = await sendAndWait(outsider, 'MessangerSocket:get_dialogs', {}, 'get_dialogs');
    assert.equal(outsiderDialogs.dialogs.length, 0, 'Постороннему виден чужой диалог');

    const initial = await sendAndWait(alice, 'MessangerSocket:load',
        { dialog_uid: dialogUid }, 'get_messages');
    assert.equal(initial.messages.length, 3, 'WebSocket не прочитал исходную сохранённую историю');
    const file = initial.messages.find(message => message.message_type === 'file');
    const attachmentUid = file?.meta_data?.attachment_uid;
    assert.match(attachmentUid || '', /^[0-9a-f-]{36}$/i,
        'Вложение отсутствует в истории Messenger');

    const outsiderRead = await sendAndWait(outsider, 'MessangerSocket:load',
        { dialog_uid: dialogUid }, 'error');
    assert.equal(outsiderRead.code, 'forbidden', 'Постороннему разрешено читать чужую историю');
    const outsiderWrite = await sendAndWait(outsider, 'MessangerSocket:message_send',
        { dialog_uid: dialogUid, message: 'Доступ постороннего' }, 'error');
    assert.equal(outsiderWrite.code, 'forbidden', 'Постороннему разрешена отправка в чужой диалог');
    const outsiderMedia = await sendAndWait(outsider, 'MediaSocket:send',
        { attachment_uid: attachmentUid, caption: 'Чужое вложение' }, 'error');
    assert.equal(outsiderMedia.code, 'forbidden', 'Постороннему разрешено отправить чужое вложение');

    const mediaStatus = await outsider.evaluate(async uid => {
        const response = await fetch('/workspace/messenger/media/' + encodeURIComponent(uid),
            { credentials: 'same-origin', cache: 'no-store' });
        return response.status;
    }, attachmentUid);
    assert.equal(mediaStatus, 404, 'Посторонний может скачать вложение');
    console.log('[OK] Запрет чтения, записи и доступа к вложению проверен через реальный транспорт');

    if (process.env.E2E_SECOND_WS_PORT) {
        const secondNode = await bob.context().newPage();
        await secondNode.goto(base + '/messenger/');
        await secondNode.locator('#messenger-app').waitFor();
        const unrelated = await outsider.context().newPage();
        await unrelated.goto(base + '/messenger/');
        await unrelated.locator('#messenger-app').waitFor();
        await Promise.all([secondNode, unrelated].map(page => openAuditSocket(page, process.env.E2E_SECOND_WS_PORT)));
        assert.equal((await sendAndWait(unrelated, 'MessangerSocket:load', { dialog_uid: dialogUid }, 'error')).code, 'forbidden');
        await sendAndWait(secondNode, 'MessangerSocket:load', { dialog_uid: dialogUid }, 'get_messages');
        const activityStart = await secondNode.evaluate(() => window.__wsAudit.events.length);
        for (const activity of ['typing', 'recording_voice', 'uploading_file']) {
            await alice.evaluate(({ dialogUid, activity }) => window.__wsAudit.socket.send(JSON.stringify({
                action: 'MessangerSocket:activity',
                data: { dialog_uid: dialogUid, activity, active: true }
            })), { dialogUid, activity });
        }
        const snapshot = await secondNode.waitForFunction(({ index, dialogUid }) => window.__wsAudit.events
            .slice(index).find(e => e.action === 'activity_snapshot' && e.dialog_uid === dialogUid && e.activities.length === 3),
        { index: activityStart, dialogUid });
        const { activities } = await snapshot.jsonValue();
        assert.deepEqual(activities.map(row => row.activity).sort(), ['recording_voice', 'typing', 'uploading_file']);
        assert.ok(activities.every(row => Object.keys(row).sort().join(',') === 'activity,user_uid'));
        const stopIndex = await secondNode.evaluate(() => window.__wsAudit.events.length);
        await alice.evaluate(dialogUid => window.__wsAudit.socket.send(JSON.stringify({
            action: 'MessangerSocket:activity',
            data: { dialog_uid: dialogUid, activity: 'uploading_file', active: false }
        })), dialogUid);
        await secondNode.waitForFunction(({ index, dialogUid }) => window.__wsAudit.events.slice(index)
            .some(e => e.action === 'activity_snapshot' && e.dialog_uid === dialogUid && e.activities.length === 2),
        { index: stopIndex, dialogUid });
        await secondNode.waitForFunction(({ index, dialogUid }) => window.__wsAudit.events.slice(index)
            .some(e => e.action === 'activity_snapshot' && e.dialog_uid === dialogUid && e.activities.length === 0),
        { index: stopIndex, dialogUid });
        assert.equal(await secondNode.evaluate(index => window.__wsAudit.events.slice(index)
            .some(e => e.action === 'sync_required'), activityStart), false);
        assert.equal(await unrelated.evaluate(uid => window.__wsAudit.events
            .some(e => e.dialog_uid === uid && ['activity','activity_snapshot'].includes(e.action)), dialogUid), false);
        await Promise.all([secondNode.close(), unrelated.close()]);
        console.log('[OK] Второй WebSocket-узел получил активность, остановку и истечение TTL без перезагрузки истории');
    }

    const bobOffset = await bob.evaluate(() => window.__wsAudit.events.length);
    const confirmed = await sendAndWait(alice, 'MessangerSocket:message_send',
        { dialog_uid: dialogUid, message: wsText }, 'send_message');
    const delivered = await receivedAfter(bob, bobOffset, 'send_message');
    assert.equal(confirmed.message.message, wsText, 'Отправителю вернулось неверное сообщение');
    assert.equal(delivered.message.uid, confirmed.message.uid,
        'Получатель не получил ту же сохранённую запись');
    assert.equal(await alice.evaluate(() => Object.keys(sessionStorage).some(key =>
        key.startsWith('wspace:messenger-dialogs:v1:') || key.startsWith('wspace:messenger-active:v1:'))), false,
        'Список диалогов сохранён в sessionStorage');
    const found = await sendAndWait(alice, 'SearchSocket:messages', { query: wsText, dialog_uid: dialogUid }, 'search_messages');
    assert.ok(found.messages.some(item => item.uid === confirmed.message.uid), 'Разрешённое сообщение не найдено');
    const hidden = await sendAndWait(outsider, 'SearchSocket:messages', { query: wsText, dialog_uid: dialogUid }, 'search_messages');
    assert.deepEqual(hidden.messages, [], 'Поиск раскрыл сообщение чужого диалога');
    console.log('[OK] Сообщение передано через WebSocket и получено обоими участниками');

    await alice.evaluate(() => window.__wsAudit.socket.close(1000, 'Контрольное отключение'));
    await alice.waitForFunction(() => window.__wsAudit?.closed === true, null, { timeout: 15000 });
    await openAuditSocket(alice);
    const restored = await sendAndWait(alice, 'MessangerSocket:load',
        { dialog_uid: dialogUid }, 'get_messages');
    assert.equal(restored.messages.filter(message => message.message === wsText).length, 1,
        'После повторного соединения появилось дублированное сообщение');
    const bobRestored = await sendAndWait(bob, 'MessangerSocket:load',
        { dialog_uid: dialogUid }, 'get_messages');
    assert.equal(bobRestored.messages.filter(message => message.message === wsText).length, 1,
        'Получатель не восстановил сообщение из базы');
    assert.equal(restored.messages.length, 4, 'После повторного соединения потеряна история');

    // Состав группы меняется штатными командами; старое соединение исключённого
    // участника остаётся открытым, но больше не имеет доступа к этой группе.
    const bobUid = await bob.evaluate(() => window.__wsAudit.events.find(e => e.action === 'Authorized')?.user_uid);
    assert.ok(bobUid, 'Не удалось определить участника проверочного диалога');
    const outsiderUid = await outsider.evaluate(() => window.__wsAudit.events.find(e => e.action === 'Authorized')?.user_uid);
    assert.ok(outsiderUid, 'Не удалось определить постороннего пользователя');
    const created = await sendAndWait(alice, 'MessangerSocket:create_dialog',
        { type: 'group', name: marker + '-группа', participants: [bobUid, outsiderUid] }, 'dialog_created');
    const groupUid = created.dialog.uid;
    assert.ok(groupUid, 'Не создана проверочная группа');
    const groupInfo = await sendAndWait(bob, 'GroupSocket:info', { dialog_uid: groupUid }, 'group_info');
    assert.equal(groupInfo.group.current_role, 'member');

    const fixture = (...args) => execFileSync('php', ['tests/e2e/messenger-websocket-verify-12.php', ...args], {
        env: { ...process.env, E2E_ENABLE_MESSENGER: '1' }, stdio: 'inherit'
    });
    const mediaResponse = (page, uid) => page.evaluate(async id => {
        const response = await fetch('/workspace/messenger/media/' + encodeURIComponent(id),
            { credentials: 'same-origin', cache: 'no-store', redirect: 'manual' });
        return response.status;
    }, uid);
    assert.equal(await mediaResponse(bob, attachmentUid), 200, 'Участник не может скачать своё доступное вложение');
    // Имитируем нарушенную связь: вложение указывает на доступную постороннему
    // группу, однако сообщение осталось в исходном закрытом диалоге.
    fixture('--attachment-dialog', groupUid);
    try {
        assert.equal(await mediaResponse(outsider, attachmentUid), 404, 'Вложение из другого диалога раскрыто постороннему');
    } finally {
        fixture('--restore-attachment');
    }

    const bobGroupOffset = await bob.evaluate(() => window.__wsAudit.events.length);
    await sendAndWait(alice, 'GroupSocket:remove_member', { dialog_uid: groupUid, member_uid: bobUid }, 'group_changed');
    await receivedAfter(bob, bobGroupOffset, 'group_removed');
    for (const [action, data] of [
        ['GroupSocket:info', { dialog_uid: groupUid }],
        ['GroupSocket:rename', { dialog_uid: groupUid, name: 'Недопустимое изменение' }],
        ['MessangerSocket:load', { dialog_uid: groupUid }],
        ['MessangerSocket:message_send', { dialog_uid: groupUid, message: 'Недопустимая запись' }]
    ]) {
        const rejected = await sendAndWait(bob, action, data, 'error');
        assert.equal(rejected.code, 'forbidden', 'Исключённый участник получил доступ: ' + action);
    }
    const removedOffset = await bob.evaluate(() => window.__wsAudit.events.length);
    const groupMessage = await sendAndWait(alice, 'MessangerSocket:message_send',
        { dialog_uid: groupUid, message: marker + '-после исключения' }, 'send_message');
    assert.ok(groupMessage.message.uid);
    const removedSearch = await sendAndWait(bob, 'SearchSocket:messages',
        { query: marker, dialog_uid: groupUid }, 'search_messages');
    assert.deepEqual(removedSearch.messages, [], 'Поиск раскрыл данные после исключения из группы');
    await sendAndWait(bob, 'MessangerSocket:get_dialogs', {}, 'get_dialogs');
    assert.equal(await bob.evaluate(({ offset, uid }) => window.__wsAudit.events.slice(offset)
        .some(e => e.action === 'send_message' && e.dialog_uid === uid), { offset: removedOffset, uid: groupUid }),
    false, 'Исключённый участник получил новое сообщение группы');
    await sendAndWait(alice, 'GroupSocket:delete_group', { dialog_uid: groupUid }, 'group_deleted');

    // Блокируем тестовый аккаунт, не разрывая соединение на стороне браузера.
    fixture('--block-target');
    try {
        await bob.waitForFunction(() => window.__wsAudit?.closed === true, null, { timeout: 15000 });
        assert.notEqual(await mediaResponse(bob, attachmentUid), 200, 'Заблокированному пользователю доступен файл');
        assert.equal(await alice.evaluate(() => window.__wsAudit.closed), false, 'Отзыв права затронул другого участника');
    } finally {
        fixture('--restore-target');
    }
    await writeFile('/tmp/notes-messenger-12-websocket-marker', marker, { mode: 0o600 });
    console.log('[OK] Переподключение, история без дубликатов и защита чужого диалога подтверждены');
} finally {
    await Promise.all(contexts.map(context => context.close()));
    await browser.close();
}
