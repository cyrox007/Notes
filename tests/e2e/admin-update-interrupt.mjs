import { readFile, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

function requiredEnv(name) {
  const value = String(process.env[name] || '').trim();
  if (!value) throw new Error(`Не задана обязательная переменная ${name}`);
  return value;
}

const origin = requiredEnv('E2E_ORIGIN');
const basePathRaw = requiredEnv('E2E_BASE_PATH');
const username = requiredEnv('E2E_USER');
const password = requiredEnv('E2E_PASSWORD');
const interruptPhase = requiredEnv('E2E_INTERRUPT_PHASE');
const expectedTarget = requiredEnv('E2E_TARGET_VERSION');
const stateRoot = requiredEnv('E2E_STATE_ROOT');
const basePath = '/' + basePathRaw.replace(/^\/+|\/+$/g, '');
const baseUrl = origin + basePath;

const allowedPhases = new Set(['migrations', 'postcheck']);
if (!allowedPhases.has(interruptPhase)) {
  throw new Error(`Неподдерживаемая фаза прерывания: ${interruptPhase}`);
}

async function login(page) {
  const response = await page.goto(`${baseUrl}/auth/login/`, {
    waitUntil: 'domcontentloaded',
  });
  if (!response || response.status() !== 200) {
    throw new Error(`Страница входа вернула HTTP ${response?.status()}`);
  }

  await page.locator('#login').fill(username);
  await page.locator('#password').fill(password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/auth/login'), {
      timeout: 15000,
    }),
    page.getByRole('button', { name: 'Войти' }).click(),
  ]);
}

async function postJson(page, path, headers = {}) {
  return await page.evaluate(async ({ path, headers }) => {
    const csrf = String(window.wspace?.security?.getCSRFToken?.() || '');
    const response = await fetch(path, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        Accept: 'application/json',
        ...(csrf ? { 'X-CSRF-Token': csrf } : {}),
        ...headers,
      },
    });

    const text = await response.text();
    let payload = null;
    try {
      payload = JSON.parse(text);
    } catch (_) {
      // Текст попадёт в диагностическую ошибку ниже.
    }

    return {
      ok: response.ok,
      status: response.status,
      text,
      payload,
    };
  }, { path, headers });
}

const browser = await chromium.launch({ headless: true });
let transactionId = '';

try {
  const context = await browser.newContext();
  const page = await context.newPage();
  const pageErrors = [];
  page.on('pageerror', (error) => pageErrors.push(error));

  await login(page);

  const checkResponse = await page.goto(`${baseUrl}/admin/updates/check`, {
    waitUntil: 'domcontentloaded',
  });
  if (!checkResponse || checkResponse.status() !== 200) {
    throw new Error(`Проверка обновления перед запуском транзакции вернула HTTP ${checkResponse?.status()}`);
  }

  const start = await postJson(page, `${basePath}/admin/updates/web-start`);
  if (!start.ok || !start.payload?.success || !start.payload?.result) {
    throw new Error(
      `Не удалось начать updater-транзакцию: HTTP=${start.status}; body=${start.text}`
    );
  }

  let result = start.payload.result;
  transactionId = String(result.transaction_id || '');
  const token = String(result.continuation_token || '');
  const targetVersion = String(result.target_version || '');

  if (!transactionId || !token) {
    throw new Error('Updater не вернул transaction_id/continuation_token');
  }
  if (targetVersion !== expectedTarget) {
    throw new Error(
      `Updater выбрал неожиданную версию: ${targetVersion}; ожидалась ${expectedTarget}`
    );
  }

  let reached = false;
  const expectedBackupPath = process.env.E2E_EXPECT_BACKUP_TABLES_FILE;
  const expectedBackup = expectedBackupPath ? JSON.parse(await readFile(expectedBackupPath, 'utf8')) : null;
  let backupChecked = false;
  let stepUrl = `${basePath}/admin/updates/web-step`;
  const handoff = (value) => {
    if (!value) return;
    const url = new URL(String(value), origin);
    if (url.origin !== origin) throw new Error('Чужой origin продолжения updater');
    stepUrl = url.pathname + url.search;
  };
  handoff(result.continuation_url);
  for (let stepNumber = 0; stepNumber < 256; stepNumber += 1) {
    const headers = {
      'X-Workspace-Update-Transaction': transactionId,
      'X-Workspace-Update-Token': token,
    };
    const busyDeadline = Date.now() + 20000;
    let step;
    do {
      step = await postJson(page, stepUrl, headers);
      // Продолжение может временно встретить блокировку предыдущего запроса.
      // Повторяем только явный безопасный ответ той же транзакции, не
      // начинаем новую операцию и не пропускаем конечные проверки отката.
      if (step.status !== 409 || step.payload?.error !== 'operation_busy'
          || step.payload?.retryable !== true
          || step.payload?.transaction_id !== transactionId
          || Date.now() >= busyDeadline) break;
      await new Promise(resolve => setTimeout(resolve, 250));
    } while (true);

    if (!step.ok || !step.payload?.success || !step.payload?.result) {
      throw new Error(
        `Шаг updater завершился ошибкой до точки прерывания: HTTP=${step.status}; body=${step.text}`
      );
    }

    result = step.payload.result;
    handoff(result.continuation_url);
    const phase = String(result.phase || '');
    const status = String(result.status || '');

    if (expectedBackup && !backupChecked && phase === 'candidate' && status === 'in_progress') {
      const journal = JSON.parse(await readFile(
        `${stateRoot}/transactions/${transactionId}.json`, 'utf8'
      ));
      const actual = (journal.backups?.database?.table_metadata || []).map((table) => table.name).sort();
      const expected = [...expectedBackup].sort();
      if (journal.live_mutation_started !== false || JSON.stringify(actual) !== JSON.stringify(expected)) {
        throw new Error('Резервная точка до переключения кода не содержит полный состав таблиц.');
      }
      backupChecked = true;
    }

    if (phase === interruptPhase && status === 'in_progress') {
      reached = true;
      break;
    }

    if (status !== 'in_progress') {
      throw new Error(
        `Updater завершился до точки прерывания ${interruptPhase}: status=${status}; phase=${phase}`
      );
    }

    const runtimeRefreshDelay = Math.max(
      0,
      Number(result.runtime_refresh_delay_ms || 0)
    );
    if (runtimeRefreshDelay > 0) {
      await new Promise((resolve) => setTimeout(resolve, runtimeRefreshDelay));
    }
  }

  if (expectedBackup && !backupChecked) {
    throw new Error('Не подтверждён состав резервной точки до изменения кода.');
  }
  if (!reached) {
    throw new Error(`Updater не достиг фазы прерывания ${interruptPhase}`);
  }

  if (pageErrors.length) throw pageErrors[0];

  // Закрываем весь браузерный контекст и намеренно не вызываем следующий
  // updater step. На диске остаётся настоящая незавершённая транзакция после
  // destructive boundary — тот же класс ситуации, что при обрыве клиента.
  await context.close();

  const journalPath = `${stateRoot}/transactions/${transactionId}.json`;
  let recoveryResponse = await fetch(`${baseUrl}/`, {
    redirect: 'follow',
    signal: AbortSignal.timeout(120000),
  });
  let recoveryBody = await recoveryResponse.text();

  if (recoveryResponse.status === 503) {
    if (
      !recoveryBody.includes('Завершается безопасное восстановление')
      || !recoveryBody.includes('Ручные команды не требуются.')
    ) {
      throw new Error(
        'Активная lease web-updater вернула неожиданный 503: '
        + recoveryBody.slice(0, 1200)
      );
    }

    // Проверяем не формулировку промежуточного ответа, а сам инвариант:
    // живой lease не должен запускать rollback и менять состояние транзакции.
    const journal = JSON.parse(await readFile(journalPath, 'utf8'));
    const expectedState = interruptPhase === 'migrations'
      ? 'code_switched'
      : 'migrations_applied';
    const actualState = String(journal.state || '');
    if (actualState !== expectedState) {
      throw new Error(
        `Активная lease изменила состояние транзакции: ${actualState}; ожидалось ${expectedState}`
      );
    }

    // После закрытия клиента имитируем истечение защиты без ожидания.
    // В обычном случае состариваем валидный lease. Если старый runtime попал
    // ровно в окно передачи и lease отсутствует, состариваем journal за пределы
    // серверного handoff grace.
    const continuationPath = `${stateRoot}/web-continuations/${transactionId}.json`;
    let continuation = null;
    try {
      continuation = JSON.parse(await readFile(continuationPath, 'utf8'));
    } catch (error) {
      if (error?.code !== 'ENOENT') throw error;
    }

    const now = Math.floor(Date.now() / 1000);
    if (continuation) {
      continuation.created_at = Math.min(
        Number(continuation.created_at || now - 2),
        now - 2
      );
      continuation.expires_at = now - 1;
      await writeFile(
        continuationPath,
        JSON.stringify(continuation, null, 2) + '\n',
        { mode: 0o600 }
      );
    } else {
      journal.updated_at = now - 300;
      await writeFile(
        journalPath,
        JSON.stringify(journal, null, 2) + '\n',
        { mode: 0o600 }
      );
    }

    // У другого HTTP-запроса уже может быть захвачен барьер восстановления.
    // 503 с документированной страницей в этом окне не означает, что rollback
    // не начался: в реальном CI зафиксировано состояние code_restored.
    // Используем прежний общий бюджет 120 s, не продлевая его при повторе.
    const deadline = performance.now() + 120000;
    const observed = new Set();
    do {
      const remaining = Math.ceil(deadline - performance.now());
      if (remaining <= 0) throw new Error('Восстановление не завершилось за 120 s');
      recoveryResponse = await fetch(`${baseUrl}/`, {
        redirect: 'follow',
        signal: AbortSignal.timeout(remaining),
      });
      recoveryBody = await recoveryResponse.text();
      if (recoveryResponse.status !== 503
        || !recoveryBody.includes('Завершается безопасное восстановление')
        || !recoveryBody.includes('Ручные команды не требуются.')) break;
      const progress = JSON.parse(await readFile(journalPath, 'utf8'));
      const stage = String(progress.state || '');
      if (!observed.has(stage)) {
        console.log('Промежуточный 503 восстановления после истечения lease: ' + stage);
        observed.add(stage);
      }
      await new Promise(resolve => setTimeout(resolve, Math.min(250, Math.max(0, deadline - performance.now()))));
    } while (true);
  }

  if (recoveryResponse.status !== 200) {
    throw new Error(
      `HTTP-запрос после истечения lease не завершил recovery: ${recoveryResponse.status}: `
      + recoveryBody.slice(0, 1200)
    );
  }

  if (!recoveryBody.includes('Вход в Workspace')) {
    throw new Error(
      'После автоматического recovery не показан штатный экран входа: '
      + recoveryBody.slice(0, 1200)
    );
  }

  const finalJournal = JSON.parse(await readFile(journalPath, 'utf8'));
  if (finalJournal.state !== 'rollback_verified') {
    throw new Error('Восстановление не достигло rollback_verified: ' + String(finalJournal.state || ''));
  }

  console.log(`INTERRUPTED_TRANSACTION=${transactionId}`);
  console.log(`INTERRUPTED_PHASE=${interruptPhase}`);
  console.log('Автоматический boot recovery после реального прерывания web-updater: OK');
} finally {
  await browser.close();
}
