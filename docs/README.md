# Документация Workspace Organizer

**Актуальная линия разработки:** 1.3.0-alpha.1, PHP 8.4+, не опубликована. Сверено 26.12.2026. **[Состояние версии 1.3 и доказательства приёмки](RELEASE_STATUS_1.3.md)** — первая ссылка для оценки готовности. В [#577](https://github.com/cyrox007/Notes/issues/577) закрыто 7/12 стендов (С01–С07); С08 локально принят 26.12, интеграция кандидатов ещё открыта, С09–С12 открыты. Внешний HTTPS/мобильная сеть — [#867](https://github.com/cyrox007/Notes/issues/867). Код, стенды и выпуск не смешиваются.

Последняя опубликованная стабильная версия — [1.1.0](releases/v1.1.0.md); опубликованный кандидат 1.2.0-rc.1 и накопительный r2 остаются источником обновления. Отдельный stable 1.2 не планируется ([решение 30.11.2026](releases/1.2-maintenance-baseline-20261130.md)). Ветка 1.3 — активная разработка. Эту страницу, текущие руководства и фактический код используйте вместо старых планов как источник актуального состояния.

## Пользователю и администратору

- [Инструкция пользователя](USER_GUIDE.md): модули, навигация, права, рабочие сценарии и ограничения.
- [Общие UI-компоненты](UI_COMPONENTS.md), [AJAX-навигация](architecture/workspace-ajax-navigation.md).
- [Наряды и распоряжения](modules/WORK_PERMITS_AND_ORDERS.md): техническая форма и граница нормативной приёмки.
- [Двухфакторная аутентификация](TWO_FACTOR_AUTH.md).
- [Резервная копия и восстановление из Admin](ADMIN_BACKUP_RESTORE.md).

## Подготовка окружения и эксплуатация

- [Системные требования](SYSTEM_REQUIREMENTS.md), [совместимость окружений](DEPLOYMENT_COMPATIBILITY.md), [совместимость shared hosting](SHARED_HOSTING_COMPATIBILITY.md).
- [Установка на обычный хостинг](HOSTING_INSTALL.md), [production-развёртывание](PRODUCTION.md), [операционные процедуры](OPERATIONS.md).
- [Messenger: Long Poll и WebSocket](MESSENGER_SERVER.md), [Open Server / OSPanel](OPEN_SERVER_WEBSOCKET.md).
- [Лицензирование](LICENSING.md), [выпуск лицензии](LICENSE_ISSUANCE.md), [доступ к обновлениям](ONLINE_UPDATE_ACCESS.md).
- [Подписанные обновления](UPDATES.md), [проверенный кандидат](UPDATE_RELEASE_CANDIDATES.md), [удалённая доставка](UPDATE_REMOTE_DELIVERY.md), [применение и откат](UPDATER_LIVE_APPLY.md), [production trust](PRODUCTION_TRUST_CEREMONY.md).
- [Резервная копия и восстановление базы данных](DATABASE_BACKUP_RESTORE.md), [изоляция DBPREFIX](database-prefix.md), [сервисная диагностика](SUPPORT_DIAGNOSTICS.md).

## Архитектура и разработка

- [Ядро](CORE.md), [архитектура БД](DB_ARCHITECTURE.md).
- [Модульная платформа](MODULE_PLATFORM.md), [разработка модулей](MODULE_DEVELOPMENT.md), [изоляция runtime](MODULE_RUNTIME_ISOLATION_1.0.md).
- [RBAC и границы доступа](RBAC.md).
- [Платформенный API](api/tasks-v1-read.md) и [OpenAPI](api/openapi-v1.json).
- [Контракт 1000 активных пользователей](PERFORMANCE_1000_USERS.md) и [воспроизводимый запуск](../tools/performance/README.md).
- [Техническое досье E2EE для независимого обзора](testing/1.3-messenger-e2ee-review.md) — не независимое заключение о безопасности.

## Текущая очередь и требования

- [Статус версии и остатки С08–С12](RELEASE_STATUS_1.3.md).
- [Два потока К/С и критерии](plans/1.3-parallel-queues.md), [дорожная карта](ROADMAP.md), [банк идей](PRODUCT_BACKLOG.md).
- [Полный план реализации 1.3](plans/1.3-implementation-plan.md) и [зафиксированный объём](plans/1.3-release-scope.md): спецификации и история решений, не живой дублирующий список задач.
- [Визуальные доски](plans/1.3-visual-boards.md), [Авто](plans/1.3-auto-fuel-gbo.md), [развитие Tasks](plans/tasks-evolution.md).

### Сохраняемые спецификации 1.1–1.2

Остатки 1.2 переданы в 1.3, первоначальные требования и доказательства не удаляются.

- [1.1 — календарь](plans/1.1-calendar.md), [общие уведомления](plans/1.1-notifications.md), [переход PHP 8.2](plans/1.1-php82-refactor.md).
- [1.2 — единый цикл](plans/1.2-unified-cycle.md), [Дефекты](plans/1.2-defects.md), [Наряды](plans/1.2-work-permits.md), [E2EE](plans/1.2-messenger-e2ee.md), [файловые пространства](plans/1.2-filespaces.md).
- [Исходная среда 1.3](plans/1.3-platform-baseline.md), [миграционная основа](plans/1.3-migration-baseline.md).

### Будущие направления (не готовые функции 1.3)

- [1.4 — общий медиаслой](plans/1.4-media.md).
- [1.5 — CodeExplorer / Workspace IDE](plans/1.5-code-explorer.md).
- [1.6 — офисный контур](plans/1.6-office.md), [AI-оркестрация](plans/ai-orchestration-roadmap.md), [управление данными и аудит](plans/platform-governance.md).

## Исторические материалы и релизы

- [История публикаций](releases/) и [CHANGELOG](../CHANGELOG.md). [Версия 1.1.0](releases/v1.1.0.md), [1.2.0-rc.1](releases/v1.2.0-rc.1.md), [исходная r2](releases/1.2-maintenance-baseline-20261130.md).
- [Аудиты](audits/) и [результаты испытаний](testing/): фиксируют точные исторические версии и не являются автоматической приёмкой 1.3.
- [Статус 1.0](RELEASE_STATUS_1.0.md), [контракт приёмки](RELEASE_ACCEPTANCE.md), [доказательства](RELEASE_EVIDENCE.md) и [правила выпуска 1.0.x](RELEASE_GOVERNANCE.md).
- [История updater](UPDATER_HISTORY.md), [архив и правила чтения](ARCHIVE.md).
