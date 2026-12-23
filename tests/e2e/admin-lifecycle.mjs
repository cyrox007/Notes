import { chromium } from 'playwright';

function requiredEnv(name) {
  const value = process.env[name];
  if (!value) throw new Error(`Missing required environment variable: ${name}`);
  return value;
}

const origin = requiredEnv('E2E_ORIGIN');
const basePathRaw = requiredEnv('E2E_BASE_PATH');
const username = requiredEnv('E2E_USER');
const targetUsername = requiredEnv('E2E_TARGET_USER');
const password = requiredEnv('E2E_PASSWORD');
const basePath = '/' + basePathRaw.replace(/^\/+|\/+$/g, '');
const baseUrl = origin + basePath;

const browser = await chromium.launch({ headless: true });
const pageErrors = [];
const escapedRequests = [];
const unexpectedHttpErrors = [];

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
    if (url.origin === origin && response.status() >= 400) {
      unexpectedHttpErrors.push(`${response.status()} ${url.pathname}`);
    }
  });
}

async function login(page) {
  const response = await page.goto(`${baseUrl}/auth/login/`, { waitUntil: 'domcontentloaded' });
  if (!response || response.status() !== 200) throw new Error(`Login page returned ${response?.status()}`);
  await page.locator('#login').fill(username);
  await page.locator('#password').fill(password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/auth/login'), { timeout: 15000 }),
    page.getByRole('button', { name: 'Войти' }).click(),
  ]);
}

async function submitAndWait(page, button) {
  const navigation = page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15000 });
  await button.click();

  const dialog = page.locator('.wspace-dialog').last();
  try {
    await dialog.waitFor({ state: 'visible', timeout: 1000 });
    await dialog.locator('.wspace-dialog__button--danger, .wspace-dialog__button--primary').last().click();
  } catch {
    // Обычные формы отправляются сразу и не открывают диалог подтверждения.
  }

  await navigation;
}

function targetRow(page) {
  return page.locator('.admin-users-table tbody tr').filter({ hasText: `@${targetUsername}` });
}

function targetQuotaRow(page) {
  return page.locator('.admin-users-table tbody tr').filter({
    has: page.locator('input[name="quota_mb"]'),
    hasText: `@${targetUsername}`,
  });
}

try {
  const context = await browser.newContext();
  const page = await context.newPage();
  instrument(page);
  await login(page);

  const desktopViewport = page.viewportSize();
  // Проверяем открытие на узком экране, а не промежуточную анимацию сдвига боковой панели.
  await page.setViewportSize({ width: 320, height: 780 });
  const adminResponse = await page.goto(`${baseUrl}/admin/`, { waitUntil: 'domcontentloaded' });
  if (!adminResponse || adminResponse.status() !== 200) throw new Error(`Admin page returned ${adminResponse?.status()}`);

  const narrowLayout = await page.locator('.admin-page').evaluate((admin) => ({
    noPageOverflow: document.documentElement.scrollWidth <= innerWidth,
    linksFit: [...admin.querySelectorAll('.admin-page__hero > a, :scope > p > a')].every((link) => {
      const bounds = link.getBoundingClientRect();
      return bounds.left >= 0 && bounds.right <= innerWidth;
    }),
  }));
  if (!narrowLayout.linksFit || !narrowLayout.noPageOverflow) {
    throw new Error('Верхние ссылки растягивают админпанель на ширине 320 px');
  }
  // Реальный Android (360 px): индикатор раскрытия не должен уходить в отдельную строку.
  const createUser = page.locator('.admin-create-user > summary');
  for (const width of [320, 360, 390]) {
    await page.setViewportSize({ width, height: 844 });
    await createUser.waitFor({ state: 'visible' });
    const checkSummary = async (open) => {
      const layout = await createUser.evaluate((summary) => {
        const style = getComputedStyle(summary);
        const indicator = getComputedStyle(summary, '::after');
        return {
          direction: style.flexDirection,
          align: style.alignItems,
          shrink: indicator.flexShrink,
          fits: summary.scrollWidth <= summary.clientWidth + 1,
          pageFits: document.documentElement.scrollWidth <= innerWidth,
          open: summary.parentElement.open,
        };
      });
      if (layout.direction !== 'row' || layout.align !== 'center'
          || layout.shrink !== '0' || !layout.fits || !layout.pageFits || layout.open !== open) {
        throw new Error(`Мобильная карточка добавления пользователя (${width}px): ${JSON.stringify(layout)}`);
      }
    };
    await checkSummary(false);
    await createUser.click();
    await page.locator('#new_user_login').waitFor({ state: 'visible' });
    await checkSummary(true);
    await createUser.click();
    await page.locator('#new_user_login').waitFor({ state: 'hidden' });
    await checkSummary(false);
  }
  console.log('S08 Admin create-user summary layout: 320/360/390 PASS');

  await page.setViewportSize(desktopViewport);

  // Admin owns its user-list controls server-side; generic findability JS must not build this surface.
  await page.locator('.admin-toolbar').waitFor({ state: 'visible', timeout: 10000 });
  await page.locator('#admin-search').waitFor({ state: 'visible', timeout: 10000 });
  await page.locator('#admin-sort').waitFor({ state: 'visible', timeout: 10000 });
  await page.locator('#admin-direction').waitFor({ state: 'visible', timeout: 10000 });
  if (await page.locator('[data-findability-slot]').count()) {
    throw new Error('Admin still exposes a generic findability slot');
  }

  // Prove the Admin JS asset loads under BASE_PATH by exercising its dynamic field UI.
  await page.locator('#add-field-btn').click();
  const transientField = page.locator('#custom-fields-container .custom-field[data-field-key^="new_"]').last();
  await transientField.waitFor({ state: 'visible', timeout: 5000 });
  const transientKey = await transientField.getAttribute('data-field-key');
  if (!transientKey) throw new Error('Dynamic Admin field has no stable data-field-key');
  const transientByKey = page.locator(`#custom-fields-container .custom-field[data-field-key="${transientKey}"]`);
  await transientByKey.locator('.remove-field').click();
  await transientByKey.waitFor({ state: 'detached', timeout: 5000 });

  let row = targetRow(page);
  await row.waitFor({ state: 'visible', timeout: 10000 });
  await row.locator('.admin-status').filter({ hasText: 'Активен' }).waitFor({ state: 'visible' });

  // Block the target user through the real admin form.
  await submitAndWait(page, row.getByRole('button', { name: 'Блокировать', exact: true }));
  await page.locator('.admin-page__flash').filter({ hasText: 'Пользователь заблокирован' })
    .waitFor({ state: 'visible', timeout: 10000 });
  row = targetRow(page);
  await row.locator('.admin-status').filter({ hasText: 'Заблокирован' }).waitFor({ state: 'visible' });

  // Reactivate through the server-rendered state transition.
  await submitAndWait(page, row.getByRole('button', { name: 'Активировать', exact: true }));
  await page.locator('.admin-page__flash').filter({ hasText: 'Пользователь активирован' })
    .waitFor({ state: 'visible', timeout: 10000 });
  row = targetRow(page);
  await row.locator('.admin-status').filter({ hasText: 'Активен' }).waitFor({ state: 'visible' });

  // Страница ролей — обязательная часть браузерного контракта Admin.
  // Раньше CI проверял только PHP/SQL и статическую разметку, поэтому реальный HTTP 500 здесь не ловился.
  const rolesResponse = await page.goto(`${baseUrl}/admin/roles`, { waitUntil: 'domcontentloaded' });
  if (!rolesResponse || rolesResponse.status() !== 200) {
    throw new Error(`Admin roles page returned ${rolesResponse?.status()}`);
  }
  await page.getByRole('heading', { name: 'Роли и ограничения', exact: true })
    .waitFor({ state: 'visible', timeout: 10000 });
  await page.getByRole('heading', { name: 'Роли пользователей', exact: true })
    .waitFor({ state: 'visible', timeout: 10000 });

  // На узком экране случайное нажатие не меняет назначений. Используем тот же
  // диалог и AJAX-адаптер, что и при удалении прикладной роли.
  const initialViewport = page.viewportSize();
  await page.setViewportSize({ width: 390, height: 844 });
  try {
    const form = targetRow(page).locator('form[action*="/roles/assign"]');
    const credential = form.getByLabel('Текущий пароль', { exact: true });
    const apply = form.getByRole('button', { name: 'Применить', exact: true });
    const dialog = page.locator('.wspace-dialog').filter({ hasText: 'Изменение ролей' });
    const isAssignment = (request) => request.method() === 'POST'
      && new URL(request.url()).pathname.replace(/\/+$/, '') === `${basePath}/admin/roles/assign`;
    const assignmentPosts = [];
    const onAssignment = (request) => { if (isAssignment(request)) assignmentPosts.push(request); };
    page.on('request', onAssignment);
    try {
      await credential.fill(password);
      await apply.focus();
      await page.keyboard.press('Enter');
      const namedDialog = page.getByRole('dialog', { name: 'Изменение ролей', exact: true });
      await namedDialog.waitFor({ state: 'visible' });
      await page.waitForFunction(() => document.activeElement?.textContent === 'Отмена'
        && document.activeElement.closest('.wspace-dialog') !== null);
      for (const key of ['Tab', 'Tab', 'Shift+Tab', 'Shift+Tab']) {
        await page.keyboard.press(key);
        if (!await namedDialog.evaluate((el) => el.contains(document.activeElement))) {
          throw new Error('Фокус клавиатуры вышел из окна подтверждения');
        }
      }
      await page.keyboard.press('Escape');
      await dialog.waitFor({ state: 'hidden' });
      if (!await apply.evaluate((el) => document.activeElement === el)) {
        throw new Error('Фокус не вернулся к кнопке назначения ролей');
      }
      if (assignmentPosts.length !== 0) throw new Error('Отмена отправила изменение ролей');
      if (await credential.inputValue() !== '') throw new Error('Пароль остался после отмены');
      await credential.fill(password);
      await apply.click();
      const request = page.waitForResponse((response) => isAssignment(response.request()));
      await dialog.getByRole('button', { name: 'Применить роли', exact: true }).click();
      const response = await request;
      if (!response.ok() && ![302, 303].includes(response.status())) {
        throw new Error('Подтверждённое назначение ролей не прошло');
      }
      await page.getByText('Роли пользователя обновлены', { exact: true }).waitFor({ state: 'visible' });
      if (assignmentPosts.length !== 1) throw new Error('Назначение ролей отправлено повторно');
    } finally {
      page.off('request', onAssignment);
    }
  } finally {
    await page.setViewportSize(initialViewport);
  }

  // Удаляем только созданную тестом прикладную роль; не используем назначенную роль.
  const roleCode = 'e2e-delete-' + Date.now();
  await page.locator('#role_code').fill(roleCode);
  await page.locator('#role_name').fill('Одноразовая роль браузерного теста');
  await page.getByRole('button', { name: 'Создать роль', exact: true }).click();
  const deletionForm = page.locator('.admin-panel-card').filter({
    has: page.getByRole('heading', { name: new RegExp('@' + roleCode + '$') }),
  }).locator('form[action*="/roles/delete"]');
  await deletionForm.waitFor({ state: 'visible' });
  await page.setViewportSize({ width: 390, height: 844 });
  try {
    const roleCard = page.locator('.admin-panel-card').filter({
      has: page.getByRole('heading', { name: new RegExp('@' + roleCode + '$') }),
    });
    const quotaName = 'policies[files][max_file_bytes]';
    const quota = roleCard.locator(`[name="${quotaName}"]`);
    const rolePermission = roleCard.locator('[name="permission_codes[]"][value="files.use"]');
    for (const change of [
      {
        path: '/roles/policies', title: 'Изменение ограничений роли', button: 'Сохранить ограничения',
        message: 'Ограничения модулей сохранены', payload: { [quotaName]: '4096' },
        read: () => quota.inputValue(), edit: () => quota.fill('4096'), value: '4096',
      },
      {
        path: '/roles/update', title: 'Изменение разрешений роли', button: 'Сохранить разрешения',
        message: 'Роль и разрешения сохранены',
        payload: { name: 'Одноразовая роль браузерного теста', 'permission_codes[]': 'files.use' },
        read: () => rolePermission.isChecked(), edit: () => rolePermission.check(), value: true,
      },
    ]) {
      const form = roleCard.locator(`form[action*="${change.path}"]`);
      const action = new URL(await form.getAttribute('action'), page.url()).href;
      const credential = form.getByLabel('Текущий пароль', { exact: true });
      const original = await change.read();
      if (original === change.value) throw new Error('В тестовой роли изменение уже применено');
      const data = {
        csrf_token: await form.locator('[name="csrf_token"]').inputValue(),
        role_id: await form.locator('[name="role_id"]').inputValue(),
        ...change.payload,
      };
      for (const [extra, expected] of [[{}, 422], [{ current_password: 'Не пароль тестовой учётной записи' }, 403]]) {
        const result = await page.request.post(action, {
          headers: { 'X-Requested-With': 'XMLHttpRequest' }, form: { ...data, ...extra },
        });
        if (result.status() !== expected) throw new Error(change.title + ': неверный ответ без подходящего пароля');
      }
      await page.reload();
      if (await change.read() !== original) throw new Error(change.title + ': отклонённый запрос изменил роль');

      const save = form.getByRole('button', { name: change.button, exact: true });
      const confirm = page.getByRole('dialog', { name: change.title, exact: true });
      const isChange = (request) => request.method() === 'POST' && request.url() === action;
      const posts = [];
      const observeChange = (request) => { if (isChange(request)) posts.push(request); };
      page.on('request', observeChange);
      try {
        await page.evaluate(() => { window.roleEditDocument = true; });
        await change.edit();
        await credential.fill(password);
        await save.click();
        await confirm.waitFor({ state: 'visible' });
        await page.keyboard.press('Escape');
        await confirm.waitFor({ state: 'hidden' });
        if (posts.length || await credential.inputValue() !== '' || await change.read() !== change.value) {
          throw new Error(change.title + ': отмена отправила запрос, оставила пароль или потеряла правку');
        }
        await credential.fill(password);
        await save.click();
        const saved = page.waitForResponse((response) => isChange(response.request()));
        await confirm.getByRole('button', { name: change.button, exact: true }).click();
        const response = await saved;
        if (!response.ok() && ![302, 303].includes(response.status())) {
          throw new Error(change.title + ': не сохранилось, HTTP ' + response.status());
        }
        await page.getByText(change.message, { exact: true }).waitFor({ state: 'visible' });
        if (posts.length !== 1 || !await page.evaluate(() => window.roleEditDocument)) {
          throw new Error(change.title + ': повторный POST или перезагрузка страницы');
        }
        await page.reload();
        if (await change.read() !== change.value) throw new Error(change.title + ': результат не сохранился');
      } finally {
        page.off('request', observeChange);
      }
    }

    const endpoint = new URL(await deletionForm.getAttribute('action'), page.url()).href;
    const input = deletionForm.getByLabel('Текущий пароль', { exact: true });
    const csrf = await deletionForm.locator('[name="csrf_token"]').inputValue();
    const id = await deletionForm.locator('[name="role_id"]').inputValue();
    const headers = { 'X-Requested-With': 'XMLHttpRequest' };
    const missing = await page.request.post(endpoint, { headers, form: { csrf_token: csrf, role_id: id } });
    if (missing.status() !== 422) throw new Error('Без пароля удаление роли должно отклоняться');
    const invalid = await page.request.post(endpoint, {
      headers, form: { csrf_token: csrf, role_id: id, current_password: 'Не пароль тестовой учётной записи' },
    });
    if (invalid.status() !== 403) throw new Error('Неверный пароль не отклонён');
    const button = deletionForm.getByRole('button', { name: 'Удалить', exact: true });
    const dialog = page.getByRole('dialog', { name: 'Удаление роли', exact: true });
    await page.evaluate(() => { window.roleDeletionDocument = true; });
    const requests = [];
    const deletes = (request) => request.method() === 'POST' && request.url() === endpoint;
    const observe = (request) => { if (deletes(request)) requests.push(request); };
    page.on('request', observe);
    try {
      await input.fill(password);
      await button.click();
      await dialog.waitFor({ state: 'visible' });
      await page.keyboard.press('Escape');
      await dialog.waitFor({ state: 'hidden' });
      if (requests.length || await input.inputValue() !== '') {
        throw new Error('Отмена отправила удаление или оставила пароль в форме');
      }
      await input.fill(password);
      await button.click();
      const responsePromise = page.waitForResponse((response) => deletes(response.request()));
      await dialog.getByRole('button', { name: 'Удалить', exact: true }).click();
      const response = await responsePromise;
      if (!response.ok() && ![302, 303].includes(response.status())) throw new Error('Верный пароль не принят');
      await page.getByText('Роль удалена', { exact: true }).waitFor({ state: 'visible' });
      await deletionForm.waitFor({ state: 'detached' });
      if (requests.length !== 1 || !await page.evaluate(() => window.roleDeletionDocument)) {
        throw new Error('Удаление отправилось повторно или перезагрузило страницу');
      }
    } finally {
      page.off('request', observe);
    }
  } finally {
    await page.setViewportSize(initialViewport);
  }

  // Управление модулями должно менять весь runtime, а не только пункт меню.
  const modulesLink = page
    .getByRole('navigation', { name: 'Разделы админпанели' })
    .getByRole('link', { name: 'Модули', exact: true });
  const modulesHref = await modulesLink.getAttribute('href');
  if (!modulesHref?.startsWith(`${basePath}/admin/modules`)) {
    throw new Error(`Ссылка управления модулями вышла за BASE_PATH: ${modulesHref}`);
  }
  await Promise.all([
    page.waitForURL((url) => url.pathname.replace(/\/+$/, '') === `${basePath}/admin/modules`, { timeout: 15000 }),
    modulesLink.click(),
  ]);
  await page.getByRole('heading', { name: 'Модули', exact: true }).waitFor({ state: 'visible', timeout: 10000 });

  const moduleRow = (id) => page.locator('.admin-users-table tbody tr').filter({
    has: page.locator('td:first-child small', { hasText: id }),
  });

  const adminModuleRow = moduleRow('admin');
  await adminModuleRow.waitFor({ state: 'visible', timeout: 10000 });
  await adminModuleRow.getByText('Отключение запрещено', { exact: true }).waitFor({ state: 'visible' });
  if (await adminModuleRow.getByRole('button', { name: 'Отключить', exact: true }).count()) {
    throw new Error('Обязательный Admin неожиданно можно отключить');
  }

  let notesModuleRow = moduleRow('notes');
  await notesModuleRow.waitFor({ state: 'visible', timeout: 10000 });
  await submitAndWait(page, notesModuleRow.getByRole('button', { name: 'Отключить', exact: true }));
  await page.locator('.admin-page__flash').filter({ hasText: 'Модуль отключён' })
    .waitFor({ state: 'visible', timeout: 10000 });
  notesModuleRow = moduleRow('notes');
  await notesModuleRow.getByText('Отключён', { exact: true }).first().waitFor({ state: 'visible' });
  await notesModuleRow.getByRole('button', { name: 'Включить', exact: true }).waitFor({ state: 'visible' });

  if (await page.getByRole('link', { name: 'Заметки', exact: true }).count()) {
    throw new Error('Отключённый Notes остался в общей навигации');
  }

  const notesRoute = await page.request.get(`${baseUrl}/notes/`, { maxRedirects: 0 });
  if (notesRoute.status() !== 404) {
    throw new Error(`Маршрут отключённого Notes вернул HTTP ${notesRoute.status()} вместо 404`);
  }

  const messengerResponse = await page.goto(`${baseUrl}/messenger/`, { waitUntil: 'domcontentloaded' });
  if (!messengerResponse || messengerResponse.status() !== 200) {
    throw new Error(`Messenger после отключения Notes вернул ${messengerResponse?.status()}`);
  }
  if (await page.locator('[data-create-workspace="note"]').count()) {
    throw new Error('Messenger оставил создание заметки после отключения Notes');
  }

  const profileResponse = await page.goto(`${baseUrl}/profile/`, { waitUntil: 'domcontentloaded' });
  if (!profileResponse || profileResponse.status() !== 200) {
    throw new Error(`Profile после отключения Notes вернул ${profileResponse?.status()}`);
  }
  if (await page.locator('#publication-notes-title').count()) {
    throw new Error('Profile оставил настройки видимости Notes после отключения модуля');
  }

  await page.goto(`${baseUrl}/admin/modules`, { waitUntil: 'domcontentloaded' });
  notesModuleRow = moduleRow('notes');
  await submitAndWait(page, notesModuleRow.getByRole('button', { name: 'Включить', exact: true }));
  await page.locator('.admin-page__flash').filter({ hasText: 'Модуль включён' })
    .waitFor({ state: 'visible', timeout: 10000 });
  notesModuleRow = moduleRow('notes');
  await notesModuleRow.getByText('Включён', { exact: true }).first().waitFor({ state: 'visible' });
  await notesModuleRow.getByRole('button', { name: 'Отключить', exact: true }).waitFor({ state: 'visible' });

  const homeResponse = await page.goto(`${baseUrl}/`, { waitUntil: 'domcontentloaded' });
  if (!homeResponse || homeResponse.status() !== 200) {
    throw new Error(`Главная после повторного включения Notes вернула ${homeResponse?.status()}`);
  }
  await page.getByRole('link', { name: 'Заметки', exact: true }).first()
    .waitFor({ state: 'visible', timeout: 10000 });

  // Возвращаемся в Admin перед проверкой внутренней навигации.
  // После проверки общей главной страницы admin-навигации в DOM закономерно нет.
  await page.goto(`${baseUrl}/admin/modules`, { waitUntil: 'domcontentloaded' });
  await page.getByRole('heading', { name: 'Модули', exact: true })
    .waitFor({ state: 'visible', timeout: 10000 });

  // Open quota settings using the real generated link.
  const settingsLink = page
    .getByRole('navigation', { name: 'Разделы админпанели' })
    .getByRole('link', { name: 'Системные настройки', exact: true });
  const settingsHref = await settingsLink.getAttribute('href');
  if (!settingsHref?.startsWith(`${basePath}/admin/settings`)) {
    throw new Error(`Admin settings link escaped BASE_PATH: ${settingsHref}`);
  }
  await Promise.all([
    page.waitForURL((url) => url.pathname.replace(/\/+$/, '') === `${basePath}/admin/settings`, { timeout: 15000 }),
    settingsLink.click(),
  ]);

  const quotaRow = targetQuotaRow(page);
  await quotaRow.waitFor({ state: 'visible', timeout: 10000 });
  const quotaInput = quotaRow.locator('input[name="quota_mb"]');
  await quotaInput.fill('25');
  await submitAndWait(page, quotaRow.getByRole('button', { name: 'Применить', exact: true }));
  await page.locator('.admin-page__flash').filter({ hasText: 'Персональный лимит обновлён' })
    .waitFor({ state: 'visible', timeout: 10000 });

  const updatedQuotaRow = targetQuotaRow(page);
  await updatedQuotaRow.waitFor({ state: 'visible', timeout: 10000 });
  if ((await updatedQuotaRow.locator('input[name="quota_mb"]').inputValue()) !== '25') {
    throw new Error('Updated storage quota did not persist in Admin UI');
  }
  await updatedQuotaRow.getByText('25 МБ', { exact: false }).waitFor({ state: 'visible', timeout: 10000 });

  // Страница обновлений должна сохранять BASE_PATH и показывать штатный
  // автоматический доступ без сетевого запроса при простом открытии.
  const updatesLink = page
    .getByRole('navigation', { name: 'Разделы админпанели' })
    .getByRole('link', { name: 'Обновления', exact: true });
  const updatesHref = await updatesLink.getAttribute('href');
  if (!updatesHref?.startsWith(`${basePath}/admin/updates`)) {
    throw new Error(`Ссылка обновлений вышла за BASE_PATH: ${updatesHref}`);
  }
  await Promise.all([
    page.waitForURL((url) => url.pathname.replace(/\/+$/, '') === `${basePath}/admin/updates`, { timeout: 15000 }),
    updatesLink.click(),
  ]);
  await page.getByRole('heading', { name: 'Обновления Workspace' }).waitFor({ state: 'visible', timeout: 10000 });
  await page.getByText('jsinteractive.ru/api/notes/v1/stable/feed.json', { exact: true })
    .waitFor({ state: 'visible', timeout: 10000 });
  await page.getByText('Настроится автоматически', { exact: true })
    .waitFor({ state: 'visible', timeout: 10000 });
  await page.getByRole('link', { name: 'Проверить обновления' })
    .waitFor({ state: 'visible', timeout: 10000 });
  if (await page.getByText('Обновлятор пока не готов:', { exact: false }).count()) {
    throw new Error('Штатный автоматический доступ ошибочно показан как неготовый');
  }
  if (await page.locator('.admin-status-grid .admin-status-card').count() < 8) {
    throw new Error('Локальное состояние обновлятора отображается не полностью');
  }
  if (await page.locator('form[action*="/admin/updates/stage"]').count()) {
    throw new Error('Форма подготовки пакета показана без подтверждённого update_available');
  }

  if (pageErrors.length) throw pageErrors[0];
  if (escapedRequests.length) {
    throw new Error(`Requests escaped BASE_PATH: ${[...new Set(escapedRequests)].join(', ')}`);
  }
  if (unexpectedHttpErrors.length) {
    throw new Error(`Unexpected HTTP errors: ${unexpectedHttpErrors.join(', ')}`);
  }

  console.log(`Admin lifecycle browser flow: OK (${targetUsername})`);
  await context.close();
} finally {
  await browser.close();
}
