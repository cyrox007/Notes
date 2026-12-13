import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { writeFile } from 'node:fs/promises';
import { randomBytes } from 'node:crypto';

const origin = process.env.E2E_ORIGIN;
const base = origin + '/' + (process.env.E2E_BASE_PATH || 'workspace').replace(/^\/+|\/+$/g, '');
const required = name => {
    if (!process.env[name]) throw new Error('Не задан параметр CI: ' + name);
    return process.env[name];
};
const browser = await chromium.launch({ headless: true });
const pages = [];
const browserErrors = [];
const apiPath = '/api/work-permits';
const cmd = () => randomBytes(16).toString('hex');
const day = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
const dateAt = time => day + ' ' + time + ':00';
const check = (result, label, status = 200) => {
    assert.equal(result.status, status, label + ' HTTP: ' + JSON.stringify(result));
    if (status < 300) assert.equal(result.json?.status, 'ok', label + ': ' + JSON.stringify(result.json));
    return result.json;
};

async function login(name, width = 1280) {
    const context = await browser.newContext({
        viewport: { width, height: 860 },
        deviceScaleFactor: 1,
        isMobile: width <= 390,
        hasTouch: width <= 390,
    });
    const page = await context.newPage();
    pages.push(page);
    page.on('pageerror', error => browserErrors.push(error.message));
    const response = await page.goto(base + '/auth/login/', { waitUntil: 'domcontentloaded' });
    assert.equal(response?.status(), 200, 'Форма входа не открылась');
    await page.locator('#login').fill(required(name));
    await page.locator('#password').fill(required('E2E_PASSWORD'));
    await Promise.all([
        page.waitForURL(url => !url.pathname.includes('/auth/login'), { timeout: 20000 }),
        page.getByRole('button', { name: 'Войти' }).click(),
    ]);
    const workspace = await page.goto(base + '/work-permits/', { waitUntil: 'domcontentloaded' });
    assert.equal(workspace?.status(), 200, 'Не открывается настоящий модуль нарядов');
    await page.locator('[data-work-permits]').waitFor({ state: 'visible' });
    return { page, context };
}

async function http(page, method, path, body = undefined, withCsrf = true) {
    return page.evaluate(async ({ base, apiPath, method, path, body, withCsrf }) => {
        const token = document.querySelector('[data-work-permits] input[name=csrf_token]')?.value;
        const options = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
        if (body !== undefined) {
            options.headers['Content-Type'] = 'application/json';
            if (withCsrf) options.headers['X-CSRF-Token'] = token || '';
            options.body = JSON.stringify(body);
        }
        const response = await fetch(base + apiPath + path, options);
        const raw = await response.text();
        let json;
        try { json = JSON.parse(raw); } catch { json = { raw: raw.slice(0, 450) }; }
        return { status: response.status, json };
    }, { base, apiPath, method, path, body, withCsrf });
}

async function layout(page, width) {
    await page.setViewportSize({ width, height: 860 });
    const measured = await page.locator('[data-work-permits]').evaluate(root => ({
        pageWidth: document.documentElement.scrollWidth,
        viewport: document.documentElement.clientWidth,
        innerWidth: window.innerWidth,
        mobileMediaMatched: matchMedia('(max-width: 900px)').matches,
        contentMargin: getComputedStyle(document.querySelector('.wrapper__content')).marginLeft,
        contentInlineStyle: document.querySelector('.wrapper__content')?.getAttribute('style'),
        bodyHasModule: document.body.matches(':has(.wp-journal)'),
        moduleDisplay: getComputedStyle(root).display,
        stylesheets: [...document.styleSheets].map(x => x.href).filter(Boolean).slice(-12),
        viewportMeta: document.querySelector('meta[name="viewport"]')?.content,
        overflowing: [...document.querySelectorAll('body *')]
            .filter(node => {
                if (!node.getClientRects().length) return false;
                const rect = node.getBoundingClientRect();
                return rect.right > document.documentElement.clientWidth + 2;
            }).slice(0, 18).map(node => ({
                tag: node.tagName.toLowerCase(), css: String(node.className).slice(0, 100),
                text: node.textContent?.trim().slice(0, 30),
                left: Math.round(node.getBoundingClientRect().left),
                right: Math.round(node.getBoundingClientRect().right),
            })),
        shownHidden: [...root.querySelectorAll('[hidden]')].filter(node =>
            getComputedStyle(node).display !== 'none').length,
        layoutOverflow: [...document.querySelectorAll('body *')].filter(element => {
            if (!element.getClientRects().length) return false;
            const box = element.getBoundingClientRect();
            return box.right > innerWidth + 4 || box.left < -4 || element.scrollWidth > element.clientWidth + 12;
        }).slice(0, 18).map(element => ({
            tag: element.tagName, className: String(element.className).slice(0, 85),
            width: element.clientWidth, scroll: element.scrollWidth,
            left: Math.round(element.getBoundingClientRect().left),
            right: Math.round(element.getBoundingClientRect().right),
        })),
        outOfBounds: [...root.querySelectorAll('input,select,textarea,button')]
            .filter(node => {
                if (!node.getClientRects().length) return false;
                const bounds = node.getBoundingClientRect();
                return bounds.left < -4 || bounds.right > innerWidth + 4;
            }).map(node => ({
                type: node.tagName.toLowerCase(), name: node.getAttribute('name'),
                label: node.textContent?.trim().slice(0, 50),
                rect: { left: Math.round(node.getBoundingClientRect().left),
                    right: Math.round(node.getBoundingClientRect().right) },
                parent: node.parentElement?.className,
            })),
    }));
    const scrolledX = await page.evaluate(() => {
        window.scrollTo(1000, window.scrollY);
        const reached = window.scrollX;
        window.scrollTo(0, window.scrollY);
        return reached;
    });
    // На мобильном Chromium scrollWidth может включать невидимую
    // смещённую боковую панель. Проверяем возможность реальной прокрутки
    // и фактическую ширину рабочей области, а не только scrollWidth.
    const contentWidth = await page.locator('.wrapper__content').evaluate(
        element => element.getBoundingClientRect().width
    );
    // В Windows полоса вертикальной прокрутки занимает часть innerWidth.
    // Доступную рабочую ширину определяет clientWidth, а не ширина окна.
    const expectedWidth = width <= 900 ? measured.viewport - 5 : measured.viewport - 300;
    assert.ok(scrolledX <= 1 && contentWidth >= expectedWidth,
        'Содержимое смещается по горизонтали на ' + width + ': '
        + JSON.stringify({ ...measured, scrolledX, contentWidth }));
    assert.equal(measured.shownHidden, 0, 'Видны скрытые формы: ' + width);
    assert.equal(measured.outOfBounds.length, 0, 'Элементы за экраном: ' + width + ': ' + JSON.stringify(measured.outOfBounds));
}

try {
    const { page: first, context: firstContext } = await login('E2E_MANAGER_ONE');
    const { page: second } = await login('E2E_MANAGER_TWO');
    const { page: worker } = await login('E2E_WORKER', 390);
    assert.equal(await worker.locator('[data-wp-management]').count(), 0,
        'Работник получил администраторскую панель');
    check(await http(worker, 'GET', '/management'), 'Управление работнику', 403);

    // Три самостоятельных раздела ЖНДР должны быть доступны по разным URL.
    await first.waitForFunction(() => {
        const list = document.querySelector('[data-wp-management-list]');
        return list && !list.hasAttribute('aria-busy');
    });
    const journalApi = '**/api/work-permits/management?*';
    let journalReads = 0;
    const interceptJournal = async route => {
        if (route.request().method() === 'GET') {
            journalReads++;
            if (journalReads === 1) return route.abort('failed');
        }
        return route.continue();
    };
    await first.route(journalApi, interceptJournal);
    const journalPage = await first.goto(base + '/work-permits/journal', {
        waitUntil: 'domcontentloaded',
    });
    assert.equal(journalPage?.status(), 200, 'Журнал выдачи недоступен');
    assert.equal(await first.locator('[data-work-permits]').getAttribute('data-wp-section'), 'journal');
    assert.equal(await first.locator('[data-wp-nav="journal"]').getAttribute('aria-current'), 'page');
    assert.equal(await first.locator('[data-wp-management]').isVisible(), true);
    assert.equal(await first.locator('[data-wp-create-panel]').isVisible(), false);

    const journalList = first.locator('[data-wp-management-list]');
    await journalList.getByText('Не удалось загрузить журнал.').waitFor();
    const retryJournal = journalList.getByRole('button', { name: 'Повторить загрузку журнала' });
    await retryJournal.waitFor({ timeout: 5000 });
    await first.evaluate(() => { window.__workPermitsJournalDocument = true; });
    await retryJournal.focus();
    await retryJournal.press('Enter');
    await journalList.getByText('Документов в выбранном состоянии нет.').waitFor();
    assert.equal(journalReads, 2, 'Повтор журнала должен отправить один GET');
    assert.equal(await retryJournal.count(), 0, 'Успешный повтор оставил кнопку ошибки');
    assert.equal(await journalList.getAttribute('aria-busy'), null);
    assert.equal(await first.evaluate(() => window.__workPermitsJournalDocument), true,
        'Повтор журнала перезагрузил документ');
    assert.equal(await first.locator('[data-wp-management-state]').evaluate(el => el === document.activeElement),
        true, 'После успешного повтора фокус остался в журнале');
    await first.unroute(journalApi, interceptJournal);

    const referencesPage = await first.goto(base + '/work-permits/references', {
        waitUntil: 'domcontentloaded',
    });
    assert.equal(referencesPage?.status(), 200, 'Страница справочников недоступна');
    assert.equal(await first.locator('[data-work-permits]').getAttribute('data-wp-section'), 'references');
    assert.equal(await first.locator('[data-wp-nav="references"]').getAttribute('aria-current'), 'page');
    assert.equal(await first.locator('[data-wp-admin]').isVisible(), true);
    assert.equal(await first.locator('[data-wp-personal]').isVisible(), false);

    await first.locator('[data-wp-admin] > summary').click();
    const importForm = first.locator('[data-wp-reference-import]');
    const applyImport = importForm.locator('[data-wp-import-apply]');
    await first.evaluate(() => { window.__workPermitsImportDocument = true; });
    async function importFixture(content) {
        await importForm.locator('input[type=file]').setInputFiles({
            name: 'references.txt', mimeType: 'text/plain', buffer: Buffer.from(content),
        });
        await importForm.getByRole('button', { name: 'Предпросмотр' }).click();
    }
    await importFixture('departments;Несуществующая организация;Проверка');
    await importForm.locator('[data-wp-import-preview]').getByText(/Организация не найдена/).waitFor();
    assert.equal(await applyImport.isDisabled(), true);
    const importFile = '\uFEFFdepartments;Северные электросети;Проверка импорта\r\n';
    await importFixture(importFile);
    await importForm.locator('[data-wp-import-preview]').getByText(/Проверка импорта/).waitFor();
    const imported = async () => {
        const response = first.waitForResponse(r => r.url().endsWith('/reference-import/apply'));
        await applyImport.click();
        return (await (await response).json()).import;
    };
    assert.deepEqual(await imported(), { created: 1, existing: 0, total: 1 });
    await first.locator('[data-wp-feedback]').filter({hasText: /Создано: 1/}).waitFor();
    await importFixture(importFile);
    await importForm.locator('[data-wp-import-preview]').getByText(/Проверка импорта/).waitFor();
    assert.deepEqual(await imported(), { created: 0, existing: 1, total: 1 });
    assert.equal(await first.evaluate(() => window.__workPermitsImportDocument), true, 'Импорт перегрузил страницу');
    check(await http(worker, 'POST', '/reference-import/preview', {}), 'Импорт требует права управления', 403);
    check(await http(worker, 'POST', '/reference-import/apply', {}), 'Применение импорта требует права управления', 403);

    const documentsPage = await first.goto(base + '/work-permits/documents', {
        waitUntil: 'domcontentloaded',
    });
    assert.equal(documentsPage?.status(), 200, 'Страница документов недоступна');
    assert.equal(await first.locator('[data-wp-nav="documents"]').getAttribute('aria-current'), 'page');
    assert.equal(await first.locator('[data-wp-create-panel]').isVisible(), true);
    assert.equal(await first.locator('[data-wp-management]').isVisible(), false);
    for (const name of ['journal', 'references']) {
        const response = await worker.context().request.get(base + '/work-permits/' + name);
        assert.equal(response.status(), 403, 'Обычный работник получил доступ к ' + name);
    }

    const orgs = check(await http(first, 'GET', '/references/organizations'), 'Организации').items;
    const org = Number(orgs[0].id);
    const sites = check(await http(first, 'GET', '/references/facilities?organization_id=' + org), 'Объекты').items;
    const staff = check(await http(first, 'GET', '/references/employees?organization_id=' + org), 'Работники').items;
    assert.ok(org > 0 && sites.length && staff.length >= 2, 'Не загружены реальные справочники');
    const facility = Number(sites[0].id);
    const a = Number(staff.find(x => x.name.includes('Иванов')).id);
    const b = Number(staff.find(x => x.name.includes('Петров')).id);

    // Контекст Playwright разделяет cookie браузера, но не клиентскую обёртку fetch.
    const unprotected = await firstContext.request.post(base + apiPath + '/', {
        data: {
            command_id: cmd(), kind: 'permit', organization_id: org, facility_id: facility,
            work_description: 'Запрещённая запись без CSRF',
        },
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    });
    assert.equal(unprotected.status(), 403,
        'Сервер принял запрос без токена CSRF, вне браузерной обёртки');
    const created = check(await http(first, 'POST', '/', {
        kind: 'permit', organization_id: org, facility_id: facility,
        work_description: 'Проверка автоматики РЗА в реальном браузере',
        command_id: cmd(),
    }), 'Создание черновика', 201).document;
    const id = Number(created.id);
    assert.ok(id > 0, 'Новый наряд не получил номер');
    const otherOwner = await http(worker, 'GET', '/' + id);
    assert.equal(otherOwner.status, 404, 'Чужой документ виден работнику');
    for (const layout of ['report', 'form']) {
        const forbiddenPdf = await worker.context().request.get(base + apiPath + '/' + id + '/pdf?layout=' + layout);
        assert.equal(forbiddenPdf.status(), 404, 'Работник скачал чужой PDF: ' + layout);
    }
    const foreignEdit = await http(worker, 'POST', '/' + id + '/edit', {
        version: 1, command_id: cmd(), work_description: 'Недопустимое изменение',
    });
    assert.equal(foreignEdit.status, 404, 'Работник изменил чужой черновик');
    const foreignIssue = await http(worker, 'POST', '/' + id + '/issue', { version: 1, command_id: cmd() });
    assert.equal(foreignIssue.status, 403, 'Работник обошёл право выдачи');

    const updated = check(await http(first, 'POST', '/' + id + '/edit', {
        version: 1, command_id: cmd(),
        organization_id: org, facility_id: facility, department_id: null,
        work_description: 'Проверить цепи управления выключателем',
        roles: { issuer: a, producer: a, responsible_manager: '', admitter: '',
            observer: '' },
        member_ids: [a],
    }), 'Состав бригады').document;
    assert.equal(Number(updated.version), 2, 'Версия после изменения бригады');

    const issuing = {
        version: 2, planned_start: dateAt('08:00'), planned_finish: dateAt('19:00'),
        work_conditions: 'Проверить ограждение места работ',
        special_instructions: 'Связь с диспетчером',
        measures: [{ equipment: 'КРУН-10 кВ', isolation: 'Отключить ячейку',
            isolated_parts: 'Оградить смежную ячейку',
            remaining_live: 'Соседняя ячейка под напряжением' }],
    };
    const concurrentIssue = await Promise.all([
        http(first, 'POST', '/' + id + '/issue', { ...issuing, command_id: cmd() }),
        http(second, 'POST', '/' + id + '/issue', { ...issuing, command_id: cmd() }),
    ]);
    assert.deepEqual(concurrentIssue.map(x => x.status).sort(), [200, 409],
        'Один из двух одновременных запросов выдачи не был отклонён');
    let detail = check(await http(first, 'GET', '/' + id), 'После выдачи').document;
    assert.equal(detail.state, 'issued');
    assert.equal(Number(detail.version), 3);

    const firstAdmission = {
        version: 3, started_at: dateAt('09:00'), admitted_employee_id: a,
        briefed_by_employee_id: b, briefing_recipient_id: a,
        workplace: 'КРУН-10, ячейка №4',
        workplace_prepared: true, briefing_confirmed: true,
    };
    const admission = await Promise.all([
        http(first, 'POST', '/' + id + '/first-admission', {
            ...firstAdmission, command_id: cmd(),
        }),
        http(second, 'POST', '/' + id + '/first-admission', {
            ...firstAdmission, command_id: cmd(),
        }),
    ]);
    assert.deepEqual(admission.map(x => x.status).sort(), [200, 409],
        'Конкурентный первый допуск создал дубль');
    detail = check(await http(first, 'GET', '/' + id), 'После первого допуска').document;
    assert.equal(detail.lifecycle.periods.length, 1);
    assert.equal(detail.lifecycle.periods[0].workplace, 'КРУН-10, ячейка №4');
    assert.equal(Number(detail.version), 4);

    const end = async (action, at, version) => check(
        await http(first, 'POST', '/' + id + '/work-period/' + action, {
            version, command_id: cmd(), ended_at: dateAt(at),
            work_stopped: true, note: action === 'break' ? 'Проверка завершена' : 'Конец рабочего дня',
        }),
        'Завершение периода ' + action
    ).document;
    const start = async (action, at, version) => check(
        await http(first, 'POST', '/' + id + '/work-period/' + action, {
            version, command_id: cmd(), started_at: dateAt(at),
            admitted_employee_id: a, briefed_by_employee_id: b,
            briefing_recipient_id: a, workplace: 'ОПУ, панель №7',
            workplace_prepared: true, briefing_confirmed: true,
        }),
        'Возобновление ' + action
    ).document;
    assert.equal(Number((await end('break', '12:00', 4)).version), 5);
    assert.equal(Number((await start('resume', '13:00', 5)).version), 6);
    assert.equal(Number((await end('day_end', '17:00', 6)).version), 7);
    detail = check(await http(second, 'GET', '/' + id), 'После смены').document;
    assert.equal(detail.lifecycle.periods.length, 2);
    assert.equal(detail.lifecycle.periods[1].workplace, 'ОПУ, панель №7');

    const journal = await second.goto(base + '/work-permits/journal', { waitUntil: 'domcontentloaded' });
    assert.equal(journal?.status(), 200);
    const factPanel = second.locator('[data-wp-daily-panel]');
    const managerRows = second.locator('[data-wp-management-list] article');
    const permitRow = managerRows.filter({ hasText: new RegExp('Наряд №' + id + ' —') });
    const orderRow = orderId => managerRows.filter({ hasText: new RegExp('Распоряжение №' + orderId + ' —') });
    const factRequests = [];
    const collectFactRequest = request => {
        if (request.url().includes(apiPath)) factRequests.push(request);
    };
    const openFacts = async (row, name, docId) => {
        const button = row.getByRole('button', { name, exact: true });
        await second.evaluate(() => { window.__wpFactDocument = true; });
        second.on('request', collectFactRequest);
        factRequests.length = 0;
        try {
            await button.focus();
            await button.press('Enter');
            await factPanel.locator('[data-wp-daily-title]').filter({
                hasText: new RegExp('№' + docId + ' · версия'),
            }).waitFor();
            assert.equal(await factPanel.locator('[data-wp-daily-title]').evaluate(el => el === document.activeElement), true);
            assert.equal(await second.evaluate(() => window.__wpFactDocument), true);
            assert.deepEqual(factRequests.filter(r => r.method() === 'POST'), [], 'Открытие записало факты');
            assert.equal(factRequests.filter(r => r.method() === 'GET'
                && r.url().endsWith(apiPath + '/' + docId)).length, 1);
        } finally {
            second.off('request', collectFactRequest);
        }
        return button;
    };
    const closeFacts = async button => {
        await factPanel.getByRole('button', { name: 'Закрыть карточку', exact: true }).click();
        assert.equal(await factPanel.isVisible(), false);
        assert.equal(await button.evaluate(el => el === document.activeElement), true);
    };
    const expectReadOnlyFacts = async () => {
        assert.equal(await factPanel.locator('[data-wp-period-start]').isVisible(), false);
        assert.equal(await factPanel.locator('[data-wp-period-stop]').isVisible(), false);
        assert.equal(await factPanel.getByRole('textbox').count(), 0);
    };
    const active = await openFacts(permitRow, 'Рабочие смены и перерывы', id);
    assert.equal(await factPanel.locator('[data-wp-daily-work]').textContent(), 'Проверить цепи управления выключателем');
    assert.equal(await factPanel.locator('[data-wp-period-start]').isVisible(), true);
    await factPanel.getByText(/Остановка: .*перерыв/).waitFor();
    await closeFacts(active);

    const completed = check(await http(second, 'POST', '/' + id + '/complete', {
        version: 7, command_id: cmd(), completed_at: dateAt('17:10'),
        producer_employee_id: a, workplace_safe: true, crew_withdrawn: true,
        note: 'Работы завершены, ограждения проверены',
    }), 'Полное окончание').document;
    assert.equal(Number(completed.version), 8);
    const lateAdmission = await http(first, 'POST', '/' + id + '/work-period/daily_admission', {
        version: 8, command_id: cmd(), started_at: dateAt('18:00'),
        admitted_employee_id: a, briefed_by_employee_id: b,
        briefing_recipient_id: a, workplace_prepared: true, briefing_confirmed: true,
    });
    assert.equal(lateAdmission.status, 409, 'После окончания разрешён новый допуск');

    const done = await openFacts(permitRow, 'Рабочие смены и перерывы', id);
    await factPanel.getByText(/Работы завершены: .*производитель:/).waitFor();
    await expectReadOnlyFacts();
    await closeFacts(done);

    const closed = check(await http(first, 'POST', '/' + id + '/close-permit', {
        version: 8, command_id: cmd(), closed_at: dateAt('17:20'),
        closer_employee_id: a, workplace_accepted: true, documents_handed_over: true,
        note: 'Документы переданы ответственному',
    }), 'Окончательное закрытие').document;
    assert.equal(closed.state, 'closed');
    detail = check(await http(second, 'GET', '/' + id), 'Закрытый наряд').document;
    assert.equal(detail.state, 'closed');
    assert.equal(detail.lifecycle.periods.length, 2);
    const order = check(await http(first, 'POST', '/', {
        kind: 'order', organization_id: org, facility_id: facility,
        roles: { issuer: a, producer: a }, member_ids: [],
        work_description: 'Проверить маркировку <условие>',
        draft_plan: {
            time_zone: 'UTC', planned_start: issuing.planned_start, planned_finish: issuing.planned_finish,
            special_instructions: issuing.special_instructions, work_conditions: issuing.work_conditions,
            measures: issuing.measures,
        },
        command_id: cmd(),
    }), 'Регистрация распоряжения', 201).document;
    const orderId = Number(order.id);
    check(await http(first, 'POST', '/' + orderId + '/issue', {
        ...issuing, version: 1, command_id: cmd(), time_zone: 'UTC',
    }), 'Выдача распоряжения');
    const stateFilter = second.locator('[data-wp-management-state]');
    // После внешних операций существующий фильтр заново читает настоящий журнал.
    await stateFilter.selectOption('closed');
    await permitRow.waitFor();
    const historical = await openFacts(permitRow, 'Фактические события', id);
    await factPanel.getByText(/Остановка: .*конец рабочего дня/).waitFor();
    await factPanel.getByText(/Работы завершены:/).waitFor();
    await factPanel.getByText(/Документ закрыт: .*закрыл:/).waitFor();
    await expectReadOnlyFacts();
    await closeFacts(historical);
    await stateFilter.selectOption('issued');
    const issuedOrder = await openFacts(orderRow(orderId), 'Фактические события', orderId);
    assert.equal(await factPanel.locator('[data-wp-daily-work]').textContent(), 'Проверить маркировку <условие>');
    await factPanel.getByText('Фактических событий пока нет.').waitFor();
    await expectReadOnlyFacts();
    await closeFacts(issuedOrder);
    check(await http(first, 'POST', '/' + orderId + '/close-order', {
        version: 2, command_id: cmd(), closed_at: dateAt('17:20'),
        closer_employee_id: a, workplace_accepted: true, documents_handed_over: true,
    }), 'Окончательное закрытие распоряжения');
    await second.setViewportSize({ width: 390, height: 860 });
    await stateFilter.selectOption('closed');
    const closedOrderRow = orderRow(orderId).filter({ hasText: /версия 3/ });
    const historicalOrder = await openFacts(closedOrderRow, 'Фактические события', orderId);
    await factPanel.getByText(/Документ закрыт: .*закрыл:/).waitFor();
    assert.equal(await factPanel.getByText(/первый допуск|Работы завершены:/).count(), 0);
    await expectReadOnlyFacts();
    // При смене ширины боковая панель плавно освобождает место.
    // Проверяем реальную геометрию после перехода, не отменяя саму анимацию.
    await second.waitForFunction(() => {
        const content = document.querySelector('.wrapper__content');
        return content && window.matchMedia('(max-width:900px)').matches
            && Math.abs(parseFloat(getComputedStyle(content).marginLeft)) <= 1
            && content.getBoundingClientRect().width >= document.documentElement.clientWidth - 5;
    }, null, { timeout: 3000 });
    await layout(second, 390);
    await closeFacts(historicalOrder);
    check(await http(worker, 'GET', '/' + orderId), 'Факты чужого распоряжения', 404);
    console.log('[OK] Фактические события наряда и распоряжения: без перезагрузки, новые записи не создаются');

    const copyRoute = '/' + orderId + '/copy-draft';
    const snapshot = check(await http(first, 'GET', '/' + orderId), 'Исходное распоряжение').document;
    const firstCommand = { version: 3, command_id: cmd() };
    check(await http(worker, 'POST', copyRoute, firstCommand), 'Копирование чужого документа', 404);
    const noCopyCsrf = await second.context().request.post(base + apiPath + copyRoute, {
        data: firstCommand, headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    });
    assert.equal(noCopyCsrf.status(), 403, 'Копирование прошло без CSRF');
    check(await http(second, 'POST', copyRoute, { ...firstCommand, version: 2 }), 'Устаревшая версия', 409);
    check(await http(second, 'POST', copyRoute, { ...firstCommand, roles: { issuer: a } }), 'Обход ограничений плана', 422);

    const originButton = await openFacts(closedOrderRow, 'Фактические события', orderId);
    const copyButton = factPanel.getByRole('button', { name: 'Копировать в новый черновик' });
    const copyPattern = '**/api/work-permits/' + orderId + '/copy-draft';
    let persisted;
    let sent;
    const dropResponse = async route => {
        sent = route.request().postDataJSON();
        const response = await route.fetch();
        assert.equal(response.status(), 201);
        persisted = (await response.json()).document;
        assert.equal(persisted.replayed, false);
        await route.abort('failed');
    };
    await second.route(copyPattern, dropResponse, { times: 1 });
    await copyButton.press('Enter');
    await second.locator('[data-wp-feedback][data-state="error"]').waitFor();
    assert.equal(await originButton.isVisible(), true);
    const replayResponse = second.waitForResponse(r => r.url().endsWith(copyRoute) && r.request().method() === 'POST');
    await copyButton.press('Enter');
    const replay = await replayResponse;
    assert.equal(replay.status(), 201);
    assert.equal(replay.request().postDataJSON().command_id, sent.command_id);
    assert.equal((await replay.json()).document.replayed, true);
    const copyId = Number(persisted.id);
    assert.notEqual(copyId, orderId);
    const editCopy = second.locator('[data-wp-editor]');
    await editCopy.locator('[data-wp-edit-title]').filter({ hasText: new RegExp('№' + copyId + ' · черновик') }).waitFor();
    assert.equal(await editCopy.locator('[data-wp-edit-title]').evaluate(el => document.activeElement === el), true);
    assert.equal(await second.evaluate(() => window.__wpFactDocument), true, 'Копирование перезагрузило страницу');
    assert.equal(await factPanel.isVisible(), false);
    const copied = check(await http(second, 'GET', '/' + copyId), 'План нового черновика').document;
    assert.equal(copied.state, 'draft');
    assert.equal(Number(copied.version), 1);
    assert.equal(copied.kind, 'order');
    assert.equal(copied.work_description, snapshot.work_description);
    assert.equal(Number(copied.organization_id), org);
    assert.equal(Number(copied.facility_id), facility);
    assert.deepEqual(copied.crew, []);
    assert.equal(copied.draft_plan.planned_start, null);
    assert.equal(copied.draft_plan.planned_finish, null);
    assert.equal(copied.draft_plan.special_instructions, snapshot.draft_plan.special_instructions);
    assert.equal(copied.draft_plan.work_conditions, snapshot.draft_plan.work_conditions);
    assert.deepEqual(copied.draft_plan.measures, snapshot.draft_plan.measures);
    assert.equal(copied.lifecycle.issuance, null);
    assert.equal(copied.lifecycle.closure ?? null, null);
    assert.deepEqual(check(await http(first, 'GET', '/' + orderId), 'Исходник после копирования').document, snapshot);
    const legacyPermit = check(await http(first, 'GET', '/' + id), 'Исходный наряд').document;
    check(await http(second, 'POST', '/' + id + '/copy-draft', {
        command_id: sent.command_id, version: Number(legacyPermit.version),
    }), 'Команда привязана к исходнику', 409);
    const permitCopy = check(await http(first, 'POST', '/' + id + '/copy-draft', {
        command_id: cmd(), version: Number(legacyPermit.version),
    }), 'Копирование наряда без ранее сохранённого плана', 201).document;
    const cleanPermit = check(await http(first, 'GET', '/' + permitCopy.id), 'Новый наряд').document;
    assert.equal(cleanPermit.kind, 'permit');
    assert.equal(cleanPermit.draft_plan, null, 'Нельзя копировать фактические параметры выдачи вместо плана');
    assert.equal(cleanPermit.lifecycle.issuance, null);
    assert.deepEqual(cleanPermit.crew, []);
    console.log('[OK] Копия плана наряда и распоряжения, один черновик после потери ответа, факты не скопированы');

    const pdf = await first.evaluate(async ({ base, id }) => {
        const response = await fetch(base + '/api/work-permits/' + id + '/pdf');
        const bytes = await response.arrayBuffer();
        return { status: response.status, type: response.headers.get('content-type'),
            firstBytes: [...new Uint8Array(bytes).slice(0, 8)].map(x =>
                String.fromCharCode(x)).join(''), size: bytes.byteLength };
    }, { base, id });
    assert.equal(pdf.status, 200, 'Скачивание настоящего PDF: ' + JSON.stringify(pdf));
    assert.ok(pdf.type?.includes('application/pdf') && pdf.firstBytes.startsWith('%PDF-')
        && pdf.size > 10000, 'Сервер вернул некорректный PDF');
    check(await http(second, 'GET', '/management?state=closed'), 'Журнал закрытых');

    // Мобильные испытания выполняются на заново загруженном сайте,
    // а не подменой размера уже открытой настольной сессии.
    const authenticatedSession = await firstContext.storageState();
    for (const width of [320, 360, 390, 768, 1440]) {
        // Cookie из уже проверенного входа, но новый профиль и первичная загрузка
        // именно в заданной ширине: не расходуем ограничение повторных авторизаций.
        const mobileContext = await browser.newContext({
            viewport: { width, height: 860 },
            isMobile: width <= 390, hasTouch: width <= 390,
            storageState: authenticatedSession,
        });
        try {
            const mobilePage = await mobileContext.newPage();
            const loaded = await mobilePage.goto(base + '/work-permits/', {
                waitUntil: 'domcontentloaded',
            });
            assert.equal(loaded?.status(), 200, 'Наряд не открылся при ширине ' + width);
            await mobilePage.locator('[data-work-permits]').waitFor({ state: 'visible' });
            await layout(mobilePage, width);
        } finally {
            await mobileContext.close();
        }
    }
    await layout(worker, 390);
    assert.deepEqual(browserErrors, [], 'Ошибки браузера');
    console.log('Реальный HTTP/MySQL: две сессии, конкурентная выдача/допуск,'
        + ' весь цикл, права, мобильные экраны, PDF — успешно');
} catch (e) {
    await writeFile('/tmp/work-permits-live-error.json', JSON.stringify({
        error: String(e), browserErrors, pageUrls: pages.map(x => x.url()),
    }, null, 2));
    for (const [index, page] of pages.entries()) {
        await page.screenshot({ path: '/tmp/work-permits-live-' + index + '.png',
            fullPage: true }).catch(() => {});
    }
    throw e;
} finally {
    await browser.close();
}
