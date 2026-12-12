import assert from 'node:assert/strict';
import {chromium} from 'playwright';

const base = new URL(process.env.E2E_ORIGIN || 'http://127.0.0.1:18096');
if (!['127.0.0.1', 'localhost'].includes(base.hostname)) throw new Error('Требуется одноразовый стенд');
const origin = base.origin + '/workspace';
const browser = await chromium.launch({headless:true, executablePath:process.env.E2E_CHROMIUM_PATH});

async function login(username, width) {
    const page = await browser.newPage({viewport:{width,height:900}});
    await page.goto(origin + '/auth/login/');
    await page.locator('#login').fill(username);
    await page.locator('#password').fill(process.env.E2E_PASSWORD);
    await Promise.all([page.waitForURL(u => !u.pathname.includes('/auth/login')),
        page.locator('button[type=submit]').first().click()]);
    if (username === 'auto-e2e-owner') {
        const scope = page.locator('[data-auto-vehicles]');
        await page.setViewportSize({width:320,height:900});
        await page.emulateMedia({reducedMotion:'reduce'});
        const match = input => input.pathname.replace(/\/$/,'') === '/workspace/api/auto';
        const retry = scope.getByRole('button',{name:'Повторить загрузку списка'});
        let reads = 0, release;
        const held = new Promise(resolve => { release = resolve; });
        await page.route(match, async route => {
            if (route.request().method() !== 'GET') return route.continue();
            reads++;
            if (reads === 1) return route.abort('failed');
            if (reads === 2) await held;
            return route.continue();
        });
        try {
            assert.equal((await page.goto(origin + '/auto/')).status(), 200);
            await page.evaluate(() => { window.__autoListDocument = true; });
            await retry.waitFor({timeout:3500});
            assert.match(await scope.locator('[data-auto-list-status]').textContent(), /Не удалось загрузить список машин/);
            assert.equal(reads, 1, 'Нельзя повторять первый запрос автоматически');
            const retryStarted = page.waitForRequest(r => r.method() === 'GET' && match(new URL(r.url())), {timeout:8000});
            await retry.press('Enter');
            await page.waitForFunction(() => document.querySelector('[data-auto-list-retry]').disabled
                && document.querySelector('[data-auto-list]').getAttribute('aria-busy') === 'true');
            await retryStarted;
            await page.keyboard.press('Enter');
            assert.equal(reads, 2, 'Повторное нажатие не должно дублировать GET');
            release();
            await retry.waitFor({state:'hidden',timeout:8000});
            await scope.locator('[data-auto-list]').getByText('Нет активных машин.',{exact:true}).waitFor();
            assert.equal(await scope.locator('[data-auto-list]').getAttribute('aria-busy'), 'false');
            assert.equal(await scope.locator('[data-auto-list-status]').textContent(), '');
            assert.equal(await scope.locator('[data-auto-list]').evaluate(element => element === document.activeElement), true);
            assert.equal(await page.evaluate(() => window.__autoListDocument), true);
            assert.equal(reads, 2);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth+2));
            console.log('Авто: первый GET оборван, один повтор с клавиатуры восстановил список без перезагрузки');
        } finally {
            release();
            await page.unroute(match);
        }
        await page.setViewportSize({width,height:900});
        return page;
    }
    assert.equal((await page.goto(origin + '/auto/')).status(), 200);
    return page;
}

try {
    const owner = await login('auto-e2e-owner', 1280);
    const driver = await login('auto-e2e-driver', 390);
    await owner.getByRole('link', {name:'Авто',exact:true}).first().waitFor();
    await owner.evaluate(() => { window.__autoSameDocument = true; });
    const create = owner.locator('[data-auto-create]');
    await create.locator('[name=title]').fill('Тестовый автопарк');
    await create.locator('[name=usage_mode]').selectOption('fleet');
    const saved = owner.waitForResponse(r => /\/api\/auto\/[a-f0-9]{32}\/?$/.test(new URL(r.url()).pathname)
        && r.request().method() === 'POST');
    await create.getByRole('button', {name:'Добавить машину'}).click();
    const response = await saved.catch(async error => {
        const feedback = await owner.locator('[data-auto-feedback]').textContent();
        throw new Error('Создание машины: ' + (feedback || 'нет ответа') + ' (' + error.name + ')');
    });
    const card = await response.json();
    assert.equal(card.status, 'ok', JSON.stringify(card));
    await owner.locator('[data-auto-title]').filter({hasText:'Тестовый автопарк'}).waitFor();
    assert.equal((await driver.request.get(origin + '/api/auto/' + card.uid)).status(), 404);

    const carSearch = '/search/?' + new URLSearchParams({q:'Тестовый автопарк',module:'auto'});
    await driver.goto(origin + carSearch);
    await driver.locator('[data-search-empty]').waitFor();
    const assign = owner.locator('[data-auto-assign]');
    await assign.locator('[name=user_id]').fill(process.env.E2E_DRIVER_ID);
    await assign.locator('[name=role]').selectOption('driver');
    await assign.getByRole('button', {name:'Назначить'}).click();
    await owner.locator('[data-auto-members]').getByRole('button', {name:'Отозвать'}).waitFor();
    await driver.goto(origin + carSearch);
    const search = driver.locator('[data-workspace-search]');
    assert.equal(await search.locator('[name=module]').inputValue(), 'auto');
    const exact = search.locator('[data-search-result]').filter({hasText:'Тестовый автопарк'});
    await exact.waitFor();
    assert.equal(await exact.getAttribute('href'), '/workspace/auto/?vehicle=' + card.uid);
    await driver.evaluate(() => { window.__autoSearchSameDocument = true; });
    await exact.click();
    await driver.locator('[data-auto-title]').filter({hasText:'Тестовый автопарк'}).waitFor();
    assert.equal(await driver.evaluate(() => window.__autoSearchSameDocument), true);

    await driver.locator('[data-auto-role]').filter({hasText:'Водитель'}).waitFor();
    assert.equal(await driver.locator('[data-auto-access]').isVisible(), false);
    const addFuel=owner.locator('[data-auto-add-fuel]');
    await addFuel.locator('[name=title]').fill('Пропановый контур');
    await addFuel.locator('[name=fuel_type]').selectOption('lpg');
    await addFuel.locator('[name=at]').fill('2026-12-01T10:00');
    await addFuel.getByRole('button',{name:'Добавить систему'}).click();
    const refuel=owner.locator('[data-auto-refuel]');
    await refuel.waitFor();
    const distanceBasis = refuel.locator('[name=distance_basis]');
    assert.equal(await distanceBasis.getAttribute('aria-describedby'), 'auto-distance-basis-help');
    const help = await refuel.locator('#auto-distance-basis-help').textContent();
    assert.match(help, /прогреве.*на бензине.*смешанный пробег.*приблизительным/);
    for (const [at,qty,odo,trip,full,basis,expected] of [
        ['2026-12-01T11:00','40','10000','80',true,'fuel_only',''],
        ['2026-12-02T11:00','10','10100','100',false,'fuel_only',''],
        ['2026-12-03T11:00','28','10350','250',true,'fuel_only','10.86 л/100 км'],
        ['2026-12-04T11:00','15','10500','',true,'mostly_fuel','Примерно 10 л/100 км'],
    ]) {
        for (const [key,value] of Object.entries({at,quantity:qty,odometer_km:odo,trip_km:trip,cost:'950.50'})) {
            await refuel.locator('[name='+key+']').fill(value);
        }
        await distanceBasis.selectOption(basis);
        await refuel.locator('[name=reset_confirmed]').check();
        if (full) await refuel.locator('[name=is_full]').check();
        try {
            const [response] = await Promise.all([
                owner.waitForResponse(r => r.request().method()==='POST'
                    && new URL(r.url()).pathname.replace(/\/$/,'').endsWith('/fuel'), {timeout:8000}),
                refuel.getByRole('button',{name:'Записать заправку'}).click({timeout:8000}),
            ]);
            assert.equal(response.status(),200);
        } catch (error) {
            const state = await refuel.evaluate(f => ({
                invalid:[...f.elements].filter(el=>el.validity&&!el.validity.valid).map(el=>el.name),
                at:f.elements.at.value, button:f.querySelector('button').disabled,
                feedback:document.querySelector('[data-auto-feedback]').textContent,
                selected:document.querySelector('[data-auto-fuel-system]').value.length,
            }));
            throw new Error('Заправка '+at+' не сохранена: '+JSON.stringify(state)+' '+error.message);
        }
        await refuel.locator('[name=quantity]').waitFor();
        await owner.waitForFunction(()=>document.querySelector('[data-auto-refuel] [name=quantity]').value==='');
        if (expected) await owner.locator('[data-auto-cycle]').filter({hasText:expected}).waitFor();
    }
    await owner.locator('[data-auto-refuels]').getByText(/950\.5000/).first().waitFor();
    await driver.reload();
    await driver.locator('[data-auto-list]').getByRole('button',{name:'Тестовый автопарк'}).click();
    await driver.locator('[data-auto-cycle]').filter({hasText:'Примерно 10 л/100 км'}).waitFor();
    assert.equal(await driver.locator('[data-auto-refuels]').getByText(/950\.5000/).count(),0);
    const maintenance = driver.locator('[data-auto-maintenance-form]');
    await maintenance.locator('[name=kind]').selectOption('lpg_service');
    for (const [key,value] of Object.entries({title:'Фильтр ГБО', at:'2026-12-01T12:00', odometer_km:'10010',
        due_odometer_km:'10320', due_on:'2026-12-03', cost:'1200.50'})) {
        await maintenance.locator('[name='+key+']').fill(value);
    }
    const maintenanceSubmit = maintenance.getByRole('button', {name:'Записать работу или расход'});
    const maintenancePath = /\/api\/auto\/[^/]+\/maintenance\/?$/;
    let attempts = 0;
    let command;
    const onMaintenance = async route => {
        if (route.request().method() !== 'POST') return route.continue();
        const body = route.request().postDataJSON();
        attempts++;
        if (attempts === 1) {
            command = body;
            return route.fulfill({status:503, json:{status:'error', message:'Временная ошибка сохранения'}});
        }
        assert.equal(body.command_id, command.command_id);
        assert.equal(body.uid, command.uid);
        await maintenance.locator('[name=title]').focus();
        return route.continue();
    };
    await driver.route(maintenancePath, onMaintenance);
    try {
        await maintenanceSubmit.focus();
        await maintenanceSubmit.press('Enter');
        await driver.locator('[data-auto-feedback]').getByText('Временная ошибка сохранения').waitFor();
        await driver.waitForFunction(() => {
            const button = document.querySelector('[data-auto-maintenance-form] [type=submit]');
            return button && !button.disabled;
        });
        assert.equal(await maintenanceSubmit.evaluate(button => button === document.activeElement), true,
            'После ошибки фокус возвращается к кнопке сохранения');
        assert.equal(await maintenance.locator('[name=title]').inputValue(), 'Фильтр ГБО');
        const [workSaved] = await Promise.all([
            driver.waitForResponse(r => r.request().method() === 'POST' && maintenancePath.test(new URL(r.url()).pathname)),
            maintenanceSubmit.press('Enter'),
        ]);
        assert.equal(workSaved.status(), 200);
        assert.equal(attempts, 2);
    } finally {
        await driver.unroute(maintenancePath, onMaintenance);
    }
    const driverEntry = driver.locator('[data-auto-maintenance-rows]').getByText(/Фильтр ГБО/);
    await driverEntry.waitFor();
    await driver.waitForFunction(() => !document.querySelector('[data-auto-maintenance-form] [type=submit]').disabled);
    assert.equal(await maintenance.locator('[name=title]').evaluate(input => input === document.activeElement), true,
        'Сохранение не перехватывает фокус, перенесённый пользователем');
    assert.match(await driverEntry.textContent(), /срок на 10320 км \(наступил\)/);
    assert.doesNotMatch(await driverEntry.textContent(), /1200\.5000/);
    await owner.locator('[data-auto-list]').getByRole('button',{name:'Тестовый автопарк'}).click();
    await owner.locator('[data-auto-maintenance-rows]').getByText(/1200\.5000/).waitFor();
    const stateButton = owner.locator('[data-auto-change-state]');
    const maintenanceRead = r => r.request().method() === 'GET' && maintenancePath.test(new URL(r.url()).pathname);
    await Promise.all([owner.waitForResponse(maintenanceRead),
        owner.getByRole('button', {name:'Архивировать'}).click()]);
    const restore = owner.getByRole('button', {name:'Вернуть из архива'});
    await restore.waitFor();
    await owner.waitForFunction(() => !document.querySelector('[data-auto-change-state]').disabled);

    let releaseRead;
    const gate = new Promise(resolve => { releaseRead = resolve; });
    const pauseMaintenance = async route => {
        if (route.request().method() === 'GET') await gate;
        await route.continue();
    };
    await owner.route(maintenancePath, pauseMaintenance);
    try {
        const refresh = owner.waitForRequest(r => r.method() === 'GET' && maintenancePath.test(new URL(r.url()).pathname));
        await owner.locator('[data-auto-members]').getByRole('button', {name:'Отозвать'}).click();
        await refresh;
        await owner.locator('[data-auto-history]').getByText(/Доступ отозван/).waitFor();
        assert.equal(await restore.isDisabled(), true, 'Восстановление недоступно, пока карточка обновляется');
        assert.equal((await driver.request.get(origin + '/api/auto/' + card.uid)).status(), 404);
    } finally {
        releaseRead();
        await owner.unroute(maintenancePath, pauseMaintenance);
    }
    await owner.waitForFunction(() => !document.querySelector('[data-auto-change-state]').disabled);

    let restorePosts = 0;
    const isRestore = r => r.method() === 'POST' && r.postDataJSON()?.action === 'restore';
    const countRestore = r => { if (isRestore(r)) restorePosts++; };
    owner.on('request', countRestore);
    try {
        const [restored] = await Promise.all([
            owner.waitForResponse(r => isRestore(r.request())),
            restore.press('Enter'),
        ]);
        assert.equal(restored.status(), 200);
        await owner.locator('[data-auto-history]').getByText(/Машина восстановлена/).waitFor();
        await owner.waitForFunction(() => {
            const button = document.querySelector('[data-auto-change-state]');
            return !button.disabled && document.activeElement === button;
        });
        assert.equal(await stateButton.innerText(), 'Архивировать');
        assert.equal(restorePosts, 1);
    } finally {
        owner.off('request', countRestore);
    }
    assert.equal((await driver.request.get(origin + '/api/auto/' + card.uid)).status(), 404);
    await driver.goto(origin + carSearch);
    await driver.locator('[data-search-empty]').waitFor();
    await driver.goto(origin + '/auto/?vehicle=' + card.uid);
    await driver.locator('[data-auto-feedback]').filter({hasText:/не найдена|недоступна/}).waitFor();
    assert.equal(await owner.evaluate(() => window.__autoSameDocument), true);
    console.log('Авто: карточка, LPG-цикл, финансовая видимость, мобильный водитель, архив и отзыв без перезагрузки подтверждены');
} finally {
    await browser.close();
}
