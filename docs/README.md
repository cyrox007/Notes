# Документация Workspace Organizer

**Актуальная линия 03.12.2026 — 1.3.** Порядок работ: [две параллельные очереди кода и стендов](plans/1.3-parallel-queues.md), координаторы #575/#577. Сведения о 1.2 ниже — история; отдельный выпуск stable 1.2 не планируется.

Последняя опубликованная стабильная версия: **1.1.0**. Ветка **1.2** находится в разработке, использует PHP 8.3+ и **ещё не принята к выпуску**. Актуальные блокеры и доказательства: [итоговый аудит 1.2 от 20 октября 2026](audits/2026-10-20-release-readiness-12.md).

Этот файл — точка входа в документацию. Если сведения в старом аудите или релизном плане расходятся с документами из раздела «Актуальные», приоритет имеют актуальные документы и фактический код соответствующей релизной ветки.

## Пользователю и администратору

- [Инструкция пользователя](USER_GUIDE.md)
- [Установка на обычный хостинг](HOSTING_INSTALL.md)
- [Совместимость окружений](DEPLOYMENT_COMPATIBILITY.md)
- [Совместимость с виртуальным хостингом](SHARED_HOSTING_COMPATIBILITY.md)
- [Open Server / OSPanel и WebSocket](OPEN_SERVER_WEBSOCKET.md)
- [Двухфакторная аутентификация](TWO_FACTOR_AUTH.md)

## Эксплуатация

- [Production-развёртывание](PRODUCTION.md)
- [Эксплуатация, резервное копирование и восстановление](OPERATIONS.md)
- [Messenger: Long Poll и WebSocket](MESSENGER_SERVER.md)
- [Лицензирование](LICENSING.md)
- [Выпуск лицензии](LICENSE_ISSUANCE.md)
- [Доступ к обновлениям через реестр](ONLINE_UPDATE_ACCESS.md)
- [Подписанные обновления](UPDATES.md)
- [Резервная копия и восстановление базы данных](DATABASE_BACKUP_RESTORE.md)
- [Сервисная диагностика и отправка отчётов](SUPPORT_DIAGNOSTICS.md)
- [Удалённая доставка обновлений](UPDATE_REMOTE_DELIVERY.md)
- [Транзакционное применение и откат обновления](UPDATER_LIVE_APPLY.md)
- [Церемония production trust](PRODUCTION_TRUST_CEREMONY.md)

## Архитектура и разработка

- [Ядро](CORE.md)
- [Архитектура БД](DB_ARCHITECTURE.md)
- [Модульная платформа](MODULE_PLATFORM.md)
- [Разработка модулей](MODULE_DEVELOPMENT.md)
- [Изоляция runtime модулей](MODULE_RUNTIME_ISOLATION_1.0.md)
- [RBAC и границы доступа](RBAC.md)
- [Системные требования](SYSTEM_REQUIREMENTS.md)
- [Контракт производительности на 1000 активных пользователей](PERFORMANCE_1000_USERS.md)

## План развития

- [Дорожная карта](ROADMAP.md)
- [Банк идей и отложенных направлений](PRODUCT_BACKLOG.md)
- [1.1 — Полный рефакторинг под PHP 8.2](plans/1.1-php82-refactor.md)
- [1.1 — Календарь и ежедневник](plans/1.1-calendar.md)
- [1.1 — Общая система уведомлений](plans/1.1-notifications.md)
- [1.2 — Единый расширенный цикл](plans/1.2-unified-cycle.md)
- [1.2 — Дефекты](plans/1.2-defects.md)
- [1.2 — Наряды и допуски](plans/1.2-work-permits.md)
- [1.2 — Messenger E2EE](plans/1.2-messenger-e2ee.md)
- [1.2 — Файловые пространства](plans/1.2-filespaces.md)
- [План Нарядов и допусков: исторический объём 1.2, остаток в 1.3](plans/1.2-work-permits.md)
- [1.4 — Общий медиаслой](plans/1.4-media.md)
- [1.5 — CodeExplorer / Workspace IDE](plans/1.5-code-explorer.md)
- [1.6 — Офисный контур](plans/1.6-office.md)

## Релизы и приёмка

- [Проверка готовности 1.2.0: блокеры и доказательства](audits/2026-10-20-release-readiness-12.md)
- [Единый обязательный объём 1.2](plans/1.2-unified-cycle.md)
- [Последний опубликованный релиз 1.1.0](releases/v1.1.0.md)

- [Workspace Organizer 1.0.16](releases/v1.0.16.md)
- [Статус линии 1.0.x](RELEASE_STATUS_1.0.md)
- [Исторический контракт приёмки 1.0.x](RELEASE_ACCEPTANCE.md)
- [Исторические доказательства приёмки 1.0.x](RELEASE_EVIDENCE.md)
- [Исторические правила релизных веток 1.0.x](RELEASE_GOVERNANCE.md)
- [Windows / OSPanel: эксплуатационная проверка 1.0.16](WINDOWS_OSPANEL_ACCEPTANCE_1.0.16.md)
- [История выпусков](releases/)

## Исторические документы

Старые планы 0.12–0.14, промежуточные аудиты, beta-hardening и планы отдельных переработок сохранены как свидетельства развития, но не являются текущим списком задач.

Полный перечень и правила чтения: [ARCHIVE.md](ARCHIVE.md). История специальных переходов старого updater: [UPDATER_HISTORY.md](UPDATER_HISTORY.md).
