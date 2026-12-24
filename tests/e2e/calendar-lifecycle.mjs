import assert from 'node:assert/strict';
import { chromium } from 'playwright';

function requiredEnv(name) {
  const value = process.env[name];
  if (!value) throw new Error(`Не задана обязательная переменная окружения: ${name}`);
  return value;
}

const origin = requiredEnv('E2E_ORIGIN');
const basePathRaw = requiredEnv('E2E_BASE_PATH');
const aliceUser = requiredEnv('E2E_ALICE_USER');
const alicePassword = requiredEnv('E2E_ALICE_PASSWORD');
const bobUser = requiredEnv('E2E_BOB_USER');
const bobPassword = requiredEnv('E2E_BOB_PASSWORD');
const basePath = '/' + basePathRaw.replace(/^\/+|\/+$/g, '');
const baseUrl = origin + basePath;

const browser = await chromium.launch({ headless: true, executablePath: process.env.E2E_CHROMIUM_PATH });
const testExternalMetadata = process.env.E2E_CALENDAR_EXTERNAL_METADATA === '1';
const pageErrors = [];
const escapedRequests = [];
const unexpectedHttpErrors = [];

function stage(message) {
  console.log(`[Calendar E2E] ${message}`);
}

function instrument(page) {
  page.on('pageerror', (error) => pageErrors.push(error));
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (url.origin === origin && url.pathname !== basePath && !url.pathname.startsWith(basePath + '/')) {
      escapedRequests.push(url.pathname);
    }
  });
  page.on('response', (response) => {
    const url = new URL(response.url());
    const injectedSaveFailure = response.status() === 503
      && response.request().method() === 'POST'
      && response.url() === `${baseUrl}/api/calendar/events`
      && response.headers()['x-calendar-test-fixture'] === 'save-unavailable';
    if (!injectedSaveFailure && url.origin === origin && response.status() >= 400 && !url.pathname.includes('/api/calendar/events/')) {
      unexpectedHttpErrors.push(`${response.status()} ${url.pathname}`);
    }
  });
}

async function login(page, username, password) {
  const response = await page.goto(`${baseUrl}/auth/login/`, { waitUntil: 'domcontentloaded' });
  if (!response || response.status() !== 200) {
    throw new Error(`Страница входа для ${username} вернула ${response?.status()}`);
  }
  await page.locator('#login').fill(username);
  await page.locator('#password').fill(password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/auth/login'), { timeout: 15000 }),
    page.getByRole('button', { name: 'Войти' }).click(),
  ]);
}

async function issueKey(context, scope) {
  const page = await context.newPage();
  try {
    await page.goto(`${baseUrl}/tasks/api-tokens/manage/`);
    await page.getByText('Список подключений обновлён', { exact: true }).waitFor();
    const form = page.locator('[data-token-create]');
    await form.locator('[name="name"]').fill('Calendar API E2E');
    await form.locator('[name="scope"]').selectOption(scope);
    const issued = page.waitForResponse((response) =>
      response.request().method() === 'POST'
      && new URL(response.url()).pathname.replace(/\/$/, '').endsWith('/tasks/api-tokens'));
    await form.locator('button[type="submit"]').click();
    const response = await issued;
    assert.equal(response.status(), 201);
    const { created } = await response.json();
    assert.equal(created.scope, scope);
    return { id: created.id, token: created.token, csrf: await form.locator('[name="csrf_token"]').inputValue() };
  } finally {
    await page.close();
  }
}

async function externalMetadata(uid, token, status) {
  const response = await fetch(`${baseUrl}/api/v1/calendar/events/${uid}`, {
    headers: token ? { Authorization: 'Bearer ' + token } : {},
  });
  assert.equal(response.status, status);
  assert.match(response.headers.get('cache-control') || '', /no-store/);
  return response.json();
}

async function openCalendar(page) {
  const response = await page.goto(`${baseUrl}/calendar/`, { waitUntil: 'domcontentloaded' });
  if (!response || response.status() !== 200) {
    throw new Error(`Calendar вернул HTTP ${response?.status()}`);
  }
  await page.locator('[data-calendar-root]').waitFor({ state: 'visible', timeout: 10000 });
  await page.locator('[data-calendar-loading]').waitFor({ state: 'hidden', timeout: 10000 });
}

function localDateParts(daysAhead = 1) {
  const value = new Date();
  value.setDate(value.getDate() + daysAhead);
  const pad = (part) => String(part).padStart(2, '0');
  const date = `${value.getFullYear()}-${pad(value.getMonth() + 1)}-${pad(value.getDate())}`;
  return {
    date,
    start: `${date}T10:15`,
    end: `${date}T11:30`,
    until: (() => {
      const until = new Date(value);
      until.setDate(until.getDate() + 21);
      return `${until.getFullYear()}-${pad(until.getMonth() + 1)}-${pad(until.getDate())}`;
    })(),
    weekday: ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'][value.getDay()],
  };
}

async function waitForCalendarIdle(page) {
  await page.locator('[data-calendar-loading]').waitFor({ state: 'hidden', timeout: 10000 });
}

async function verifyDayReadRecovery(page) {
  const day = page.locator('[data-calendar-view="day"]');
  const next = page.locator('[data-calendar-next]');
  const period = page.locator('[data-calendar-period]');
  const feedback = page.locator('[data-calendar-feedback]');
  await day.press('Enter');
  await waitForCalendarIdle(page);
  const oldPeriod = await period.textContent();
  await page.evaluate(() => { document.documentElement.dataset.calendarReadRecovery = 'same-document'; });
  const endpoint = url => url.origin === origin && url.pathname === basePath + '/api/calendar/events'
    && url.searchParams.has('from') && url.searchParams.has('to');
  let failureUrl, release;
  const wait = new Promise(resolve => { release = resolve; });
  const failFirstRead = async route => {
    failureUrl = route.request().url();
    await wait;
    await route.abort('failed');
  };
  await page.route(endpoint, failFirstRead, { times: 1 });
  try {
    await next.press('Enter');
    await page.locator('[data-calendar-loading]').waitFor({ state: 'visible', timeout: 10000 });
    assert.notEqual(await period.textContent(), oldPeriod);
    assert.equal(await next.evaluate(button => button === document.activeElement), true);
    release();
    await feedback.filter({ hasText: /^Не удалось загрузить календарь\.$/ })
      .waitFor({ state: 'visible', timeout: 10000 });
    await page.getByText('Не удалось открыть расписание.', { exact: true }).waitFor();
    await waitForCalendarIdle(page);
    assert.equal(await next.evaluate(button => button === document.activeElement), true);
    const selectedPeriod = await period.textContent();
    const [response] = await Promise.all([
      page.waitForResponse(item => item.url() === failureUrl && item.request().method() === 'GET', { timeout: 10000 }),
      day.press('Enter'),
    ]);
    assert.equal(response.status(), 200);
    await waitForCalendarIdle(page);
    await feedback.waitFor({ state: 'hidden', timeout: 10000 });
    assert.equal(await period.textContent(), selectedPeriod);
    assert.equal(await day.evaluate(button => button === document.activeElement), true);
    assert.equal(await page.locator('html').getAttribute('data-calendar-read-recovery'), 'same-document');
  } finally {
    release();
    await page.unroute(endpoint, failFirstRead);
  }
  await page.locator('[data-calendar-today]').press('Enter');
  await waitForCalendarIdle(page);
}

async function verifyLatestDayReadMobile(storageState) {
  const context = await browser.newContext({
    storageState, locale: 'ru-RU', timezoneId: 'Europe/Stockholm',
    viewport: {width: 390, height: 844}, isMobile: true, hasTouch: true,
  });
  const page = await context.newPage();
  const cdp = await context.newCDPSession(page);
  await cdp.send('Network.enable');
  await cdp.send('Network.emulateNetworkConditions', {
    offline: false, latency: 180, downloadThroughput: 40000, uploadThroughput: 12000,
  });
  instrument(page);
  const created = [];
  try {
    await openCalendar(page);
    const markers = ['Устаревший период ' + Date.now(), 'Актуальный период ' + Date.now()];
    for (let offset = 1; offset <= 2; offset++) {
      const result = await page.evaluate(async ({offset, title}) => {
        const day = new Date();
        day.setDate(day.getDate() + offset);
        const date = [day.getFullYear(), String(day.getMonth()+1).padStart(2,'0'), String(day.getDate()).padStart(2,'0')].join('-');
        const response = await fetch(wspace.path('/api/calendar/events'), {
          method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json'},
          body:JSON.stringify({title,starts_at:date+'T10:00',ends_at:date+'T11:00',
            timezone:'Europe/Stockholm',all_day:false,recurrence:null,reminder_offsets:[]}),
        });
        return {status:response.status, uid:(await response.json()).event?.uid};
      }, {offset,title:markers[offset-1]});
      assert.equal(result.status, 200);
      assert.ok(result.uid);
      created.push(result.uid);
    }
    const day = page.locator('[data-calendar-view="day"]');
    const next = page.locator('[data-calendar-next]');
    const loading = page.locator('[data-calendar-loading]');
    await day.press('Enter');
    await waitForCalendarIdle(page);
    const endpoint = url => url.origin === origin && url.pathname === basePath + '/api/calendar/events'
      && url.searchParams.has('from') && url.searchParams.has('to');
    let release, first;
    const held = new Promise(resolve => { release = resolve; });
    const pauseFirst = async route => {
      first = route.request();
      await held;
      await route.continue().catch(() => {});
    };
    await page.route(endpoint, pauseFirst, {times: 1});
    try {
      await next.press('Enter');
      await loading.waitFor({state: 'visible'});
      const deadline = Date.now() + 10000;
      while (!first && Date.now() < deadline) await new Promise(resolve => setTimeout(resolve, 20));
      assert.ok(first, 'Первый запрос периода не дошёл до сетевой фикстуры');
      const started = Date.now();
      let releaseLatest;
      const latestHeld = new Promise(resolve => { releaseLatest = resolve; });
      const pauseLatest = async route => {
        await latestHeld;
        await route.continue().catch(() => {});
      };
      await page.route(endpoint, pauseLatest, {times:1});
      try {
        const [aborted, currentRequest] = await Promise.all([
          page.waitForEvent('requestfailed', {predicate: request => request === first, timeout: 10000}),
          page.waitForRequest(request => endpoint(new URL(request.url())) && request.url() !== first.url()),
          next.press('Enter'),
        ]);
        assert.match(aborted.failure()?.errorText || '', /ABORTED/i);
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        assert.equal(await loading.isVisible(), true, 'Отмена старого запроса не должна скрывать текущий индикатор');
        const latest = page.waitForResponse(response => response.request() === currentRequest, {timeout:10000});
        releaseLatest();
        const response = await latest;
        assert.equal(response.status(), 200);
        assert.match(response.headers()['cache-control'] || '', /no-store/i);
        const payload = await response.json();
        assert.ok(payload.events.some(event => event.uid === created[1] && event.title === markers[1]));
        assert.ok(!payload.events.some(event => event.uid === created[0]));
      } finally {
        releaseLatest();
        await page.unroute(endpoint, pauseLatest);
      }
      await waitForCalendarIdle(page);
      await page.locator('[data-calendar-feedback]').waitFor({state: 'hidden'});
      const latestCard = page.locator('.calendar-agenda-card').filter({hasText:markers[1]});
      await latestCard.waitFor({state:'visible'});
      assert.equal(await page.locator('.calendar-agenda-card').filter({hasText:markers[0]}).count(), 0);
      release();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      assert.equal(await latestCard.count(), 1);
      assert.equal(await page.locator('.calendar-agenda-card').filter({hasText:markers[0]}).count(), 0);
      stage(`390px/180ms: устаревший период не отображён, актуальное событие подтверждено, ${Date.now() - started} мс`);
    } finally {
      release();
      await page.unroute(endpoint, pauseFirst);
    }
    await verifyDayReadRecovery(page);
  } finally {
    for (const uid of created) {
      await page.evaluate(async uid => {
        const response = await fetch(wspace.path('/api/calendar/events/' + encodeURIComponent(uid)), {method:'DELETE'});
        if (!response.ok) throw new Error('Не удалось удалить тестовое событие: ' + response.status);
      }, uid);
    }
    await context.close();
  }
}

async function verifyEditorRacesMobile(storageState) {
  const context = await browser.newContext({
    storageState, locale: 'ru-RU', timezoneId: 'Europe/Stockholm',
    viewport: {width: 390, height: 844}, isMobile: true, hasTouch: true, reducedMotion:'reduce',
  });
  const page = await context.newPage();
  const cdp = await context.newCDPSession(page);
  await cdp.send('Network.enable');
  await cdp.send('Network.emulateNetworkConditions', {
    offline:false, latency:180, downloadThroughput:40000, uploadThroughput:12000,
  });
  await page.addInitScript(() => localStorage.setItem('workspace.calendar.view','day'));
  instrument(page);
  const api = baseUrl + '/api/calendar/events';
  const editor = page.locator('[data-calendar-editor]');
  const fields = name => editor.locator('[data-field="' + name + '"]');
  const save = editor.locator('[data-calendar-save]');
  const remove = editor.locator('[data-calendar-delete]');
  const form = editor.locator('[data-calendar-form]');
  const modalFeedback = editor.locator('[data-calendar-form-feedback]');
  const create = page.locator('[data-calendar-create]');
  const card = title => page.locator('.calendar-agenda-card').filter({hasText:title});
  const firstTitle = 'Мобильная гонка A ' + Date.now();
  const secondTitle = 'Мобильная гонка B ' + Date.now();
  let first, second;
  const waitAbort = () => page.waitForEvent('requestfailed', {
    predicate: request => request.method() === 'GET' && request.url() === api + '/' + first,
    timeout:10000,
  });
  const readHold = async (trigger) => {
    let release;
    const held = new Promise(resolve => { release = resolve; });
    const pause = async route => {
      await held;
      await route.continue().catch(() => {});
    };
    await page.route(api + '/' + first, pause, {times:1});
    try {
      await Promise.all([
        page.waitForRequest(request => request.method() === 'GET' && request.url() === api + '/' + first),
        card(firstTitle).press('Enter'),
      ]);
      await editor.waitFor({state:'visible'});
      assert.equal(await fields('uid').inputValue(), '');
      assert.equal(await form.getAttribute('aria-busy'), 'true');
      assert.equal(await save.isDisabled(), true);
      assert.equal(await remove.isHidden(), true);
      const [aborted] = await Promise.all([waitAbort(), trigger()]);
      assert.match(aborted.failure()?.errorText || '', /ABORTED/i);
    } finally {
      release();
      await page.unroute(api + '/' + first, pause);
    }
  };
  const makeEvent = async title => page.evaluate(async ({api, title}) => {
    const now = new Date();
    const pad = val => String(val).padStart(2, '0');
    const date = [now.getFullYear(),pad(now.getMonth()+1),pad(now.getDate())].join('-');
    const response = await fetch(api, {
      method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json'},
      body:JSON.stringify({title,starts_at:date+'T10:00',ends_at:date+'T11:00',
        timezone:'Europe/Stockholm',all_day:false,recurrence:null,reminder_offsets:[]}),
    });
    return {status:response.status, uid:(await response.json()).event?.uid};
  }, {api,title});
  const currentEvent = async uid => {
    const response = await context.request.get(api + '/' + uid);
    assert.equal(response.status(), 200);
    return (await response.json()).event;
  };
  try {
    await openCalendar(page);
    const createdA = await makeEvent(firstTitle);
    const createdB = await makeEvent(secondTitle);
    assert.equal(createdA.status, 200);
    assert.equal(createdB.status, 200);
    first = createdA.uid;
    second = createdB.uid;
    assert.ok(first && second && first !== second);
    await openCalendar(page);
    await readHold(() => page.keyboard.press('Escape'));
    await editor.waitFor({state:'hidden'});
    assert.equal(await fields('uid').inputValue(), '');
    await modalFeedback.waitFor({state:'hidden'});

    // Воспроизводим смену намерения раньше завершения запроса, даже если
    // анимация модального окна уже закрывает кнопку от указателя.
    await readHold(() => create.evaluate(button => button.click()));
    assert.equal(await fields('uid').inputValue(), '');
    assert.equal(await save.isEnabled(), true);
    assert.equal(await remove.isHidden(), true);
    await modalFeedback.waitFor({state:'hidden'});
    await page.keyboard.press('Escape');
    await editor.waitFor({state:'hidden'});

    let updated = secondTitle;
    for (const method of ['PUT','DELETE']) {
      const intended = updated;
      let releaseLatest;
      const latestHeld = new Promise(resolve => { releaseLatest = resolve; });
      const pauseLatest = async route => {
        await latestHeld;
        await route.continue().catch(() => {});
      };
      await page.route(api + '/' + second, pauseLatest, {times:1});
      try {
        const currentRequest = page.waitForRequest(request => request.method() === 'GET' && request.url() === api + '/' + second);
        await readHold(() => card(intended).evaluate(button => button.click()));
        await currentRequest;
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        assert.equal(await form.getAttribute('aria-busy'), 'true');
        assert.equal(await save.isDisabled(), true);
        assert.equal(await remove.isHidden(), true);
        releaseLatest();
        await waitForEditorEvent(page, editor, second, intended);
      } finally {
        releaseLatest();
        await page.unroute(api + '/' + second, pauseLatest);
      }
      assert.equal(await form.getAttribute('aria-busy'), null);
      await modalFeedback.waitFor({state:'hidden'});
      if (method === 'PUT') {
        updated += ' обновлено';
        await fields('title').fill(updated);
      } else {
        page.once('dialog', dialog => dialog.accept());
      }
      const [response] = await Promise.all([
        page.waitForResponse(item => item.request().method() === method && item.url().startsWith(api + '/')),
        (method === 'PUT' ? save : remove).click(),
      ]);
      assert.equal(response.url(), api + '/' + second);
      assert.equal(response.status(), 200);
      await editor.waitFor({state:'hidden'});
      await waitForCalendarIdle(page);
      assert.equal((await currentEvent(first)).title, firstTitle, 'Устаревший UID не должен становиться целью записи');
      if (method === 'PUT') assert.equal((await currentEvent(second)).title, updated);
      else assert.equal(await card(updated).count(), 0);
    }

    await readHold(() => page.evaluate(() => {
      const link = document.querySelector('.sidebar__menu [data-nav-key="home"]');
      return wspace.navigation.visit(link.href);
    }));
    await page.locator('[data-calendar-root]').waitFor({state:'detached'});
    await page.goto(baseUrl + '/calendar/?event=' + first, {waitUntil:'domcontentloaded'});
    await waitForEditorEvent(page, editor, first, firstTitle);
    stage('390px/180ms: редактор отменяет старые GET; сохранение и удаление меняют только выбранный UID');
  } finally {
    await context.close();
  }
}

async function waitForEditorEvent(page, editor, uid, expectedTitle = '') {
  await editor.waitFor({ state: 'visible', timeout: 10000 });
  await page.waitForFunction(
    ({ uidValue, titleValue }) => {
      const root = document.querySelector('[data-calendar-editor]');
      const form = root?.querySelector('[data-calendar-form]');
      const uidField = root?.querySelector('[data-field="uid"]');
      const titleField = root?.querySelector('[data-field="title"]');
      if (!root || root.hidden || !form || !uidField || !titleField) return false;
      if (form.classList.contains('is-saving')) return false;
      if (uidField.value !== uidValue) return false;
      return titleValue === '' || titleField.value === titleValue;
    },
    { uidValue: uid, titleValue: expectedTitle },
    { timeout: 10000 }
  );
}

async function searchCalendar(page, term) {
  const search = page.locator('[data-workspace-search]');
  if (!(await search.isVisible())) {
    const menu = page.locator(':is(.workspace-mobile-nav__more,.navbar__menu-button):visible');
    if (await menu.isVisible() && await menu.getAttribute('aria-expanded') !== 'true') await menu.click();
    await page.locator('.sidebar__menu [data-nav-key="search"]').click();
    await search.waitFor({ state: 'visible' });
  }
  await search.getByRole('searchbox').fill(term);
  await search.locator('[name="module"]').selectOption('calendar');
  // Повторный клик по навигации мог заменить форму между fill и submit.
  // Дожидаемся ответа именно на отправленный запрос, не старой пустой выдачи.
  const [response] = await Promise.all([
    page.waitForResponse((response) => {
      const url = new URL(response.url());
      return url.origin === origin && url.pathname.replace(/\/$/, '') === basePath + '/search'
        && url.searchParams.get('q') === term && url.searchParams.get('module') === 'calendar';
    }),
    search.getByRole('button', { name: 'Найти' }).click(),
  ]);
  assert.equal(response.status(), 200);
  await page.waitForURL((url) => url.searchParams.get('q') === term
    && url.searchParams.get('module') === 'calendar');
  return search;
}

try {
  const aliceContext = await browser.newContext({ locale: 'ru-RU', timezoneId: 'Europe/Stockholm' });
  const alicePage = await aliceContext.newPage();
  instrument(alicePage);

  stage('вход первого пользователя');
  await login(alicePage, aliceUser, alicePassword);
  await openCalendar(alicePage);
  const planning = alicePage.locator('[data-calendar-planning-root]');
  await planning.locator('[data-planning-list] > *').first().waitFor();
  const planningMarker = await alicePage.evaluate(() => (window.calendarPlanningMarker = crypto.randomUUID()));
  const planningUrl = (target) => target.pathname.replace(/\/$/, '').endsWith('/api/calendar/planning/agenda');
  const nextPlan = planning.locator('[data-planning-next]');
  let releasePrevious;
  let previousStarted;
  const previousReady = new Promise((resolve) => { previousStarted = resolve; });
  const slowPrevious = new Promise((resolve) => { releasePrevious = resolve; });
  let dayReads = 0;
  const orderOfDays = async (route) => {
    const n = ++dayReads;
    if (n === 1) { previousStarted(); await slowPrevious; }
    return route.fulfill({ json: { items: [{ kind: 'time_block', title: n === 1 ? 'Предыдущий ответ' : 'Выбранный день' }] } });
  };
  await alicePage.route(planningUrl, orderOfDays);
  try {
    await nextPlan.press('Enter');
    await previousReady;
    await nextPlan.press('Enter');
    await planning.getByRole('button', { name: /Выбранный день/ }).waitFor();
    const currentDay = await planning.locator('[data-planning-date]').inputValue();
    const received = alicePage.waitForResponse((response) =>
      planningUrl(new URL(response.url())) && response.status() === 200);
    releasePrevious();
    await (await received).finished();
    await alicePage.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    assert.equal(await planning.getByRole('button', { name: /Предыдущий ответ/ }).count(), 0, 'Поздний ответ заменил текущий план');
    assert.equal(await planning.getByRole('button', { name: /Выбранный день/ }).count(), 1);
    assert.equal(await planning.locator('[data-planning-date]').inputValue(), currentDay);
    assert.equal(await alicePage.evaluate(() => window.calendarPlanningMarker), planningMarker);
  } finally {
    releasePrevious();
    await alicePage.unroute(planningUrl, orderOfDays);
  }
  stage('Ежедневник не заменяет выбранный день запоздавшим ответом.');

  const stamp = Date.now();
  const title = `Calendar lifecycle %_ ${stamp}`;
  const updatedTitle = `${title} — изменено`;
  const description = `Описание браузерного сценария ${stamp}`;
  const updatedDescription = `${description}; сохранено повторно`;
  const location = 'Переговорная A';
  const updatedLocation = 'Переговорная B';
  const timing = localDateParts(1);

  stage('локализованная ошибка чтения дня и клавиатурный повтор без перезагрузки');
  await verifyDayReadRecovery(alicePage);
  await verifyLatestDayReadMobile(await aliceContext.storageState());
  await verifyEditorRacesMobile(await aliceContext.storageState());

  stage('переключение месяц/неделя/день');
  for (const view of ['week', 'day', 'month']) {
    await alicePage.locator(`[data-calendar-view="${view}"]`).click();
    await waitForCalendarIdle(alicePage);
    const pressed = await alicePage.locator(`[data-calendar-view="${view}"]`).getAttribute('aria-pressed');
    if (pressed !== 'true') throw new Error(`Представление Calendar ${view} не стало активным`);
  }

  stage('создание повторяющегося события с напоминанием');
  await alicePage.locator('[data-calendar-create]').click();
  const editor = alicePage.locator('[data-calendar-editor]');
  await editor.waitFor({ state: 'visible', timeout: 5000 });
  await editor.locator('[data-field="title"]').fill(title);
  await editor.locator('[data-field="description"]').fill(description);
  await editor.locator('[data-field="location"]').fill(location);
  await editor.locator('[data-field="starts_at"]').fill(timing.start);
  await editor.locator('[data-field="ends_at"]').fill(timing.end);
  await editor.locator('[data-field="timezone"]').selectOption('Europe/Stockholm');
  await editor.locator('[data-field="frequency"]').selectOption('weekly');
  await editor.locator('[data-field="interval"]').fill('1');
  await editor.locator('[data-field="until"]').fill(timing.until);

  const weekdayInput = editor.locator(`[data-weekday][value="${timing.weekday}"]`);
  await weekdayInput.locator('xpath=..').click();
  if (!(await weekdayInput.isChecked())) {
    throw new Error(`День недели ${timing.weekday} не выбрался через видимый переключатель`);
  }

  const reminderInput = editor.locator('[data-reminder-offset][value="900"]');
  await reminderInput.locator('xpath=..').click();
  if (!(await reminderInput.isChecked())) {
    throw new Error('Напоминание за 15 минут не выбралось через видимый переключатель');
  }

  stage('фокус после временного сбоя сохранения');
  await alicePage.route(`${baseUrl}/api/calendar/events`, async (route) => {
    assert.equal(route.request().method(), 'POST');
    await route.fulfill({
      status: 503,
      headers: { 'X-Calendar-Test-Fixture': 'save-unavailable' },
      json: { message: 'Временная недоступность стенда' },
    });
  }, { times: 1 });
  const saveButton = editor.locator('[data-calendar-save]');
  await saveButton.press('Enter');
  await editor.getByText('Временная недоступность стенда', { exact: true }).waitFor();
  await alicePage.waitForFunction(() => document.activeElement?.matches('[data-calendar-save]'));
  assert.equal(await editor.locator('[data-field="title"]').inputValue(), title);

  const createRequest = alicePage.waitForResponse((response) => {
    const url = new URL(response.url());
    const path = url.pathname.replace(/\/+$/, '');
    return response.request().method() === 'POST' && path.endsWith('/api/calendar/events');
  }, { timeout: 10000 });
  await editor.locator('[data-calendar-save]').click();
  const createResponse = await createRequest;
  if (!createResponse.ok()) throw new Error(`Создание события вернуло HTTP ${createResponse.status()}`);
  const createdPayload = await createResponse.json();
  const eventUid = createdPayload?.event?.uid || '';
  if (!/^[0-9a-f-]{36}$/i.test(eventUid)) throw new Error('Созданное событие не вернуло корректный UID');

  await editor.waitFor({ state: 'hidden', timeout: 5000 });
  await waitForCalendarIdle(alicePage);
  await alicePage.locator('.calendar-event-chip').filter({ hasText: title }).first().waitFor({ state: 'visible', timeout: 10000 });

  stage('проверка недельного и дневного представлений');
  for (const view of ['week', 'day']) {
    await alicePage.locator(`[data-calendar-view="${view}"]`).click();
    await waitForCalendarIdle(alicePage);
    await alicePage.locator('.calendar-agenda-card').filter({ hasText: title }).first().waitFor({ state: 'visible', timeout: 10000 });
  }

  stage('повторное открытие и изменение события');
  await alicePage.locator('.calendar-agenda-card').filter({ hasText: title }).first().click();
  await waitForEditorEvent(alicePage, editor, eventUid, title);
  if ((await editor.locator('[data-field="frequency"]').inputValue()) !== 'weekly') {
    throw new Error('Повторение события не восстановилось в редакторе');
  }
  if (!(await editor.locator('[data-reminder-offset][value="900"]').isChecked())) {
    throw new Error('Напоминание события не восстановилось в редакторе');
  }

  await editor.locator('[data-field="title"]').fill(updatedTitle);
  await editor.locator('[data-field="description"]').fill(updatedDescription);
  await editor.locator('[data-field="location"]').fill(updatedLocation);

  const updateRequest = alicePage.waitForResponse((response) => {
    const url = new URL(response.url());
    return response.request().method() === 'PUT' && url.pathname.endsWith(`/api/calendar/events/${eventUid}`);
  }, { timeout: 10000 });
  await editor.locator('[data-calendar-save]').click();
  const updateResponse = await updateRequest;
  if (!updateResponse.ok()) throw new Error(`Изменение события вернуло HTTP ${updateResponse.status()}`);
  await editor.waitFor({ state: 'hidden', timeout: 5000 });
  await waitForCalendarIdle(alicePage);
  await alicePage.locator('.calendar-agenda-card').filter({ hasText: updatedTitle }).first().waitFor({ state: 'visible', timeout: 10000 });

  stage('проверка глубокой ссылки после полной загрузки');
  const deepLinkResponse = await alicePage.goto(`${baseUrl}/calendar/?event=${eventUid}`, { waitUntil: 'domcontentloaded' });
  if (!deepLinkResponse || deepLinkResponse.status() !== 200) {
    throw new Error(`Глубокая ссылка Calendar вернула HTTP ${deepLinkResponse?.status()}`);
  }
  await waitForEditorEvent(alicePage, editor, eventUid, updatedTitle);
  if ((await editor.locator('[data-field="location"]').inputValue()) !== updatedLocation) {
    throw new Error('Глубокая ссылка не восстановила изменённое место события');
  }
  if ((await editor.locator('[data-field="description"]').inputValue()) !== updatedDescription) {
    throw new Error('Глубокая ссылка не восстановила описание события');
  }
  await editor.locator('[data-calendar-close]').last().click();
  await editor.waitFor({ state: 'hidden', timeout: 5000 });

  stage('поиск названия и переход в редактор без перезагрузки');
  await alicePage.evaluate(() => { window.calendarSearchMarker = 42; });
  let search = await searchCalendar(alicePage, updatedDescription);
  await search.locator('[data-search-empty]').waitFor();
  search = await searchCalendar(alicePage, '%_ ' + stamp);
  const match = search.locator('[data-search-result]').filter({ hasText: updatedTitle });
  await match.waitFor({ state: 'visible', timeout: 10000 });
  if (await search.locator('[data-search-result]').count() !== 1
      || await match.getAttribute('href') !== `${basePath}/calendar/?event=${eventUid}`
      || (await search.textContent()).includes(updatedDescription)
      || (await search.textContent()).includes(updatedLocation)) {
    throw new Error('В выдаче поиска некорректная ссылка, дубли или лишние поля события');
  }
  await match.click();
  await waitForEditorEvent(alicePage, editor, eventUid, updatedTitle);
  if (await alicePage.evaluate(() => window.calendarSearchMarker) !== 42) {
    throw new Error('Переход из поиска перезагрузил документ');
  }
  await editor.locator('[data-calendar-close]').last().click();
  await editor.waitFor({ state: 'hidden', timeout: 5000 });

  stage('проверка изоляции второго пользователя');
  const bobContext = await browser.newContext({ locale: 'ru-RU', timezoneId: 'Europe/Stockholm' });
  const bobPage = await bobContext.newPage();
  instrument(bobPage);
  await login(bobPage, bobUser, bobPassword);
  await openCalendar(bobPage);
  if (await bobPage.getByText(updatedTitle, { exact: true }).count()) {
    throw new Error('Calendar показал второму пользователю чужое событие');
  }
  const foreignRead = await bobPage.evaluate(async ({ uid, path }) => {
    const response = await fetch(`${path}/api/calendar/events/${encodeURIComponent(uid)}`, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    });
    return { status: response.status, body: await response.json().catch(() => null) };
  }, { uid: eventUid, path: basePath });
  if (foreignRead.status !== 404 || foreignRead.body?.code !== 'calendar_not_found') {
    throw new Error(`Чтение чужого события завершилось неожиданно: ${JSON.stringify(foreignRead)}`);
  }
  search = await searchCalendar(bobPage, '%_ ' + stamp);
  await search.locator('[data-search-empty]').waitFor();
  if (await search.locator('[data-search-result]').count()) {
    throw new Error('Поиск раскрыл второму пользователю чужое событие');
  }
  let metadataKey;
  if (testExternalMetadata) {
    stage('внешнее чтение с отдельным ключом и проверкой владельца');
    metadataKey = await issueKey(aliceContext, 'calendar.metadata.read');
    const foreignKey = await issueKey(bobContext, 'calendar.metadata.read');
    const tasksKey = await issueKey(aliceContext, 'tasks.read');
    assert.deepEqual(await externalMetadata(eventUid, metadataKey.token, 200),
      { api_version: 'v1', uid: eventUid, title: updatedTitle });
    assert.equal((await externalMetadata(eventUid, tasksKey.token, 401)).error, 'invalid_token');
    assert.equal((await externalMetadata(eventUid, null, 401)).error, 'unauthorized');
    assert.equal((await aliceContext.request.get(`${baseUrl}/api/v1/calendar/events/${eventUid}`)).status(), 401);
    assert.deepEqual(await externalMetadata(eventUid, foreignKey.token, 404),
      await externalMetadata('00000000-0000-4000-8000-000000000000', foreignKey.token, 404));
    assert.equal((await externalMetadata('not-a-uuid', metadataKey.token, 422)).error, 'invalid_parameter');
  }
  await bobContext.close();

  stage('удаление события и проверка сохранённого результата');
  await alicePage.goto(`${baseUrl}/calendar/?event=${eventUid}`, { waitUntil: 'domcontentloaded' });
  await waitForEditorEvent(alicePage, editor, eventUid, updatedTitle);
  alicePage.once('dialog', (dialog) => dialog.accept());
  const deleteRequest = alicePage.waitForResponse((response) => {
    const url = new URL(response.url());
    return response.request().method() === 'DELETE' && url.pathname.endsWith(`/api/calendar/events/${eventUid}`);
  }, { timeout: 10000 });
  await editor.locator('[data-calendar-delete]').click();
  const deleteResponse = await deleteRequest;
  if (!deleteResponse.ok()) throw new Error(`Удаление события вернуло HTTP ${deleteResponse.status()}`);
  await editor.waitFor({ state: 'hidden', timeout: 5000 });
  await openCalendar(alicePage);
  if (await alicePage.getByText(updatedTitle, { exact: true }).count()) {
    throw new Error('Удалённое событие осталось видимым после перезагрузки');
  }

  search = await searchCalendar(alicePage, '%_ ' + stamp);
  await search.locator('[data-search-empty]').waitFor();
  if (await search.locator('[data-search-result]').count()) {
    throw new Error('Отменённое событие осталось в выдаче поиска');
  }

  if (metadataKey) {
    stage('отменённое событие, аудит и отзыв ключа');
    assert.equal((await externalMetadata(eventUid, metadataKey.token, 404)).error, 'not_found');
    const history = await aliceContext.request.get(`${baseUrl}/tasks/api-tokens/history/`);
    assert.equal(history.status(), 200);
    const { items } = await history.json();
    for (const status of [200, 404, 422]) {
      assert.ok(items.some((item) => item.action === 'calendar.metadata.read' && Number(item.status_code) === status));
    }
    const revoke = await aliceContext.request.post(`${baseUrl}/tasks/api-tokens/${metadataKey.id}/revoke/`, {
      headers: { 'X-CSRF-Token': metadataKey.csrf },
    });
    assert.equal(revoke.status(), 200);
    assert.equal((await externalMetadata(eventUid, metadataKey.token, 401)).error, 'invalid_token');
  }

  if (pageErrors.length) throw pageErrors[0];
  if (escapedRequests.length) {
    throw new Error(`Запросы вышли за BASE_PATH: ${[...new Set(escapedRequests)].join(', ')}`);
  }
  if (unexpectedHttpErrors.length) {
    throw new Error(`Неожиданные HTTP-ошибки: ${unexpectedHttpErrors.join(', ')}`);
  }

  console.log(`Браузерный жизненный цикл Calendar: OK (${eventUid})`);
  await aliceContext.close();
} finally {
  await browser.close();
}
