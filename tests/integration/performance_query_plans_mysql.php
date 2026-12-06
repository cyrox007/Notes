<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/CliRuntime.php';
$root = \Core\CliRuntime::loadEnvironment();
\Core\CliRuntime::registerAutoloader($root);
require_once $root . '/tools/performance/QueryPlans.php';

function checkPlans(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** Проверяем именно существующие CLI-команды, а не их копии в тесте. */
function runPlanCommand(string $root, array $arguments, int $expected = 0): string
{
    $error = tempnam(sys_get_temp_dir(), 'perf-plan-stderr-');
    try {
        $process = proc_open([PHP_BINARY, ...$arguments], [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $error, 'w'],
        ], $pipes, $root);
        checkPlans(is_resource($process), 'Не запущена CLI-команда');
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        if ($status !== $expected) {
            // Все данные и ключи этого теста одноразовые; не печатаем целый JSON.
            throw new RuntimeException('Код CLI ' . $status . ', ожидался ' . $expected . ': '
                . substr((string) file_get_contents($error), 0, 3000) . ' '
                . substr((string) $output, 0, 2000));
        }
        return (string) $output;
    } finally {
        unlink($error);
    }
}

/** Измеряем штатный счётчик менеджера, а не число строк в плане SQL. */
function measuredReads(\Core\DatabaseManager $db, callable $read): array
{
    $before = $db->getQueryStats()['total_queries'];
    $result = $read();
    return [$result, $db->getQueryStats()['total_queries'] - $before];
}

function checkCalendarLinkGrowth(string $root, \Core\DatabaseManager $db, int $owner, int $outsider): void
{
    require_once $root . '/modules/calendar/services/CalendarLinkService.php';
    require_once $root . '/modules/notes/NotesCalendarLinkProvider.php';
    require_once $root . '/modules/tasks/TasksCalendarLinkProvider.php';
    require_once $root . '/modules/files/FilesCalendarLinkProvider.php';
    $registry = new \Core\ModuleCapabilityRegistry();
    $providers = [
        'note' => new \Modules\Notes\NotesCalendarLinkProvider($db),
        'task' => new \Modules\Tasks\TasksCalendarLinkProvider($db),
        'file' => new \Modules\Files\FilesCalendarLinkProvider($db),
    ];
    $modules = ['note' => 'notes', 'task' => 'tasks', 'file' => 'files'];
    foreach ($providers as $type => $provider) {
        $registry->register($modules[$type], 'workspace.' . $modules[$type] . '.calendar-links', $provider);
    }
    $registry->seal();
    $service = new \Modules\Calendar\Services\CalendarLinkService($db, $registry);
    $source = (string) $db->fetchValue(
        "SELECT uid FROM calendar_events WHERE owner_user_id=? AND status='active' ORDER BY id LIMIT 1", [$owner]
    );
    checkPlans($source !== '', 'Нет синтетического события для связей');
    $uids = [
        'note' => array_column($db->fetchAll('SELECT uid FROM notes WHERE user_id=? AND is_deleted=0 ORDER BY id LIMIT 7', [$owner]), 'uid'),
        'task' => array_column($db->fetchAll('SELECT uid FROM tasks WHERE user_id=? AND is_deleted=0 ORDER BY id LIMIT 6', [$owner]), 'uid'),
        'file' => array_column($db->fetchAll("SELECT uid FROM user_files WHERE user_id=? AND is_deleted=0 AND type<>'folder' ORDER BY id LIMIT 6", [$owner]), 'uid'),
    ];
    checkPlans(count($uids['note']) === 7 && count($uids['task']) === 6 && count($uids['file']) === 6, 'Недостаточно целей Calendar');
    $uids['note'][0] = strtoupper($uids['note'][0]);
    $small = [];
    $large = [];
    // Чередуем типы, чтобы проверять именно исходный порядок, не порядок групп.
    for ($i = 0; $i < 6; ++$i) {
        foreach (['note','task','file'] as $type) {
            $entry = ['type' => $type, 'uid' => $uids[$type][$i]];
            $large[] = $entry;
            if ($i === 0) {
                $small[] = $entry;
            }
        }
    }

    $service->replaceLinks($owner, 'event', $source, $small);
    [$smallRows, $smallCount] = measuredReads($db, fn () => $service->linksForItem($owner, 'event', $source));
    $service->replaceLinks($owner, 'event', $source, $large);
    [$largeRows, $largeCount] = measuredReads($db, fn () => $service->linksForItem($owner, 'event', $source));
    // Эталон прежнего последовательного алгоритма: один разрешающий вызов
    // поставщика на каждую связь, плюс два чтения самого Calendar.
    [$serial, $serialCount] = measuredReads($db, function () use ($large, $providers, $owner): array {
        $result = [];
        foreach ($large as $link) {
            $result[] = $providers[$link['type']]->resolveCalendarLinkTarget($owner, $link['uid']);
        }
        return $result;
    });
    checkPlans(count($smallRows) === 3 && count($largeRows) === 18
        && $smallCount === $largeCount && $largeCount < $serialCount + 2,
        'Calendar: число SQL растёт с числом связей: ' . $smallCount . '/' . $largeCount);
    foreach ($largeRows as $i => $row) {
        checkPlans($row['type'] === $large[$i]['type'] && $row['uid'] === $large[$i]['uid']
            && $row['available'] === true && $row['title'] === $serial[$i]['title']
            && $row['subtitle'] === $serial[$i]['subtitle'] && $row['href'] === $serial[$i]['href'],
            'Calendar: изменились порядок или метаданные связи');
    }

    $foreign = (string) $db->fetchValue('SELECT uid FROM notes WHERE user_id=? ORDER BY id LIMIT 1', [$outsider]);
    $folder = (string) $db->fetchValue("SELECT uid FROM user_files WHERE user_id=? AND type='folder' ORDER BY id LIMIT 1", [$owner]);
    $deleted = $uids['note'][6];
    $db->execute('UPDATE notes SET is_deleted=1 WHERE uid=? AND user_id=?', [$deleted, $owner]);
    try {
        $mixed = [...$small, ['type' => 'note','uid' => $foreign], ['type' => 'file','uid' => $folder],
            ['type' => 'note','uid' => $deleted], ['type' => 'task','uid' => str_repeat('0',32)]];
        $rows = $service->replaceLinks($owner, 'event', $source, $mixed);
        checkPlans(array_column($rows, 'available') === [true,true,true,false,false,false,false],
            'Calendar: чужая, удалённая, отсутствующая цель или папка стала доступной');
        foreach (array_slice($rows, 3) as $row) {
            checkPlans($row['href'] === null && $row['title'] === 'Связанный объект недоступен', 'Calendar: раскрыты закрытые метаданные');
        }
        $noProvider = new \Modules\Calendar\Services\CalendarLinkService($db, new \Core\ModuleCapabilityRegistry());
        checkPlans(!in_array(true, array_column($noProvider->linksForItem($owner, 'event', $source), 'available'), true),
            'Calendar: отсутствующая capability раскрывает метаданные');
        $db->execute("UPDATE users SET account_status='blocked' WHERE id=?", [$owner]);
        try {
            checkPlans(!in_array(true, array_column($service->linksForItem($owner, 'event', $source), 'available'), true),
                'Calendar: заблокированный пользователь получил метаданные');
        } finally {
            $db->execute("UPDATE users SET account_status='active' WHERE id=?", [$owner]);
        }
        try {
            $service->linksForItem($outsider, 'event', $source);
            throw new LogicException('Calendar: доступ к чужому событию разрешён');
        } catch (InvalidArgumentException) {
            // Ожидаемый отказ проверки владельца исходного события.
        }
    } finally {
        $db->execute('UPDATE notes SET is_deleted=0 WHERE uid=? AND user_id=?', [$deleted, $owner]);
        $service->replaceLinks($owner, 'event', $source, []);
    }
    echo 'N+1 Calendar: 3 связи=' . $smallCount . ', 18 связей=' . $largeCount
        . ', последовательный эквивалент для 18=' . ($serialCount + 2) . " SQL\n";
}

function checkCrewRevisionGrowth(string $root, \Core\DatabaseManager $db, int $owner, int $outsider): void
{
    require_once $root . '/modules/work-permits/services/WorkPermitChangeService.php';
    require_once $root . '/modules/work-permits/services/WorkPermitDraftService.php';
    $service = new \Modules\WorkPermits\Services\WorkPermitChangeService($db);
    $documents = array_column($db->fetchAll(
        'SELECT id FROM work_permit_documents WHERE created_by_user_id=? ORDER BY id LIMIT 2', [$owner]
    ), 'id');
    checkPlans(count($documents) === 2, 'Нет двух документов для истории бригад');
    [$document, $other] = array_map('intval', $documents);
    [$empty, $emptyCount] = measuredReads($db, fn () => $service->details($document));
    checkPlans($empty['crew_revisions'] === [] && $emptyCount === 2, 'Изменилось поведение пустой истории');

    $add = function (int $doc, int $version, bool $withMembers = true) use ($db): void {
        $db->execute(
            "INSERT INTO work_permit_crew_revisions(document_id,previous_version,changed_at,reason)
             VALUES (?, ?, '2026-10-30 12:00:00', 'Синтетический снимок истории')", [$doc, $version]
        );
        $id = (int) $db->lastInsertId();
        if ($withMembers) {
            // Обратный порядок вставки: выдача должна сохранить прежнюю сортировку.
            foreach ([['member',102,'Член 2'],['issuer',101,'Выдавший'],['member',101,'Член 1']] as [$role,$employee,$name]) {
                $db->execute(
                    'INSERT INTO work_permit_crew_revision_members(revision_id,role,employee_id,employee_name,electrical_group)
                     VALUES (?,?,?,?,?)', [$id,$role,$employee,$name . ' ' . $version,'IV']
                );
            }
        }
    };
    $add($document, 1);
    $add($other, 1);
    [$one, $oneCount] = measuredReads($db, fn () => $service->details($document));
    for ($i = 2; $i <= 20; ++$i) {
        $add($document, $i, $i !== 10);
    }
    [$many, $manyCount] = measuredReads($db, fn () => $service->details($document));
    // Сравнение с прежней формой: отдельный SELECT по каждой ревизии.
    [$serial, $serialCount] = measuredReads($db, function () use ($db, $document): array {
        $revisions = $db->fetchAll(
            'SELECT id,previous_version,changed_at,reason FROM work_permit_crew_revisions WHERE document_id=? ORDER BY id ASC', [$document]
        );
        foreach ($revisions as &$revision) {
            $revision['members'] = $db->fetchAll(
                'SELECT role,employee_id,employee_name,electrical_group FROM work_permit_crew_revision_members
                 WHERE revision_id=? ORDER BY role,employee_id', [$revision['id']]
            );
        }
        unset($revision);
        return $revisions;
    });
    checkPlans($oneCount === 3 && $manyCount === $oneCount && $serialCount + 1 === 22,
        'Наряды: число SQL зависит от числа ревизий');
    checkPlans(count($one['crew_revisions']) === 1 && count($many['crew_revisions']) === 20
        && $many['crew_revisions'] === $serial && $many['crew_revisions'][9]['members'] === []
        && count($service->details($other)['crew_revisions']) === 1,
        'Наряды: изменились порядок, история или граница документа');
    $drafts = new \Modules\WorkPermits\Services\WorkPermitDraftService($db);
    checkPlans($drafts->detail($document, $outsider) === null, 'Наряды: чужой документ стал доступным');
    echo 'N+1 Наряды: 1 ревизия=' . $oneCount . ', 20 ревизий=' . $manyCount
        . ', последовательный эквивалент для 20=' . ($serialCount + 1) . " SQL\n";
}

function checkTrashGrowth(string $root, \Core\DatabaseManager $db, int $owner, int $outsider): void
{
    require_once $root . '/modules/files/services/FileSpaceAccessService.php';
    require_once $root . '/modules/files/services/FileSpaceObjectService.php';
    $access = new \App\Services\Files\FileSpaceAccessService($db);
    $objects = new \App\Services\Files\FileSpaceObjectService($db, $access);
    checkPlans(!$access->actor($owner)['is_admin'], 'Нужна проверка обычного пользователя Files');
    $space = $access->space();
    $spaceId = (int) $space['id'];
    $rule = function (string $scope, string $permission, string $effect) use ($db, $spaceId, $owner): void {
        $db->execute(
            "INSERT INTO file_space_acl(space_id,scope_key,subject_type,subject_id,permission_key,effect)
             VALUES (?,?,'user',?,?,?)", [$spaceId,$scope,$owner,$permission,$effect]
        );
    };
    $rule('space', 'view', 'allow');
    $rule('space', 'restore', 'allow');
    // Чужие правила на той же области и ненужные разрешения не должны
    // попасть в пакет или изменить результат проверки.
    $db->execute("INSERT INTO file_space_acl(space_id,scope_key,subject_type,subject_id,permission_key,effect)
        VALUES (?,'space','user',?,'restore','deny'),(?,'space','user',?,'upload','allow')",
        [$spaceId,$outsider,$spaceId,$owner]);
    $method = new ReflectionMethod($access, 'loadRules');
    $filtered = $method->invoke($access, $spaceId, ['space'], ['restore'], $access->actor($owner));
    checkPlans(count($filtered['space']['restore'] ?? []) === 1 && !isset($filtered['space']['upload']),
        'В пакет ACL попали чужие или ненужные правила');
    $db->execute("DELETE FROM file_space_acl WHERE space_id=? AND scope_key='space' AND subject_type='user' AND subject_id=? AND permission_key='restore'",[$spaceId,$outsider]);
    $add = function (?int $parent, string $name, int $version, bool $deleted = false) use ($db, $spaceId, $owner): int {
        $db->execute(
            "INSERT INTO file_space_nodes(uid,space_id,parent_id,node_type,name,created_by,version,is_deleted,deleted_at)
             VALUES (?,?,?,'folder',?,?,?,?,?)",
            [bin2hex(random_bytes(16)),$spaceId,$parent,$name,$owner,$version,$deleted ? 1 : 0,
                $deleted ? '2026-10-30 12:00:00' : null]
        );
        return (int) $db->lastInsertId();
    };
    $parents = [];
    $children = [];
    for ($i = 1; $i <= 20; ++$i) {
        $parents[] = $parent = $add(null, 'Папка корзины ' . $i, 10 + $i);
        $children[] = $add($parent, 'Удалённый объект ' . $i, 1, true);
        if ($i === 1) {
            [$one, $oneCount] = measuredReads($db, fn () => $objects->trash($owner));
            checkPlans(count($one) === 1, 'Нет первой записи корзины');
        }
    }
    [$many, $manyCount] = measuredReads($db, fn () => $objects->trash($owner));
    [$serial, $serialCount] = measuredReads($db, function () use ($access, $db, $parents, $owner): array {
        $versions = [];
        foreach ($parents as $id) {
            $rights = $access->decisions($owner, 'global', $id, ['view','restore']);
            if ($rights['view']['allowed'] && $rights['restore']['allowed']) {
                $versions[$id] = (int) $db->fetchValue("SELECT version FROM file_space_nodes WHERE id=? AND node_type='folder' AND is_deleted=0", [$id]);
            }
        }
        return $versions;
    });
    checkPlans(count($many) === 20 && $oneCount === $manyCount && $manyCount < $serialCount + 2,
        'Files: число запросов растёт с числом родительских папок');
    checkPlans(array_column($many, 'id') === array_reverse($children), 'Files: нарушен порядок корзины');
    foreach ($many as $item) {
        checkPlans($item['parent_version'] === $serial[$item['parent_id']], 'Files: версия родителя отличается от одиночной проверки');
    }

    $rule('node:' . $parents[19], 'restore', 'deny');
    $db->execute('UPDATE file_space_nodes SET inherit_acl=0 WHERE id=?', [$parents[18]]);
    $db->execute("UPDATE file_space_nodes SET is_deleted=1,deleted_at='2026-10-30 12:00:00' WHERE id=?", [$parents[17]]);
    $rule('node:' . $parents[16], 'view', 'deny');
    $nested = $add($parents[16], 'Вложенная папка закрытого предка', 31);
    $rule('node:' . $nested, 'view', 'allow');
    $rule('node:' . $nested, 'restore', 'allow');
    $nestedDeleted = $add($nested, 'Удалённый под закрытым предком', 1, true);
    $rootDeleted = $add(null, 'Удалённый объект корня', 1, true);
    $after = array_column($objects->trash($owner), null, 'id');
    foreach ([$children[19],$children[18],$children[17],$children[16],$nestedDeleted] as $id) {
        checkPlans(!isset($after[$id]), 'Files: недоступный объект раскрыт в корзине');
    }
    checkPlans(isset($after[$children[0]], $after[$rootDeleted])
        && $after[$rootDeleted]['parent_version'] === (int) $space['version'],
        'Files: исчезли разрешённые записи или версия корня');
    checkPlans($objects->trash($outsider) === [], 'Files: пользователь без ACL получил корзину');
    echo 'N+1 Files: 1 родитель=' . $oneCount . ', 20 родителей=' . $manyCount
        . ', последовательный эквивалент для 20=' . ($serialCount + 2) . " SQL\n";
}

/** Сравнение на одной и той же синтетической БД, без FORCE INDEX. */
function checkIndexPlans(string $root, \Core\DatabaseManager $db, PDO $admin, \Core\DatabasePrefix $namespace, array $command, string $fixture, string $credentials): void
{
    runPlanCommand($root, ['tools/performance/prepare-users.php', '--count=1200', '--prefix=' . $fixture, '--output=' . $credentials]);
    runPlanCommand($root, ['tools/performance/prepare-dataset.php', '--max-users=60', '--prefix=' . $fixture, '--large-registries=stand']);
    $space = (int) $db->fetchValue("SELECT id FROM file_spaces WHERE uid='global'");
    // Смешанный реестр активных и удалённых объектов; только одноразовая БД.
    $db->execute(
        "INSERT INTO file_space_nodes(uid,space_id,parent_id,node_type,name,created_by,is_deleted,deleted_at)
         SELECT MD5(CONCAT('index-trash:',uid)),space_id,NULL,node_type,name,created_by,1,
                DATE_SUB(UTC_TIMESTAMP(),INTERVAL MOD(id,720) HOUR)
         FROM file_space_nodes WHERE space_id=? AND is_deleted=0 ORDER BY id LIMIT 900", [$space]
    );
    $db->execute("UPDATE notes SET is_deleted=1 WHERE MOD(id,5)=0");
    $db->execute("UPDATE users SET is_active=0,account_status='inactive' WHERE MOD(id,10)=0");
    // У первых трёх владельцев сохраняем действующие учётные записи.
    $db->execute("UPDATE users SET is_active=1,account_status='active' WHERE LEFT(username,11)=? AND username IN (?,?,?)",
        [$fixture,$fixture.'0001',$fixture.'0002',$fixture.'0003']);
    $indexes = [
        ['users','idx_users_active_directory',['is_active','account_status','firstname','lastname','username','id'],
            '20261201_users_active_directory_index.sql'],
        ['file_space_nodes','idx_file_space_nodes_trash',['space_id','is_deleted','deleted_at','id'],
            '20261201_file_space_nodes_trash_index.sql'],
    ];
    $assertIndex = static function (string $physical, string $index, array $columns) use ($admin): void {
        $statement = $admin->prepare(
            'SELECT COLUMN_NAME FROM information_schema.statistics
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX'
        );
        $statement->execute([$physical,$index]);
        checkPlans($statement->fetchAll(PDO::FETCH_COLUMN) === $columns, 'Неверный состав индекса: ' . $index);
    };
    $snapshot = static function (string $physical) use ($admin): string {
        $rows = $admin->query('SELECT * FROM ' . $physical . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        return hash('sha256', serialize($rows));
    };
    $snapshots = [];
    $migrations = [];
    foreach ($indexes as [$table,$index,$columns,$migration]) {
        $physical = $namespace->name($table);
        // Каноническая чистая установка уже обязана содержать индекс.
        $assertIndex($physical,$index,$columns);
        $snapshots[$physical] = $snapshot($physical);
        // Только в одноразовой CI-БД воспроизводим схему перед обновлением.
        $admin->exec("ALTER TABLE {$physical} DROP INDEX {$index}");
        $admin->query("ANALYZE TABLE {$physical}")->fetchAll();
        $migrations[] = $root . '/database/migrations/' . $migration;
    }
    $before = json_decode(runPlanCommand($root, $command), true, 64, JSON_THROW_ON_ERROR);
    checkPlans($before['valid'], 'Не получены исходные планы');
    $config = \Core\Config::$db_connection;
    $installer = new \Core\InstallerDatabaseService();
    for ($i = 0; $i < 2; ++$i) {
        $installer->importSchemas($config['hostname'], (int) $config['port'], $config['database'],
            $config['username'], $config['password'], $migrations);
        foreach ($indexes as [$table,$index,$columns]) {
            $physical = $namespace->name($table);
            $assertIndex($physical,$index,$columns);
            checkPlans($snapshot($physical) === $snapshots[$physical], 'Миграция изменила данные: ' . $table);
            $admin->query("ANALYZE TABLE {$physical}")->fetchAll();
        }
    }
    $after = json_decode(runPlanCommand($root, $command), true, 64, JSON_THROW_ON_ERROR);
    checkPlans($after['valid'] && $before['table_rows'] === $after['table_rows']
        && $before['fixture_rows'] === $after['fixture_rows'], 'Планы не сопоставимы по набору данных');
    $expect = [
        'profile.directory' => ['idx_users_active_directory',40],
        'profile.search' => ['idx_users_active_directory',40],
        'tasks.board.people' => ['idx_users_active_directory',51],
        'files.global.trash' => ['idx_file_space_nodes_trash',300],
        'files.global.root' => ['idx_file_space_nodes_parent',80],
    ];
    foreach ($expect as $id => [$index,$limit]) {
        $previous = $before['cases'][$id]['actual'];
        $current = $after['cases'][$id]['actual'];
        $matched = array_values(array_filter($current, static fn (array $node): bool =>
            $node['executed'] && str_contains($node['operator'], 'using ' . $index)));
        checkPlans($matched !== [], 'Оптимизатор не выбрал ожидаемый индекс: ' . $id);
        checkPlans(!array_filter($current, static fn (array $node): bool => str_starts_with($node['operator'],'Sort')),
            'Лишняя сортировка: ' . $id);
        if ($limit !== null) {
            checkPlans($matched[0]['rows'] <= $limit && $matched[0]['loops'] === 1,
                'Просмотрено больше ожидаемого числа строк: ' . $id);
        }
        checkPlans($previous[0]['rows'] === $current[0]['rows'], 'Изменилось число результатов: ' . $id);
        echo 'INDEX_REGRESSION ' . json_encode(['case'=>$id,'before'=>$previous,'after'=>$current],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    }
    echo 'Индексы: чистая схема, две попытки миграции, сохранность данных и планы без FORCE INDEX подтверждены.' . PHP_EOL;
}

/** Проверяем границы пользовательских реестров на неизменном большом наборе. */
function checkPagedRegistries(string $root, \Core\DatabaseManager $db, int $owner, int $outsider): void
{
    require_once $root . '/modules/tasks/services/TaskBoardService.php';
    require_once $root . '/modules/files/services/FileShareService.php';
    $boards = new \App\Services\TaskBoardService($db);
    $access = new \App\Services\Files\FileSpaceAccessService($db);
    $objects = new \App\Services\Files\FileSpaceObjectService($db, $access);
    $spaceId = (int) $access->space()['id'];
    $allTrash = $db->fetchAll('SELECT id,parent_id FROM file_space_nodes WHERE space_id=? AND is_deleted=1 ORDER BY deleted_at DESC,id DESC', [$spaceId]);
    checkPlans(count($allTrash) > 300, 'Недостаточно данных корзины');
    $expectedTrash = [];
    foreach (array_chunk($allTrash, 300) as $batch) {
        $parents = $access->restoreContainerVersions($owner, array_values(array_unique(array_map(
            static fn(array $row): ?int => $row['parent_id'] === null ? null : (int) $row['parent_id'], $batch
        ), SORT_REGULAR)));
        foreach ($batch as $row) {
            $key = $row['parent_id'] === null ? 'root' : 'node:' . $row['parent_id'];
            if (isset($parents[$key])) $expectedTrash[] = (int) $row['id'];
        }
    }
    $trashIds = [];
    $offset = 0;
    do {
        $page = $objects->trashPage($owner, $offset);
        checkPlans(count($page['items']) <= 50, 'Переполнение страницы корзины');
        array_push($trashIds, ...array_column($page['items'], 'id'));
        $next = $page['next_offset'];
        checkPlans($next === null || $next > $offset, 'Цикл страниц корзины');
        $offset = $next;
    } while ($offset !== null);
    checkPlans($trashIds === $expectedTrash, 'Потеря, дубли или утечка ACL корзины');
    echo 'Корзина: ' . count($trashIds) . " доступных объектов без дублей.\n";
    require_once $root . '/modules/messenger/services/MessengerService.php';
    require_once $root . '/modules/messenger/handlers/MessengerCrypto.php';
    $ownerUid = (string) $db->fetchValue('SELECT uid FROM users WHERE id=?', [$owner]);
    $outsiderUid = (string) $db->fetchValue('SELECT uid FROM users WHERE id=?', [$outsider]);
    $sender = (int) $db->fetchValue('SELECT id FROM users WHERE id<>? AND id<>? AND is_active=1 ORDER BY id LIMIT 1',[$owner,$outsider]);
    checkPlans($sender > 0,'Нет синтетического отправителя');
    $mutedUid = '';
    for ($i = 0; $i < 110; $i++) {
        $uid = \Core\Uuid::v4();
        $db->execute("INSERT INTO dialogs(uid,type,name,created_by) VALUES (?,'group',?,?)", [$uid, 'Пагинация диалогов ' . $i, $owner]);
        $dialog = (int) $db->fetchValue('SELECT id FROM dialogs WHERE uid=?', [$uid]);
        $db->execute("INSERT INTO user_to_dialogs(dialog_id,user_id,role,archived_at,muted_until) VALUES (?,?,'owner',?,?)",
            [$dialog,$owner,$i < 55 ? '2026-10-30 12:00:00' : null,$i === 0 ? date('Y-m-d H:i:s',time()+3600) : null]);
        if ($i === 0) $mutedUid = $uid;
        // Больше одного пакета непрочитанных; отправитель должен иметь членство.
        $db->execute("INSERT INTO user_to_dialogs(dialog_id,user_id,role) VALUES (?,?,'member')",[$dialog,$sender]);
        $messageUid = \Core\Uuid::v4();
        $db->execute('INSERT INTO messages(uid,dialog_id,from_user_id,message) VALUES (?,?,?,?)',
            [$messageUid,$dialog,$sender,\App\Helpers\MessengerCrypto::encrypt('Проверка сводки '.$i,$messageUid)]);
    }
    $messenger = new \App\Services\MessengerService($db);
    $firstContacts = $messenger->contactPage($owner);
    $secondContacts = $messenger->contactPage($owner, 2);
    checkPlans(count($firstContacts['items']) === 50 && $firstContacts['next_page'] === 2
        && count($secondContacts['items']) === 50
        && !array_intersect(array_column($firstContacts['items'],'uid'),array_column($secondContacts['items'],'uid')),
        'Страницы контактов пересекаются или не ограничены');
    checkPlans(!in_array($ownerUid,array_column($firstContacts['items'],'uid'),true),'В справочнике присутствует сам пользователь');
    $needle = (string) $db->fetchValue('SELECT username FROM users WHERE id=?',[$outsider]);
    $found = $messenger->contactPage($owner,1,$needle);
    checkPlans(in_array($outsiderUid,array_column($found['items'],'uid'),true),'Контакт вне первой страницы не найден');
    echo "Контакты Messenger: серверный поиск, две страницы, исключение себя подтверждены.\n";
    $reference = $messenger->listDialogs($ownerUid);
    require_once $root . '/modules/messenger/services/MessengerDialogStateService.php';
    $stateService = new \App\Services\MessengerDialogStateService($db);
    $counts = $stateService->folderCounts($ownerUid);
    checkPlans($counts['active'] + $counts['archive'] === count($reference)
        && $counts['archive'] === count(array_filter($reference,static fn(array $d): bool => $d['archived_at'] !== null)),
        'SQL-счётчики папок отличаются от полной выдачи');
    $unreadFull = $messenger->listDialogs($ownerUid,null,51,'all',null,true);
    $compact = $messenger->notificationDialogs($ownerUid);
    $expectedCompact = array_map(static fn(array $row): array => array_intersect_key($row,
        array_flip(['uid','title','unread_count','last_message_preview','muted_until','muted'])), $unreadFull);
    checkPlans(count($compact) > 100 && $compact === $expectedCompact,'Сводка уведомлений отличается от полной выдачи или не проверен второй пакет');
    $muted = array_column($stateService->listStates($ownerUid,true),null,'dialog_uid');
    $compactByUid = array_column($compact,null,'uid');
    checkPlans(isset($muted[$mutedUid]) && $compactByUid[$mutedUid]['muted'] === true,
        'Непрочитанный чат с отключёнными уведомлениями потерял состояние');
    $preview = $messenger->dialogPage($ownerUid,0,'all','Проверка сводки 109');
    checkPlans(count($preview['items']) === 1 && $preview['items'][0]['last_message_preview'] === 'Проверка сводки 109',
        'Поиск по расшифрованному предпросмотру не работает');
    checkPlans(array_sum(array_column($compact,'unread_count')) === array_sum(array_column($reference,'unread_count')),
        'Глобальный счётчик зависит от страницы');
    echo 'Сводка Messenger: ' . count($reference) . ' диалогов, ' . count($compact) . " непрочитанных, без состава групп.\n";
    foreach (['active','archive'] as $folder) {
        $expected = array_values(array_filter($reference, static fn(array $row): bool => ($row['archived_at'] !== null) === ($folder === 'archive')));
        $actual = [];
        $offset = 0;
        do {
            $page = $messenger->dialogPage($ownerUid,$offset,$folder);
            checkPlans(count($page['items']) <= 50, 'Переполнение страницы диалогов');
            array_push($actual,...array_column($page['items'],'uid'));
            $next = $page['next_offset'];
            checkPlans($next === null || $next > $offset,'Цикл страниц диалогов');
            $offset = $next;
        } while ($offset !== null);
        checkPlans($actual === array_column($expected,'uid') && count($actual) > 50,'Потеря, дубли или порядок диалогов');
        checkPlans($messenger->listDialogs($outsiderUid,0,1,'all',$actual[0]) === [],'Чужой диалог раскрыт по UID');
    }
    $match = $messenger->dialogPage($ownerUid,0,'archive','Пагинация диалогов 54');
    checkPlans(count($match['items']) === 1,'Поиск вне первой страницы диалогов');
    $unread = $messenger->listDialogs($ownerUid,null,51,'all',null,true);
    checkPlans(array_column($unread,'uid') === array_column(array_values(array_filter($reference,static fn(array $d): bool => $d['unread_count'] > 0)),'uid'),
        'Непрочитанные зависят от страницы');
    echo "Диалоги: активные, архив, поиск, ACL и полный список непрочитанных подтверждены.\n";
    $first = $boards->listBoards($owner, 1);
    $second = $boards->listBoards($owner, 2);
    checkPlans(count($first) === 51 && count($second) >= 10, 'Нет второй страницы досок');
    array_pop($first);
    $all = [...array_column($first,'id'),...array_column($second,'id')];
    checkPlans(count($all) === count(array_unique($all)), 'Дубли досок');
    checkPlans(!array_intersect($all,array_column($boards->listBoards($outsider,1),'id')), 'Раскрыта чужая доска');
    $board = $db->fetchOne("SELECT b.id,b.uid FROM task_boards b JOIN task_board_items i ON i.board_id=b.id
        WHERE b.owner_user_id=? GROUP BY b.id,b.uid ORDER BY COUNT(*) DESC LIMIT 1", [$owner]);
    $uid = $board['uid'];
    $allTasks = $boards->listTasks($owner,$uid);
    $pages = [];
    foreach (['pending','studying','in_progress','review','completed','archive'] as $status) {
        $pages[$status] = 1;
    }
    $first = $boards->listTaskPages($owner,$uid,$pages);
    checkPlans(count($first['items']) <= 180 && array_sum($first['counts']) === count($allTasks),
        'Доска не ограничена или статистика посчитана по странице');
    $seen = [];
    foreach ($pages as $status => $page) {
        $expected = array_values(array_filter($allTasks, static fn(array $item): bool =>
            $status === 'archive' ? $item['archived_at'] !== null : $item['archived_at'] === null && $item['status'] === $status));
        $ids = [];
        do {
            $data = $boards->listTaskPages($owner,$uid,[$status=>$page]);
            $part = array_filter($data['items'], static fn(array $item): bool =>
                $status === 'archive' ? $item['archived_at'] !== null : $item['archived_at'] === null && $item['status'] === $status);
            checkPlans(count($part) <= 30, 'Переполнена колонка');
            array_push($ids,...array_column($part,'id'));
            $page++;
        } while ($data['has_more'][$status]);
        checkPlans($ids === array_column($expected,'id'), 'Потеря, дубли или порядок в колонке ' . $status);
        array_push($seen,...$ids);
    }
    checkPlans(count($seen) === count(array_unique($seen)), 'Карточка повторяется в разных колонках');
    try {
        $boards->listTaskPages($outsider,$uid,[]);
        throw new RuntimeException('Чужая доска доступна по странице');
    } catch (DomainException $error) {
        checkPlans($error->getCode() === 404,'Неожиданный отказ ACL');
    }
    $first = $boards->activeUsers(1,$owner);
    $second = $boards->activeUsers(2,$owner);
    array_pop($first);
    checkPlans(count($first) === 50 && count($second) === 51
        && !array_intersect(array_column($first,'id'),array_column($second,'id')), 'Дубли справочника');
    $candidates = $boards->memberCandidates($owner,$uid,1);
    checkPlans(count($candidates) === 51,'Не ограничен список кандидатов');
    $original = $db->fetchAll('SELECT user_id,role FROM task_board_members WHERE board_id=? ORDER BY user_id',[(int)$board['id']]);
    // Пустая видимая страница не должна удалить ни одного участника.
    $boards->replaceMembers($owner,$uid,[],[]);
    checkPlans($db->fetchAll('SELECT user_id,role FROM task_board_members WHERE board_id=? ORDER BY user_id',[(int)$board['id']]) === $original,
        'Сохранение страницы удалило невидимых участников');

    $folder = $db->fetchOne("SELECT id,uid FROM user_files WHERE user_id=? AND type='folder'
        AND parent_id IS NULL ORDER BY (SELECT COUNT(*) FROM user_files c WHERE c.parent_id=user_files.id) DESC,id LIMIT 1",[$owner]);
    // Временное право на чтение публичной ссылки. Только одноразовая БД.
    $db->execute("INSERT IGNORE INTO user_roles(user_id,role_id) SELECT ?,id FROM roles WHERE code='superadmin'",[$owner]);
    $token = bin2hex(random_bytes(32));
    $db->execute('INSERT INTO file_shares(file_id,owner_user_id,share_token,is_active) VALUES (?,?,?,1)',[(int)$folder['id'],$owner,$token]);
    try {
        $shares = new \App\Services\FileShareService($db);
        $expected = $db->fetchAll('SELECT id FROM user_files WHERE user_id=? AND parent_id=? AND is_deleted=0 ORDER BY type DESC,name ASC,id ASC',[$owner,(int)$folder['id']]);
        checkPlans(count($expected) >= 1000,'Нет крупной публичной папки');
        $ids = [];
        $page = 1;
        do {
            $data = $shares->folderView($token,null,$page++);
            checkPlans(count($data['items']) <= 50,'Переполнена публичная папка');
            array_push($ids,...array_column($data['items'],'id'));
        } while ($data['has_more']);
        checkPlans($ids === array_column($expected,'id'),'Потеря, дубли или порядок файлов');
        $foreign = $db->fetchValue("SELECT uid FROM user_files WHERE user_id=? AND type='folder' LIMIT 1",[$outsider]);
        if ($foreign) {
            try {
                $shares->folderView($token,(string)$foreign,2);
                throw new RuntimeException('Публичная ссылка раскрыла чужую папку');
            } catch (DomainException $error) {
                checkPlans($error->getCode() === 404,'Неожиданный отказ ACL файлов');
            }
        }
        $db->execute('UPDATE file_shares SET is_active=0 WHERE share_token=?',[$token]);
        try {
            $shares->folderView($token,null,2);
            throw new RuntimeException('Отозванная ссылка сохранила доступ к странице');
        } catch (DomainException $error) {
            checkPlans($error->getCode() === 404,'Неожиданный отказ отзыва ссылки');
        }
    } finally {
        $db->execute('DELETE FROM file_shares WHERE share_token=?',[$token]);
    }
    echo "Пагинация: доски, шесть колонок, кандидаты, сохранение состава и публичная папка проверены.\n";
}

if (getenv('CI') !== 'true' || getenv('DBHOST') !== '127.0.0.1'
    || getenv('DBNAME') !== 'workspace_sql_profile_test') {
    throw new RuntimeException('Проверка разрешена только в одноразовой БД CI');
}
$config = \Core\Config::$db_connection;
$dsn = 'mysql:host=' . $config['hostname'] . ';port=' . $config['port'] . ';dbname=' . $config['database'];
$admin = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$password = bin2hex(random_bytes(24));
$admin->exec("CREATE USER 'perf_plan_reader'@'%' IDENTIFIED BY " . $admin->quote($password));
$admin->exec("GRANT SELECT ON " . chr(96) . $config['database'] . chr(96) . ".* TO 'perf_plan_reader'@'%'");
putenv('PERF_SQL_DBUSER=perf_plan_reader');
putenv('PERF_SQL_DBPASS=' . $password);
putenv('UNIQUE_KEY=' . bin2hex(random_bytes(32)));
putenv('MSG_SECRET_KEY=' . bin2hex(random_bytes(32)));
putenv('WS_TICKET_SECRET=' . bin2hex(random_bytes(32)));

$schemaFiles = array_map(static fn (string $file): string => $root . '/' . $file,
    \Core\DatabaseOwnership::fromPackageRoot($root)->schemaFiles());
foreach (['database/migrations/20261017_mutation_commands.sql',
          'database/migrations/20261019_defects_foundation.sql',
          'database/migrations/20261021_notification_action_tokens.sql'] as $migration) {
    $schemaFiles[] = $root . '/' . $migration;
}
$installer = new \Core\InstallerDatabaseService();
$credentials = tempnam(sys_get_temp_dir(), 'perf-plan-users-');
try {
    foreach (['', 'plans_'] as $prefix) {
        putenv('DBPREFIX=' . $prefix);
        $installer->importSchemas($config['hostname'], (int) $config['port'], $config['database'],
            $config['username'], $config['password'], $schemaFiles);
        $fixture = 'perf_plans_';
        runPlanCommand($root, ['tools/performance/prepare-users.php', '--count=3', '--prefix=' . $fixture,
            '--output=' . $credentials]);
        $dataset = ['tools/performance/prepare-dataset.php', '--max-users=3', '--prefix=' . $fixture,
            '--large-registries=ci', '--visual-boards'];
        $seedOutput = runPlanCommand($root, $dataset);
        checkPlans(in_array('Добавлено визуальных досок: 24', explode("\n", $seedOutput), true)
            && in_array('Добавлено объектов досок: 288', explode("\n", $seedOutput), true),
            'Не подготовлены визуальные доски и объекты для каждого владельца');
        // Keep a nonempty Auto plan without expanding the shared fixture.
        $fixtureDb = \Core\DatabaseManager::forConnection(new \Core\PrefixPDO(
            $dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $autoOwners = $fixtureDb->fetchAll('SELECT id FROM users WHERE LEFT(username,11)=:prefix ORDER BY id',
            ['prefix' => $fixture]);
        $fixtureDb->execute("INSERT INTO auto_vehicles(uid,owner_user_id,title,usage_mode,time_zone,currency_code)
            VALUES (:uid,:owner,'Синтетическое Авто','fleet','Europe/Moscow','RUB')",
            ['uid' => str_repeat('a',32), 'owner' => (int) $autoOwners[0]['id']]);
        $vehicle = (int) $fixtureDb->fetchValue('SELECT id FROM auto_vehicles WHERE uid=:uid', ['uid' => str_repeat('a',32)]);
        $fixtureDb->execute("INSERT INTO auto_vehicle_assignments(vehicle_id,user_id,role) VALUES (:vehicle,:user,'driver')",
            ['vehicle' => $vehicle, 'user' => (int) $autoOwners[1]['id']]);
        $command = ['tools/performance/sample-metrics.php', '--explain-cases', '--fixture-prefix=' . $fixture];
        $first = json_decode(runPlanCommand($root, $command), true, 64, JSON_THROW_ON_ERROR);
        checkPlans($first['valid'] && count($first['cases']) === count(QueryPlans::catalog($root)), 'Не выполнены все пробы');
        checkPlans($first['dbprefix_enabled'] === ($prefix !== ''), 'Не совпадает DBPREFIX отчёта');
        checkPlans($first['table_rows']['auto_vehicles'] === 1 && $first['table_rows']['auto_vehicle_assignments'] === 1,
            'SQL-план Авто не получил синтетическую машину и назначение');
        foreach ($first['cases'] as $id => $case) {
            checkPlans($case['status'] === 'ok' && $case['estimated'] !== [] && $case['actual'] !== [], 'Неполный план ' . $id);
            checkPlans(in_array(true, array_column($case['actual'], 'executed'), true), 'Нет фактического выполнения ' . $id);
        }
        checkPlans(!str_contains(json_encode($first, JSON_THROW_ON_ERROR), $password), 'Пароль наблюдателя попал в отчёт');
        checkPlans(!str_contains(json_encode($first, JSON_THROW_ON_ERROR), $fixture . '0001'), 'Логин пользователя попал в отчёт');
        $pdo = new \Core\PrefixPDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $db = \Core\DatabaseManager::forConnection($pdo);
        // Проверяем фактическую схему на том же PDO и отсутствие замены соединения.
        $connectionId = (int) $db->fetchValue('SELECT CONNECTION_ID()');
        $legacy = \Core\SchemaReadiness::inspect($root);
        $shared = \Core\SchemaReadiness::inspect($root, $db);
        checkPlans($legacy === $shared && $shared['ready'], 'Результат проверки схемы изменился');
        checkPlans((int) $db->fetchValue('SELECT CONNECTION_ID()') === $connectionId, 'Проверка заменила рабочее PDO');
        echo "Готовность схемы: прежний и общий PDO-контракты совпали; соединение сохранено.\n";
        $owners = $db->fetchAll('SELECT id FROM users WHERE LEFT(username,11)=:prefix ORDER BY id', ['prefix' => $fixture]);
        checkPlans(count($owners) === 3, 'Не созданы три независимых владельца');
        $counts = [];
        foreach ($owners as $row) {
            $counts[] = (int) $db->fetchValue('SELECT COUNT(*) FROM notes WHERE user_id=:id', ['id' => (int) $row['id']]);
        }
        checkPlans($counts === [80,40,12], 'Не сохранено неравномерное распределение заметок: ' . json_encode($counts));
        checkPlans(array_column($first['fixture_rows']['personal'], 'notes') === $counts,
            'Распределение владельцев отсутствует в отчёте или неверно');
        foreach (['owner_shares','folder_children','board_items','group_messages','global_nodes','owner_defects','owner_permits'] as $key) {
            checkPlans(($first['fixture_rows']['registries'][$key] ?? 0) >= 80, 'Не зафиксирован объём ' . $key);
        }
        checkPlans($first['table_rows']['file_shares'] === 80 && $first['table_rows']['defects'] === 80
            && $first['table_rows']['work_permit_documents'] === 80, 'Не наполнены крупные реестры');
        checkPlans((int) $db->fetchValue('SELECT COUNT(*) FROM task_board_members WHERE user_id=:id', ['id' => $owners[2]['id']]) === 0,
            'Посторонний пользователь попал в состав доски');
        checkPlans((int) $db->fetchValue("SELECT COUNT(*) FROM user_to_dialogs u JOIN dialogs d ON d.id=u.dialog_id
            WHERE u.user_id=:id AND d.type='group'", ['id' => $owners[2]['id']]) === 0, 'Посторонний пользователь попал в группу');

        $seedOutput = runPlanCommand($root, $dataset);
        checkPlans(in_array('Добавлено визуальных досок: 0', explode("\n", $seedOutput), true)
            && in_array('Добавлено объектов досок: 0', explode("\n", $seedOutput), true),
            'Визуальные доски или объекты продублированы повторным наполнением');
        $second = json_decode(runPlanCommand($root, $command), true, 64, JSON_THROW_ON_ERROR);
        checkPlans($first['table_rows'] === $second['table_rows'] && $first['fixture_rows'] === $second['fixture_rows'],
            'Повторное наполнение изменило число строк или распределение');
        $only = json_decode(runPlanCommand($root, [...$command, '--case=notes.personal.first']), true, 64, JSON_THROW_ON_ERROR);
        checkPlans(array_keys($only['cases']) === ['notes.personal.first'], 'Не работает выбор одной пробы');
        runPlanCommand($root, [...$command, '--case=SELECT 1'], 1);
        putenv('PERF_ISOLATED_STAND=0');
        runPlanCommand($root, $command, 1);
        putenv('PERF_ISOLATED_STAND=1');
        // Запрещены даже реальные учётные данные администратора.
        putenv('PERF_SQL_DBUSER=' . $config['username']);
        putenv('PERF_SQL_DBPASS=' . $config['password']);
        runPlanCommand($root, $command, 1);
        putenv('PERF_SQL_DBUSER=perf_plan_reader');
        putenv('PERF_SQL_DBPASS=' . $password);
        checkCalendarLinkGrowth($root, $db, (int) $owners[0]['id'], (int) $owners[2]['id']);
        checkCrewRevisionGrowth($root, $db, (int) $owners[0]['id'], (int) $owners[2]['id']);
        checkTrashGrowth($root, $db, (int) $owners[0]['id'], (int) $owners[2]['id']);
        checkIndexPlans($root, $db, $admin, $pdo->namespace, $command, $fixture, $credentials);
        checkPagedRegistries($root, $db, (int) $owners[0]['id'], (int) $owners[2]['id']);
        echo 'DBPREFIX=' . $prefix . ': ' . count($first['cases'])
            . " планов, распределения, границы объектов и повторное наполнение подтверждены.\n";
    }
} finally {
    unlink($credentials);
    $admin->exec("DROP USER 'perf_plan_reader'@'%'");
}
