<?php
declare(strict_types=1);

namespace App\Services {
    // На изолированном стенде политика не ограничивает число задач.
    // Реальная проверка ролей выполняется существующим платформенным тестом.
    final class RolePolicyService {
        public function effectiveValue(int $user, string $module, string $key): int {
            return 0;
        }
    }
}

namespace Core {
    // Только HTTP-граница изолирована; контроллер, ORM и транзакции работают с реальной БД.
    class Controller {}
    final class Request {
        public function __construct(private int $user, private array $data) {}
        public function session(string $key, mixed $default = null): mixed {
            return $key === 'user_id' ? $this->user : $default;
        }
        public function post(string $key, mixed $default = null): mixed {
            return $this->data[$key] ?? $default;
        }
        public function server(string $key, mixed $default = null): mixed { return $default; }
    }
    final class Router {
        public static array $redirects = [];
        public static function getInstance(): self { return new self(); }
        public function redirect(string $to, string $type = 'name', array $params = []): void {
            self::$redirects[] = [$to, $type, $params];
        }
    }
}

namespace {
    require_once dirname(__DIR__, 2) . '/core/RuntimeAutoloader.php';
    Core\RuntimeAutoloader::register(dirname(__DIR__, 2));
    require_once dirname(__DIR__, 2) . '/core/DatabaseManager.php';
    require_once dirname(__DIR__, 2) . '/core/MutationCommandStore.php';
    require_once dirname(__DIR__, 2) . '/modules/tasks/services/TaskApiCreateService.php';
    require_once dirname(__DIR__, 2) . '/modules/tasks/services/TaskVersionMutationService.php';
    require_once dirname(__DIR__, 2) . '/modules/tasks/controllers/TaskController.php';
    require_once dirname(__DIR__, 2) . '/modules/tasks/TasksCapability.php';

    use App\Services\Tasks\TaskVersionMutationService;
    use Core\DatabaseManager;
    use Modules\Tasks\TaskApiCreateService;

    $name = getenv('TEST_DB_NAME') ?: '';
    if (!str_contains(strtolower($name), 'test')) {
        throw new RuntimeException('Требуется изолированная тестовая база');
    }
    $db = DatabaseManager::forConnection(new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            getenv('TEST_DB_HOST') ?: '127.0.0.1',
            (int) (getenv('TEST_DB_PORT') ?: 3306), $name),
        getenv('TEST_DB_USER') ?: 'workspace',
        getenv('TEST_DB_PASS') ?: 'workspace',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    ));

    function ensure(bool $value, string $message): void {
        if (!$value) throw new RuntimeException('Tasks API: ' . $message);
    }

    try {
        $db->execute("CREATE TABLE users (
            id INT PRIMARY KEY, uid VARCHAR(64) NULL, username VARCHAR(64) NULL,
            firstname VARCHAR(64) NULL, lastname VARCHAR(64) NULL, avatar VARCHAR(255) NULL, role INT NULL,
            is_active TINYINT NOT NULL DEFAULT 1,
            account_status VARCHAR(24) NOT NULL DEFAULT 'active', anonymized_at DATETIME NULL
        ) ENGINE=InnoDB");
        $db->execute('INSERT INTO users (id) VALUES (11),(12)');
        $db->execute('CREATE TABLE roles (id INT PRIMARY KEY, code VARCHAR(64) NOT NULL UNIQUE) ENGINE=InnoDB');
        $db->execute('CREATE TABLE permissions (id INT PRIMARY KEY, code VARCHAR(96) NOT NULL UNIQUE) ENGINE=InnoDB');
        $db->execute('CREATE TABLE user_roles (user_id INT NOT NULL, role_id INT NOT NULL,
            PRIMARY KEY (user_id,role_id)) ENGINE=InnoDB');
        $db->execute('CREATE TABLE role_permissions (role_id INT NOT NULL, permission_id INT NOT NULL,
            PRIMARY KEY (role_id,permission_id)) ENGINE=InnoDB');
        $db->execute("INSERT INTO roles VALUES (1,'user')");
        $db->execute("INSERT INTO permissions VALUES (1,'tasks.use')");
        $db->execute('INSERT INTO user_roles VALUES (11,1)');
        $db->execute('INSERT INTO role_permissions VALUES (1,1)');
        $db->execute('CREATE TABLE tasks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            uid CHAR(32) NOT NULL UNIQUE,
            user_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT NULL,
            status VARCHAR(24) NOT NULL DEFAULT "pending",
            priority VARCHAR(24) NOT NULL DEFAULT "medium",
            due_date DATETIME NULL, completed_at DATETIME NULL,
            archived_at DATETIME NULL, is_deleted TINYINT NOT NULL DEFAULT 0,
            is_profile_public TINYINT NOT NULL DEFAULT 0,
            deleted_at DATETIME NULL, version BIGINT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB');
        $ddl = file_get_contents(dirname(__DIR__, 2) . '/database/migrations/20261017_mutation_commands.sql');
        ensure(is_string($ddl), 'нет платформенного журнала');
        $db->execute(substr($ddl, strpos($ddl, 'CREATE TABLE')));
        $creator = new TaskApiCreateService($db);
        $created = $creator->create(11, 'task-create-command-001', ['title' => 'Новая задача', 'priority' => 'high']);
        $repeat = $creator->create(11, 'task-create-command-001', ['priority' => 'high', 'title' => 'Новая задача']);
        ensure(($created['success'] ?? false) && ($repeat['replayed'] ?? false), 'повтор создания не идемпотентен');
        ensure($created['task_uid'] === $repeat['task_uid'], 'повтор выдал второй UID');
        ensure((int) $db->fetchValue('SELECT COUNT(*) FROM tasks') === 1, 'создалась вторая задача');

        $mutator = new TaskVersionMutationService($db);
        $updated = $mutator->mutateOwned(11, $created['task_uid'], 1, 'task-update-command-001',
            'task.api.update', ['title' => 'Исправлено']);
        ensure($updated['version'] === 2, 'не повысилась версия');
        $repeated = $mutator->mutateOwned(11, $created['task_uid'], 1, 'task-update-command-001',
            'task.api.update', ['title' => 'Исправлено']);
        ensure($repeated['replayed'] === true && $repeated['version'] === 2, 'повтор изменения не сохранён');

        $conflict = $mutator->mutateOwned(11, $created['task_uid'], 1,
            'task-update-command-002', 'task.api.update', ['title' => 'Устарело']);
        ensure($conflict['error'] === 'version_conflict', 'нет конфликта версии');
        ensure($db->fetchValue('SELECT title FROM tasks WHERE uid=:uid',
            [':uid' => $created['task_uid']]) === 'Исправлено', 'конфликт изменил данные');
        $denied = false;
        try {
            $mutator->mutateOwned(12, $created['task_uid'], 2,
                'task-update-command-003', 'task.api.update', ['title' => 'Чужое']);
        } catch (RuntimeException) {
            $denied = true;
        }
        ensure($denied, 'можно изменить чужую задачу');

        // Внешняя команда смены состояния обязана сохранять историю версий и
        // проставлять время завершения на сервере, а не доверять клиенту.
        $finished = $mutator->mutateOwned(11, $created['task_uid'], 2,
            'task-status-command-001', 'task.api.update', ['status' => 'completed']);
        ensure(($finished['success'] ?? false) && $finished['version'] === 3,
            'внешний API не завершил личную задачу');
        $finishedAt = $db->fetchValue('SELECT completed_at FROM tasks WHERE uid=:uid',
            [':uid' => $created['task_uid']]);
        ensure(is_string($finishedAt) && $finishedAt !== '', 'отсутствует время завершения');
        $finishedAgain = $mutator->mutateOwned(11, $created['task_uid'], 2,
            'task-status-command-001', 'task.api.update', ['status' => 'completed']);
        ensure($finishedAgain['replayed'] === true && $finishedAgain['version'] === 3,
            'повтор завершения изменил версию');
        $completeAgain = $mutator->mutateOwned(11, $created['task_uid'], 3,
            'task-status-command-002', 'task.api.update', ['status' => 'completed']);
        ensure($completeAgain['version'] === 4 && $db->fetchValue(
            'SELECT completed_at FROM tasks WHERE uid=:uid', [':uid' => $created['task_uid']]
        ) === $finishedAt, 'повторная фиксация состояния подменила дату завершения');
        $returned = $mutator->mutateOwned(11, $created['task_uid'], 4,
            'task-status-command-003', 'task.api.update', ['status' => 'in_progress']);
        ensure($returned['version'] === 5 && $db->fetchValue(
            'SELECT completed_at FROM tasks WHERE uid=:uid', [':uid' => $created['task_uid']]
        ) === null, 'возврат задачи в работу не очистил завершение');


        $db->execute('UPDATE tasks SET archived_at=NOW() WHERE uid=:uid',
            [':uid' => $created['task_uid']]);
        $archiveDenied = false;
        try {
            $mutator->mutateOwned(11, $created['task_uid'], 5,
                'task-status-command-004', 'task.api.update', ['status' => 'completed']);
        } catch (RuntimeException $e) {
            $archiveDenied = str_contains($e->getMessage(), 'недоступна');
        }
        ensure($archiveDenied, 'внешний API обошёл архив задачи');

        $db->execute('UPDATE tasks SET archived_at=NULL,is_deleted=1 WHERE uid=:uid',
            [':uid' => $created['task_uid']]);
        $deletedDenied = false;
        try {
            $mutator->mutateOwned(11, $created['task_uid'], 5,
                'task-status-command-005', 'task.api.update', ['title' => 'Изменение удалённого']);
        } catch (RuntimeException $e) {
            $deletedDenied = str_contains($e->getMessage(), 'недоступна');
        }
        ensure($deletedDenied, 'внешний API изменил удалённую задачу');

        // Внешний и автономный API используют один предметный валидатор.
        ensure(TaskVersionMutationService::normalizeApiChanges(['status' => 'review']) === ['status' => 'review'],
            'общий валидатор не принимает разрешённое состояние');
        foreach ([['status' => 'hidden'], ['completed_at' => '2026-12-14 12:00:00'], []] as $invalidChanges) {
            $deniedChanges = false;
            try {
                TaskVersionMutationService::normalizeApiChanges($invalidChanges);
            } catch (InvalidArgumentException) {
                $deniedChanges = true;
            }
            ensure($deniedChanges, 'общий валидатор принял недопустимые изменения');
        }

        // Старые квитанции создания и изменения не открывают удалённый объект.
        foreach ([
            static fn () => $creator->create(11, 'task-create-command-001', ['title' => 'Новая задача', 'priority' => 'high']),
            static fn () => $mutator->mutateOwned(11, $created['task_uid'], 1, 'task-update-command-001',
                'task.api.update', ['title' => 'Исправлено']),
        ] as $replay) {
            $deniedReplay = false;
            try { $replay(); } catch (RuntimeException|DomainException) { $deniedReplay = true; }
            ensure($deniedReplay, 'квитанция раскрыла удалённую задачу');
        }
        $db->execute('UPDATE tasks SET is_deleted=0,user_id=12 WHERE uid=:uid', [':uid'=>$created['task_uid']]);
        try {
            $creator->create(11, 'task-create-command-001', ['title' => 'Новая задача', 'priority' => 'high']);
            throw new LogicException('повтор раскрыл задачу другого владельца');
        } catch (DomainException $error) {
            ensure($error->getCode() === 404, 'неверный отказ бывшему владельцу');
        }

        $collision = false;
        try {
            $creator->create(11, 'task-create-command-001', ['title' => 'Иной запрос']);
        } catch (InvalidArgumentException) {
            $collision = true;
        }
        ensure($collision, 'один command_id принят для другого содержимого');

        $beforeTaskCount = (int) $db->fetchValue('SELECT COUNT(*) FROM tasks');
        // CHECK отклоняет завершение квитанции, не требуя SUPER при включённом binlog.
        $db->execute("ALTER TABLE mutation_commands ADD CONSTRAINT reject_search_create_receipt
            CHECK (command_id <> 'search-create-rollback-001' OR status <> 'applied')");
        try {
            $failed = false;
            try {
                $creator->create(11, 'search-create-rollback-001', ['title' => 'Откатываемое создание']);
            } catch (PDOException $error) {
                $failed = (int) ($error->errorInfo[1] ?? 0) === 3819
                    && str_contains($error->getMessage(), 'reject_search_create_receipt');
            }
            ensure($failed && !$db->inTransaction()
                && (int) $db->fetchValue('SELECT COUNT(*) FROM tasks') === $beforeTaskCount
                && $db->fetchValue('SELECT id FROM mutation_commands WHERE command_id=:command',
                    [':command' => 'search-create-rollback-001']) === null,
                'отказ квитанции не откатил создание');
        } finally {
            $db->execute('ALTER TABLE mutation_commands DROP CHECK reject_search_create_receipt');
        }
        $retryCreate = $creator->create(11, 'search-create-rollback-001', ['title' => 'Откатываемое создание']);
        ensure(($retryCreate['success'] ?? false)
            && (int) $db->fetchValue('SELECT COUNT(*) FROM tasks') === $beforeTaskCount + 1,
            'повтор после отката не создал ровно одну задачу');
        $createReplay = $creator->create(11, 'search-create-rollback-001', ['title' => 'Откатываемое создание']);
        ensure($createReplay['replayed'] === true && $createReplay['task_uid'] === $retryCreate['task_uid']
            && (int) $db->fetchValue('SELECT COUNT(*) FROM tasks') === $beforeTaskCount + 1,
            'повтор после отката не должен создать вторую задачу');
        echo "Tasks: создание через API, повтор и откат подтверждены\n";

        // Версионный путь изменения личной задачи: только изменение видимого заголовка.
        $searchTask = $creator->create(11, 'search-source-create-001', ['title' => 'Исходный заголовок']);
        $searchUid = $searchTask['task_uid'];
        $mutateSearch = static fn (int $version, string $action, array $changes): array => $mutator->mutateOwned(
            11, $searchUid, $version, 'search-source-change-' . $version, $action, $changes);
        $expectSource = static function (int $version, string $action, array $changes, ?string $title) use (
            $mutateSearch, $db, $searchUid
        ): void {
            $result = $mutateSearch($version, $action, $changes);
            ensure(($result['success'] ?? false) && $result['version'] === $version + 1
                && $db->fetchValue(
                    'SELECT title FROM tasks WHERE uid=:uid AND user_id=11 AND is_deleted=0 AND archived_at IS NULL',
                    [':uid' => $searchUid]) === $title, 'неверный видимый источник: ' . $action);
        };
        $expectSource(1, 'task.update', ['title' => 'Исходный заголовок'], 'Исходный заголовок');
        $expectSource(2, 'task.update', ['description' => 'Закрытое описание'], 'Исходный заголовок');
        $expectSource(3, 'task.update', ['title' => 'Новый заголовок'], 'Новый заголовок');
        $expectSource(4, 'task.archive', ['archived_at' => '2026-12-16 12:00:00'], null);
        $expectSource(5, 'task.update', ['title' => 'Заголовок в архиве'], null);
        $expectSource(6, 'task.restore', ['archived_at' => null], 'Заголовок в архиве');
        $db->beginTransaction();
        try {
            $offline = $mutator->mutateOffline(11, $searchUid, 7, 'search-source-offline-001',
                ['title' => 'Откатываемый заголовок']);
            ensure($offline['success'] && $offline['applied_version'] === 8
                && $db->fetchValue('SELECT title FROM tasks WHERE uid=:uid', [':uid' => $searchUid]) === 'Откатываемый заголовок',
                'автономное изменение не сохранило заголовок в транзакции');
        } finally {
            $db->endTransaction(false);
        }
        $restored = $db->fetchOne('SELECT title,version FROM tasks WHERE uid=:uid', [':uid' => $searchUid]);
        ensure($restored['title'] === 'Заголовок в архиве' && (int) $restored['version'] === 7
            && $db->fetchValue(
                'SELECT id FROM mutation_commands WHERE command_id=:command',
                [':command' => 'search-source-offline-001']) === null, 'откат оставил заголовок или квитанцию');
        $expectSource(7, 'task.delete', ['is_deleted' => 1, 'deleted_at' => '2026-12-16 12:00:00'], null);
        $deleteReplay = $mutateSearch(7, 'task.delete', ['is_deleted' => 1, 'deleted_at' => '2026-12-16 12:00:00']);
        ensure($deleteReplay['replayed'] === true && (int) $db->fetchValue('SELECT version FROM tasks WHERE uid=:uid', [':uid' => $searchUid]) === 8,
            'повтор удаления изменил версию задачи');
        // Веб-контроллер использует тот же реальный менеджер и изолированное соединение.
        $instance = new ReflectionProperty(DatabaseManager::class, 'instance');
        $instance->setValue(null, $db);
        $web = new \App\Controllers\TaskController();
        $webInput = ['title' => '  Веб   задача  ', 'description' => 'Описание',
            'status' => 'completed', 'priority' => 'high', 'due_date' => '2026-12-16T12:00'];
        $webCount = (int) $db->fetchValue('SELECT COUNT(*) FROM tasks');
        $web->create(new Core\Request(11, $webInput));
        $webRow = $db->fetchOne("SELECT * FROM tasks WHERE user_id=11 AND title='Веб задача'");
        ensure($webRow !== null && $webRow['description'] === 'Описание' && $webRow['status'] === 'completed'
            && $webRow['priority'] === 'high' && $webRow['completed_at'] !== null
            && $webRow['due_date'] === '2026-12-16 12:00:00' && (int) $webRow['is_deleted'] === 0
            && (int) $db->fetchValue('SELECT COUNT(*) FROM tasks') === $webCount + 1
            && Core\Router::$redirects === [['tasks', 'name', []]], 'веб-создание нарушило форму или редирект');

        $db->execute("ALTER TABLE tasks ADD CONSTRAINT reject_web_title
            CHECK (title <> 'Откатываемая веб задача')");
        try {
            $failed = false;
            try {
                $web->create(new Core\Request(11, ['title' => 'Откатываемая веб задача']));
            } catch (PDOException $error) {
                $failed = (int) ($error->errorInfo[1] ?? 0) === 3819
                    && str_contains($error->getMessage(), 'reject_web_title');
            }
            ensure($failed && !$db->inTransaction()
                && (int) $db->fetchValue('SELECT COUNT(*) FROM tasks') === $webCount + 1
                && Core\Router::$redirects === [['tasks', 'name', []]], 'отказ записи не откатил веб-создание');
        } finally {
            $db->execute('ALTER TABLE tasks DROP CHECK reject_web_title');
            $instance->setValue(null, null);
        }
        echo "Tasks: веб-создание, сохранение формы и откат подтверждены\n";
        // Межмодульный контракт: настоящий поставщик, ACL и БД без HTTP-двойников.
        $workspaceCreator = new \Modules\Tasks\TasksCapability($db);
        $workspaceCount = (int) $db->fetchValue('SELECT COUNT(*) FROM tasks');
        $sourceDescription = "Описание\nИсточник: сообщение Messenger";
        $workspaceTask = $workspaceCreator->createWorkspaceTask(
            11, '  Задача   из сообщения  ', $sourceDescription, 'HIGH', '2026-12-16T12:00');
        $workspaceRow = $db->fetchOne('SELECT * FROM tasks WHERE uid=:uid', [':uid' => $workspaceTask['uid']]);
        ensure($workspaceRow !== null && (int) $workspaceRow['user_id'] === 11
            && $workspaceTask === ['uid' => $workspaceRow['uid'], 'title' => 'Задача из сообщения',
                'priority' => 'high', 'due_date' => '2026-12-16 12:00:00']
            && $workspaceRow['title'] === $workspaceTask['title'] && $workspaceRow['description'] === $sourceDescription
            && $workspaceRow['status'] === 'pending' && $workspaceRow['priority'] === 'high'
            && $workspaceRow['due_date'] === $workspaceTask['due_date'] && $workspaceRow['completed_at'] === null
            && (int) $workspaceRow['is_deleted'] === 0 && !$db->inTransaction(),
            'межмодульное создание изменило контракт или не сохранило задачу');
        try {
            $workspaceCreator->createWorkspaceTask(12, 'Без права', '');
            ensure(false, 'межмодульное создание обошло ACL');
        } catch (DomainException $error) {
            ensure($error->getCode() === 403, 'неверный отказ ACL');
        }
        $db->beginTransaction();
        try {
            $externalTask = $workspaceCreator->createWorkspaceTask(11, 'Внешняя транзакция', '');
            ensure($db->inTransaction()
                && $db->fetchValue('SELECT id FROM tasks WHERE uid=:uid', [':uid' => $externalTask['uid']]) !== null,
                'поставщик завершил внешнюю транзакцию или не сохранил задачу');
        } finally {
            $db->endTransaction(false);
        }

        ensure((int) $db->fetchValue('SELECT COUNT(*) FROM tasks') === $workspaceCount + 1,
            'откат внешней транзакции оставил задачу');

        $db->execute("ALTER TABLE tasks ADD CONSTRAINT reject_workspace_title
            CHECK (title <> 'Откатываемая межмодульная задача')");
        try {
            $failed = false;
            try {
                $workspaceCreator->createWorkspaceTask(11, 'Откатываемая межмодульная задача', '');
            } catch (PDOException $error) {
                $failed = (int) ($error->errorInfo[1] ?? 0) === 3819
                    && str_contains($error->getMessage(), 'reject_workspace_title');
            }
            ensure($failed && !$db->inTransaction()
                && (int) $db->fetchValue('SELECT COUNT(*) FROM tasks') === $workspaceCount + 1,
                'отказ записи не откатил межмодульное создание');
        } finally {
            $db->execute('ALTER TABLE tasks DROP CHECK reject_workspace_title');
        }
        echo "Tasks: межмодульное создание, ACL, внешняя транзакция и откат подтверждены\n";

        echo "Tasks: версионная запись, повтор, архив, восстановление и откат подтверждены\n";
        echo "Tasks API: создание, статусы, версии, даты завершения, повтор, архив и владельцы проверены\n";
    } finally {
        $db->execute('DROP TABLE IF EXISTS mutation_commands');
        $db->execute('DROP TABLE IF EXISTS tasks');
        $db->execute('DROP TABLE IF EXISTS role_permissions');
        $db->execute('DROP TABLE IF EXISTS user_roles');
        $db->execute('DROP TABLE IF EXISTS permissions');
        $db->execute('DROP TABLE IF EXISTS roles');
        $db->execute('DROP TABLE IF EXISTS users');
    }
}
