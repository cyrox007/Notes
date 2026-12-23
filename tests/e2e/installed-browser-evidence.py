"""Проверка штатного Mozilla Firefox через WebDriver."""
import json
import os
import platform
import subprocess
import time
import traceback
from pathlib import Path
from tempfile import TemporaryDirectory
from urllib.parse import parse_qs, urlparse

from selenium import webdriver
from selenium.common.exceptions import StaleElementReferenceException, TimeoutException, WebDriverException
from selenium.webdriver.common.by import By
from selenium.webdriver.support import expected_conditions as EC
from selenium.webdriver.support.ui import WebDriverWait


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def make_driver(browser):
    require(browser == "firefox", "Неизвестный штатный браузер")
    options = webdriver.FirefoxOptions()
    options.add_argument("-headless")
    options.binary_location = os.environ["E2E_FIREFOX_BINARY"]
    return webdriver.Firefox(options=options)


def interactable(wait, locator):
    # Нативный WebDriver должен попадать в реально видимую часть элемента.
    # После AJAX элемент может быть заменён, а высокий редактор — вне viewport.
    def locate(driver):
        element = EC.element_to_be_clickable(locator)(driver)
        if not element:
            return False
        return element if driver.execute_script("""
            const el = arguments[0];
            el.scrollIntoView({block: 'center', inline: 'nearest', behavior: 'instant'});
            const rect = el.getBoundingClientRect();
            const left = Math.max(0, rect.left), right = Math.min(innerWidth, rect.right);
            const top = Math.max(0, rect.top), bottom = Math.min(innerHeight, rect.bottom);
            if (right <= left || bottom <= top) return false;
            const hit = document.elementFromPoint((left + right) / 2, (top + bottom) / 2);
            return hit === el || el.contains(hit);
        """, element) else False

    return wait.until(locate)


def check_files(driver, base, wait):
    driver.get(base + "/files/")
    stamp = str(time.time_ns())
    folder_name = "WebDriver folder " + stamp
    wait.until(EC.element_to_be_clickable((By.ID, "btn-create-folder"))).click()
    wait.until(EC.visibility_of_element_located((By.ID, "folder-name-input"))).send_keys(folder_name)
    driver.find_element(By.CSS_SELECTOR, "#modal-create-folder .modal-ok").click()
    wait.until(lambda d: any(folder_name in el.text for el in d.find_elements(By.CSS_SELECTOR, ".file-manager__item")))
    file_name = "webdriver-" + stamp + ".txt"
    file_content = "Проверка содержимого " + stamp
    with TemporaryDirectory() as temp_dir:
        file_path = Path(temp_dir) / file_name
        file_path.write_text(file_content, encoding="utf-8")
        # Передаём драйверу канонический путь существующего файла.
        file_path = file_path.resolve(strict=True)
        driver.execute_script("""
            window.__notesFileProbe = {changeSeen: false};
            document.addEventListener('change', event => {
                if (event.target.id !== 'file-input') return;
                const file = event.target.files?.[0];
                window.__notesFileProbe = {
                    changeSeen: true, count: event.target.files?.length ?? 0,
                    expectedName: file?.name === arguments[0],
                    expectedSize: file?.size === arguments[1],
                };
            }, {capture: true});
        """, file_name, file_path.stat().st_size)
        try:
            driver.find_element(By.ID, "file-input").send_keys(str(file_path))
            file_id = wait.until(lambda d: d.execute_script("""
                return [...document.querySelectorAll('.file-manager__item')]
                    .find(el => el.querySelector('.file-manager__item-name')?.textContent.trim() === arguments[0])
                    ?.getAttribute('data-id') || false;
            """, file_name))
        except WebDriverException:
            # Диагностика выбора файла без содержимого, имени и локального пути.
            try:
                probe = driver.execute_script("return window.__notesFileProbe || null")
                print("Диагностика выбора файла:", json.dumps(probe), flush=True)
            except WebDriverException:
                print("Диагностика выбора файла недоступна", flush=True)
            raise
        require(bool(file_id), "У загруженного файла отсутствует идентификатор")
        downloaded = driver.execute_async_script("""
            const done = arguments[arguments.length - 1];
            fetch(arguments[0] + encodeURIComponent(arguments[1]) + '/', {credentials: 'same-origin', cache: 'no-store'})
              .then(async r => done({http: r.status, text: await r.text()}))
              .catch(() => done({http: 0, text: ''}));
        """, base + "/files/get/", file_id)
        require(downloaded == {"http": 200, "text": file_content}, "Содержимое скачанного файла не совпадает")
    return ["folder-create", "file-upload-download"]


def check_messenger(driver, base):
    # Две независимые штатные сессии Firefox, реальные действия интерфейса.
    # Используем тех же испытательных пользователей и селекторы, что и Playwright.
    peer = make_driver("firefox")
    wait = WebDriverWait(driver, 30, ignored_exceptions=(StaleElementReferenceException,))
    peer_wait = WebDriverWait(peer, 30, ignored_exceptions=(StaleElementReferenceException,))
    marker = "Messenger-WebDriver-" + str(time.time_ns())

    def ready(browser, browser_wait):
        browser.get(base + "/messenger/")
        browser_wait.until(EC.visibility_of_element_located((By.ID, "messenger-app")))
        browser_wait.until(lambda d: d.execute_script(
            "return document.querySelector('#new-chat-button')?.disabled === false"
        ))

    def shown(browser_wait, text):
        browser_wait.until(lambda d: d.execute_script(
            "return [...document.querySelectorAll('#message-list .messenger-message')].some(el => el.textContent.includes(arguments[0]))",
            text
        ))

    def send(browser, browser_wait, text):
        browser_wait.until(lambda d: d.execute_script(
            "return document.querySelector('#message-list')?.getAttribute('aria-busy') === 'false'"
        ))
        field = interactable(browser_wait, (By.ID, "message-input"))
        field.send_keys(text)
        require(field.get_attribute("value") == text, "Черновик исчез до отправки")
        interactable(browser_wait, (By.ID, "message-send-button")).click()
        shown(browser_wait, text)
        browser_wait.until(lambda d: d.find_element(By.ID, "message-input").get_attribute("value") == "")

    try:
        peer.set_window_size(1366, 768)
        peer.get(base + "/auth/login/")
        peer_wait.until(EC.visibility_of_element_located((By.ID, "login"))).send_keys(os.environ["E2E_TARGET_USER"])
        peer.find_element(By.ID, "password").send_keys(os.environ["E2E_PASSWORD"])
        peer.find_element(By.CSS_SELECTOR, "button[type='submit']").click()
        peer_wait.until(EC.visibility_of_element_located((By.ID, "main-content")))
        require("/auth/login" not in peer.current_url, "Вход второго участника не выполнен")
        cookies = [d.get_cookie("PHPSESSID") for d in (driver, peer)]
        require(all(cookies) and cookies[0]["value"] != cookies[1]["value"], "Нет двух независимых сессий")
        ready(peer, peer_wait)
        ready(driver, wait)
        interactable(wait, (By.ID, "new-chat-button")).click()
        contact = wait.until(lambda d: next((el for el in d.find_elements(
            By.CSS_SELECTOR, "#new-chat-dialog .messenger-contact"
        ) if "@" + os.environ["E2E_TARGET_USER"] in el.text), False))
        contact.click()
        require(contact.find_element(By.CSS_SELECTOR, "input[type=checkbox]").is_selected(), "Участник не выбран")
        interactable(wait, (By.ID, "create-chat-button")).click()
        wait.until(lambda d: d.execute_script("return document.querySelector('#chat-active')?.hidden === false"))
        first, second = marker + "-first", marker + "-reply"
        send(driver, wait, first)
        incoming = peer_wait.until(lambda d: next((el for el in d.find_elements(
            By.CSS_SELECTOR, ".messenger-dialog-item"
        ) if first in el.text), False))
        incoming.click()
        shown(peer_wait, first)
        send(peer, peer_wait, second)
        shown(wait, second)
        dialogs = [parse_qs(urlparse(d.current_url).query).get("dialog") for d in (driver, peer)]
        require(bool(dialogs[0]) and dialogs[0] == dialogs[1], "Участники открыли разные диалоги")
        for browser, browser_wait in ((driver, wait), (peer, peer_wait)):
            browser.refresh()
            shown(browser_wait, first)
            shown(browser_wait, second)
        print("Messenger: Firefox; две сессии, двусторонняя доставка, история после перезагрузки — OK", flush=True)
        return ["messenger-two-sessions", "messenger-bidirectional", "messenger-reload"]
    finally:
        peer.quit()


def check_pwa(driver, base, wait):
    # Не регистрируем worker из теста: ждём штатной активации и захвата клиента.
    scope = base + "/"
    worker = scope + "service-worker.js"
    driver.set_script_timeout(20)
    # Диагностика не раскрывает URL с параметрами, токены или содержимое данных.
    def worker_state(browser):
        return browser.execute_async_script("""
            const done = arguments[arguments.length - 1], scope = arguments[0], worker = arguments[1];
            const panel = document.querySelector('[data-push-devices]');
            const info = {
                secure: window.isSecureContext, api: Boolean(navigator.serviceWorker),
                panel: Boolean(panel), panelState: panel?.querySelector('[role=status]')?.dataset.state || null,
                pushAPI: 'PushManager' in window, notificationAPI: 'Notification' in window,
                scopeMatches: false, active: null, scriptMatches: false, controllerMatches: false
            };
            if (!info.api) return done(info);
            navigator.serviceWorker.getRegistration(scope).then(registration => {
                info.scopeMatches = registration?.scope === scope;
                info.active = registration?.active?.state || null;
                info.installing = registration?.installing?.state || null;
                info.waiting = registration?.waiting?.state || null;
                info.scriptMatches = registration?.active?.scriptURL === worker;
                info.controllerMatches = navigator.serviceWorker.controller?.scriptURL === worker;
                done(info);
            }, error => done({...info, error: error.name}));
        """, scope, worker)

    try:
        wait.until(lambda d: (lambda state: state["scopeMatches"] and state["active"] == "activated"
            and state["scriptMatches"] and state["controllerMatches"])(worker_state(d)))
    except TimeoutException:
        print("PWA worker: " + json.dumps(worker_state(driver)), flush=True)
        raise
    result = driver.execute_async_script("""
        const done = arguments[arguments.length - 1], scope = arguments[0];
        (async () => {
            const link = document.querySelector('link[rel="manifest"]')?.href;
            if (link !== scope + 'manifest.webmanifest') throw new Error('manifest');
            const response = await fetch(link);
            if (!response.ok) throw new Error('manifest HTTP');
            const manifest = await response.json();
            const urls = [manifest.id, manifest.scope, manifest.start_url, ...manifest.shortcuts.map(item => item.url)];
            const privateResponse = await fetch(scope + 'notes/', {credentials:'same-origin'});
            await privateResponse.text();
            return {
                validManifest: manifest.display === 'standalone' && urls.every(value => new URL(value, link).href.startsWith(scope))
                    && new URL(manifest.scope, link).href === scope,
                noStore: privateResponse.ok && /\\bno-store\\b/i.test(privateResponse.headers.get('Cache-Control') || ''),
                cacheEmpty: (await caches.keys()).length === 0,
                privateStorageEmpty: !Object.keys(localStorage).some(key => key.startsWith('workspace.note.draft:'))
                    && !Object.keys(sessionStorage).some(key => key.startsWith('wspace:messenger-dialogs:v1:') || key.startsWith('wspace:messenger-active:v1:'))
            };
        })().then(done, error => done({error:error.name}));
    """, scope)
    require(result == {"validManifest": True, "noStore": True, "cacheEmpty": True, "privateStorageEmpty": True}, "PWA: " + json.dumps(result))
    return ["pwa-worker", "pwa-manifest", "pwa-private-storage"]


def check_logout(driver, base, wait):
    # Тот же штатный выход и известные ключи, без очистки всего origin.
    driver.execute_script("""
        localStorage.setItem('workspace.note.draft:' + arguments[0] + '/notes/legacy/edit', 'Старый черновик');
        sessionStorage.setItem('wspace:messenger-dialogs:v1:legacy', 'Старый список');
        sessionStorage.setItem('wspace:messenger-active:v1:legacy', 'Старый диалог');
        localStorage.setItem('unrelated-fixture-preference', 'keep');
    """, urlparse(base).path)
    interactable(wait, (By.CSS_SELECTOR, '.navbar__logout-form button[type="submit"]')).click()
    wait.until(EC.visibility_of_element_located((By.ID, "login")))
    result = driver.execute_async_script("""
        const done = arguments[arguments.length - 1], base = arguments[0];
        (async () => {
            const response = await fetch(base + '/notes/', {credentials:'same-origin'});
            await response.text();
            return {
                denied: [401,403,404].includes(response.status) || (response.redirected && new URL(response.url).pathname.includes('/auth/login')),
                storage: [
                    localStorage.getItem('workspace.note.draft:' + new URL(base).pathname + '/notes/legacy/edit'),
                    sessionStorage.getItem('wspace:messenger-dialogs:v1:legacy'),
                    sessionStorage.getItem('wspace:messenger-active:v1:legacy'),
                    localStorage.getItem('unrelated-fixture-preference')
                ],
                cacheEmpty: (await caches.keys()).length === 0
            };
        })().then(done, error => done({error:error.name}));
    """, base)
    require(result == {"denied": True, "storage": [None,None,None,"keep"], "cacheEmpty": True}, "Очистка после выхода: " + json.dumps(result))
    return ["pwa-logout"]


def check_workspace(driver, base):
    # Повторяется только поиск DOM во время перерисовки, не команда записи.
    wait = WebDriverWait(driver, 20, ignored_exceptions=(StaleElementReferenceException,))
    driver.set_window_size(1366, 768)
    driver.get(base + "/auth/login/")
    wait.until(EC.visibility_of_element_located((By.ID, "login"))).send_keys(os.environ["E2E_USER"])
    driver.find_element(By.ID, "password").send_keys(os.environ["E2E_PASSWORD"])
    driver.find_element(By.CSS_SELECTOR, "button[type='submit']").click()
    wait.until(EC.visibility_of_element_located((By.ID, "main-content")))
    require("/auth/login" not in driver.current_url, "Вход не выполнен")
    require(driver.get_cookie("PHPSESSID") is not None, "Нет авторизованной сессии")
    modules = {
        "/notes/": ".notes",
        "/tasks/": ".tasks",
        "/files/": ".file-manager",
        "/profile/": ".profile",
        "/messenger/": ".messenger-app",
    }
    for path, selector in modules.items():
        driver.get(base + path)
        wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, selector)))
        require(driver.execute_script(
            "return document.documentElement.scrollWidth <= document.documentElement.clientWidth + 2"
        ), "Горизонтальное переполнение " + path)
    driver.get(base + "/tasks/")
    wait.until(EC.element_to_be_clickable((By.ID, "open-create-task"))).click()
    title = "WebDriver " + str(time.time_ns())
    wait.until(EC.visibility_of_element_located((By.ID, "title"))).send_keys(title)
    marker = str(time.time_ns())
    driver.execute_script("window.__notesWebDriverMarker = arguments[0]", marker)
    driver.find_element(By.CSS_SELECTOR, "#create-task-modal button[type='submit']").click()
    wait.until(lambda d: d.execute_script(
        "return [...document.querySelectorAll('.task-item')].some(el => el.textContent.includes(arguments[0]))", title
    ))
    require(driver.execute_script("return window.__notesWebDriverMarker") == marker, "AJAX перезагрузил документ")
    # Используем те же реальные формы и селекторы, что и в AJAX-испытании.
    driver.get(base + "/notes/")
    note_name = "WebDriver note " + str(time.time_ns())
    wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, ".notes__create input[name='notename']"))).send_keys(note_name)
    driver.find_element(By.CSS_SELECTOR, ".notes__create button[type='submit']").click()
    wait.until(lambda d: d.execute_script(
        "return document.querySelector('form.note__edit input[name=notename]')?.value === arguments[0]", note_name
    ))
    editor = interactable(wait, (By.CSS_SELECTOR, "form.note__edit textarea[name='content']"))
    editor.click()
    editor.send_keys("Закрытый тестовый текст " + note_name)
    wait.until(lambda d: "только в открытом редакторе" in d.find_element(By.CSS_SELECTOR, ".note-draft-status").text)
    require(driver.execute_script(
        "return !Object.keys(localStorage).some(k => k.startsWith('workspace.note.draft:'))"
    ), "Приватный черновик попал в localStorage")
    interactable(wait, (By.XPATH, "//form[contains(@class,'note__edit')]//button[normalize-space()='Сохранить текст']")).click()
    wait.until(lambda d: d.find_element(By.CSS_SELECTOR, ".note-draft-status").text == "Все изменения сохранены на сервере")

    file_checks = check_files(driver, base, wait)
    messenger_checks = check_messenger(driver, base)

    push = driver.execute_async_script("""
        const done = arguments[arguments.length - 1];
        fetch(arguments[0], {credentials: 'same-origin'})
          .then(async r => done({http: r.status, status: (await r.json()).status}))
          .catch(() => done({http: 0, status: 'error'}));
    """, base + "/api/notifications/push/status")
    require(push == {"http": 200, "status": "ok"}, "Статус Push не получен")
    # Marionette WebDriver Refresh использует LOAD_FLAGS_BYPASS_CACHE.
    # После принудительной перезагрузки контроллер Service Worker намеренно
    # отсутствует (Mozilla #2088101). Проверяем PWA при обычном переходе,
    # не отменяя проверку истории Messenger после принудительной перезагрузки.
    driver.get(base + "/notes/")
    wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, ".notes")))
    pwa_checks = check_pwa(driver, base, wait) + check_logout(driver, base, wait)
    return ["login", "module-navigation", "desktop-layout", "ajax-task-create", "note-save", "private-draft-storage"] + file_checks + messenger_checks + ["push-status"] + pwa_checks


def run_evidence():
    browser = os.environ["E2E_WEBDRIVER_BROWSER"]
    origin = os.environ["E2E_ORIGIN"].rstrip("/")
    base = origin + "/" + os.environ.get("E2E_BASE_PATH", "").strip("/")
    base = base.rstrip("/")
    driver = make_driver(browser)
    try:
        caps = driver.capabilities
        require(str(caps.get("browserName", "")).lower() == browser, "Запущен другой браузер")
        require(bool(caps.get("browserVersion")), "Не установлена версия браузера")
        checks = check_workspace(driver, base)
        result = {
            "status": "ok", "browser": caps["browserName"],
            "version": caps["browserVersion"], "os": platform.platform(),
            "mode": "installed-browser-webdriver", "profile": "full",
            "nativeFileSelection": "passed",
            "dbprefix": os.environ.get("DBPREFIX", ""),
            "commit": subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip(),
            "checks": checks,
        }
        Path(os.environ["E2E_BROWSER_RESULT_OUT"]).write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        print(json.dumps(result, ensure_ascii=False))
    finally:
        driver.quit()


def main():
    try:
        run_evidence()
    except Exception as error:
        # Большие журналы CI могут быть недоступны. Сохраняем только
        # обезличенное место отказа, не содержимое DOM, cookies, URL или текст
        # исключения WebDriver. Исходный exception всё равно проваливает job.
        frames = [
            {"function": frame.name, "line": frame.lineno}
            for frame in traceback.extract_tb(error.__traceback__)
            if Path(frame.filename).name == Path(__file__).name
        ]
        result = {
            "status": "error",
            "phase": "webdriver",
            "errorType": type(error).__name__,
            "frames": frames,
            "dbprefix": os.environ.get("DBPREFIX", ""),
        }
        Path(os.environ["E2E_BROWSER_RESULT_OUT"]).write_text(
            json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
        )
        print(json.dumps(result, ensure_ascii=False), flush=True)
        raise


if __name__ == "__main__":
    main()
