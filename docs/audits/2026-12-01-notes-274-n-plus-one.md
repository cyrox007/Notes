# #274 — аудит N+1 пользовательских списков и вложенных связей

Основа: `5f5bcfd0b68334d3fa716335f5faa073a9e9de70`. Область: только повторные чтения, вызванные увеличением числа объектов списка. Не меняем индексы, размеры страниц, транзакции записи, правила ACL.

| Модуль | Проверенные чтения / существующая реализация | Решение |
|---|---|---|
| Notes | NoteController::index, edit, NoteModel, представления и NotesCapability: списки метаданных, вложения одной заметки, публикации | Списки не вызывают геттеры связей для каждой строки |
| Tasks | TaskController::hydrateTaskRelations, TaskBoardService::listTasks, TaskReadApiService, TaskAssigneeQueueService, TaskBoardOperationalSummary, контроллеры досок | Подзадачи/категории и исполнители загружаются пакетно; три фиксированные временные группы — не N+1 |
| Files | FileController, FileShareService, FileSpaceFolderService::browse, FileSpaceAccessService::childrenRights, FileSpaceObjectService::trash | Корзина проверяла права/версию каждого различного родителя отдельно. Пакетное чтение предков и ACL, единый алгоритм наследования. Обычная выдача уже пакетная |
| Calendar | CalendarEventService, CalendarTimeBlockService, CalendarAgendaService, CalendarLinkService | Связи разрешались по одной; группировка по типам, пакетные провайдеры Notes, Tasks, Files с прежней проверкой доступа |
| Messenger | MessengerService::listDialogs/getMessages/participantsForDialogIds/hydrateMessage, MessengerSearchService, MessengerReactionService, MessengerReceiptService, MessengerLongPollService, групповые списки | Участники, реакции, отправители и ответы уже пакетные; расшифровка не обращается к БД |
| Дефекты | DefectRegistryService, DefectReportService, DefectReferenceService, DefectHistoryService, API | JOIN и агрегации; SELECT для каждой службы при изменении назначения относится к записи, не к выдаче списка |
| Наряды | WorkPermitDraftService, WorkPermitReferenceService, WorkPermitTemplateService, WorkPermitCrewService, WorkPermitChangeService, WorkPermitIssuanceService, WorkPermitDailyService, WorkPermitClosureService, WorkPermitSafetyAuthorizationService, контроллер | История изменений бригады: отдельный SELECT на каждую ревизию. Один JOIN по документу, группировка снимков по revision_id, исходный порядок |
| Profile | UserDirectoryController, ProfilePublicationService, ProfileMetricsService, ProfileCustomFieldsService, поставщики публикаций | Фиксированный набор провайдеров, не запрос на каждую запись |
| Admin | AdminUserService::decorateUsers, RoleManagementService, ModuleManagementService, административные контроллеры | Роли и привилегии пакетно; lifecycleFor использует уже загруженный реестр |
| Общие службы | WorkspaceHomeSummary, DatabaseNotificationCenter, NotificationActionAvailability, DatabaseNotificationPreferences, NotificationDeliveryReviewQueue | Пакетные связи уведомлений; фиксированный состав возможностей. Коррелированные подзапросы исследовать отдельно планами выполнения |

## Проверки

В существующем MySQL-тесте нагрузочного контура используем те же три синтетических пользователя и схемы с обоими DBPREFIX. Счётчик DatabaseManager::getQueryStats сравнивает малую и большую выдачу; отдельно измеряется последовательный эквивалент прежнего алгоритма. Для Calendar проверяются порядок, регистр UID, недоступные и удалённые цели, отсутствие capability, блокировка пользователя и чужое событие. Для нарядов — пустая история, пустая ревизия, точное равенство старой формы снимка, границы документа и отказ чужому пользователю. Для Files — различные родители, порядок корзины, совпадение версии с одиночным чтением, запреты наследования, закрытые/удалённые предки, корень и отсутствие ACL.

Глубина отдельного пути, пакетное сканирование скрытых узлов, последовательные операции записи и фиксированный набор модулей не являются N+1 пользовательского списка. Их не переписываем в этой задаче. Не подменять полные стендовые измерения CI.
