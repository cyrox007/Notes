import fs from 'node:fs';
import os from 'node:os';
import { chromium, firefox, webkit } from 'playwright';

const origin = (process.env.E2E_ORIGIN || 'http://127.0.0.1:18100').replace(/\/$/, '');
const basePathRaw = process.env.E2E_BASE_PATH || '/workspace';
const basePath = '/' + basePathRaw.replace(/^\/+|\/+$/g, '');
const baseUrl = origin + (basePath === '/' ? '' : basePath);
const username = process.env.E2E_USER || 'release-evidence-user';
const password = process.env.E2E_PASSWORD || 'ReleaseEvidencePass123!';
const cookieOut = process.env.E2E_COOKIE_OUT || '/tmp/release-evidence-cookie.txt';
const resultOut = process.env.E2E_BROWSER_RESULT_OUT || '/tmp/release-browser-evidence.json';

// Старые релизные профили остаются неизменными. Для 1.3 используется
// утверждённая матрица без Safari/WebKit; мобильные ширины сохраняются.
const branded = process.env.E2E_BRANDED_BROWSERS === '1';
const scenarios = [
  { name: 'chromium-desktop', launcher: chromium, context: { viewport: { width: 1366, height: 768 } } },
  { name: 'firefox-desktop', launcher: firefox, context: { viewport: { width: 1366, height: 768 } } },
  ...(!branded ? [{ name: 'webkit-desktop', launcher: webkit, context: { viewport: { width: 1366, height: 768 } } }] : []),
  {
    name: 'chromium-mobile-390',
    launcher: chromium,
    mobile: true,
    context: { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true, deviceScaleFactor: 2 },
  },
  {
    name: branded ? 'chromium-mobile-412' : 'webkit-mobile-412',
    launcher: branded ? chromium : webkit,
    mobile: true,
    context: { viewport: { width: 412, height: 915 }, hasTouch: true, isMobile: true, deviceScaleFactor: 2 },
  },
];

// Исторический профиль сохраняет пять сценариев. В 1.3 проверяем также
// официальные браузеры, не подменяя отсутствующий пакет Chromium.
const blocked = [];
if (branded) {
  const desktop = { viewport: { width: 1366, height: 768 } };
  scenarios.push(
    { name: 'chrome-desktop', launcher: chromium, launch: { channel: 'chrome' }, context: desktop, brand: 'Google Chrome' },
    { name: 'edge-desktop', launcher: chromium, launch: { channel: 'msedge' }, context: desktop, brand: 'Microsoft Edge' },
  );
  for (const [name, brand, path, version] of [
    ['opera-desktop', 'Opera', process.env.E2E_OPERA_PATH, process.env.E2E_OPERA_VERSION],
    ['yandex-desktop', 'Яндекс Браузер', process.env.E2E_YANDEX_PATH, process.env.E2E_YANDEX_VERSION],
  ]) {
    if (!path || !version || !fs.existsSync(path)) {
      blocked.push({ scenario: name, browser: brand, status: 'blocked', reason: 'Не установлен подтверждённый пакет браузера' });
      continue;
    }
    scenarios.push({ name, brand, launcher: chromium, launch: { executablePath: path }, context: desktop, packageVersion: version });
  }
}
const pushStatusPath = (basePath === '/' ? '' : basePath) + '/api/notifications/push/status';

const modules = [
  { path: '/notes/', selector: '.notes' },
  { path: '/tasks/', selector: '.tasks' },
  {
    path: '/files/',
    selector: '.file-manager',
    readySelector: '#file-manager-quota.file-manager__quota--ready',
    errorSelector: '#file-manager-quota.file-manager__quota--error',
  },
  { path: '/profile/', selector: '.profile' },
];

async function assertDocumentFits(page, label) {
  const layout = await page.evaluate(() => ({
    viewport: document.documentElement.clientWidth,
    scroll: document.documentElement.scrollWidth,
  }));
  if (layout.scroll > layout.viewport + 2) {
    throw new Error(label + ' overflows document horizontally: ' + layout.scroll + ' > ' + layout.viewport);
  }
}

function isExpectedMessengerNavigationAbort(request) {
  const url = new URL(request.url());
  const messengerBase = (basePath === '/' ? '' : basePath) + '/messenger';
  const expectedBackgroundPaths = new Set([
    messengerBase + '/realtime/poll',
    messengerBase + '/socket-ticket',
    messengerBase + '/calls',
  ]);
  const action = new URLSearchParams(request.postData() || '').get('action');
  const readonlyAction = url.pathname === messengerBase + '/realtime/action'
    && ['PingSocket:index', 'MessangerSocket:get_dialogs', 'DialogStateSocket:list', 'MessangerSocket:load', 'ReceiptSocket:list'].includes(action);
  const readonlyPushStatus = url.pathname === pushStatusPath && request.method() === 'GET';
  if (url.origin !== origin || (!expectedBackgroundPaths.has(url.pathname) && !readonlyAction && !readonlyPushStatus)) return false;

  const failure = String(request.failure()?.errorText || '');
  const normalizedFailure = failure.toLowerCase();
  return failure === 'net::ERR_ABORTED'
    || failure === 'NS_BINDING_ABORTED'
    || normalizedFailure.includes('cancel');
}

function isWorkspaceFavicon(request) {
  const url = new URL(request.url());
  return url.origin === origin
    && url.pathname === baseUrl.slice(origin.length) + '/assets/img/workspace-brand-mark.svg'
    && /^\?v=[0-9a-f]+$/.test(url.search)
    && request.method() === 'GET'
    && ['image', 'other'].includes(request.resourceType());
}

async function assertCancelledFavicons(context, urls, scenarioName) {
  for (const url of urls) {
    // Firefox can cancel an icon fetch on leaving a document. Confirm the
    // exact asset separately; don't discard missing or broken SVG responses.
    const response = await context.request.get(url, { maxRedirects: 0, timeout: 10000 });
    const type = response.headers()['content-type'] || '';
    if (response.status() !== 200 || !/^image\/svg\+xml\b/i.test(type)
      || !/<svg(?:[\s>])/i.test(await response.text())) {
      throw new Error(scenarioName + ': cancelled favicon did not return an SVG on recheck (HTTP '
        + response.status() + ')');
    }
  }
}

async function waitForSocketTicket(page, label) {
  // The shared shell starts notifications after DOMContentLoaded. A load event
  // alone does not guarantee its fetch has finished before the next navigation.
  const response = await page.waitForResponse(
    response => response.url() === baseUrl + '/messenger/socket-ticket'
      && response.request().method() === 'POST',
    { timeout: 30000 },
  ).catch(error => {
    throw new Error(label + ': notification ticket response was not received', { cause: error });
  });
  const error = await response.finished();
  if (error || response.status() !== 200) {
    throw new Error(label + ': notification ticket failed: ' + (error || response.status()));
  }
  const payload = await response.json();
  if (payload.status !== 'ok' || typeof payload.ticket !== 'string' || payload.ticket === '') {
    throw new Error(label + ': notification ticket response is invalid');
  }
}

async function login(page, scenarioName) {
  const response = await page.goto(baseUrl + '/auth/login/', { waitUntil: 'load' });
  if (!response || response.status() !== 200) {
    throw new Error(scenarioName + ': login page returned ' + (response ? response.status() : 'no response'));
  }

  await page.locator('#login').fill(username);
  await page.locator('#password').fill(password);
  await Promise.all([
    waitForSocketTicket(page, scenarioName + ' home'),
    page.waitForURL(url => !url.pathname.includes('/auth/login'), { timeout: 15000 }),
    page.getByRole('button', { name: 'Войти' }).click(),
  ]);
  await page.locator('#main-content').waitFor({ state: 'visible', timeout: 15000 });
  await page.waitForLoadState('load');
}

async function assertPwa(page, scenarioName) {
  const scope = baseUrl + '/';
  const workerUrl = scope + 'service-worker.js';
  // Проверяем результат штатной регистрации, а не регистрируем worker из теста.
  await page.waitForFunction(async ({ scope, workerUrl }) => {
    if (!window.isSecureContext || !navigator.serviceWorker) return false;
    const registration = await navigator.serviceWorker.getRegistration(scope);
    return registration?.scope === scope
      && registration.active?.state === 'activated'
      && registration.active.scriptURL === workerUrl
      && navigator.serviceWorker.controller?.scriptURL === workerUrl;
  }, { scope, workerUrl }, { timeout: 20000 });
  const result = await page.evaluate(async scope => {
    const link = document.querySelector('link[rel="manifest"]')?.href;
    if (link !== scope + 'manifest.webmanifest') throw new Error('Неверная ссылка на манифест');
    const response = await fetch(link);
    if (!response.ok) throw new Error('Манифест HTTP ' + response.status);
    const manifest = await response.json();
    const urls = [manifest.id, manifest.scope, manifest.start_url, ...manifest.shortcuts.map(item => item.url)];
    const validManifest = manifest.display === 'standalone'
      && urls.every(value => new URL(value, link).href.startsWith(scope))
      && new URL(manifest.scope, link).href === scope;
    const privateResponse = await fetch(scope + 'notes/', { credentials: 'same-origin' });
    await privateResponse.text();
    const noStore = privateResponse.ok && /\bno-store\b/i.test(privateResponse.headers.get('Cache-Control') || '');
    const cacheNames = await caches.keys();
    const privateStorageEmpty = !Object.keys(localStorage).some(key => key.startsWith('workspace.note.draft:'))
      && !Object.keys(sessionStorage).some(key => key.startsWith('wspace:messenger-dialogs:v1:') || key.startsWith('wspace:messenger-active:v1:'));
    return { workerActive: true, validManifest, noStore, cacheEmpty: cacheNames.length === 0, privateStorageEmpty };
  }, scope);
  if (!Object.values(result).every(Boolean)) throw new Error(scenarioName + ': PWA ' + JSON.stringify(result));
  console.log('PWA: ' + scenarioName + ' — worker, manifest, no-store, пустой CacheStorage и приватные ключи OK');
  return result;
}

async function assertMessengerDialogGeometry(page, scenarioName) {
  const response = await page.goto(baseUrl + '/messenger/', { waitUntil: 'load' });
  if (!response || response.status() !== 200) {
    throw new Error(
      scenarioName + ': /messenger/ returned ' + (response ? response.status() : 'no response')
    );
  }

  await page.locator('.messenger-app').waitFor({ state: 'visible', timeout: 15000 });
  await page.locator('#workspace-action-dialog').waitFor({ state: 'attached', timeout: 10000 });

  const dialogIds = [
    ['workspace-action-dialog', 'workspace-action-form'],
    ['group-info-dialog', null],
    ['storage-file-dialog', null],
  ];

  for (const [dialogId, formId] of dialogIds) {
    const geometry = await page.evaluate(({ dialogId, formId }) => {
      const dialog = document.getElementById(dialogId);
      if (!(dialog instanceof HTMLDialogElement)) {
        throw new Error('Не найден dialog #' + dialogId);
      }

      const surface = formId
        ? document.getElementById(formId)
        : dialog.querySelector('.messenger-dialog-modal__surface');
      if (!(surface instanceof HTMLElement)) {
        throw new Error('Не найден surface для #' + dialogId);
      }

      dialog.showModal();
      const dialogRect = dialog.getBoundingClientRect();
      const surfaceRect = surface.getBoundingClientRect();
      const result = {
        dialogWidth: dialog.clientWidth,
        surfaceWidth: surfaceRect.width,
        contentLeft: dialogRect.left + dialog.clientLeft,
        surfaceLeft: surfaceRect.left,
      };
      dialog.close();
      return result;
    }, { dialogId, formId });

    if (Math.abs(geometry.dialogWidth - geometry.surfaceWidth) > 1) {
      throw new Error(
        scenarioName + ': #' + dialogId + ' surface width differs from dialog: '
        + geometry.surfaceWidth + ' vs ' + geometry.dialogWidth
      );
    }
    if (Math.abs(geometry.contentLeft - geometry.surfaceLeft) > 1) {
      throw new Error(
        scenarioName + ': #' + dialogId + ' surface is horizontally shifted inside dialog'
      );
    }
  }
}

async function assertMobileShell(page, scenarioName) {
  const control = page.locator(':is(.workspace-mobile-nav__more,.navbar__menu-button[data-sidebar-toggle]):visible');
  const sidebar = page.locator('#workspaceSidebar');
  await control.waitFor({ state: 'visible', timeout: 10000 });
  await sidebar.waitFor({ state: 'attached', timeout: 10000 });

  await page.waitForFunction(() => (
    (document.querySelector('.workspace-mobile-nav__more') || document.querySelector('.navbar__menu-button[data-sidebar-toggle]'))?.getAttribute('aria-expanded') === 'false'
  ));
  await control.click();
  await page.waitForFunction(() => (
    document.getElementById('workspaceSidebar')?.classList.contains('sidebar--open')
    && (document.querySelector('.workspace-mobile-nav__more') || document.querySelector('.navbar__menu-button[data-sidebar-toggle]'))?.getAttribute('aria-expanded') === 'true'
  ));

  const backdropVisible = await page.locator('.sidebar-backdrop').evaluate(el => el.classList.contains('is-visible'));
  if (!backdropVisible) {
    throw new Error(scenarioName + ': mobile sidebar backdrop did not open');
  }

  await page.keyboard.press('Escape');
  await page.waitForFunction(() => (
    !document.getElementById('workspaceSidebar')?.classList.contains('sidebar--open')
    && (document.querySelector('.workspace-mobile-nav__more') || document.querySelector('.navbar__menu-button[data-sidebar-toggle]'))?.getAttribute('aria-expanded') === 'false'
  ));
}

const results = [];
const sessionCookies = [];

for (const scenario of scenarios) {
  const started = performance.now();
  const browser = await scenario.launcher.launch({ headless: true, ...scenario.launch });

  try {
    const context = await browser.newContext(scenario.context);
    const page = await context.newPage();
    const pageErrors = [];
    const failedRequests = [];
    const escapedRequests = [];
    const cancelledFavicons = new Set();
    page.on('response', response => {
      const url = new URL(response.url());
      if (url.origin === origin && url.pathname === pushStatusPath && response.status() >= 400) {
        failedRequests.push('Статус Push: HTTP ' + response.status());
      }
      if (isWorkspaceFavicon(response.request()) && response.status() >= 400) {
        failedRequests.push('Значок Notes: HTTP ' + response.status());
      }
    });
    page.on('pageerror', error => pageErrors.push(String(error?.stack || error)));
    page.on('requestfailed', request => {
      // При навигации браузер вправе отменить фоновые запросы Messenger:
      // Long Poll и получение ticket для необязательного WebSocket-ускорителя.
      // Такая отмена освобождает канал и не является сетевой ошибкой релиза.
      if (isExpectedMessengerNavigationAbort(request)) return;
      if (scenario.name === 'firefox-desktop'
        && request.failure()?.errorText === 'NS_BINDING_ABORTED' && isWorkspaceFavicon(request)) {
        cancelledFavicons.add(request.url());
        return;
      }
      failedRequests.push(request.url() + ': ' + (request.failure()?.errorText || 'request failed'));
    });
    page.on('request', request => {
      const url = new URL(request.url());
      if (
        url.origin === origin
        && url.pathname !== basePath
        && !url.pathname.startsWith(basePath + '/')
      ) {
        escapedRequests.push(url.pathname);
      }
    });

    await login(page, scenario.name);
    // Отмена фонового чтения при переходе допустима; само API обязано
    // успешно ответить в авторизованной сессии, независимо от навигации.
    if (branded) {
      const push = await context.request.get(origin + pushStatusPath);
      if (push.status() !== 200 || (await push.json()).status !== 'ok') {
        throw new Error(scenario.name + ': проверка статуса Push не пройдена');
      }
    }
    const userAgent = await page.evaluate(() => navigator.userAgent);
    if (scenario.name === 'opera-desktop' && !/\bOPR\//.test(userAgent)) {
      throw new Error('Opera: идентичность браузера не подтверждена');
    }
    if (scenario.name === 'yandex-desktop' && !/\bYaBrowser\//.test(userAgent)) {
      throw new Error('Яндекс Браузер: идентичность браузера не подтверждена');
    }
    await assertDocumentFits(page, scenario.name + ' home');

    if (scenario.mobile) {
      await assertMobileShell(page, scenario.name);
    } else {
      // Проверяем реальную геометрию top-layer Messenger-модалок в каждом
      // desktop-движке, а не только наличие нужных CSS-селекторов.
      await assertMessengerDialogGeometry(page, scenario.name);
    }

    for (const module of modules) {
      const [, response] = await Promise.all([
        waitForSocketTicket(page, scenario.name + ' ' + module.path),
        page.goto(baseUrl + module.path, { waitUntil: 'load' }),
      ]);
      if (!response || response.status() !== 200) {
        throw new Error(scenario.name + ': ' + module.path + ' returned ' + (response ? response.status() : 'no response'));
      }
      await page.locator(module.selector).waitFor({ state: 'visible', timeout: 15000 });
      await page.locator('#main-content').waitFor({ state: 'visible', timeout: 15000 });
      if (module.readySelector) {
        // Не уходим со страницы сразу после появления оболочки: квота
        // загружается штатным AJAX уже после открытия файлового менеджера.
        const ready = page.locator(module.readySelector);
        await ready.or(page.locator(module.errorSelector)).waitFor({ state: 'visible', timeout: 15000 });
        if (!(await ready.isVisible())) {
          throw new Error(scenario.name + ': ' + module.path + ' данные квоты не загрузились');
        }
      }
      await assertDocumentFits(page, scenario.name + ' ' + module.path);
    }

    const pwa = branded ? await assertPwa(page, scenario.name) : null;

    await assertCancelledFavicons(context, cancelledFavicons, scenario.name);
    if (pageErrors.length > 0) {
      throw new Error(scenario.name + ': page error: ' + pageErrors[0]);
    }
    if (failedRequests.length > 0) {
      throw new Error(scenario.name + ': request failed: ' + failedRequests[0]);
    }
    if (escapedRequests.length > 0) {
      throw new Error(
        scenario.name + ': request escaped BASE_PATH: ' + [...new Set(escapedRequests)].join(', ')
      );
    }

    const cookies = await context.cookies(baseUrl + '/');
    const cookieHeader = cookies.map(cookie => cookie.name + '=' + cookie.value).join('; ');
    if (!cookieHeader.includes('PHPSESSID=')) {
      throw new Error(scenario.name + ': authenticated browser context did not produce PHPSESSID');
    }
    sessionCookies.push(cookieHeader);

    results.push({
      scenario: scenario.name,
      mobile: Boolean(scenario.mobile),
      browser: scenario.brand ?? scenario.launcher.name(),
      mode: scenario.mobile ? 'mobile-emulation' : (scenario.brand ? 'installed-browser' : 'playwright-engine'),
      version: browser.version(),
      package_version: scenario.packageVersion ?? null,
      os: os.platform() + ' ' + os.release(),
      viewport: scenario.context.viewport,
      duration_ms: Math.round(performance.now() - started),
      modules: modules.map(module => module.path),
      ...(pwa ? { pwa } : {}),
      status: 'ok',
    });

    await context.close();
  } finally {
    await browser.close();
  }
}

const uniqueSessions = [...new Set(sessionCookies)];
if (uniqueSessions.length !== scenarios.length) {
  throw new Error(
    'Expected ' + scenarios.length + ' independent authenticated sessions, got ' + uniqueSessions.length
  );
}
fs.writeFileSync(cookieOut, uniqueSessions.join('\n') + '\n', { mode: 0o600 });

fs.writeFileSync(
  resultOut,
  JSON.stringify({
    status: blocked.length ? 'blocked' : 'ok',
    blocked,
    origin,
    base_path: basePath,
    authenticated_sessions: uniqueSessions.length,
    scenarios: results,
  }, null, 2) + '\n',
);

console.log('Cross-browser/mobile evidence: ' + results.length + '/' + scenarios.length + ' scenarios OK');
