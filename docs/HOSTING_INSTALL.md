# Установка Workspace Organizer на обычный хостинг

Цель fresh-install сценария (сохранена в 1.3): **не требовать SSH, Composer, ручного импорта SQL или ручного создания `.env` на сервере**.

Рекомендуемый способ — использовать готовый hosting bundle опубликованной версии из GitHub Release. ZIP содержит внутренний runtime и web-installer; каталог `vendor/` не нужен. 1.3.0-alpha.1 не опубликована, её пакеты проверяются только на изолированных стендах. [Текущий статус](RELEASE_STATUS_1.3.md).

Подробная матрица ограничений дешёвого virtual/shared hosting и граница обязательных PHP-возможностей: [SHARED_HOSTING_COMPATIBILITY.md](SHARED_HOSTING_COMPATIBILITY.md).

## Что нужно от хостинга

Минимум:

- PHP 8.4+ для линии разработки 1.3; для опубликованной r2 сохраняется минимум PHP 8.3;
- MySQL 8.0+ или MariaDB 10.5+;
- extensions `mysqli`, `pdo_mysql`, `mbstring`, `sodium`, `openssl`, `zlib`, `fileinfo`, `gd`;
- доступные `getenv` и `putenv` для загрузки `.env`;
- Argon2id в `password_hash`;
- возможность PHP записывать в каталог приложения во время установки;
- возможность PHP создать private storage вне document root;
- рабочие `session.save_path`, временный каталог загрузок, `flock` и атомарное переименование файлов;
- права пользователя БД `CREATE`, `ALTER`, `DROP` и `TRIGGER` внутри собственной базы;
- Apache `mod_rewrite` либо эквивалентный routing в Nginx/панели;
- для Messenger fallback — обычные длительные HTTP requests и достаточная параллельность PHP workers;
- для рекомендуемого низколатентного WebSocket fast path — PHP CLI, возможность держать долгоживущий native PHP process и WebSocket reverse proxy `/ws`.

Composer, Smarty и Workerman для runtime не требуются.

Если тариф не позволяет long-running process/WebSocket proxy, ничего дополнительно включать не требуется: Messenger штатно и полностью работает через authenticated HTTP Long Poll. WebSocket можно добавить позже как необязательное ускорение — он уменьшает задержку и нагрузку на PHP workers, но не открывает отдельные функции.

> Старый тариф с PHP 7.4 и MySQL 5.7 не соответствует минимальному окружению 1.3: установщик остановится до изменения БД и покажет несовместимые требования.

## Fresh install без CLI

1. Скачайте ZIP `workspace-organizer-v*.zip` из GitHub Release.
2. Загрузите и распакуйте его, например в `public_html/workspace`.
3. Создайте MySQL пользователя/базу в панели, если тариф не разрешает приложению `CREATE DATABASE`.
4. Откройте:

```text
https://example.com/workspace/install.php
```

5. Installer проверит PHP/extensions, `ini_get`, `getenv/putenv`, хранилище PHP-сессий, временный каталог загрузок, файловые блокировки/атомарное переименование, встроенное ядро, writable-каталоги, private storage, локальные HTTPS/DNS-предпосылки updater, `memory_limit` и ограничения загрузки. Наличие socket-функций не считается доказательством доступности исходящего TCP/443: это подтверждается только реальным обращением к серверу обновлений.
6. Укажите реквизиты БД. До импорта схем мастер проверит версию сервера, примет MySQL 8.0+ либо MariaDB 10.5+ и на пустой базе выполнит безопасную пробу прав `CREATE/ALTER/TRIGGER/DROP`. Мастер создаст `SITEURL`, `BASE_PATH`, private storage и секреты. Messenger по умолчанию устанавливается в Long Poll-only режиме (`WS_ENABLED=0`). WebSocket-ускорение можно включить отдельной галкой; только тогда используются `WS_PUBLIC_URL` и `WS_ALLOWED_ORIGINS`. На Windows/OpenServer с layout `domains\\...` и HTTP installer автоматически предлагает direct-host профиль вида `ws://notes.local:27800`, чтобы Messenger можно было тестировать без reverse proxy. Для HTTPS остаётся `wss://.../ws` через proxy.
7. Создайте первого администратора.
8. После успешного завершения `.env` блокирует повторный доступ к installer.

## Что installer делает автоматически

- при наличии MySQL privilege создаёт отсутствующую БД;
- импортирует canonical schemas и проверяет обязательные таблицы фактической композиции через `DatabaseOwnership`; полная и сокращённая поставки различаются, число из старой версии не является универсальным;
- создаёт RBAC + `role_module_policies`, shared task boards, settings/quota и module lifecycle schema;
- создаёт private storage вне document root и проверяет на нём реальный `flock` и атомарный `rename`;
- создаёт пространства `file_manager`, `messenger`, `notes`, `users`, `rate-limit`, `logs`, `legacy`;
- создаёт writable runtime dirs `cache`/`compile`;
- генерирует отдельные `UNIQUE_KEY`, `MSG_SECRET_KEY`, `WS_TICKET_SECRET`;
- записывает `WS_MAX_CONNECTIONS` и `WS_MAX_PAYLOAD_BYTES` для native WebSocket runtime;
- формирует production `.env` с `LOG_LEVEL=INFO`;
- создаёт первого superadmin и каноническую RBAC assignment;
- учитывает установку в подкаталог;
- выставляет same-site WebSocket URL вида `/ws`;
- не создаёт `.env` до успешной финализации admin account.

## Если база не существует

Installer сначала пробует создать её сам. Если пользователь БД не имеет `CREATE DATABASE`, создайте пустую БД в панели хостинга и повторите шаг установки. MySQL 5.7 и более старые версии отклоняются до импорта схем; для MariaDB минимальная поддерживаемая ветка — 10.5.

Не импортируйте SQL вручную — web-installer делает это сам.

## Private storage

Типичный shared hosting:

```text
/home/account/public_html/workspace
```

Private storage должен находиться выше web-root, например:

```text
/home/account/.workspace-organizer-private-<id>
```

Если hosting запрещает PHP запись вне `public_html`, такой тариф не соответствует security contract проекта.

## Realtime Messenger: основной Long Poll + необязательный WebSocket

Если оператор явно включил WebSocket-ускорение, installer записывает примерно (по умолчанию Long Poll, `WS_ENABLED=0`):

```env
WS_ENABLED=1
WS_PUBLIC_URL=wss://example.com/workspace/ws
WS_ALLOWED_ORIGINS=https://example.com
WS_HOST=127.0.0.1
WS_PORT=27800
WS_MAX_CONNECTIONS=256
WS_MAX_PAYLOAD_BYTES=2097152
```

Web-installer не может универсально запустить долгоживущий процесс на любой панели. Messenger после web-install сразу работает через основной HTTP Long Poll transport; при желании WebSocket-ускоритель запускается отдельно:

```bash
php ws_server/server.php check
php ws_server/server.php start
```

Проверка:

```bash
php ws_server/server.php status
php bin/ws_doctor.php
```

В production при включённом WebSocket встроенный native server должен работать под process manager с automatic restart, а браузер подключается через `wss://` reverse proxy, не напрямую к `27800`. Если WS недоступен, клиент автоматически переключается на `/messenger/realtime/poll` и `/messenger/realtime/action`, продолжает durable-синхронизацию и в фоне пытается вернуть WebSocket.

Fallback использует те же Messenger handlers, RBAC/role policies, maintenance и license gates. Long-poll request освобождает PHP session lock; `MESSENGER_LONG_POLL_TIMEOUT_SECONDS` по умолчанию равен 15 секундам (5–25).

Полная инструкция — `docs/MESSENGER_SERVER.md`. Для Open Server — `docs/OPEN_SERVER_WEBSOCKET.md`.

Если панель предлагает **Background processes / Supervisor / WebSocket / Reverse proxy**, используйте их для `php ws_server/server.php start` и проксирования публичного `/ws` на `127.0.0.1:27800`.

## Upgrade существующей установки

Web-installer предназначен только для fresh install. Он **не нужен** для обновления поверх уже работающей установки и не должен использоваться как способ обновить существующую БД.

Если новая версия распаковывается поверх старой вручную, сразу после замены файлов и **до открытия приложения в браузере** выполните compatibility migration runner:

```bash
php bin/migrate.php --status
php bin/migrate.php --dry-run
php bin/migrate.php
php bin/healthcheck.php --json
```

Начиная с 1.0.3 HTTP-runtime сам проверяет фактический контракт схемы. Если файлы уже новые, а БД ещё старая, приложение отвечает диагностическим HTTP 503 «Требуется обновление базы данных» вместо случайных 500 на отдельных страницах. После успешной миграции достаточно обновить страницу.

Перед upgrade обязательны backup БД, private storage и crypto keys.

## Как собирается hosting bundle

Workflow `Build hosting package`:

- проверяет vendor-free runtime без `vendor/`;
- запускает native view/RFC6455 contracts;
- собирает ZIP без `.env`, `.git`, `.github`, logs, private storage и `vendor/`;
- проверяет наличие `install.php`, `NativeViewRenderer` и `NativeMessengerServer`;
- для tag `v*` прикладывает ZIP к GitHub Release;
- для ручного запуска сохраняет ZIP как Actions artifact.

То есть конечный сервер получает self-contained PHP runtime проекта без сторонних Composer packages.
