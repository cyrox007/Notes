#!/usr/bin/env node

// Автономный тест генератора нагрузки: только локальный сервер и три учётные записи.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import http from 'node:http';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
// Условия итогового отчёта проверяются без HTTP и без ускорения настоящего нагрузочного таймера.
function testSteadyAcceptance() {
  const runner = fs.readFileSync(path.join(root, 'tools/performance/load-runner.mjs'), 'utf8');
  const profile = JSON.parse(fs.readFileSync(path.join(root, 'tools/performance/profile-1.3.json'), 'utf8'));
  const start = runner.indexOf('class Histogram');
  const end = runner.indexOf('function chooseOperation');
  assert.ok(start >= 0 && end > start, 'Не найден блок расчёта метрик runner');
  const context = {
    currentPhase: 'ramp',
    performance: { now: () => 0 },
    profile,
    process: { version: process.version, platform: process.platform, arch: process.arch, env: {} },
  };
  const Metrics = vm.runInNewContext(runner.slice(start, end) + '\nMetrics', context);
  const settings = { nominalUsers: 1000, peakUsers: 1200, rampSeconds: 600, steadySeconds: 1800,
    soakSeconds: 7200, peakSeconds: 300, recoverySeconds: 300 };
  function syntheticReport(readP95, writeP95) {
    let now = 0;
    context.performance.now = () => now;
    context.currentPhase = 'ramp';
    const metrics = new Metrics(settings, 'http://127.0.0.1/', 'profile-1.3.json', 'full');
    function recordPhase(phase, count) {
      context.currentPhase = phase;
      metrics.sampleActive(phase);
      for (const { name, kind } of profile.operations) {
        const slow = phase === 'steady' ? { read: readP95, write: writeP95 }[kind] : undefined;
        if (slow === null) continue;
        for (let i = 0; i < count; i++) metrics.record(name, kind, phase,
          i % 10 === 0 ? (slow ?? 100) : 100, 200, true);
      }
    }
    for (let i = 0; i < 1000; i++) metrics.recordSessionReady();
    recordPhase('steady', 100);
    recordPhase('soak', 400);
    context.currentPhase = 'peak';
    for (let i = 0; i < 200; i++) metrics.recordSessionReady();
    recordPhase('peak', 20);
    for (let i = 0; i < 200; i++) metrics.recordSessionInactive();
    recordPhase('recovery', 20);
    now = 10200000;
    return metrics.report();
  }
  for (const [readP95, writeP95, expected] of [
    [900, 1500, false], [701, 1200, false], [700, 1201, false],
    [700, 1200, true], [700, null, false],
  ]) {
    const report = syntheticReport(readP95, writeP95);
    assert.equal(report.by_kind.read.latency.p95_ms, 100);
    assert.equal(report.by_kind.write.latency.p95_ms, 100);
    assert.equal(report.acceptance.requirements.phase_requirements.steady.passed, true);
    assert.equal(report.acceptance.passed, expected, 'Порог p95 устойчивой фазы нельзя скрыть общим p95');
    assert.equal(report.acceptance.requirements.steady_read_p95_ms_le_700.actual, readP95);
    assert.equal(report.acceptance.requirements.steady_write_p95_ms_le_1200.actual, writeP95);
  }
  console.log('p95 устойчивой фазы: 5/5 синтетических сценариев.');
}
testSteadyAcceptance();

const temporary = fs.mkdtempSync(path.join(os.tmpdir(), 'notes-capacity-'));
const credentialsFile = path.join(temporary, 'credentials.ndjson');
const reportFile = path.join(temporary, 'report.json');
const users = Array.from({ length: 3 }, (_, i) => ({
  username: 'perf_12_' + (i + 1),
  password: 'synthetic-password',
}));
fs.writeFileSync(credentialsFile, users.map(item => JSON.stringify(item)).join('\n') + '\n', { mode: 0o600 });

const sessions = new Map();
const authenticated = new Set();
const errors = [];
let loginCount = 0;
let authorizedCalls = 0;
let taskMutations = 0;
let folderCreates = 0;
let folderRenames = 0;
let folderDeletes = 0;
let folderSequence = 0;
let transferSequence = 100000;
let transferUploads = 0;
let transferDownloads = 0;
let transferDeletes = 0;
const messengerWriters = new Set();
const openedBoards = new Set();
const openedWorkspaces = new Set();
let emptyWorkspaceLinks = false;
const openedAutoReports = new Set();
const defects = new Map();
let emptyBoardList = false;
let transportFault = null;

const server = http.createServer(async (req, res) => {
  const cookie = req.headers.cookie || '';
  const sessionId = /(?:^|;\s*)sid=([^;]+)/.exec(cookie)?.[1] || '';
  const requestedPath = new URL(req.url || '/', 'http://127.0.0.1').pathname;
  if (!requestedPath.startsWith('/workspace/')) {
    errors.push('Запрос вышел за базовый путь приложения');
    res.writeHead(404).end();
    return;
  }
  const pathname = requestedPath.slice('/workspace'.length);

  if (pathname === '/auth/login/' || pathname === '/auth/login') {
    if (req.method === 'GET') {
      const id = 'synthetic-' + String(sessions.size + 1);
      const csrf = 'token-' + id;
      sessions.set(id, { csrf, authorized: false });
      res.writeHead(200, {
        'Content-Type': 'text/html',
        'Set-Cookie': 'sid=' + id + '; HttpOnly; SameSite=Lax',
      });
      res.end('<form><input name="csrf_token" value="' + csrf + '"></form>');
      return;
    }
    const data = new URLSearchParams(await readBody(req));
    const state = sessions.get(sessionId);
    if (!state || data.get('csrf_token') !== state.csrf || !users.some(
      user => user.username === data.get('login') && user.password === data.get('password')
    )) {
      errors.push('Вход без проверенного CSRF или неправильной учётной записи');
      res.writeHead(403).end();
      return;
    }
    state.authorized = true;
    state.username = data.get('login');
    authenticated.add(sessionId);
    loginCount++;
    res.writeHead(302, { Location: '/workspace/' }).end();
    return;
  }

  const state = sessions.get(sessionId);
  if (!state?.authorized) {
    errors.push('Рабочий запрос без собственной авторизованной сессии');
    res.writeHead(302, { Location: '/workspace/auth/login/' }).end();
    return;
  }
  authorizedCalls++;
  if (pathname === '/notes/' && transportFault) {
    if (transportFault === 'empty') {
      res.writeHead(200).end();
      return;
    }
    res.writeHead(200, { 'Content-Length': 100, 'Content-Type': 'text/plain' });
    res.write('abc');
    if (transportFault === 'abort') {
      setTimeout(() => res.destroy(), 30);
    } else {
      // Каждый кусок приходит раньше тайм-аута простаивания: абсолютный срок
      // всё равно должен прервать запрос, не оставив зависший сокет.
      const drip = setInterval(() => res.write('a'), 25);
      res.on('close', () => clearInterval(drip));
    }
    return;
  }
  if (req.method === 'GET' && pathname.startsWith('/api/workspaces/')) {
    const uid = createHash('sha256').update('performance:workspace:' + state.username).digest('hex').slice(0, 32);
    let response;
    if (pathname === '/api/workspaces/' + uid) {
      response = { uid, name: 'perf-workspace-' + state.username, version: 2, role: 'owner', state: 'active' };
    } else if (pathname === '/api/workspaces/' + uid + '/links') {
      assert.equal(new URL(req.url, 'http://127.0.0.1').searchParams.get('page'), '1');
      openedWorkspaces.add(state.username);
      response = { page: 1, can_change: true, version: 2,
        items: emptyWorkspaceLinks ? [] : [{ type: 'note', uid: '3'.repeat(32), title: 'Performance заметка 001' }] };
    } else {
      errors.push('Пространство выбрано не из текущей синтетической учётной записи');
      res.writeHead(404).end();
      return;
    }
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(response));
    return;
  }
  if (req.method === 'GET' && pathname.startsWith('/api/auto/')) {
    const uid = Number(sessionId.split('-').at(-1)).toString(16).padStart(32, '0');
    let response;
    if (pathname === '/api/auto/') {
      response = { items: [{ uid, title: 'perf-auto-report' }] };
    } else if (pathname === `/api/auto/${uid}/report`) {
      const filters = new URL(req.url, 'http://127.0.0.1').searchParams;
      assert.equal(filters.get('from'), '2026-10-01');
      assert.equal(filters.get('to'), '2026-10-31');
      openedAutoReports.add(sessionId);
      response = { from: '2026-10-01', to: '2026-10-31', odometer: { distance_m: 300000 },
        fuels: ['gasoline','lpg'].map(fuel_type => ({ fuel_type, fuel_unit: 'l', refuels: 4 })) };
    } else {
      errors.push('Отчёт выбран вне списка Авто текущей сессии');
      res.writeHead(404).end();
      return;
    }
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(response));
    return;
  }
  if (req.method === 'GET' && pathname.startsWith('/api/boards/')) {
    const board = { uid: Number(sessionId.split('-').at(-1)).toString(16).padStart(32, '0'),
      title: 'perf-board-own', state: 'active' };
    const json = payload => {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify(payload));
    };
    if (pathname === '/api/boards/') {
      const filters = new URL(req.url, 'http://127.0.0.1').searchParams;
      assert.equal(filters.get('q'), 'perf-board-');
      assert.equal(filters.get('page'), '1');
      return json({ page: 1, items: emptyBoardList ? [] : [board] });
    }
    if (pathname === '/api/boards/' + board.uid) {
      openedBoards.add(sessionId);
      return json({ ...board, objects: [{ type: 'text' }] });
    }
    errors.push('Доска не выбрана из списка собственной сессии');
    res.writeHead(404).end();
    return;
  }
  if (req.method !== 'GET' && req.headers['x-csrf-token'] !== state.csrf) {
    errors.push('Изменяющая команда без CSRF');
    res.writeHead(403).end();
    return;
  }
  if (req.method === 'POST' && pathname === '/api/defects/') {
    const data = JSON.parse(await readBody(req));
    if (data.object_id !== 17 || data.service_ids?.join(',') !== '23,31'
        || !data.description?.startsWith('perf-defect-') || !data.command_id) {
      errors.push('Неверные испытательные данные дефекта');
      res.writeHead(422).end();
      return;
    }
    const id = defects.size + 1;
    defects.set(id, { sessionId, marker: data.description, commandId: data.command_id, version: 1 });
    res.writeHead(201, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ status: 'ok', defect: { id, replayed: false } }));
    return;
  }
  const closeDefect = /^\/api\/defects\/(\d+)\/close$/.exec(pathname);
  if (req.method === 'POST' && closeDefect) {
    const data = JSON.parse(await readBody(req));
    const id = Number(closeDefect[1]);
    const defect = defects.get(id);
    if (defect?.sessionId !== sessionId || data.version !== defect.version
        || data.completed_work !== defect.marker || data.command_id === defect.commandId) {
      errors.push('Закрытие дефекта не использовало собственный ID и версию');
      res.writeHead(409).end();
      return;
    }
    defect.version++;
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ status: 'ok', defect: { id, version: defect.version, replayed: false } }));
    return;
  }
  if (req.method === 'POST' && pathname === '/messenger/realtime/action') {
    const form = new URLSearchParams(await readBody(req));
    const data = JSON.parse(form.get('data'));
    const dialog = { uid: 'saved-' + sessionId };
    let event;
    if (form.get('action') === 'ForwardSocket:saved') {
      event = { action: 'saved_dialog', dialog };
    } else if (form.get('action') === 'MessangerSocket:message_send'
        && data.dialog_uid === dialog.uid && /^perf-message-\d+-\d+$/.test(data.message)) {
      messengerWriters.add(sessionId);
      event = { action: 'send_message', dialog_uid: dialog.uid, message: { uid: data.message } };
    } else {
      errors.push('Команда Messenger не привязана к собственному диалогу');
      res.writeHead(400).end();
      return;
    }
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ status: 'ok', events: [event] }));
    return;
  }
  if (req.method === 'GET' && pathname === '/api/v1/tasks') {
    state.taskVersion ??= 1;
    state.taskStatus ??= 'pending';
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ items: [{
      uid: 'a'.repeat(32), version: state.taskVersion,
      status: state.taskStatus, archived_at: null,
    }] }));
    return;
  }
  if (req.method === 'POST' && /^\/tasks\/[a-f0-9]{32}\/update$/.test(pathname)) {
    const body = new URLSearchParams(await readBody(req));
    const version = Number(body.get('expected_version'));
    const status = body.get('status');
    if (!/^perf-task-[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(body.get('command_id') || '')
        || !['in_progress', 'review'].includes(status)) {
      errors.push('Неверная изменяющая команда Tasks');
      res.writeHead(422).end();
      return;
    }
    if (version !== state.taskVersion) {
      errors.push('Потеряна версионность изменяющей команды Tasks');
      res.writeHead(409).end();
      return;
    }
    state.taskVersion += 1;
    state.taskStatus = status;
    taskMutations += 1;
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ success: true, version: state.taskVersion }));
    return;
  }
  if (req.method === 'POST' && pathname === '/files/upload/') {
    const contentType = String(req.headers['content-type'] || '');
    const body = await readBody(req);
    const header = 'Content-Type: text/plain\r\n\r\n';
    const start = body.indexOf(header);
    const end = body.indexOf('\r\n--', start + header.length);
    if (!contentType.startsWith('multipart/form-data; boundary=----notes-perf-')
        || start < 0 || end < 0 || !body.includes('name="file"; filename="perf-')) {
      errors.push('Некорректная загрузка настоящего файла');
      res.writeHead(422).end(JSON.stringify({ success: false }));
      return;
    }
    const contents = body.slice(start + header.length, end);
    if (!contents.startsWith('notes-perf-content-')) {
      errors.push('Подмена синтетического содержимого');
      res.writeHead(422).end(JSON.stringify({ success: false }));
      return;
    }
    state.uploadedFiles ??= new Map();
    const id = ++transferSequence;
    state.uploadedFiles.set(id, contents);
    transferUploads += 1;
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ success: true, file: { id, size: Buffer.byteLength(contents) } }));
    return;
  }
  if (req.method === 'GET' && /^\/files\/get\/[0-9]+\/$/.test(pathname)) {
    const id = Number(pathname.split('/')[3]);
    const contents = state.uploadedFiles?.get(id);
    if (contents === undefined) {
      errors.push('Скачивание чужого или неизвестного файла');
      res.writeHead(404).end();
      return;
    }
    transferDownloads += 1;
    res.writeHead(200, { 'Content-Type': 'text/plain', 'Content-Length': Buffer.byteLength(contents) });
    res.end(contents);
    return;
  }
  if (req.method === 'POST' && ['/files/create-folder/', '/files/rename/', '/files/delete/'].includes(pathname)) {
    const form = new URLSearchParams(await readBody(req));
    state.folders ??= new Map();
    let payload = null;
    if (pathname === '/files/create-folder/') {
      const name = form.get('name') || '';
      if (!/^perf-folder-[0-9]+-[0-9]+$/.test(name)) errors.push('Некорректное имя временной папки');
      const id = ++folderSequence;
      state.folders.set(id, name);
      folderCreates += 1;
      payload = { success: true, folder: { id, name } };
    } else {
      const id = Number(form.get('id'));
      if (pathname === '/files/delete/' && state.uploadedFiles?.has(id)) {
        state.uploadedFiles.delete(id);
        transferDeletes += 1;
        payload = { success: true };
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify(payload));
        return;
      }
      if (!state.folders.has(id)) {
        errors.push('Изменение не принадлежащей сеансу папки');
        res.writeHead(404, { 'Content-Type': 'application/json' }).end(JSON.stringify({ success: false }));
        return;
      }
      if (pathname === '/files/rename/') {
        const name = form.get('name') || '';
        if (!name.endsWith('-renamed')) errors.push('Неверное переименование папки');
        state.folders.set(id, name);
        folderRenames += 1;
      } else {
        state.folders.delete(id);
        folderDeletes += 1;
      }
      payload = { success: true };
    }
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(payload));
    return;
  }
  if (pathname === '/') {
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end('<input name="csrf_token" value="' + state.csrf + '">');
    return;
  }
  if (req.method === 'DELETE' && pathname.startsWith('/api/calendar/events/')) {
    if (req.headers['content-type'] || (await readBody(req)).length > 0) {
      errors.push('Удаление события Calendar отправило JSON-заголовок или тело');
      res.writeHead(400).end();
      return;
    }
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ status: 'ok' }));
    return;
  }
  if (req.method === 'POST' && pathname === '/api/calendar/events/') {
    res.writeHead(201, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ event: { uid: 'event-' + Date.now() } }));
    return;
  }
  res.writeHead(200, { 'Content-Type': 'application/json' });
  res.end(JSON.stringify({ status: 'ok', items: [], report: { total: 0 } }));
});

function readBody(req) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    req.on('data', chunk => chunks.push(chunk));
    req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
    req.on('error', reject);
  });
}

function run(options, overrides = {}, interruption = null) {
  return new Promise((resolve, reject) => {
    const child = spawn(process.execPath, ['tools/performance/load-runner.mjs', ...options], {
      cwd: root,
      env: { ...process.env, ...overrides },
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    let transcript = '';
    child.stdout.on('data', chunk => { transcript += chunk.toString(); });
    child.stderr.on('data', chunk => { transcript += chunk.toString(); });
    const watchdog = setTimeout(() => child.kill('SIGKILL'), 20000);
    let signalSent = false;
    const observe = interruption && setInterval(() => {
      if (signalSent || !fs.existsSync(interruption.checkpoint)) return;
      const snapshot = JSON.parse(fs.readFileSync(interruption.checkpoint, 'utf8'));
      if (snapshot.run_state !== 'in_progress' || snapshot.sessions.ready !== 3) return;
      signalSent = true;
      Promise.resolve().then(() => interruption.beforeSignal?.(snapshot)).then(
        () => child.kill(interruption.signal),
        error => { child.kill('SIGKILL'); reject(error); }
      );
    }, 50);
    child.on('error', error => {
      clearTimeout(watchdog);
      if (observe) clearInterval(observe);
      reject(error);
    });
    child.on('close', (code, signal) => {
      clearTimeout(watchdog);
      if (observe) clearInterval(observe);
      resolve({ code, signal, signalSent, transcript });
    });
  });
}

try {
  await new Promise((resolve, reject) => server.listen(0, '127.0.0.1', error => {
    if (error) reject(error);
    else resolve();
  }));
  const target = 'http://127.0.0.1:' + server.address().port + '/workspace';
  const options = [
    '--mode=smoke',
    '--profile=tools/performance/profile-1.2.json',
    '--base-url=' + target,
    '--credentials=' + credentialsFile,
    '--output=' + reportFile,
    '--users=3',
    '--ramp=1',
    '--steady=5',
  ];
  const smoke = await run(options, { PERF_MODE: 'smoke' });
  assert.equal(smoke.code, 2, 'Пробный тест не должен выдать релизную приёмку: ' + smoke.transcript);
  const report = JSON.parse(fs.readFileSync(reportFile, 'utf8'));
  assert.equal(report.sessions.ready, 3);
  assert.equal(fs.existsSync(reportFile + '.partial.json'), false, 'Штатный итог заменяет контрольный снимок');
  assert.equal(report.sessions.failed, 0);
  assert.equal(report.sessions.active_peak, 3);
  assert.equal(report.acceptance.passed, false);
  assert.equal(report.sessions.phase_activity.steady.min, 3);
  assert.equal(report.acceptance.requirements.phase_requirements.soak.passed, false);
  assert.equal(report.acceptance.requirements.phase_requirements.peak.passed, false);
  assert.ok(report.requests.total > 0);
  assert.equal(report.requests.errors, 0, 'Ошибки маршрутов: ' + smoke.transcript);
  assert.equal(authenticated.size, 3);
  assert.equal(loginCount, 3);
  assert.ok(authorizedCalls >= 3);
  assert.deepEqual(errors, []);

  // Принудительно выбираем 100% изменяющих запросов, чтобы случайное
  // распределение пробного профиля не скрывало неработающую запись Tasks.
  const writeProfilePath = path.join(temporary, 'write-profile.json');
  const writeReportPath = path.join(temporary, 'write-report.json');
  const writeProfile = JSON.parse(fs.readFileSync(
    path.join(root, 'tools/performance/profile-1.2.json'), 'utf8'
  ));
  writeProfile.operations = [{ name: 'tasks_status_change', kind: 'write', weight: 100 }];
  fs.writeFileSync(writeProfilePath, JSON.stringify(writeProfile));
  const writeRun = await run([
    '--mode=smoke',
    '--profile=' + writeProfilePath,
    '--base-url=' + target,
    '--credentials=' + credentialsFile,
    '--output=' + writeReportPath,
    '--users=3', '--ramp=1', '--steady=3',
  ], { PERF_MODE: 'smoke' });
  assert.equal(writeRun.code, 2, 'Пробная изменяющая нагрузка завершилась неправильно: ' + writeRun.transcript);
  const writeReport = JSON.parse(fs.readFileSync(writeReportPath, 'utf8'));
  assert.ok(taskMutations >= 3, 'Не выполнены реальные изменяющие запросы Tasks');
  assert.equal(writeReport.requests.errors, 0, 'Ошибки записи Tasks: ' + writeRun.transcript);
  assert.equal(writeReport.acceptance.passed, false);
  assert.deepEqual(errors, []);

  // Отдельный испытательный профиль гарантированно выполняет запись Files.
  const filesProfilePath = path.join(temporary, 'files-profile.json');
  const filesReportPath = path.join(temporary, 'files-report.json');
  const filesProfile = JSON.parse(fs.readFileSync(
    path.join(root, 'tools/performance/profile-1.2.json'), 'utf8'
  ));
  filesProfile.operations = [{ name: 'files_folder_cycle', kind: 'write', weight: 100 }];
  fs.writeFileSync(filesProfilePath, JSON.stringify(filesProfile));
  const filesRun = await run([
    '--mode=smoke',
    '--profile=' + filesProfilePath,
    '--base-url=' + target,
    '--credentials=' + credentialsFile,
    '--output=' + filesReportPath,
    '--users=3', '--ramp=1', '--steady=3',
  ], { PERF_MODE: 'smoke' });
  assert.equal(filesRun.code, 2, 'Файловый цикл не прошёл пробный прогон: ' + filesRun.transcript);
  const filesReport = JSON.parse(fs.readFileSync(filesReportPath, 'utf8'));
  assert.ok(folderCreates >= 3, 'Реальное создание папок не проверено');
  assert.equal(folderCreates, folderRenames, 'Не все созданные папки переименованы');
  assert.equal(folderCreates, folderDeletes, 'Не все тестовые папки удалены');
  assert.ok([...sessions.values()].every(item => (item.folders?.size || 0) === 0),
    'После испытания остались синтетические папки');
  assert.equal(filesReport.requests.errors, 0, 'Ошибки файловой записи: ' + filesRun.transcript);
  assert.deepEqual(filesReport.acceptance.requirements.all_operations_exercised.missing, []);
  assert.equal(filesReport.acceptance.passed, false);
  assert.deepEqual(errors, []);

  // Отдельный профиль не допускает случайной подмены передачи файла чтением.
  const transferProfilePath = path.join(temporary, 'transfer-profile.json');
  const transferReportPath = path.join(temporary, 'transfer-report.json');
  const transferProfile = JSON.parse(fs.readFileSync(
    path.join(root, 'tools/performance/profile-1.2.json'), 'utf8'
  ));
  transferProfile.operations = [{ name: 'files_transfer_cycle', kind: 'write', weight: 100 }];
  fs.writeFileSync(transferProfilePath, JSON.stringify(transferProfile));
  const transferRun = await run([
    '--mode=smoke',
    '--profile=' + transferProfilePath,
    '--base-url=' + target,
    '--credentials=' + credentialsFile,
    '--output=' + transferReportPath,
    '--users=3', '--ramp=1', '--steady=3',
  ], { PERF_MODE: 'smoke' });
  assert.equal(transferRun.code, 2,
    'Пробная передача синтетического файла завершилась неправильно: ' + transferRun.transcript);
  const transferReport = JSON.parse(fs.readFileSync(transferReportPath, 'utf8'));
  assert.ok(transferUploads >= 3, 'Отсутствуют реальные HTTP-загрузки');
  assert.equal(transferUploads, transferDownloads, 'Не все файлы скачаны для проверки');
  assert.equal(transferUploads, transferDeletes, 'После передачи остались загруженные файлы');
  assert.ok([...sessions.values()].every(item => (item.uploadedFiles?.size || 0) === 0),
    'После испытания остались содержимое или метаданные файлов');
  assert.equal(transferReport.requests.errors, 0,
    'Ошибка передачи: ' + transferRun.transcript);
  assert.deepEqual(transferReport.acceptance.requirements.all_operations_exercised.missing, []);
  assert.equal(transferReport.acceptance.passed, false);
  assert.deepEqual(errors, []);

  const messengerProfilePath = path.join(temporary, 'messenger-profile.json');
  const messengerReportPath = path.join(temporary, 'messenger-report.json');
  const messengerProfile = JSON.parse(fs.readFileSync(
    path.join(root, 'tools/performance/profile-1.3.json'), 'utf8'
  ));
  assert.ok(messengerProfile.operations.some(op => op.name === 'messenger_saved_send' && op.kind === 'write'));
  messengerProfile.operations = [{ name: 'messenger_saved_send', kind: 'write', weight: 100 }];
  fs.writeFileSync(messengerProfilePath, JSON.stringify(messengerProfile));
  const messengerRun = await run([
    '--mode=smoke',
    '--profile=' + messengerProfilePath,
    '--base-url=' + target,
    '--credentials=' + credentialsFile,
    '--output=' + messengerReportPath,
    '--users=3', '--ramp=1', '--steady=3',
  ], { PERF_MODE: 'smoke' });
  assert.equal(messengerRun.code, 2, messengerRun.transcript);
  const messengerReport = JSON.parse(fs.readFileSync(messengerReportPath, 'utf8'));
  assert.equal(messengerWriters.size, 3, 'Messenger не подтвердил запись тремя независимыми сессиями');
  assert.equal(messengerReport.requests.errors, 0, messengerRun.transcript);
  assert.deepEqual(errors, []);

  const boardsProfilePath = path.join(temporary, 'boards-profile.json');
  const boardsReportPath = path.join(temporary, 'boards-report.json');
  const boardsProfile = JSON.parse(fs.readFileSync(
    path.join(root, 'tools/performance/profile-1.3.json'), 'utf8'
  ));
  assert.equal(boardsProfile.operations.reduce((total, op) => total + op.weight, 0), 100);
  const boardsOperation = boardsProfile.operations.find(op => op.name === 'visual_boards_open');
  assert.equal(boardsOperation?.kind, 'read');
  boardsProfile.operations = [{ ...boardsOperation, weight: 100 }];
  fs.writeFileSync(boardsProfilePath, JSON.stringify(boardsProfile));
  const boardsArgs = ['--mode=smoke', '--profile=' + boardsProfilePath, '--base-url=' + target,
    '--credentials=' + credentialsFile, '--output=' + boardsReportPath,
    '--users=3', '--ramp=1', '--steady=3'];
  const boardsRun = await run(boardsArgs, { PERF_MODE: 'smoke' });
  assert.equal(boardsRun.code, 2, boardsRun.transcript);
  assert.equal(openedBoards.size, 3);
  assert.equal(JSON.parse(fs.readFileSync(boardsReportPath, 'utf8')).requests.errors, 0);
  emptyBoardList = true;
  const emptyBoardsRun = await run(boardsArgs, { PERF_MODE: 'smoke' });
  assert.equal(emptyBoardsRun.code, 2, emptyBoardsRun.transcript);
  const emptyReport = JSON.parse(fs.readFileSync(boardsReportPath, 'utf8'));
  assert.ok(emptyReport.requests.errors >= 3, emptyBoardsRun.transcript);
  assert.equal(openedBoards.size, 3);
  assert.deepEqual(errors, []);

  const workspaceProfilePath = path.join(temporary, 'workspace-profile.json');
  const workspaceReportPath = path.join(temporary, 'workspace-report.json');
  const workspaceProfile = JSON.parse(fs.readFileSync(path.join(root, 'tools/performance/profile-1.3.json'), 'utf8'));
  const workspaceOperation = workspaceProfile.operations.find(op => op.name === 'workspaces_open');
  assert.equal(workspaceOperation?.kind, 'read');
  workspaceProfile.operations = [{ ...workspaceOperation, weight: 100 }];
  fs.writeFileSync(workspaceProfilePath, JSON.stringify(workspaceProfile));
  const workspaceArgs = ['--mode=smoke', '--profile=' + workspaceProfilePath, '--base-url=' + target,
    '--credentials=' + credentialsFile, '--output=' + workspaceReportPath, '--users=3', '--ramp=1', '--steady=3'];
  const workspaceRun = await run(workspaceArgs, { PERF_MODE: 'smoke' });
  assert.equal(workspaceRun.code, 2, workspaceRun.transcript);
  assert.equal(openedWorkspaces.size, 3);
  assert.equal(JSON.parse(fs.readFileSync(workspaceReportPath, 'utf8')).requests.errors, 0);
  emptyWorkspaceLinks = true;
  const emptyWorkspaceRun = await run(workspaceArgs, { PERF_MODE: 'smoke' });
  assert.equal(emptyWorkspaceRun.code, 2, emptyWorkspaceRun.transcript);
  const noLinks = JSON.parse(fs.readFileSync(workspaceReportPath, 'utf8'));
  assert.ok(noLinks.requests.errors >= 3);
  assert.ok(noLinks.acceptance.requirements.all_operations_exercised.missing.includes('workspaces_open'));
  assert.deepEqual(errors, []);

  const autoProfilePath = path.join(temporary, 'auto-profile.json');
  const autoReportPath = path.join(temporary, 'auto-report.json');
  const autoProfile = JSON.parse(fs.readFileSync(path.join(root, 'tools/performance/profile-1.3.json'), 'utf8'));
  const autoOperation = autoProfile.operations.find(op => op.name === 'auto_report_open');
  assert.equal(autoOperation?.kind, 'read');
  autoProfile.operations = [{ ...autoOperation, weight: 100 }];
  fs.writeFileSync(autoProfilePath, JSON.stringify(autoProfile));
  const autoRun = await run(['--mode=smoke', '--profile=' + autoProfilePath, '--base-url=' + target,
    '--credentials=' + credentialsFile, '--output=' + autoReportPath, '--users=3', '--ramp=1', '--steady=3'],
    { PERF_MODE: 'smoke' });
  assert.equal(autoRun.code, 2, autoRun.transcript);
  assert.equal(openedAutoReports.size, 3);
  assert.equal(JSON.parse(fs.readFileSync(autoReportPath, 'utf8')).requests.errors, 0);
  assert.deepEqual(errors, []);

  const defectsProfilePath = path.join(temporary, 'defects-profile.json');
  const defectsReportPath = path.join(temporary, 'defects-report.json');
  const defectsFixturePath = path.join(temporary, 'defects-fixture.json');
  const defectsProfile = JSON.parse(fs.readFileSync(path.join(root, 'tools/performance/profile-1.3.json'), 'utf8'));
  assert.ok(defectsProfile.operations.some(op => op.name === 'defects_create_close' && op.kind === 'write'));
  defectsProfile.operations = [{ name: 'defects_create_close', kind: 'write', weight: 100 }];
  fs.writeFileSync(defectsProfilePath, JSON.stringify(defectsProfile));
  fs.writeFileSync(defectsFixturePath, JSON.stringify({ object_id: 17, service_ids: [23, 31] }));
  const defectsRun = await run([
    '--mode=smoke',
    '--profile=' + defectsProfilePath,
    '--base-url=' + target,
    '--credentials=' + credentialsFile,
    '--defects-fixture=' + defectsFixturePath,
    '--output=' + defectsReportPath,
    '--users=3', '--ramp=1', '--steady=3',
  ], { PERF_MODE: 'smoke' });
  assert.equal(defectsRun.code, 2, defectsRun.transcript);
  const defectsReport = JSON.parse(fs.readFileSync(defectsReportPath, 'utf8'));
  assert.equal(defectsReport.requests.errors, 0, defectsRun.transcript);
  assert.equal(new Set([...defects.values()].map(defect => defect.sessionId)).size, 3);
  assert.ok([...defects.values()].every(defect => defect.version === 2));
  assert.deepEqual(errors, []);

  // Реальный незавершённый HTTP-ответ ранее оставлял Promise ожидать бесконечно.
  const faultProfilePath = path.join(temporary, 'transport-profile.json');
  const faultProfile = JSON.parse(fs.readFileSync(path.join(root, 'tools/performance/profile-1.3.json'), 'utf8'));
  faultProfile.operations = [{ name: 'notes_list', kind: 'read', weight: 100 }];
  faultProfile.request_timeout_ms = 250;
  fs.writeFileSync(faultProfilePath, JSON.stringify(faultProfile));
  for (const [fault, reason] of [['abort', 'HTTP_BODY_ABORTED'], ['drip', 'HTTP_TIMEOUT'], ['empty', null]]) {
    transportFault = fault;
    const faultReportPath = path.join(temporary, fault + '.json');
    const failure = await run([
      '--mode=smoke', '--profile=' + faultProfilePath, '--base-url=' + target,
      '--credentials=' + credentialsFile, '--output=' + faultReportPath,
      '--users=3', '--ramp=1', '--steady=2',
    ], { PERF_MODE: 'smoke' });
    assert.equal(failure.code, 2, 'Контролируемый отказ без зависания: ' + failure.transcript);
    const faultReport = JSON.parse(fs.readFileSync(faultReportPath, 'utf8'));
    assert.equal(faultReport.sessions.ready, 3);
    if (reason) {
      assert.ok(faultReport.requests.transport_reasons[reason] > 0, JSON.stringify(faultReport.requests));
    } else {
      assert.equal(faultReport.requests.transport_failures, 0, 'Пустое тело HTTP200 не является транспортным сбоем');
    }
    assert.equal(faultReport.requests.errors, faultReport.requests.total);
    assert.equal(faultReport.acceptance.passed, false);
  }
  transportFault = null;

  // Контрольный отчёт до сигнала должен содержать три реальные независимые сессии.
  // SIGINT/SIGTERM оставляют итоговый отчёт, SIGKILL — последний атомарный снимок.
  for (const [signal, code] of [['SIGINT', 130], ['SIGTERM', 143], ['SIGKILL', null]]) {
    const interruptedFile = path.join(temporary, 'interrupted-' + signal + '.json');
    const checkpoint = interruptedFile + '.partial.json';
    const interruptedOptions = [
      '--mode=smoke', '--profile=' + faultProfilePath, '--base-url=' + target,
      '--credentials=' + credentialsFile, '--output=' + interruptedFile,
      '--users=3', '--ramp=1', '--steady=60',
    ];
    const beforeSignal = signal === 'SIGTERM' ? async snapshot => {
      // Второй живой процесс с тем же output не может захватить снимок первого.
      const concurrent = await run(interruptedOptions, { PERF_MODE: 'smoke' });
      assert.equal(concurrent.code, 1, concurrent.transcript);
      assert.match(concurrent.transcript, /существующие результаты сохранены/);
      const remaining = JSON.parse(fs.readFileSync(checkpoint, 'utf8'));
      assert.equal(remaining.started_at, snapshot.started_at);
      assert.equal(remaining.sessions.ready, 3);
      assert.equal(fs.existsSync(interruptedFile), false);
    } : undefined;
    const stopped = await run(interruptedOptions, { PERF_MODE: 'smoke' }, { signal, checkpoint, beforeSignal });
    assert.equal(stopped.signalSent, true, 'Сигнал подан после готовности трёх сессий');
    assert.equal(stopped.code, code, stopped.transcript);
    const partial = JSON.parse(fs.readFileSync(checkpoint, 'utf8'));
    assert.equal(partial.sessions.ready, 3);
    assert.equal(partial.sessions.started, 3);
    assert.equal(partial.acceptance.passed, false);
    assert.equal(partial.acceptance.evaluated_as_release_evidence, false);
    if (signal === 'SIGKILL') {
      assert.equal(stopped.signal, signal);
      assert.equal(partial.run_state, 'in_progress');
      assert.equal(fs.existsSync(interruptedFile), false);
    } else {
      const final = JSON.parse(fs.readFileSync(interruptedFile, 'utf8'));
      assert.equal(final.run_state, 'interrupted');
      assert.equal(final.interrupted_signal, signal);
      assert.equal(final.sessions.active_now, 0);
      assert.equal(final.acceptance.passed, false);
      assert.deepEqual(final, partial);
    }
    assert.equal(JSON.stringify(partial).includes(users[0].password), false);
  }
  console.log('Обрыв ответа, абсолютный тайм-аут, пустой HTTP200, SIGINT/SIGTERM и контрольный снимок SIGKILL проверены.');

  // Чужой контрольный снимок не заменяется и не удаляется другим запуском.
  const occupiedOutput = path.join(temporary, 'occupied.json');
  const occupiedCheckpoint = occupiedOutput + '.partial.json';
  const foreignSnapshot = '{"run_state":"interrupted","owner":"other-run"}';
  fs.writeFileSync(occupiedCheckpoint, foreignSnapshot, { mode: 0o600 });
  const blockedRun = await run([
    '--mode=smoke', '--profile=' + faultProfilePath, '--base-url=' + target,
    '--credentials=' + credentialsFile, '--output=' + occupiedOutput,
    '--users=3', '--ramp=1', '--steady=2',
  ], { PERF_MODE: 'smoke' });
  assert.equal(blockedRun.code, 1, blockedRun.transcript);
  assert.match(blockedRun.transcript, /существующие результаты сохранены/);
  assert.equal(fs.readFileSync(occupiedCheckpoint, 'utf8'), foreignSnapshot);
  assert.equal(fs.existsSync(occupiedOutput), false);

  const duplicateCredentials = path.join(temporary, 'duplicate.ndjson');
  fs.writeFileSync(duplicateCredentials, [users[0], { ...users[0], username: users[0].username.toUpperCase() }]
    .map(item => JSON.stringify(item)).join('\n'), { mode: 0o600 });
  const duplicate = await run([
    '--mode=smoke', '--profile=' + messengerProfilePath, '--base-url=' + target,
    '--credentials=' + duplicateCredentials, '--users=2',
  ], { PERF_MODE: 'smoke' });
  assert.notEqual(duplicate.code, 0);
  assert.match(duplicate.transcript, /уникальные непустые логины/);

  const denied = await run([
    '--mode=full',
    '--profile=tools/performance/profile-1.2.json',
    '--base-url=' + target,
    '--credentials=' + credentialsFile,
    '--output=' + path.join(temporary, 'denied.json'),
  ], { PERF_MODE: 'full', PERF_FIXTURE_CONFIRM: '', PERF_ISOLATED_STAND: '' });
  assert.notEqual(denied.code, 0);
  assert.match(denied.transcript, /изолированном стенде/);
  console.log('Пробный HTTP-прогон, запись Tasks, файловые операции, передача содержимого с очисткой, отправка Messenger и закрытие дефектов проверены.');
} finally {
  await new Promise(resolve => server.close(resolve));
  fs.rmSync(temporary, { recursive: true, force: true });
}
