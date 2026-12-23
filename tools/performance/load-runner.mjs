#!/usr/bin/env node

import { createHash, randomUUID } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const args = parseArgs(process.argv.slice(2));
const profilePath = path.resolve(args.profile || process.env.PERF_PROFILE || path.join(here, 'profile.json'));
const credentialPath = path.resolve(args.credentials || process.env.PERF_CREDENTIALS || '');
const baseUrl = normalizeBaseUrl(args['base-url'] || process.env.PERF_BASE_URL || '');
const mode = String(args.mode || process.env.PERF_MODE || 'full').toLowerCase();
const outputPath = path.resolve(args.output || process.env.PERF_OUTPUT || 'performance-report.json');
const checkpointPath = outputPath + '.partial.json';
const insecureTls = truthy(args['insecure-tls'] ?? process.env.PERF_INSECURE_TLS);
const profile = loadJson(profilePath);

validateProfile(profile);
if (!baseUrl) fail('Укажите PERF_BASE_URL или --base-url.');
if (!credentialPath || !fs.existsSync(credentialPath)) {
  fail('Файл PERF_CREDENTIALS не найден. Сначала подготовьте синтетических пользователей.');
}

const credentials = loadCredentials(credentialPath);
const settings = resolveSettings(profile, mode, args);
const sqlRouteOutput = args['sql-route-output'] ? path.resolve(String(args['sql-route-output'])) : null;
const sqlSlowLog = args['sql-slow-log'] === true;
const sqlRoutes = [];
if (sqlSlowLog && (!sqlRouteOutput || process.env.PERF_SQL_LOG_DISPOSABLE !== '1')) {
  fail('Slow Log разрешён только в последовательном режиме на одноразовом стенде.');
}
let sqlRouteErrors = 0;
if (sqlRouteOutput && (mode !== 'smoke' || settings.nominalUsers !== 1
    || sqlRouteOutput === outputPath || sqlRouteOutput === checkpointPath
    || process.env.PERF_FIXTURE_CONFIRM !== 'WORKSPACE_PERFORMANCE_ONLY'
    || process.env.PERF_ISOLATED_STAND !== '1')) {
  fail('SQL-профиль маршрутов требует smoke, одного пользователя, отдельного файла и подтверждённого стенда.');
}
if (mode === 'full' || mode === 'baseline') {
  if (process.env.PERF_FIXTURE_CONFIRM !== 'WORKSPACE_PERFORMANCE_ONLY'
      || process.env.PERF_ISOLATED_STAND !== '1') {
    fail('Нагрузочный тест разрешён только на явно подтверждённом изолированном стенде.');
  }
}
if (mode === 'full') {
  if (settings.nominalUsers < 1000 || settings.peakUsers < 1200
      || settings.rampSeconds < 300 || settings.steadySeconds < 1800
      || settings.soakSeconds < 7200 || settings.peakSeconds < 300
      || settings.recoverySeconds < 300) {
    fail('Полный профиль нельзя сокращать или выдавать укороченный прогон за приёмку.');
  }
}
if (credentials.length < settings.maxUsers) {
  fail(`Недостаточно учётных записей: нужно ${settings.maxUsers}, доступно ${credentials.length}.`);
}

const defectsFixture = profile.operations.some(op => op.name === 'defects_create_close')
  ? loadDefectsFixture(args['defects-fixture'] || process.env.PERF_DEFECTS_FIXTURE)
  : null;

const target = new URL(baseUrl);
const agents = {
  http: new http.Agent({ keepAlive: true, maxSockets: Math.max(64, settings.maxUsers * 2) }),
  https: new https.Agent({
    keepAlive: true,
    maxSockets: Math.max(64, settings.maxUsers * 2),
    rejectUnauthorized: !insecureTls,
  }),
};

let currentPhase = 'startup';
let stopping = false;
let interruptedSignal = null;
let interruptedPhase = null;
let checkpointError = false;
const pendingRequests = new Set();
let globalSequence = 0;
const virtualUsers = [];
let metrics;

for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, () => {
    if (interruptedSignal) return;
    interruptedSignal = signal;
    interruptedPhase = currentPhase;
    stopping = true;
    console.error(`\nПолучен ${signal}: прекращаю нагрузку и сохраняю накопленный отчёт.`);
    saveCheckpoint();
    for (const req of pendingRequests) req.destroy(transportError('HTTP_INTERRUPTED'));
    agents.http.destroy();
    agents.https.destroy();
  });
}


// Отводим ограниченное время завершить обычный вход перед началом
// измерения устойчивой нагрузки. Не подменяем недостаток сессий успехом.
async function waitForSessions(expected, maxSeconds) {
  const deadline = Date.now() + maxSeconds * 1000;
  while (!stopping && metrics.sessionsActive < expected && Date.now() < deadline) {
    await sleep(100);
  }
}

async function rampUsers(targetCount, seconds) {
  const missing = Math.max(0, targetCount - virtualUsers.length);
  if (missing === 0) return;

  const spacing = seconds > 0 ? (seconds * 1000) / missing : 0;
  for (let i = 0; i < missing && !stopping; i += 1) {
    const id = virtualUsers.length + 1;
    const credential = credentials[id - 1];
    const vu = {
      id,
      credential,
      enabled: true,
      cookies: new CookieJar(),
      csrfToken: '',
      calendarUids: [],
      taskItems: [],
      promise: null,
    };
    virtualUsers.push(vu);
    vu.promise = runVirtualUser(vu);
    if (spacing > 0 && i < missing - 1) await sleep(spacing);
  }
}

async function runVirtualUser(vu) {
  const loginOk = await login(vu);
  if (!loginOk) {
    metrics.recordSessionFailure();
    return;
  }
  metrics.recordSessionReady();
  try {
    const pending = sqlRouteOutput ? [...profile.operations] : null;
    while (!stopping && vu.enabled && (!pending || pending.length > 0)) {
      const op = pending ? pending.shift() : chooseOperation(profile.operations);
      try {
        await executeOperation(vu, op);
      } catch (error) {
        metrics.recordTransportFailure(error);
      }
      if (!pending) await sleep(randomInt(settings.thinkMinMs, settings.thinkMaxMs));
    }
  } finally {
    metrics.recordSessionInactive();
  }
}

async function login(vu) {
  for (let attempt = 1; attempt <= 5 && !stopping; attempt += 1) {
    const started = performance.now();
    try {
      const loginPage = await request(vu, 'GET', '/auth/login/', { captureBody: true });
      const loginCsrf = extractCsrf(loginPage.body);
      if (loginPage.status !== 200 || !loginCsrf) {
        throw new Error('Не удалось получить защитный токен штатной формы входа.');
      }
      const body = new URLSearchParams({
        login: vu.credential.username,
        password: vu.credential.password,
        csrf_token: loginCsrf,
      }).toString();
      const response = await request(vu, 'POST', '/auth/login', {
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body,
        captureBody: true,
        followRedirects: true,
      });

      if (response.status >= 200 && response.status < 400 && !response.url.pathname.includes('/auth/login')) {
        vu.csrfToken = extractCsrf(response.body);
        if (!vu.csrfToken) {
          const home = await request(vu, 'GET', '/', { captureBody: true });
          vu.csrfToken = extractCsrf(home.body);
        }
        if (!vu.csrfToken) throw new Error('После входа нет CSRF-токена для команд записи.');
        metrics.recordLogin(performance.now() - started, true, response.status);
        return true;
      }
      metrics.recordLogin(performance.now() - started, false, response.status);
    } catch (error) {
      metrics.recordLogin(performance.now() - started, false, 0, error);
    }
    await sleep(Math.min(5000, 500 * 2 ** attempt));
  }
  return false;
}

async function executeOperation(vu, op) {
  switch (op.name) {
    case 'home':
      return measuredRequest(vu, op, 'GET', '/');
    case 'notes_list':
      return measuredRequest(vu, op, 'GET', `/notes/?page=${randomInt(1, 3)}&limit=50`);
    case 'notes_search':
      return measuredRequest(vu, op, 'GET', `/notes/?q=${encodeURIComponent('perf')}&page=1&limit=50`);
    case 'tasks_list':
      return measuredRequest(vu, op, 'GET', '/tasks/');
    case 'tasks_boards':
      return measuredRequest(vu, op, 'GET', '/tasks/boards');
    case 'tasks_status_change':
      return taskStatusChange(vu, op);
    case 'workspaces_open':
      return openWorkspace(vu, op);
    case 'visual_boards_open':
      return openVisualBoard(vu, op);
    case 'auto_report_open':
      return openAutoReport(vu, op);
    case 'calendar_page':
      return measuredRequest(vu, op, 'GET', '/calendar/');
    case 'calendar_range': {
      const now = Date.now();
      const from = new Date(now - 7 * 86400000).toISOString();
      const to = new Date(now + 30 * 86400000).toISOString();
      return measuredRequest(vu, op, 'GET', `/api/calendar/events/?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`);
    }
    case 'files_list':
      return measuredRequest(vu, op, 'GET', '/files/');
    case 'files_folder_cycle':
      return filesFolderCycle(vu, op);
    case 'files_transfer_cycle':
      return filesTransferCycle(vu, op);
    case 'files_spaces':
      return measuredRequest(vu, op, 'GET', '/files/spaces/global/');
    case 'messenger_saved_send':
      return sendSavedMessage(vu, op);
    case 'messenger_page':
      return measuredRequest(vu, op, 'GET', '/messenger/');
    case 'notifications_count':
      return measuredRequest(vu, op, 'GET', '/api/notifications/unread-count');
    case 'notifications_center':
      return measuredRequest(vu, op, 'GET', '/api/notifications/');
    case 'messenger_long_poll':
      return measuredRequest(vu, op, 'GET', '/messenger/realtime/poll?wait_seconds=1');
    case 'defects_list':
      return measuredRequest(vu, op, 'GET', '/api/defects/?status=open&limit=40');
    case 'defects_create_close':
      return createAndCloseDefect(vu, op);
    case 'defects_report':
      return measuredRequest(vu, op, 'GET', '/api/defects/report?status=all&area_limit=10');
    case 'calendar_create':
      return calendarCreate(vu, op);
    case 'calendar_update':
      return calendarUpdate(vu, op);
    case 'calendar_delete':
      return calendarDelete(vu, op);
    default:
      throw new Error(`Неизвестная операция профиля: ${op.name}`);
  }
}

async function openWorkspace(vu, op) {
  const { username } = vu.credential;
  if (!/^perf_[a-z0-9_]+$/.test(username)) throw new Error('Для Workspaces нужна синтетическая учётная запись perf_.');
  const uid = createHash('sha256').update('performance:workspace:' + username).digest('hex').slice(0, 32);
  const flags = {
    captureBody: true,
    followRedirects: false,
    expectedStatus: 200,
    headers: { Accept: 'application/json' },
  };
  const path = '/api/workspaces/' + uid;
  const usable = body => {
    const space = safeJson(body);
    return space?.uid === uid && space.name === 'perf-workspace-' + username
      && space.role === 'owner' && space.state === 'active'
      && Number.isSafeInteger(space.version) && space.version >= 2;
  };
  const response = await measuredRequest(vu, { ...op, name: 'workspaces_metadata' }, 'GET', path, {
    ...flags, validateBody: usable,
  });
  if (response.status !== 200 || !usable(response.body)) return;
  return measuredRequest(vu, op, 'GET', path + '/links?page=1', {
    ...flags,
    validateBody: body => {
      const links = safeJson(body);
      return links?.page === 1 && links.can_change === true
        && links.version === safeJson(response.body).version
        && Array.isArray(links.items) && links.items.some(item =>
          item?.type === 'note' && typeof item.uid === 'string' && /^[a-f0-9]{32}$/.test(item.uid)
          && item.title === 'Performance заметка 001');
    },
  });
}

async function openVisualBoard(vu, op) {
  const isFixture = item => typeof item?.uid === 'string' && /^[a-f0-9]{32}$/.test(item.uid)
    && typeof item.title === 'string' && item.title.startsWith('perf-board-');
  const flags = {
    captureBody: true,
    followRedirects: false,
    expectedStatus: 200,
    headers: { Accept: 'application/json' },
  };
  const usable = body => {
    const list = safeJson(body);
    return list?.page === 1 && Array.isArray(list.items) && list.items.some(isFixture);
  };
  const list = await measuredRequest(vu, op, 'GET', '/api/boards/?q=perf-board-&page=1', {
    ...flags, validateBody: usable,
  });
  if (list.status !== 200 || !usable(list.body)) return;
  const boards = safeJson(list.body).items.filter(isFixture);
  const uid = boards[randomInt(0, boards.length - 1)].uid;
  return measuredRequest(vu, op, 'GET', `/api/boards/${uid}`, {
    ...flags,
    validateBody: body => {
      const board = safeJson(body);
      return board?.uid === uid && board.state === 'active'
        && Array.isArray(board.objects) && board.objects.length > 0;
    },
  });
}

async function openAutoReport(vu, op) {
  const fixture = item => item?.title === 'perf-auto-report' && typeof item.uid === 'string'
    && /^[a-f0-9]{32}$/.test(item.uid);
  const flags = {
    captureBody: true,
    followRedirects: false,
    expectedStatus: 200,
    headers: { Accept: 'application/json' },
  };
  const list = await measuredRequest(vu, op, 'GET', '/api/auto/?archived=0', {
    ...flags, validateBody: body => {
      const { items } = safeJson(body) ?? {};
      return Array.isArray(items) && items.some(fixture);
    },
  });
  const items = safeJson(list.body)?.items;
  const car = list.status === 200 && Array.isArray(items) ? items.find(fixture) : null;
  if (!car) return;
  return measuredRequest(vu, op, 'GET', `/api/auto/${car.uid}/report?from=2026-10-01&to=2026-10-31`, {
    ...flags,
    validateBody: body => {
      const report = safeJson(body);
      return report?.from === '2026-10-01' && report.to === '2026-10-31'
        && Array.isArray(report.fuels) && ['gasoline','lpg'].every(type =>
          report.fuels.some(fuel => fuel.fuel_type === type && fuel.fuel_unit === 'l' && fuel.refuels >= 4))
        && report.odometer?.distance_m > 0;
    },
  });
}

function loadDefectsFixture(file) {
  if (!file) fail('Операция defects_create_close требует JSON-файл PERF_DEFECTS_FIXTURE.');
  const fixture = loadJson(file);
  const isId = value => Number.isSafeInteger(value) && value > 0;
  if (!isId(fixture?.object_id) || !Array.isArray(fixture.service_ids)
      || !fixture.service_ids.length || !fixture.service_ids.every(isId)) {
    fail('В PERF_DEFECTS_FIXTURE нужны object_id и service_ids испытательных справочников.');
  }
  return fixture;
}

async function createAndCloseDefect(vu, op) {
  const marker = 'perf-defect-' + randomUUID();
  const created = await measuredRequest(vu, op, 'POST', '/api/defects/', {
    headers: jsonHeaders(vu),
    body: JSON.stringify({
      object_id: defectsFixture.object_id,
      service_ids: defectsFixture.service_ids,
      description: marker,
      priority: 'normal',
      discovered_at: new Date().toISOString(),
      registered_by_name: 'Нагрузочное испытание',
      command_id: randomUUID(),
    }),
    captureBody: true,
    expectedStatus: 201,
    validateBody: body => {
      const result = safeJson(body);
      return result?.status === 'ok' && Number.isSafeInteger(result.defect?.id)
        && result.defect.id > 0 && result.defect.replayed === false;
    },
  });
  const defect = safeJson(created.body)?.defect;
  if (created.status !== 201 || !Number.isSafeInteger(defect?.id) || defect.id < 1
      || defect.replayed !== false) return;

  await measuredRequest(vu, op, 'POST', '/api/defects/' + defect.id + '/close', {
    headers: jsonHeaders(vu),
    body: JSON.stringify({
      version: 1,
      completed_work: marker,
      completed_by_name: 'Нагрузочное испытание',
      closed_at: new Date().toISOString(),
      command_id: randomUUID(),
    }),
    captureBody: true,
    expectedStatus: 200,
    validateBody: body => {
      const result = safeJson(body);
      return result?.status === 'ok' && result.defect?.id === defect.id
        && result.defect.version === 2 && result.defect.replayed === false;
    },
  });
}

async function sendSavedMessage(vu, op) {
  if (!vu.savedDialogUid) {
    const result = await messengerAction(vu, { name: 'messenger_saved_dialog', kind: 'read' }, 'ForwardSocket:saved', {},
      events => events.some(event => event?.action === 'saved_dialog' && typeof event.dialog?.uid === 'string' && event.dialog.uid.length > 0));
    const response = safeJson(result.body);
    const events = response?.events;
    vu.savedDialogUid = result.status === 200 && response?.status === 'ok' && Array.isArray(events)
      ? events.find(event => event?.action === 'saved_dialog')?.dialog?.uid
      : null;
    if (typeof vu.savedDialogUid !== 'string' || !vu.savedDialogUid) return;
  }

  await messengerAction(vu, op, 'MessangerSocket:message_send', {
    dialog_uid: vu.savedDialogUid,
    message: 'perf-message-' + vu.id + '-' + (++globalSequence),
  }, events => events.some(event =>
    event?.action === 'send_message' && event.dialog_uid === vu.savedDialogUid
      && typeof event.message?.uid === 'string' && event.message.uid.length > 0));
}

function messengerAction(vu, op, action, data, hasAcknowledgement) {
  return measuredRequest(vu, op, 'POST', '/messenger/realtime/action', {
    headers: { ...jsonHeaders(vu), 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ action, data: JSON.stringify(data) }).toString(),
    captureBody: true,
    validateBody: body => {
      const response = safeJson(body);
      return response?.status === 'ok' && Array.isArray(response.events) && hasAcknowledgement(response.events);
    },
  });
}

async function taskStatusChange(vu, op) {
  // Реальная запись, а не просмотр под видом изменяющей операции.
  // Используются только личные задачи авторизованного синтетического пользователя.
  if (vu.taskItems.length === 0) {
    const lookup = await measuredRequest(vu, {
      ...op, name: 'tasks_status_lookup', kind: 'read',
    }, 'GET', '/api/v1/tasks?limit=30', { captureBody: true });
    if (lookup.status !== 200) return lookup;
    const items = safeJson(lookup.body)?.items;
    if (!Array.isArray(items)) {
      throw new Error('Личный API задач не вернул список для нагрузочной записи');
    }
    vu.taskItems = items.filter(item => /^[a-f0-9]{32}$/.test(String(item.uid || ''))
      && Number.isInteger(item.version) && item.version > 0
      && item.archived_at === null);
    if (vu.taskItems.length === 0) {
      throw new Error('Нет действующих личных задач для изменяющего испытания');
    }
  }
  const task = vu.taskItems[randomInt(0, vu.taskItems.length - 1)];
  const nextStatus = task.status === 'in_progress' ? 'review' : 'in_progress';
  const body = new URLSearchParams({
    expected_version: String(task.version),
    command_id: 'perf-task-' + randomUUID(),
    status: nextStatus,
    csrf_token: vu.csrfToken,
  }).toString();
  const response = await measuredRequest(vu, op, 'POST',
    '/tasks/' + encodeURIComponent(task.uid) + '/update', {
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': vu.csrfToken,
      },
      body, captureBody: true,
    });
  const result = safeJson(response.body);
  if (response.status === 200 && result?.success === true
      && Number.isInteger(result.version) && result.version > task.version) {
    task.status = nextStatus;
    task.version = result.version;
  } else if (response.status === 409) {
    // Обнаруженный конфликт нельзя выдавать за успешную запись.
    vu.taskItems = [];
  } else if (response.status === 200) {
    throw new Error('Задача не подтверждена серверной версией после изменения');
  }
  return response;
}

// Каждый цикл создаёт отдельную личную папку, переименовывает и удаляет её.
// Не используем существующие файлы: только собственные синтетические объекты.
async function filesFolderCycle(vu, op) {
  const commandName = 'perf-folder-' + vu.id + '-' + (++globalSequence);
  const send = (operation, route, fields) => measuredRequest(vu, {
    ...op, name: 'files_folder_' + operation,
  }, 'POST', route, {
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-Token': vu.csrfToken,
    },
    body: new URLSearchParams({ ...fields, csrf_token: vu.csrfToken }).toString(),
    captureBody: true,
    requireJsonSuccess: true,
  });
  const created = await send('create', '/files/create-folder/', {
    name: commandName, parent_id: '0',
  });
  const createdData = safeJson(created.body);
  const id = Number(createdData?.folder?.id);
  if (created.status !== 200 || createdData?.success !== true
      || !Number.isSafeInteger(id) || id < 1) {
    throw new Error('Создание личной папки не подтверждено идентификатором');
  }
  let renameError = null;
  try {
    const renamed = await send('rename', '/files/rename/', {
      id: String(id), name: commandName + '-renamed',
    });
    if (renamed.status !== 200 || safeJson(renamed.body)?.success !== true) {
      throw new Error('Переименование нагрузочной папки не подтверждено');
    }
  } catch (error) {
    renameError = error;
  }

  // Очистка обязательна даже после ошибки переименования:
  // удаление ограничено ID только что созданной личной папки.
  const deleted = await send('delete', '/files/delete/', { id: String(id) });
  if (deleted.status !== 200 || safeJson(deleted.body)?.success !== true) {
    throw new Error('Не удалена синтетическая папка: ' + id);
  }
  if (renameError) throw renameError;
  metrics.coveredOperations.add(op.name);
  return deleted;
}

// Небольшой настоящий файл проходит полный цикл физического хранилища.
async function filesTransferCycle(vu, op) {
  const sequence = ++globalSequence;
  const filename = 'perf-' + vu.id + '-' + sequence + '.txt';
  const contents = 'notes-perf-content-' + vu.id + '-' + sequence + '\\n';
  const boundary = '----notes-perf-' + vu.id + '-' + sequence;
  const multipart = Buffer.concat([
    Buffer.from('--' + boundary + '\r\n'
      + 'Content-Disposition: form-data; name="parent_id"\r\n\r\n0\r\n'
      + '--' + boundary + '\r\n'
      + 'Content-Disposition: form-data; name="csrf_token"\r\n\r\n'
      + vu.csrfToken + '\r\n'
      + '--' + boundary + '\r\n'
      + 'Content-Disposition: form-data; name="file"; filename="' + filename + '"\r\n'
      + 'Content-Type: text/plain\r\n\r\n'),
    Buffer.from(contents),
    Buffer.from('\r\n--' + boundary + '--\r\n'),
  ]);
  // Размер строго ограничен, чтобы один синтетический пользователь не мог
  // исчерпать хранилище только из-за настроек профиля нагрузки.
  if (multipart.length > 4096) throw new Error('Слишком большой синтетический файл');

  const upload = await measuredRequest(vu, { ...op, name: 'files_transfer_upload' },
    'POST', '/files/upload/', {
      headers: {
        Accept: 'application/json',
        'Content-Type': 'multipart/form-data; boundary=' + boundary,
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': vu.csrfToken,
      },
      body: multipart, captureBody: true, requireJsonSuccess: true,
    });
  const uploadResult = safeJson(upload.body);
  const id = Number(uploadResult?.file?.id);
  if (upload.status !== 200 || uploadResult?.success !== true
      || !Number.isSafeInteger(id) || id < 1) {
    throw new Error('Загрузка синтетического файла не подтверждена идентификатором');
  }
  try {
    const downloaded = await measuredRequest(vu, {
      ...op, name: 'files_transfer_download', kind: 'read',
    }, 'GET', '/files/get/' + id + '/', {
      captureBody: true, expectedBody: contents,
    });
    if (downloaded.status !== 200 || downloaded.body !== contents) {
      throw new Error('Скачанное содержимое не совпадает с загруженным');
    }
  } finally {
    // Удаляем только созданный этим запросом файл даже при сбое скачивания.
    const deleted = await measuredRequest(vu, {
      ...op, name: 'files_transfer_delete',
    }, 'POST', '/files/delete/', {
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': vu.csrfToken,
      },
      body: new URLSearchParams({
        id: String(id), csrf_token: vu.csrfToken,
      }).toString(),
      captureBody: true, requireJsonSuccess: true,
    });
    if (deleted.status !== 200 || safeJson(deleted.body)?.success !== true) {
      throw new Error('Синтетический загруженный файл не удалён: ' + id);
    }
  }
  metrics.coveredOperations.add(op.name);
  return upload;
}

async function calendarCreate(vu, op) {
  if (!vu.csrfToken) return calendarReadFallback(vu, op);
  if (vu.calendarUids.length >= 20) return calendarDelete(vu, op);

  const payload = calendarPayload(vu, ++globalSequence);
  const response = await measuredRequest(vu, op, 'POST', '/api/calendar/events/', {
    headers: jsonHeaders(vu),
    body: JSON.stringify(payload),
    captureBody: true,
  });
  if (response.status >= 200 && response.status < 300) {
    const parsed = safeJson(response.body);
    const uid = String(parsed?.event?.uid || '');
    if (uid) vu.calendarUids.push(uid);
  }
  return response;
}

async function calendarUpdate(vu, op) {
  if (!vu.csrfToken || vu.calendarUids.length === 0) return calendarReadFallback(vu, op);
  const uid = vu.calendarUids[randomInt(0, vu.calendarUids.length - 1)];
  return measuredRequest(vu, op, 'PUT', `/api/calendar/events/${encodeURIComponent(uid)}`, {
    headers: jsonHeaders(vu),
    body: JSON.stringify(calendarPayload(vu, ++globalSequence)),
  });
}

async function calendarDelete(vu, op) {
  if (!vu.csrfToken || vu.calendarUids.length === 0) return calendarReadFallback(vu, op);
  const index = randomInt(0, vu.calendarUids.length - 1);
  const uid = vu.calendarUids[index];
  const response = await measuredRequest(vu, op, 'DELETE', `/api/calendar/events/${encodeURIComponent(uid)}`, {
    headers: { Accept: 'application/json', 'X-CSRF-Token': vu.csrfToken },
    captureBody: true,
    expectedStatus: 200,
    validateBody: body => safeJson(body)?.status === 'ok',
  });
  if (response.status === 200 && safeJson(response.body)?.status === 'ok') {
    vu.calendarUids.splice(index, 1);
  }
  return response;
}

async function calendarReadFallback(vu, op) {
  const fallback = { ...op, name: `${op.name}_fallback_read`, kind: 'read' };
  const now = Date.now();
  const from = new Date(now - 86400000).toISOString();
  const to = new Date(now + 7 * 86400000).toISOString();
  return measuredRequest(vu, fallback, 'GET', `/api/calendar/events/?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`);
}

function calendarPayload(vu, sequence) {
  const start = new Date(Date.now() + randomInt(1, 30) * 86400000 + randomInt(8, 16) * 3600000);
  start.setUTCMinutes(0, 0, 0);
  const end = new Date(start.getTime() + 3600000);
  return {
    title: `Нагрузочное событие ${vu.id}-${sequence}`,
    description: 'Синтетическая запись performance-runner',
    location: '',
    all_day: false,
    timezone: 'UTC',
    starts_at: start.toISOString().slice(0, 16),
    ends_at: end.toISOString().slice(0, 16),
    recurrence: null,
    reminder_offsets: [],
  };
}

function jsonHeaders(vu) {
  return {
    'Content-Type': 'application/json',
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'X-CSRF-Token': vu.csrfToken,
  };
}

async function measuredRequest(vu, op, method, requestPath, options = {}) {
  const started = performance.now();
  try {
    const response = await request(vu, method, requestPath, { ...options, sqlOperation: op.name });
    const duration = performance.now() - started;
    const validBody = (response.bodyBytes > 0 || options.expectedStatus === 204 || method === 'HEAD')
      && (!options.requireJsonSuccess || safeJson(response.body)?.success === true)
      && (options.expectedBody === undefined || response.body === options.expectedBody)
      && (!options.validateBody || options.validateBody(response.body));
    const ok = response.status >= 200 && response.status < 300
      && (options.expectedStatus === undefined || response.status === options.expectedStatus)
      && !response.url.pathname.includes('/auth/login') && validBody;
    metrics.record(op.name, op.kind, currentPhase, duration, response.status, ok);
    return response;
  } catch (error) {
    const duration = performance.now() - started;
    metrics.record(op.name, op.kind, currentPhase, duration, 0, false, error);
    throw error;
  }
}

async function request(vu, method, requestPath, options = {}) {
  if (interruptedSignal) throw transportError('HTTP_INTERRUPTED');
  const deadline = performance.now() + settings.requestTimeoutMs;
  let url = new URL(requestPath.replace(/^\/+/, ''), target);
  let currentMethod = method;
  let body = options.body ?? null;
  const headers = { ...(options.headers || {}) };
  const follow = options.followRedirects !== false;
  const maxRedirects = 5;

  for (let redirect = 0; redirect <= maxRedirects; redirect += 1) {
    const send = () => {
      if (interruptedSignal) throw transportError('HTTP_INTERRUPTED');
      const remaining = deadline - performance.now();
      if (remaining <= 0) throw transportError('HTTP_TIMEOUT');
      return requestOnce(vu, url, currentMethod, headers, body, options.captureBody === true, remaining);
    };
    const response = sqlRouteOutput
      ? await profileHttpRequest(send, options.sqlOperation || 'login', currentMethod, url)
      : await send();
    const location = response.headers.location;
    if (!follow || !location || ![301, 302, 303, 307, 308].includes(response.status)) return response;
    if (redirect === maxRedirects) throw transportError('HTTP_REDIRECT_LIMIT');

    url = new URL(location, url);
    if (url.origin !== target.origin) {
      throw transportError('HTTP_REDIRECT_ORIGIN');
    }
    if ([301, 302, 303].includes(response.status) && currentMethod !== 'GET' && currentMethod !== 'HEAD') {
      currentMethod = 'GET';
      body = null;
      delete headers['Content-Type'];
      delete headers['Content-Length'];
    }
  }
  throw new Error('Не удалось завершить HTTP-запрос.');
}

// Идентификатор маршрута не содержит URL-параметров, UID и иных значений.
// Для неизвестного сегмента оставляем только признак параметра.
const publicRouteSegments = new Set([
  'auth','login','notes','tasks','boards','auto','api','v1','update','calendar','events',
  'files','spaces','global','create-folder','rename','delete','upload','get',
  'messenger','realtime','action','poll','notifications','unread-count','defects','report','close',
]);

function routeLabel(url) {
  const relative = url.pathname.startsWith(target.pathname)
    ? url.pathname.slice(target.pathname.length) : '';
  return '/' + relative.split('/').filter(Boolean)
    .map(segment => publicRouteSegments.has(segment) ? segment : ':parameter').join('/');
}

function sqlCommand(options, input) {
  const result = spawnSync('php', [path.join(here, 'sample-metrics.php'), ...options,
    ...(sqlSlowLog ? ['--sql-slow-log'] : [])], {
    input, encoding: 'utf8', timeout: 20000, maxBuffer: 64 * 1024 * 1024,
  });
  if (result.status !== 0 || result.error) throw new Error('Сбор SQL-профиля не завершился успешно.');
  return JSON.parse(result.stdout);
}

async function profileHttpRequest(send, operation, method, url) {
  let before;
  const entry = { operation, method, route: routeLabel(url) };
  try {
    before = sqlCommand(['--sql-snapshot', '--sql-quiescent']);
  } catch {
    sqlRouteErrors += 1;
    entry.error = 'Не получен исходный изолированный снимок';
  }
  try {
    const response = await send();
    entry.status = response.status;
    return response;
  } finally {
    if (before) {
      try {
        const after = sqlCommand(['--sql-snapshot', '--sql-quiescent']);
        entry.sql = sqlCommand(['--sql-delta'], JSON.stringify({ before, after }));
      } catch {
        sqlRouteErrors += 1;
        entry.error = 'Не получена достоверная дельта SQL';
      }
    }
    // Не препятствуем штатной очистке синтетических объектов при сбое измерения.
    sqlRoutes.push(entry);
  }
}

// Не сохраняем URL, содержимое ответа и тексты исключений в диагностику.
function transportError(code) {
  const error = new Error(code);
  error.code = code;
  return error;
}

function transportReason(error) {
  const code = error?.code;
  return ['HTTP_TIMEOUT', 'HTTP_BODY_ABORTED', 'HTTP_INTERRUPTED',
    'HTTP_REDIRECT_LIMIT', 'HTTP_REDIRECT_ORIGIN', 'ECONNRESET', 'ECONNREFUSED', 'ETIMEDOUT', 'EPIPE', 'ENOTFOUND', 'EAI_AGAIN'].includes(code)
    ? code : 'OTHER';
}

function requestOnce(vu, url, method, headers, body, captureBody, timeoutMs) {
  return new Promise((resolve, reject) => {
    const isHttps = url.protocol === 'https:';
    const client = isHttps ? https : http;
    const requestHeaders = {
      Accept: headers.Accept || 'text/html,application/json;q=0.9,*/*;q=0.8',
      'User-Agent': `Workspace-Performance-Runner/1.2 vu/${vu.id}`,
      ...headers,
    };
    const cookie = vu.cookies.header();
    if (cookie) requestHeaders.Cookie = cookie;
    if (body !== null && body !== undefined) {
      requestHeaders['Content-Length'] = Buffer.byteLength(body);
    }

    let settled = false;
    let timer;
    function finish(error, response) {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      pendingRequests.delete(req);
      if (error) reject(error);
      else resolve(response);
    }
    const req = client.request({
      protocol: url.protocol,
      hostname: url.hostname,
      port: url.port || undefined,
      path: `${url.pathname}${url.search}`,
      method,
      headers: requestHeaders,
      agent: isHttps ? agents.https : agents.http,
    }, res => {
      vu.cookies.absorb(res.headers['set-cookie']);
      const chunks = [];
      let bytes = 0;
      let bodyBytes = 0;
      res.on('data', chunk => {
        bodyBytes += chunk.length;
        if (!captureBody || bytes >= 2_000_000) return;
        bytes += chunk.length;
        if (bytes <= 2_000_000) chunks.push(chunk);
      });
      res.on('end', () => {
        finish(null, {
          status: res.statusCode || 0,
          headers: res.headers,
          bodyBytes,
          body: captureBody ? Buffer.concat(chunks).toString('utf8') : '',
          url,
        });
      });
      // Ошибка/обрыв тела не обязаны вызвать error на ClientRequest.
      res.on('aborted', () => finish(transportError('HTTP_BODY_ABORTED')));
      res.on('error', error => finish(error));
      res.on('close', () => {
        if (!res.complete) finish(transportError('HTTP_BODY_ABORTED'));
      });
    });
    pendingRequests.add(req);
    // Абсолютный срок включает очередь сокетов и медленно поступающее тело.
    timer = setTimeout(() => {
      const error = transportError('HTTP_TIMEOUT');
      finish(error);
      req.destroy(error);
    }, timeoutMs);
    req.on('error', error => finish(error));
    if (body !== null && body !== undefined) req.write(body);
    req.end();
  });
}

class CookieJar {
  constructor() {
    this.values = new Map();
  }

  absorb(setCookie) {
    if (!setCookie) return;
    const rows = Array.isArray(setCookie) ? setCookie : [setCookie];
    for (const row of rows) {
      const pair = String(row).split(';', 1)[0];
      const index = pair.indexOf('=');
      if (index <= 0) continue;
      const name = pair.slice(0, index).trim();
      const value = pair.slice(index + 1).trim();
      if (!value) this.values.delete(name);
      else this.values.set(name, value);
    }
  }

  header() {
    return [...this.values.entries()].map(([key, value]) => `${key}=${value}`).join('; ');
  }
}

class Histogram {
  constructor(maxMs = 60000) {
    this.maxMs = maxMs;
    this.counts = new Uint32Array(maxMs + 1);
    this.overflow = 0;
    this.total = 0;
    this.sum = 0;
    this.min = Infinity;
    this.max = 0;
  }

  add(value) {
    const ms = Math.max(0, Math.round(Number(value) || 0));
    this.total += 1;
    this.sum += ms;
    this.min = Math.min(this.min, ms);
    this.max = Math.max(this.max, ms);
    if (ms <= this.maxMs) this.counts[ms] += 1;
    else this.overflow += 1;
  }

  percentile(percent) {
    if (this.total === 0) return 0;
    const targetCount = Math.max(1, Math.ceil(this.total * percent));
    let seen = 0;
    for (let ms = 0; ms <= this.maxMs; ms += 1) {
      seen += this.counts[ms];
      if (seen >= targetCount) return ms;
    }
    return this.max;
  }

  summary() {
    return {
      count: this.total,
      min_ms: this.total ? this.min : 0,
      mean_ms: this.total ? Math.round((this.sum / this.total) * 100) / 100 : 0,
      p50_ms: this.percentile(0.50),
      p95_ms: this.percentile(0.95),
      p99_ms: this.percentile(0.99),
      max_ms: this.max,
      overflow_60s: this.overflow,
    };
  }
}

class Metrics {
  constructor(runSettings, targetUrl, sourceProfile, runMode) {
    this.startedAt = new Date();
    this.startedMono = performance.now();
    this.runSettings = runSettings;
    this.targetUrl = targetUrl;
    this.sourceProfile = sourceProfile;
    this.runMode = runMode;
    this.total = 0;
    this.errors = 0;
    this.statuses = {};
    this.sessionsReady = 0;
    this.sessionFailures = 0;
    this.sessionsActive = 0;
    this.sessionsActivePeak = 0;
    this.phaseActivity = new Map();
    this.login = new Histogram();
    this.loginFailures = 0;
    this.loginTransportReasons = {};
    this.byKind = new Map();
    this.byOperation = new Map();
    this.coveredOperations = new Set();
    this.byPhase = new Map();
    this.steadyByKind = new Map();
    this.transportFailures = 0;
    this.transportReasons = {};
  }

  recordSessionReady() {
    this.sessionsReady += 1;
    this.sessionsActive += 1;
    this.sessionsActivePeak = Math.max(this.sessionsActivePeak, this.sessionsActive);
    this.sampleActive(currentPhase);
  }

  recordSessionInactive() {
    this.sessionsActive = Math.max(0, this.sessionsActive - 1);
    this.sampleActive(currentPhase);
  }

  sampleActive(phase) {
    if (!['steady', 'soak', 'peak', 'recovery'].includes(phase)) return;
    const old = this.phaseActivity.get(phase);
    if (!old) {
      this.phaseActivity.set(phase, { min: this.sessionsActive, max: this.sessionsActive, samples: 1 });
      return;
    }
    old.min = Math.min(old.min, this.sessionsActive);
    old.max = Math.max(old.max, this.sessionsActive);
    old.samples += 1;
  }

  recordSessionFailure() {
    this.sessionFailures += 1;
  }

  recordLogin(duration, ok, status, error) {
    this.login.add(duration);
    if (error) {
      const reason = transportReason(error);
      this.loginTransportReasons[reason] = (this.loginTransportReasons[reason] || 0) + 1;
    }
    if (!ok) this.loginFailures += 1;
    const key = `login:${status}`;
    this.statuses[key] = (this.statuses[key] || 0) + 1;
  }

  record(name, kind, phase, duration, status, ok) {
    this.total += 1;
    if (!ok) this.errors += 1;
    this.statuses[String(status)] = (this.statuses[String(status)] || 0) + 1;
    this.bucket(this.byKind, kind).record(duration, ok, status);
    if (phase === 'steady' && (kind === 'read' || kind === 'write')) {
      this.bucket(this.steadyByKind, kind).record(duration, ok, status);
    }
    this.bucket(this.byOperation, name).record(duration, ok, status);
    if (ok) this.coveredOperations.add(name);
    this.bucket(this.byPhase, phase).record(duration, ok, status);
  }

  recordTransportFailure(error) {
    this.transportFailures += 1;
    const reason = transportReason(error);
    this.transportReasons[reason] = (this.transportReasons[reason] || 0) + 1;
  }

  bucket(map, key) {
    if (!map.has(key)) map.set(key, new MetricBucket());
    return map.get(key);
  }

  report() {
    const elapsedSeconds = Math.max(0.001, (performance.now() - this.startedMono) / 1000);
    const errorRate = this.total ? this.errors / this.total : 1;
    const read = this.byKind.get('read')?.histogram.summary() || emptySummary();
    const write = this.byKind.get('write')?.histogram.summary() || emptySummary();
    const overall = mergeBuckets([...this.byKind.values()]).histogram.summary();
    const steadyReadP95 = this.steadyByKind.get('read')?.histogram.percentile(0.95) ?? null;
    const steadyWriteP95 = this.steadyByKind.get('write')?.histogram.percentile(0.95) ?? null;
    const activity = Object.fromEntries(this.phaseActivity);
    const missingOperations = profile.operations
      .map(op => op.name).filter(name => !this.coveredOperations.has(name));
    const requiredSeconds = this.runSettings.rampSeconds + this.runSettings.steadySeconds
      + this.runSettings.soakSeconds + this.runSettings.peakSeconds
      + this.runSettings.recoverySeconds;
    const completedDuration = elapsedSeconds >= requiredSeconds * 0.98;
    const simultaneousSessions = (activity.steady?.min || 0) >= this.runSettings.nominalUsers
      && (activity.soak?.min || 0) >= this.runSettings.nominalUsers
      && (activity.peak?.max || 0) >= this.runSettings.peakUsers
      && (activity.recovery?.min || 0) >= this.runSettings.nominalUsers;
    const operationCoverage = missingOperations.length === 0
      && (this.byKind.get('write')?.total || 0) > 0
      && (this.byKind.get('realtime')?.total || 0) > 0;
    const phasesToCheck = ['steady', 'soak', 'peak', 'recovery'];
    const phaseAcceptance = Object.fromEntries(phasesToCheck.map(name => {
      const bucket = this.byPhase.get(name);
      const latency = bucket?.histogram.summary() || emptySummary();
      const errorRate = bucket?.total ? bucket.errors / bucket.total : 1;
      return [name, {
        requests: bucket?.total || 0,
        error_rate: errorRate,
        p99_ms: latency.p99_ms,
        passed: !!bucket && bucket.total > 0 && errorRate < 0.005 && latency.p99_ms <= 2500,
      }];
    }));
    const phasesPassed = Object.values(phaseAcceptance).every(item => item.passed);
    const acceptance = {
      passed: this.runMode === 'full'
        && this.sessionsReady >= this.runSettings.peakUsers
        && this.sessionFailures === 0
        && simultaneousSessions
        && completedDuration
        && operationCoverage
        && phasesPassed
        && errorRate < 0.005
        && read.p95_ms <= 700
        && write.p95_ms <= 1200
        && overall.p99_ms <= 2500
        && steadyReadP95 !== null && steadyReadP95 <= 700
        && steadyWriteP95 !== null && steadyWriteP95 <= 1200,
      evaluated_as_release_evidence: this.runMode === 'full',
      requirements: {
        nominal_sessions_ready: { expected: this.runSettings.nominalUsers, actual: this.sessionsReady },
        peak_sessions_ready: { expected: this.runSettings.peakUsers, actual: this.sessionsReady },
        simultaneous_session_coverage: { expected: true, actual: simultaneousSessions },
        complete_phase_duration: { expected: true, actual: completedDuration },
        all_operations_exercised: { expected: true, actual: operationCoverage, missing: missingOperations },
        phase_requirements: phaseAcceptance,
        no_failed_sessions: { expected: 0, actual: this.sessionFailures },
        error_rate_lt_0_5_percent: { expected: 0.005, actual: errorRate },
        read_p95_ms_le_700: { expected: 700, actual: read.p95_ms },
        write_p95_ms_le_1200: { expected: 1200, actual: write.p95_ms },
        overall_p99_ms_le_2500: { expected: 2500, actual: overall.p99_ms },
        steady_read_p95_ms_le_700: { expected: 700, actual: steadyReadP95 },
        steady_write_p95_ms_le_1200: { expected: 1200, actual: steadyWriteP95 },
      },
    };

    return {
      schema: 1,
      runner: 'Workspace Organizer performance runner',
      started_at: this.startedAt.toISOString(),
      finished_at: new Date().toISOString(),
      elapsed_seconds: Math.round(elapsedSeconds * 100) / 100,
      mode: this.runMode,
      base_url: this.targetUrl,
      profile_path: this.sourceProfile,
      settings: this.runSettings,
      sessions: {
        ready: this.sessionsReady,
        active_peak: this.sessionsActivePeak,
        phase_activity: activity,
        failed: this.sessionFailures,
        login_failures: this.loginFailures,
        login_transport_reasons: this.loginTransportReasons,
        login_latency: this.login.summary(),
      },
      requests: {
        total: this.total,
        errors: this.errors,
        error_rate: errorRate,
        rps: Math.round((this.total / elapsedSeconds) * 100) / 100,
        transport_failures: this.transportFailures,
        transport_reasons: this.transportReasons,
        statuses: this.statuses,
        latency: overall,
      },
      by_kind: mapSummary(this.byKind),
      by_operation: mapSummary(this.byOperation),
      by_phase: mapSummary(this.byPhase),
      acceptance,
      environment: {
        node: process.version,
        platform: process.platform,
        arch: process.arch,
        commit: process.env.PERF_COMMIT_SHA || '',
        environment_name: process.env.PERF_ENVIRONMENT_NAME || '',
        infrastructure: process.env.PERF_INFRASTRUCTURE || '',
      },
    };
  }
}

class MetricBucket {
  constructor() {
    this.histogram = new Histogram();
    this.total = 0;
    this.errors = 0;
    this.statuses = {};
  }

  record(duration, ok, status) {
    this.total += 1;
    if (!ok) this.errors += 1;
    this.histogram.add(duration);
    this.statuses[String(status)] = (this.statuses[String(status)] || 0) + 1;
  }
}

function mergeBuckets(buckets) {
  const merged = new MetricBucket();
  for (const bucket of buckets) {
    merged.total += bucket.total;
    merged.errors += bucket.errors;
    for (const [status, count] of Object.entries(bucket.statuses)) {
      merged.statuses[status] = (merged.statuses[status] || 0) + count;
    }
    const h = bucket.histogram;
    merged.histogram.total += h.total;
    merged.histogram.sum += h.sum;
    merged.histogram.min = Math.min(merged.histogram.min, h.min);
    merged.histogram.max = Math.max(merged.histogram.max, h.max);
    merged.histogram.overflow += h.overflow;
    for (let i = 0; i < h.counts.length; i += 1) merged.histogram.counts[i] += h.counts[i];
  }
  if (!Number.isFinite(merged.histogram.min)) merged.histogram.min = 0;
  return merged;
}

function mapSummary(map) {
  return Object.fromEntries([...map.entries()].map(([key, bucket]) => [key, {
    requests: bucket.total,
    errors: bucket.errors,
    error_rate: bucket.total ? bucket.errors / bucket.total : 0,
    statuses: bucket.statuses,
    latency: bucket.histogram.summary(),
  }]));
}

function emptySummary() {
  return { count: 0, min_ms: 0, mean_ms: 0, p50_ms: 0, p95_ms: 0, p99_ms: 0, max_ms: 0, overflow_60s: 0 };
}

function chooseOperation(operations) {
  const roll = Math.random() * operations.reduce((sum, op) => sum + op.weight, 0);
  let cursor = 0;
  for (const op of operations) {
    cursor += op.weight;
    if (roll < cursor) return op;
  }
  return operations[operations.length - 1];
}

function resolveSettings(source, selectedMode, cli) {
  if (!['full', 'smoke', 'baseline'].includes(selectedMode)) fail('PERF_MODE должен быть full, baseline или smoke.');
  if (selectedMode !== 'full') {
    const users = positiveInt(cli.users || process.env.PERF_USERS || 20, 'users');
    return {
      nominalUsers: users,
      peakUsers: users,
      maxUsers: users,
      rampSeconds: Number(cli.ramp || process.env.PERF_RAMP_SECONDS || 5),
      steadySeconds: Number(cli.steady || process.env.PERF_STEADY_SECONDS || 20),
      soakSeconds: 0,
      peakSeconds: 0,
      recoverySeconds: 0,
      thinkMinMs: selectedMode === 'baseline' ? source.think_time_ms.min : 100,
      thinkMaxMs: selectedMode === 'baseline' ? source.think_time_ms.max : 500,
      requestTimeoutMs: source.request_timeout_ms,
    };
  }
  const nominalUsers = positiveInt(cli.users || process.env.PERF_USERS || source.nominal_users, 'users');
  const peakUsers = positiveInt(process.env.PERF_PEAK_USERS || source.peak_users, 'peak_users');
  if (peakUsers < nominalUsers) fail('peak_users не может быть меньше nominal_users.');
  return {
    nominalUsers,
    peakUsers,
    maxUsers: peakUsers,
    rampSeconds: Number(process.env.PERF_RAMP_SECONDS || source.ramp_seconds),
    steadySeconds: Number(process.env.PERF_STEADY_SECONDS || source.steady_seconds),
    soakSeconds: Number(process.env.PERF_SOAK_SECONDS || source.soak_seconds),
    peakSeconds: Number(process.env.PERF_PEAK_SECONDS || source.peak_seconds),
    recoverySeconds: Number(process.env.PERF_RECOVERY_SECONDS || source.recovery_seconds),
    thinkMinMs: source.think_time_ms.min,
    thinkMaxMs: source.think_time_ms.max,
    requestTimeoutMs: source.request_timeout_ms,
  };
}

function validateProfile(source) {
  if (source?.schema !== 1) fail('Неподдерживаемая версия профиля нагрузки.');
  if (!Array.isArray(source.operations) || source.operations.length === 0) fail('Профиль не содержит операций.');
  const names = new Set();
  let weight = 0;
  for (const op of source.operations) {
    if (!op || typeof op.name !== 'string' || names.has(op.name)) fail('Имена операций должны быть уникальными строками.');
    if (!['read', 'write', 'realtime'].includes(op.kind)) fail(`Некорректный тип операции ${op.name}.`);
    if (!Number.isFinite(op.weight) || op.weight <= 0) fail(`Некорректный вес операции ${op.name}.`);
    names.add(op.name);
    weight += op.weight;
  }
  if (Math.abs(weight - 100) > 0.0001) fail(`Сумма весов операций должна быть 100, сейчас ${weight}.`);
  if (source.nominal_users < 1000) fail('Полный профиль обязан содержать не менее 1000 пользователей.');
  if (source.peak_users <= source.nominal_users) fail('Пиковая нагрузка должна быть выше штатной.');
  if (source.ramp_seconds < 300 || source.ramp_seconds > 600) fail('Разогрев полного профиля должен длиться 5–10 минут.');
  if (source.steady_seconds < 1800) fail('Устойчивый этап должен длиться не менее 30 минут.');
  if (source.soak_seconds < 7200) fail('Длительная проверка должна длиться не менее 2 часов.');
}

function loadCredentials(file) {
  const rows = fs.readFileSync(file, 'utf8').split(/\r?\n/).filter(Boolean);
  const usernames = new Set();
  return rows.map((row, index) => {
    const value = safeJson(row);
    if (!value || typeof value.username !== 'string' || typeof value.password !== 'string') {
      fail(`Некорректная строка учётных данных ${index + 1}.`);
    }
    const username = value.username.trim().toLowerCase();
    if (!username || usernames.has(username)) {
      fail(`Строка ${index + 1}: для независимых сессий нужны уникальные непустые логины.`);
    }
    usernames.add(username);
    return value;
  });
}

function loadJson(file) {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch (error) {
    fail(`Не удалось прочитать JSON ${file}: ${error.message}`);
  }
}

function safeJson(value) {
  try {
    return JSON.parse(value);
  } catch {
    return null;
  }
}

function extractCsrf(html) {
  if (!html) return '';
  const direct = html.match(/name=["']csrf_token["'][^>]*value=["']([^"']+)["']/i);
  if (direct) return direct[1];
  const reverse = html.match(/value=["']([^"']+)["'][^>]*name=["']csrf_token["']/i);
  return reverse ? reverse[1] : '';
}

function parseArgs(values) {
  const result = {};
  for (const value of values) {
    if (!value.startsWith('--')) continue;
    const [key, ...rest] = value.slice(2).split('=');
    result[key] = rest.length ? rest.join('=') : true;
  }
  return result;
}

function normalizeBaseUrl(value) {
  const raw = String(value || '').trim();
  if (!raw) return '';
  const url = new URL(raw);
  if (!['http:', 'https:'].includes(url.protocol)) fail('PERF_BASE_URL должен использовать http или https.');
  url.hash = '';
  url.search = '';
  if (!url.pathname.endsWith('/')) url.pathname += '/';
  return url.toString();
}

function positiveInt(value, name) {
  const number = Number.parseInt(String(value), 10);
  if (!Number.isInteger(number) || number < 1) fail(`${name} должен быть положительным целым числом.`);
  return number;
}

function truthy(value) {
  return ['1', 'true', 'yes', 'on'].includes(String(value || '').toLowerCase());
}

function randomInt(min, max) {
  const lo = Math.ceil(min);
  const hi = Math.floor(max);
  return Math.floor(Math.random() * (hi - lo + 1)) + lo;
}

function sleep(ms) {
  return new Promise(resolve => setTimeout(resolve, Math.max(0, ms)));
}

async function sleepSeconds(seconds) {
  const until = Date.now() + Math.max(0, seconds) * 1000;
  while (!stopping && Date.now() < until) {
    metrics.sampleActive(currentPhase);
    await sleep(Math.min(1000, until - Date.now()));
  }
}

function printSummary(report, file) {
  console.log('');
  console.log(`Отчёт: ${file}`);
  console.log(`Сессии: ${report.sessions.ready}/${report.settings.nominalUsers}; запросы: ${report.requests.total}; RPS: ${report.requests.rps}`);
  console.log(`Ошибки: ${(report.requests.error_rate * 100).toFixed(3)}%; p95 чтения: ${report.by_kind.read?.latency?.p95_ms ?? 0} мс; p95 записи: ${report.by_kind.write?.latency?.p95_ms ?? 0} мс; p99: ${report.requests.latency.p99_ms} мс`);
  console.log(`Приёмочный результат: ${report.acceptance.passed ? 'ПРОЙДЕН' : 'НЕ ПРОЙДЕН/НЕ ПРИЁМОЧНЫЙ РЕЖИМ'}`);
}

function fail(message) {
  console.error(message);
  process.exit(1);
}

function runReport(state) {
  const report = metrics.report();
  report.run_state = state;
  report.current_phase = currentPhase;
  report.interrupted_signal = interruptedSignal;
  report.interrupted_phase = interruptedPhase;
  report.generator = { memory_bytes: process.memoryUsage(), cpu_microseconds: process.cpuUsage(), pending_http: pendingRequests.size };
  report.sessions.started = virtualUsers.length;
  report.sessions.active_now = metrics.sessionsActive;
  report.sessions.pending = Math.max(0, virtualUsers.length - metrics.sessionsReady - metrics.sessionFailures);
  if (state !== 'completed') {
    report.acceptance.passed = false;
    report.acceptance.evaluated_as_release_evidence = false;
  }
  if (state === 'in_progress') {
    report.snapshot_at = report.finished_at;
    report.finished_at = null;
  }
  return report;
}

function reportExists(file) {
  try {
    fs.lstatSync(file);
    return true;
  } catch (error) {
    if (error.code === 'ENOENT') return false;
    throw error;
  }
}

function writeReport(file, report, exclusive = false) {
  fs.mkdirSync(path.dirname(file), { recursive: true, mode: 0o700 });
  const temporary = file + '.tmp-' + randomUUID();
  const fd = fs.openSync(temporary, 'wx', 0o600);
  try {
    try {
      fs.writeFileSync(fd, JSON.stringify(report, null, 2) + '\n');
    } finally {
      fs.closeSync(fd);
    }
    // Первый снимок публикуем без перезаписи чужого или незавершённого запуска.
    if (exclusive) fs.linkSync(temporary, file);
    else fs.renameSync(temporary, file);
  } finally {
    fs.rmSync(temporary, { force: true });
  }
}

function saveCheckpoint() {
  if (!metrics || checkpointError) return;
  try {
    writeReport(checkpointPath, runReport(interruptedSignal ? 'interrupted' : 'in_progress'));
  } catch {
    checkpointError = true;
    stopping = true;
    console.error('Не удалось сохранить промежуточный отчёт. Прогон прекращён.');
  }
}

function enterPhase(phase) {
  currentPhase = phase;
  metrics.sampleActive(phase);
  saveCheckpoint();
}

metrics = new Metrics(settings, baseUrl, profilePath, mode);
try {
  if (reportExists(outputPath) || (sqlRouteOutput && reportExists(sqlRouteOutput))) {
    fail('Итоговый отчёт уже существует. Укажите новый путь --output; существующие результаты сохранены.');
  }
  writeReport(checkpointPath, runReport('in_progress'), true);
  // Повторная проверка уже под эксклюзивно захваченным снимком устраняет гонку
  // с предыдущим запуском, который успел опубликовать итог и удалить свой снимок.
  if (reportExists(outputPath)) {
    fs.rmSync(checkpointPath);
    fail('Итоговый отчёт уже существует. Укажите новый путь --output; существующие результаты сохранены.');
  }
} catch {
  fail('Не удалось создать собственный контрольный снимок. Укажите новый путь --output; существующие результаты сохранены.');
}
let completed = false;
const checkpointTimer = setInterval(saveCheckpoint, 10000);
checkpointTimer.unref();
try {
  console.log(`Профиль: ${mode}; база: ${baseUrl}; пользователей: ${settings.nominalUsers}; пик: ${settings.peakUsers}`);
  enterPhase('ramp');
  await rampUsers(settings.nominalUsers, settings.rampSeconds);
  if (sqlRouteOutput) {
    await Promise.allSettled(virtualUsers.map(vu => vu.promise));
  } else {
    await waitForSessions(settings.nominalUsers, 60);
  }

  if (!stopping && !sqlRouteOutput) {
    enterPhase('steady');
    await sleepSeconds(settings.steadySeconds);
  }
  if (!stopping && settings.soakSeconds > 0) {
    enterPhase('soak');
    await sleepSeconds(settings.soakSeconds);
  }
  if (!stopping && settings.peakUsers > settings.nominalUsers && settings.peakSeconds > 0) {
    enterPhase('peak');
    const peakRamp = Math.min(60, settings.peakSeconds);
    await rampUsers(settings.peakUsers, peakRamp);
    await waitForSessions(settings.peakUsers, 60);
    await sleepSeconds(Math.max(0, settings.peakSeconds - peakRamp));

    for (let i = settings.nominalUsers; i < virtualUsers.length; i += 1) {
      virtualUsers[i].enabled = false;
    }
  }
  if (!stopping && settings.recoverySeconds > 0) {
    enterPhase('recovery');
    await sleepSeconds(settings.recoverySeconds);
  }
  completed = !stopping && !checkpointError;
} finally {
  clearInterval(checkpointTimer);
  currentPhase = 'shutdown';
  metrics.sampleActive(currentPhase);
  stopping = true;
  for (const vu of virtualUsers) vu.enabled = false;
  await Promise.allSettled(virtualUsers.map(vu => vu.promise).filter(Boolean));
  agents.http.destroy();
  agents.https.destroy();

  const report = runReport(interruptedSignal ? 'interrupted' : completed ? 'completed' : 'failed');
  try {
    // Даже если сторонний процесс создал итог во время работы, не перезаписываем его.
    writeReport(outputPath, report, true);
  } catch {
    writeReport(checkpointPath, runReport('failed'));
    fail('Не удалось опубликовать новый итоговый отчёт. Существующий файл не изменён; контрольный снимок сохранён.');
  }
  // При штатном завершении итоговый файл заменяет временный контрольный снимок.
  // При прерывании оставляем оба, а при SIGKILL остаётся последний снимок.
  if (report.run_state === 'completed') fs.rmSync(checkpointPath, { force: true });
  else writeReport(checkpointPath, report);
  printSummary(report, outputPath);

  if (sqlRouteOutput) {
    const missing = report.acceptance.requirements.all_operations_exercised.missing;
    const valid = sqlRouteErrors === 0 && report.sessions.ready === 1
      && report.requests.errors === 0 && report.requests.transport_failures === 0
      && missing.length === 0 && sqlRoutes.length > 0
      && sqlRoutes.some(entry => entry.sql?.executions > 0);
    writeReport(sqlRouteOutput, {
      schema: 1, valid, commit_sha: process.env.PERF_COMMIT_SHA || 'unknown',
      coverage: 'Последовательные HTTP-интервалы на выделенном стенде; не причинная трассировка параллельной нагрузки',
      slow_log_diagnostic: sqlSlowLog,
      errors: sqlRouteErrors, missing_operations: missing, routes: sqlRoutes,
    }, true);
    if (!valid) process.exitCode = 2;
  } else if (!report.acceptance.passed) {
    process.exitCode = 2;
  }
  if (interruptedSignal) process.exitCode = interruptedSignal === 'SIGINT' ? 130 : 143;
}

