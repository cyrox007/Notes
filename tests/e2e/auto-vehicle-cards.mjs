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

    const assign = owner.locator('[data-auto-assign]');
    await assign.locator('[name=user_id]').fill(process.env.E2E_DRIVER_ID);
    await assign.locator('[name=role]').selectOption('driver');
    await assign.getByRole('button', {name:'Назначить'}).click();
    await owner.locator('[data-auto-members]').getByRole('button', {name:'Отозвать'}).waitFor();
    await driver.reload();
    await driver.locator('[data-auto-list]').getByRole('button', {name:'Тестовый автопарк'}).click();
    await driver.locator('[data-auto-role]').filter({hasText:'Водитель'}).waitFor();
    assert.equal(await driver.locator('[data-auto-access]').isVisible(), false);
    await owner.getByRole('button', {name:'Архивировать'}).click();
    await owner.getByRole('button', {name:'Вернуть из архива'}).waitFor();
    await owner.locator('[data-auto-members]').getByRole('button', {name:'Отозвать'}).click();
    await owner.locator('[data-auto-history]').getByText(/Доступ отозван/).waitFor();
    assert.equal((await driver.request.get(origin + '/api/auto/' + card.uid)).status(), 404);
    await owner.getByRole('button', {name:'Вернуть из архива'}).click();
    await owner.locator('[data-auto-history]').getByText(/Машина восстановлена/).waitFor();
    assert.equal((await driver.request.get(origin + '/api/auto/' + card.uid)).status(), 404);
    assert.equal(await owner.evaluate(() => window.__autoSameDocument), true);
    console.log('Авто: карточка, мобильный водитель, архив и отзыв без перезагрузки подтверждены');
} finally {
    await browser.close();
}
