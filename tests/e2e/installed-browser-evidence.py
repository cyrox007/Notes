"""Проверка штатных Firefox/Safari через общий интерфейс WebDriver."""
import json
import os
import platform
import subprocess
import time
from pathlib import Path
from tempfile import TemporaryDirectory

from selenium import webdriver
from selenium.common.exceptions import StaleElementReferenceException, WebDriverException
from selenium.webdriver.common.by import By
from selenium.webdriver.support import expected_conditions as EC
from selenium.webdriver.support.ui import WebDriverWait


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def make_driver(browser):
    if browser == "safari":
        require(platform.system() == "Darwin", "Safari требует macOS")
        return webdriver.Safari()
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


def check_files(driver, base, wait, memory=False):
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
        # На macOS временный каталог может быть доступен через символическую
        # ссылку. Передаём SafariDriver канонический путь существующего файла.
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
            if memory:
                # Реальный Safari и штатный обработчик Files; искусственный
                # File проверяет приложение отдельно от дефекта SafariDriver.
                driver.execute_script("""
                    const input = document.getElementById('file-input');
                    const transfer = new DataTransfer();
                    transfer.items.add(new File([arguments[1]], arguments[0], {type:'text/plain'}));
                    input.files = transfer.files;
                    input.dispatchEvent(new Event('change', {bubbles:true}));
                """, file_name, file_content)
            else:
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
    return ["folder-create", "file-upload-download-memory" if memory else "file-upload-download"]


def check_workspace(driver, base, profile="full"):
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
    if profile == "files-memory":
        require(driver.capabilities.get("browserName", "").lower() == "safari", "Диагностический профиль требует Safari")
        return ["login"] + check_files(driver, base, wait, memory=True)
    require(profile == "full", "Неизвестный профиль WebDriver")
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

    push = driver.execute_async_script("""
        const done = arguments[arguments.length - 1];
        fetch(arguments[0], {credentials: 'same-origin'})
          .then(async r => done({http: r.status, status: (await r.json()).status}))
          .catch(() => done({http: 0, status: 'error'}));
    """, base + "/api/notifications/push/status")
    require(push == {"http": 200, "status": "ok"}, "Статус Push не получен")
    return ["login", "module-navigation", "desktop-layout", "ajax-task-create", "note-save", "private-draft-storage"] + file_checks + ["push-status"]


def main():
    browser = os.environ["E2E_WEBDRIVER_BROWSER"]
    origin = os.environ["E2E_ORIGIN"].rstrip("/")
    base = origin + "/" + os.environ.get("E2E_BASE_PATH", "").strip("/")
    base = base.rstrip("/")
    driver = make_driver(browser)
    try:
        caps = driver.capabilities
        require(str(caps.get("browserName", "")).lower() == browser, "Запущен другой браузер")
        require(bool(caps.get("browserVersion")), "Не установлена версия браузера")
        profile = os.environ.get("E2E_WEBDRIVER_PROFILE", "full")
        checks = check_workspace(driver, base, profile)
        result = {
            "status": "ok", "browser": caps["browserName"],
            "version": caps["browserVersion"], "os": platform.platform(),
            "mode": "installed-browser-webdriver", "profile": profile,
            "nativeFileSelection": "not-tested" if profile == "files-memory" else "passed",
            "dbprefix": os.environ.get("DBPREFIX", ""),
            "commit": subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip(),
            "checks": checks,
        }
        Path(os.environ["E2E_BROWSER_RESULT_OUT"]).write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        print(json.dumps(result, ensure_ascii=False))
    finally:
        driver.quit()


if __name__ == "__main__":
    main()
