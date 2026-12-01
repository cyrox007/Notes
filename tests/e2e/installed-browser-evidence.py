"""Проверка штатных Firefox/Safari через общий интерфейс WebDriver."""
import json
import os
import platform
import subprocess
import time
from pathlib import Path

from selenium import webdriver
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


def check_workspace(driver, base):
    wait = WebDriverWait(driver, 20)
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
    wait.until(lambda d: any(title in el.text for el in d.find_elements(By.CSS_SELECTOR, ".task-item")))
    require(driver.execute_script("return window.__notesWebDriverMarker") == marker, "AJAX перезагрузил документ")
    push = driver.execute_async_script("""
        const done = arguments[arguments.length - 1];
        fetch(arguments[0], {credentials: 'same-origin'})
          .then(async r => done({http: r.status, status: (await r.json()).status}))
          .catch(() => done({http: 0, status: 'error'}));
    """, base + "/api/notifications/push/status")
    require(push == {"http": 200, "status": "ok"}, "Статус Push не получен")
    return ["login", "module-navigation", "desktop-layout", "ajax-task-create", "push-status"]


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
        checks = check_workspace(driver, base)
        result = {
            "status": "ok", "browser": caps["browserName"],
            "version": caps["browserVersion"], "os": platform.platform(),
            "mode": "installed-browser-webdriver", "dbprefix": os.environ.get("DBPREFIX", ""),
            "commit": subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip(),
            "checks": checks,
        }
        Path(os.environ["E2E_BROWSER_RESULT_OUT"]).write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        print(json.dumps(result, ensure_ascii=False))
    finally:
        driver.quit()


if __name__ == "__main__":
    main()
