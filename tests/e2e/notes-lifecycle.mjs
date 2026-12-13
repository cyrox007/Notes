import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');

function requiredEnv(name) {
  const value = process.env[name];
  if (!value) throw new Error(`Missing required environment variable: ${name}`);
  return value;
}

const origin = requiredEnv('E2E_ORIGIN');
const basePathRaw = requiredEnv('E2E_BASE_PATH');
const username = requiredEnv('E2E_USER');
const password = requiredEnv('E2E_PASSWORD');
const basePath = '/' + basePathRaw.replace(/^\/+|\/+$/g, '');
const baseUrl = origin + basePath;

const browser = await chromium.launch({
  headless: true,
  executablePath: process.env.E2E_CHROMIUM_PATH || undefined,
});
const browserErrors = [];
const escapedRequests = [];
const unexpectedHttpErrors = [];

function instrumentPage(page, { allow404 = () => false, allowConflict = () => false } = {}) {
  page.on('pageerror', (error) => browserErrors.push(error));
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (url.origin === origin && url.pathname !== basePath && !url.pathname.startsWith(basePath + '/')) {
      escapedRequests.push(url.pathname);
    }
  });
  page.on('response', (response) => {
    const url = new URL(response.url());
    if (url.origin !== origin || response.status() < 400 || allow404(url, response)
      || (response.status() === 409 && allowConflict(url, response))) return;
    unexpectedHttpErrors.push(`${response.status()} ${url.pathname}`);
  });
}

async function login(page) {
  const response = await page.goto(`${baseUrl}/auth/login/`, { waitUntil: 'domcontentloaded' });
  if (!response || response.status() !== 200) {
    throw new Error(`Login page returned ${response?.status()}`);
  }
  await page.locator('#login').fill(username);
  await page.locator('#password').fill(password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/auth/login'), { timeout: 15000 }),
    page.getByRole('button', { name: 'Войти' }).click(),
  ]);
  await page.locator('#main-content').waitFor({ state: 'visible', timeout: 15000 });
}

async function assertEditPage(page, stage) {
  await page.waitForLoadState('domcontentloaded');
  const editor = page.locator('.note__edit');
  if (await editor.count()) return;

  const url = page.url();
  const title = await page.title().catch(() => '');
  const body = (await page.locator('body').innerText().catch(() => '')).replace(/\s+/g, ' ').trim().slice(0, 1800);
  throw new Error(`${stage}: expected note editor at ${url}; title=${JSON.stringify(title)}; body=${JSON.stringify(body)}`);
}

async function acceptNextDialog(page, expectedText) {
  return new Promise((resolve, reject) => {
    page.once('dialog', async (dialog) => {
      try {
        if (expectedText && !dialog.message().includes(expectedText)) {
          throw new Error(`Unexpected dialog: ${dialog.message()}`);
        }
        const message = dialog.message();
        await dialog.accept();
        resolve(message);
      } catch (error) {
        reject(error);
      }
    });
  });
}

try {
  const ownerContext = await browser.newContext();
  const ownerPage = await ownerContext.newPage();
  let conflictPath = '';
  instrumentPage(ownerPage, { allowConflict: (url, response) => url.pathname === conflictPath && response.request().method() === 'POST' });
  await login(ownerPage);

  const stamp = Date.now();
  const originalName = `Notes lifecycle ${stamp}`;
  const updatedName = `${originalName} updated`;
  const updatedContent = `Browser lifecycle content ${stamp}`;
  const attachmentName = `lifecycle-${stamp}.txt`;
  const attachmentContent = `Notes lifecycle attachment ${stamp}\n`;

  await ownerPage.goto(`${baseUrl}/notes/`, { waitUntil: 'domcontentloaded' });
  await ownerPage.locator('.notes__create input[name="notename"]').fill(originalName);
  await Promise.all([
    ownerPage.waitForURL((url) => /\/notes\/[\w-]+\/edit\/?$/.test(url.pathname), { timeout: 15000 }),
    ownerPage.locator('.notes__create button[type="submit"]').click(),
  ]);

  const editUrl = ownerPage.url();
  if (!new URL(editUrl).pathname.startsWith(`${basePath}/notes/`)) {
    throw new Error(`Create redirect escaped BASE_PATH: ${editUrl}`);
  }
  await assertEditPage(ownerPage, 'after create');

  const saveEditorRoot = ownerPage.locator('[data-note-editor-013]');
  const saveSentinel = `save-ajax-${stamp}`;
  await saveEditorRoot.evaluate((element, value) => { element.dataset.ajaxSentinel = value; }, saveSentinel);
  const updateAction = await ownerPage.locator('.note__edit').getAttribute('action');
  if (!updateAction) throw new Error('У формы редактирования отсутствует маршрут сохранения');
  const updatePath = new URL(updateAction, editUrl).pathname;
  conflictPath = updatePath;

  await ownerPage.locator('.note__edit input[name="notename"]').fill(updatedName);
  await ownerPage.locator('.note__edit textarea[name="content"]').fill(updatedContent);
  const saveResponsePromise = ownerPage.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.origin === origin && url.pathname === updatePath && response.request().method() === 'POST';
  }, { timeout: 15000 });
  await ownerPage.getByRole('button', { name: 'Сохранить текст' }).click();
  const saveResponse = await saveResponsePromise;
  if (saveResponse.status() !== 200) {
    throw new Error(`AJAX-сохранение заметки завершилось с HTTP ${saveResponse.status()}`);
  }
  const savePayload = await saveResponse.json();
  if (!savePayload?.success || savePayload?.note?.notename !== updatedName) {
    throw new Error(`Сервер вернул некорректный JSON после сохранения: ${JSON.stringify(savePayload)}`);
  }
  await ownerPage.getByRole('heading', { name: updatedName, exact: true }).waitFor({ state: 'visible', timeout: 10000 });
  await ownerPage.getByText('Все изменения сохранены на сервере', { exact: true }).waitFor({ state: 'visible', timeout: 10000 });
  if ((await saveEditorRoot.getAttribute('data-ajax-sentinel')) !== saveSentinel) {
    throw new Error('Сохранение текста вызвало полную перезагрузку редактора');
  }
  if (ownerPage.url() !== editUrl) {
    throw new Error(`AJAX-сохранение изменило URL редактора: ${ownerPage.url()}`);
  }

  // Две независимые сессии того же владельца, без подмены ответа сервера.
  const secondContext = await browser.newContext();
  const secondPage = await secondContext.newPage();
  await login(secondPage);
  await secondPage.goto(editUrl);
  const textBox = (page) => page.locator('.note__edit textarea[name="content"]');
  const saveButton = (page) => page.getByRole('button', { name: 'Сохранить текст', exact: true });
  const isSave = (request) => new URL(request.url()).pathname === updatePath && request.method() === 'POST';
  const saveText = (page, button = saveButton(page)) => Promise.all([
    page.waitForResponse((response) => isSave(response.request())), button.press('Enter'),
  ]).then(([response]) => response);
  let ownerWrites = 0;
  ownerPage.on('request', (request) => { if (isSave(request)) ownerWrites++; });
  const conflictHeading = ownerPage.getByRole('heading', { name: 'Заметка изменилась в другой вкладке' });
  const serverText = ownerPage.getByRole('textbox', { name: 'Текст на сервере' });
  const ownerDraft = 'Правка без сети ' + stamp;
  const remoteText = 'Сохранено в другой вкладке ' + stamp;
  await ownerPage.setViewportSize({ width: 320, height: 800 });
  const draftStatus = ownerPage.locator('.note-draft-status');
  const statusText = (message) => draftStatus.and(ownerPage.getByText(message, { exact: true }));
  await ownerContext.setOffline(true);
  await statusText('Нет подключения. Все изменения сохранены на сервере').waitFor({ timeout: 5000 });
  await textBox(ownerPage).fill(ownerDraft);
  await statusText('Нет подключения. Есть несохранённые изменения (только в открытом редакторе)').waitFor();
  await Promise.all([ownerPage.waitForEvent('requestfailed', { predicate: isSave }), saveButton(ownerPage).press('Enter')]);
  await ownerPage.locator('.note__edit').getByRole('alert').filter({ hasText: 'Не удалось связаться с сервером' }).waitFor();
  await textBox(secondPage).fill(remoteText);
  if ((await saveText(secondPage)).status() !== 200) throw new Error('Вторая вкладка не сохранила версию');
  await statusText('Нет подключения. Не удалось подтвердить сохранение. Черновик только в открытом редакторе').waitFor();
  await ownerContext.setOffline(false);
  await statusText('Не удалось подтвердить сохранение. Черновик только в открытом редакторе').waitFor();
  if (ownerWrites !== 1) throw new Error('Заметка отправилась без действия пользователя');
  const conflictResponse = await saveText(ownerPage);
  if (conflictResponse.status() !== 409 || (await conflictResponse.json()).code !== 'version_conflict') {
    throw new Error('Устаревшая версия заметки должна быть отклонена');
  }
  await conflictHeading.waitFor();
  const checks = {
    focused: await conflictHeading.evaluate((element) => document.activeElement === element),
    localPreserved: (await textBox(ownerPage).inputValue()) === ownerDraft,
    remoteDisplayed: (await serverText.inputValue()) === remoteText,
    ordinarySaveDisabled: !await saveButton(ownerPage).isEnabled(),
    panelFits: await ownerPage.locator('[data-note-conflict]').evaluate((panel) => panel.scrollWidth <= panel.clientWidth + 1),
  };
  if (!Object.values(checks).every(Boolean)) throw new Error('Состояние конфликта: ' + JSON.stringify(checks));
  await secondPage.reload();
  if ((await textBox(secondPage).inputValue()) !== remoteText) throw new Error('Конфликт изменил версию на сервере');

  // Выбор версии сервера не отправляет запись. Затем проверяем второй выбор.
  await ownerPage.getByRole('button', { name: 'Оставить версию с сервера' }).press('Enter');
  await conflictHeading.waitFor({ state: 'hidden' });
  if (ownerWrites !== 2 || (await textBox(ownerPage).inputValue()) !== remoteText) {
    throw new Error('Чтение выбранной версии не должно отправлять запись');
  }
  const newerText = 'Ещё одна правка с сервера ' + stamp;
  await textBox(secondPage).fill(newerText);
  if ((await saveText(secondPage)).status() !== 200) throw new Error('Не сохранена следующая версия');
  await textBox(ownerPage).fill(updatedContent);
  if ((await saveText(ownerPage)).status() !== 409) throw new Error('Второй конфликт не обнаружен');
  await conflictHeading.waitFor();
  const keepDraft = ownerPage.getByRole('button', { name: 'Сохранить мой текст' });
  if ((await saveText(ownerPage, keepDraft)).status() !== 200) throw new Error('Явный выбор локальной версии не сохранён');
  await conflictHeading.waitFor({ state: 'hidden' });
  await ownerPage.getByText('Все изменения сохранены на сервере', { exact: true }).waitFor();
  if (ownerWrites !== 4 || (await saveEditorRoot.getAttribute('data-ajax-sentinel')) !== saveSentinel) {
    throw new Error('Сравнение версий вызвало повторную запись или перезагрузку');
  }
  console.log('Notes stale revision: offline preserves both versions; both keyboard choices verified without reload.');
  // The actual server commits, but the first response is lost before the editor sees it.
  const lostResponseText = 'Сохранено, но ответ потерян ' + stamp;
  const lostResponseRoute = (url) => url.pathname === updatePath;
  let committedResponse;
  await ownerPage.route(lostResponseRoute, async (route) => {
    committedResponse = (await route.fetch()).status();
    await route.abort('failed');
  }, { times: 1 });
  await textBox(ownerPage).fill(lostResponseText);
  await Promise.all([ownerPage.waitForEvent('requestfailed', { predicate: isSave }), saveButton(ownerPage).press('Enter')]);
  await statusText('Не удалось подтвердить сохранение. Черновик только в открытом редакторе').waitFor();
  if (committedResponse !== 200 || ownerWrites !== 5) throw new Error('Стенд не воспроизвёл сохранение с потерей ответа');
  await secondPage.reload();
  if ((await textBox(secondPage).inputValue()) !== lostResponseText) throw new Error('Запись после потери ответа не сохранилась');
  // Returning to the last confirmed draft does not settle a lost response.
  await textBox(ownerPage).fill(updatedContent);
  await statusText('Не удалось подтвердить сохранение. Черновик только в открытом редакторе').waitFor({ timeout: 5000 });
  await ownerPage.getByRole('link', { name: 'К списку', exact: true }).click();
  const leaveDialog = ownerPage.getByRole('dialog', { name: 'Несохранённые изменения' });
  await leaveDialog.getByRole('button', { name: 'Отмена', exact: true }).press('Enter');
  await leaveDialog.waitFor({ state: 'hidden' });
  if (ownerPage.url() !== editUrl || ownerWrites !== 5
      || (await textBox(ownerPage).inputValue()) !== updatedContent) {
    throw new Error('Отмена перехода должна сохранить неподтверждённый текст без новой записи');
  }
  await textBox(ownerPage).fill(lostResponseText);
  const sameTextResponse = await saveText(ownerPage);
  if (sameTextResponse.status() !== 409) throw new Error('Повтор должен получить текущий снимок, а не записать новый');
  await statusText('Все изменения сохранены на сервере').waitFor({ timeout: 5000 });
  if (await conflictHeading.isVisible() || ownerWrites !== 6) throw new Error('Совпавший снимок показал конфликт или отправил лишнюю запись');
  if ((await ownerPage.locator('.note__edit input[name="revision"]').inputValue()) !== (await secondPage.locator('.note__edit input[name="revision"]').inputValue())) {
    throw new Error('Редактор не принял подтверждённую ревизию');
  }
  await textBox(ownerPage).fill(updatedContent);
  if ((await saveText(ownerPage)).status() !== 200) throw new Error('Новая правка не сохранилась после подтверждения версии');
  await statusText('Все изменения сохранены на сервере').waitFor();
  if (ownerWrites !== 7 || (await saveEditorRoot.getAttribute('data-ajax-sentinel')) !== saveSentinel) {
    throw new Error('Подтверждение версии вызвало повторную запись или перезагрузку');
  }
  console.log('Notes lost save response: matching snapshot confirms saved text; real conflicts still require user choice.');
  await secondContext.close();
  await ownerPage.setViewportSize({ width: 1280, height: 720 });

  await ownerPage.reload({ waitUntil: 'domcontentloaded' });
  await assertEditPage(ownerPage, 'after AJAX save reload');
  if ((await ownerPage.locator('.note__edit input[name="notename"]').inputValue()) !== updatedName) {
    throw new Error('Updated note name did not round-trip through storage');
  }
  if ((await ownerPage.locator('.note__edit textarea[name="content"]').inputValue()) !== updatedContent) {
    throw new Error('Updated note content did not round-trip through encrypted storage');
  }

  const ajaxSentinel = `ajax-${stamp}`;
  const editorRoot = ownerPage.locator('[data-note-editor-013]');
  await editorRoot.evaluate((element, value) => { element.dataset.ajaxSentinel = value; }, ajaxSentinel);
  const assertEditorStayedMounted = async (stage) => {
    const value = await editorRoot.getAttribute('data-ajax-sentinel');
    if (value !== ajaxSentinel) throw new Error(`${stage}: редактор был полностью перезагружен`);
    if (ownerPage.url() !== editUrl) throw new Error(`${stage}: изменился URL редактора`);
  };

  await ownerPage.locator('#attachmentInput').setInputFiles({
    name: attachmentName,
    mimeType: 'text/plain',
    buffer: Buffer.from(attachmentContent, 'utf8'),
  });
  await ownerPage.locator('#uploadForm button[type="submit"]').click();
  const attachment = ownerPage.locator('.attachment-item').filter({ hasText: attachmentName });
  await attachment.waitFor({ state: 'visible', timeout: 15000 });
  await assertEditorStayedMounted('после загрузки вложения');

  const privateAttachmentHref = await attachment.locator('a').getAttribute('href');
  if (!privateAttachmentHref || !privateAttachmentHref.startsWith(`${basePath}/notes/attachment/`)) {
    throw new Error(`Private attachment URL is not BASE_PATH-aware: ${privateAttachmentHref}`);
  }
  const privateDownload = await ownerContext.request.get(origin + privateAttachmentHref);
  if (privateDownload.status() !== 200 || (await privateDownload.text()) !== attachmentContent) {
    throw new Error(`Authenticated attachment download failed: HTTP ${privateDownload.status()}`);
  }

  await ownerPage.locator('#shareForm button[type="submit"]').click();
  await ownerPage.locator('#shareUrl').waitFor({ state: 'visible', timeout: 15000 });
  await assertEditorStayedMounted('после создания публичной ссылки');
  const shareValue = await ownerPage.locator('#shareUrl').inputValue();
  const resolvedShare = new URL(shareValue, ownerPage.url());
  const shareUrl = resolvedShare.href;
  if (resolvedShare.origin !== origin || !resolvedShare.pathname.startsWith(`${basePath}/notes/shared/`)) {
    throw new Error(`Share URL is not BASE_PATH-aware: ${shareUrl}`);
  }

  const publicContext = await browser.newContext();
  const publicPage = await publicContext.newPage();
  let sharedLinkRevoked = false;
  instrumentPage(publicPage, {
    allow404: (url, response) => sharedLinkRevoked && url.href === shareUrl && response.status() === 404,
  });
  const publicResponse = await publicPage.goto(shareUrl, { waitUntil: 'domcontentloaded' });
  if (!publicResponse || publicResponse.status() !== 200) {
    throw new Error(`Public share returned HTTP ${publicResponse?.status()}`);
  }
  await publicPage.getByRole('heading', { name: updatedName }).waitFor({ state: 'visible', timeout: 15000 });
  await publicPage.getByText(updatedContent, { exact: true }).waitFor({ state: 'visible', timeout: 15000 });

  const publicAttachment = publicPage.locator('.attachment-item').filter({ hasText: attachmentName }).locator('a');
  const publicAttachmentHref = await publicAttachment.getAttribute('href');
  if (!publicAttachmentHref || !publicAttachmentHref.startsWith(`${basePath}/notes/shared/`)) {
    throw new Error(`Public attachment URL is not BASE_PATH-aware: ${publicAttachmentHref}`);
  }
  const publicDownload = await publicContext.request.get(origin + publicAttachmentHref);
  if (publicDownload.status() !== 200 || (await publicDownload.text()) !== attachmentContent) {
    throw new Error(`Public attachment download failed: HTTP ${publicDownload.status()}`);
  }

  await ownerPage.evaluate(() => {
    if (window.wspace?.feedback) window.wspace.feedback.confirm = async () => true;
  });
  await ownerPage.locator('#unshareNote').click();
  await ownerPage.locator('#shareForm').waitFor({ state: 'visible', timeout: 15000 });
  await assertEditorStayedMounted('после отключения публичной ссылки');

  sharedLinkRevoked = true;
  const revokedResponse = await publicPage.goto(shareUrl, { waitUntil: 'domcontentloaded' });
  if (!revokedResponse || revokedResponse.status() !== 404) {
    throw new Error(`Revoked share must return 404, got ${revokedResponse?.status()}`);
  }
  const revokedAttachment = await publicContext.request.get(origin + publicAttachmentHref);
  if (revokedAttachment.status() !== 404) {
    throw new Error('Вложение осталось доступным после отзыва публичной ссылки');
  }
  await publicPage.getByText('Заметка не найдена, ссылка отключена или срок её действия истёк', { exact: true })
    .waitFor({ state: 'visible', timeout: 10000 });

  await ownerPage.goto(`${baseUrl}/notes/`, { waitUntil: 'domcontentloaded' });
  await ownerPage.setViewportSize({ width: 390, height: 844 });
  await ownerPage.emulateMedia({ reducedMotion: 'reduce' });
  const listUrl = ownerPage.url();
  const notesRoot = ownerPage.locator('.notes');
  const listSentinel = `list-ajax-${stamp}`;
  await notesRoot.evaluate((element, value) => { element.dataset.ajaxSentinel = value; }, listSentinel);

  const deleteRow = ownerPage.locator('#personal .notes__list_item').filter({ hasText: updatedName });
  await deleteRow.waitFor({ state: 'visible', timeout: 10000 });
  const deleteAction = await deleteRow.locator('.notes__delete-form').getAttribute('action');
  if (!deleteAction) throw new Error('У формы удаления отсутствует маршрут');
  const deletePath = new URL(deleteAction, listUrl).pathname;
  const deleteButton = deleteRow.locator('.notes__btn--delete');
  const matchesDelete = (url) => url.origin === origin && url.pathname === deletePath;
  const otherNotes = await ownerPage.locator('#personal .notes__name a[href]').count() - 1;
  if (process.env.E2E_NOTES_REQUIRE_EMPTY === '1' && otherNotes !== 0) {
    throw new Error('Для проверки пустого списка нужна отдельная учётная запись без заметок');
  }
  const deleteRequests = [];
  ownerPage.on('request', (request) => {
    if (request.method() === 'POST' && matchesDelete(new URL(request.url()))) deleteRequests.push(request);
  });
  let releaseFirst;
  const firstRelease = new Promise((resolve) => { releaseFirst = resolve; });
  const injectOutage = async (route) => {
    if (route.request().method() !== 'POST') return route.fallback();
    await firstRelease;
    await route.abort('failed');
  };
  await ownerPage.route(matchesDelete, injectOutage);
  const firstRequest = ownerPage.waitForRequest(
    (request) => request.method() === 'POST' && matchesDelete(new URL(request.url())),
    { timeout: 5000 },
  );
  const firstDialog = acceptNextDialog(ownerPage, 'Вы уверены, что хотите удалить эту заметку?');
  await deleteButton.focus();
  await ownerPage.keyboard.press('Enter');
  await firstDialog;
  try {
    await firstRequest;
    if (!(await deleteButton.isDisabled()) || !(await deleteRow.isVisible())) {
      throw new Error('Во время запроса кнопка не заблокирована или заметка скрылась раньше ответа');
    }
    await ownerPage.keyboard.press('Enter');
  } finally {
    releaseFirst();
  }
  const failureMessage = deleteRow.locator('.wspace-inline-feedback[role="alert"]');
  await failureMessage.waitFor({ state: 'visible', timeout: 5000 });
  if ((await failureMessage.textContent())?.trim() !==
      'Не удалось удалить заметку. Проверьте подключение и повторите попытку.') {
    throw new Error(`Непонятное сообщение при обрыве связи: ${await failureMessage.textContent()}`);
  }
  if (deleteRequests.length !== 1 || await deleteButton.isDisabled() || !(await deleteRow.isVisible())) {
    throw new Error('После сбоя заметка или доступность повтора не восстановились');
  }
  await ownerPage.waitForFunction(() => document.activeElement?.matches('.notes__btn--delete'));

  // Только первая попытка работает через сетевую заглушку. Повтор и его
  // перенаправление должен обрабатывать сам браузер, без route.continue().
  await ownerPage.unroute(matchesDelete, injectOutage);
  let refreshResponse = null;
  let refreshFailure = null;
  const fromDelete = (request) => {
    const source = request.redirectedFrom();
    return request.method() === 'GET' && source?.method() === 'POST' && matchesDelete(new URL(source.url()));
  };
  ownerPage.on('response', (response) => {
    if (fromDelete(response.request())) refreshResponse = response;
  });
  ownerPage.on('requestfailed', (request) => {
    if (fromDelete(request)) refreshFailure = request.failure()?.errorText || 'unknown';
  });
  const deleteResponsePromise = ownerPage.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.origin === origin && url.pathname === deletePath && response.request().method() === 'POST';
  }, { timeout: 15000 });
  const expectedFocus = await deleteRow.evaluate((element) => {
    const links = [...element.closest('#personal').querySelectorAll('.notes__name a[href]')];
    const index = links.indexOf(element.querySelector('.notes__name a[href]'));
    return [links[index + 1]?.href, links[index - 1]?.href].filter(Boolean);
  });
  const deleteDialogPromise = acceptNextDialog(ownerPage, 'Вы уверены, что хотите удалить эту заметку?');
  await deleteRow.locator('.notes__btn--delete').focus();
  await ownerPage.keyboard.press('Enter');
  await deleteDialogPromise;
  const deleteResponse = await deleteResponsePromise;
  if (deleteResponse.status() >= 400) {
    throw new Error(`AJAX-удаление заметки завершилось с HTTP ${deleteResponse.status()}`);
  }
  try {
    await deleteRow.waitFor({ state: 'detached', timeout: 5000 });
  } catch (error) {
    console.error('delete status', deleteResponse.status(), 'redirect',
      deleteResponse.headers().location, 'list response', refreshResponse?.status(),
      'list transport failure', refreshFailure, 'feedback', await failureMessage.allTextContents());
    throw error;
  }
  await ownerPage.waitForFunction((neighbors) => {
    const links = [...document.querySelectorAll('#personal .notes__name a[href]')];
    const target = neighbors.map((href) => links.find((item) => item.href === href)).find(Boolean) ||
      links[0] || document.querySelector('.notes__create input[name="notename"]');
    return target && document.activeElement === target;
  }, expectedFocus, { timeout: 5000 });

  if ((await notesRoot.getAttribute('data-ajax-sentinel')) !== listSentinel) {
    throw new Error('Удаление заметки вызвало полную перезагрузку списка Notes');
  }
  if (ownerPage.url() !== listUrl) {
    throw new Error(`AJAX-удаление изменило URL списка Notes: ${ownerPage.url()}`);
  }
  if (await ownerPage.locator('#personal .notes__list_item').filter({ hasText: updatedName }).count()) {
    throw new Error('Deleted note is still visible in the personal Notes list');
  }

  if (deleteRequests.length !== 2) {
    throw new Error(`Ожидался один POST на попытку, получено: ${deleteRequests.length}`);
  }
  if (deleteResponse.status() !== 302 || refreshResponse?.status() !== 200 || refreshFailure) {
    throw new Error('Вторая попытка не получила штатный переход POST → список 200');
  }
  console.log('Повтор удаления: 2 POST, штатный переход к списку 200 без сетевой заглушки.');
  if (otherNotes === 0) {
    await ownerPage.locator('#personal').getByText('Здесь ничего нет', { exact: true })
      .waitFor({ state: 'visible', timeout: 5000 });
    if ((await ownerPage.locator('.notes__count').textContent())?.trim() !== '0') {
      throw new Error('Пустой список заметок не обнулил счётчик');
    }
  }

  if (browserErrors.length) throw browserErrors[0];
  if (escapedRequests.length) {
    throw new Error(`Requests escaped BASE_PATH: ${[...new Set(escapedRequests)].join(', ')}`);
  }
  if (unexpectedHttpErrors.length) {
    throw new Error(`Unexpected HTTP errors: ${unexpectedHttpErrors.join(', ')}`);
  }

  if (otherNotes === 0) console.log('Пустой список, счётчик 0 и переход фокуса к созданию: OK');
  console.log('Жизненный цикл Notes и AJAX-действия редактора и списка: OK');

  await publicContext.close();
  await ownerContext.close();
} finally {
  await browser.close();
}
