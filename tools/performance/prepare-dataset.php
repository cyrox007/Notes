<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/CliRuntime.php';
$root = \Core\CliRuntime::loadEnvironment();
\Core\CliRuntime::registerAutoloader($root);
require_once $root . '/core/Config.php';
require_once $root . '/modules/messenger/runtime.php';

use App\Helpers\CryptMethods;
use App\Services\MessengerSavedService;
use App\Services\MessengerService;
use Core\DatabaseManager;
use Core\DatabasePrefix;
use Core\ModuleCapabilityRegistry;
use Core\ORM;
use Modules\Boards\Services\BoardObjectService;
use Modules\Notes\NotesCalendarLinkProvider;
use Modules\Workspaces\WorkspaceService;

$options = getopt('', [
    'confirm:',
    'prefix:',
    'max-users:',
    'notes-per-user:',
    'tasks-per-user:',
    'files-per-user:',
    'messages-per-user:',
    'calendar-per-user:',
    'notifications-per-user:',
    'large-registries:',
    'visual-boards',
    'auto-journals',
    'workspaces',
    'help',
]);

if (isset($options['help'])) {
    echo "Использование:\n";
    echo "  php tools/performance/prepare-dataset.php --confirm=WORKSPACE_PERFORMANCE_ONLY [параметры]\n\n";
    echo "Команда наполняет только синтетических пользователей с perf-префиксом.\n";
    echo "По умолчанию: 1200 пользователей, 12 заметок, 18 задач, 12 файлов, 12 сообщений, 8 событий Calendar и 8 уведомлений на пользователя.\n";
    echo "Дополнительный профиль крупных реестров: --large-registries=ci|stand (нужен PERF_ISOLATED_STAND=1).\n";
    echo "--visual-boards: 8 досок по 12 объектов (нужен PERF_ISOLATED_STAND=1).\n";
    echo "--auto-journals: автомобиль и журнал за октябрь 2026 (нужен PERF_ISOLATED_STAND=1).\n";
    echo "--workspaces: своё рабочее пространство со ссылкой на заметку (нужен PERF_ISOLATED_STAND=1).\n";
    echo "Запускать только на отдельном нагрузочном стенде.\n";
    exit(0);
}

$confirm = trim((string) ($options['confirm'] ?? getenv('PERF_FIXTURE_CONFIRM') ?: ''));
$prefix = trim((string) ($options['prefix'] ?? 'perf_11_'));
$maxUsers = positiveOption($options, 'max-users', 1200, 5000);
$large = $options['large-registries'] ?? null;
$visualBoards = array_key_exists('visual-boards', $options);
$autoJournals = array_key_exists('auto-journals', $options);
$workspaces = array_key_exists('workspaces', $options);
$targets = [
    'notes' => positiveOption($options, 'notes-per-user', 12, 200),
    'tasks' => positiveOption($options, 'tasks-per-user', 18, 300),
    'files' => positiveOption($options, 'files-per-user', 12, 200),
    'messages' => positiveOption($options, 'messages-per-user', 12, 200),
    'calendar' => positiveOption($options, 'calendar-per-user', 8, 100),
    'notifications' => positiveOption($options, 'notifications-per-user', 8, 100),
];

try {
    if ($confirm !== 'WORKSPACE_PERFORMANCE_ONLY') {
        throw new RuntimeException('Нужно явно подтвердить отдельное нагрузочное окружение: --confirm=WORKSPACE_PERFORMANCE_ONLY');
    }
    if (preg_match('/^perf_[a-z0-9_]{1,24}$/D', $prefix) !== 1) {
        throw new InvalidArgumentException('Префикс обязан начинаться с perf_ и содержать только строчные латинские буквы, цифры и подчёркивания');
    }

    if ($large !== null && (!in_array($large, ['ci','stand'], true) || getenv('PERF_ISOLATED_STAND') !== '1')) {
        throw new RuntimeException('Для крупных реестров требуется ci|stand и отдельное подтверждение PERF_ISOLATED_STAND=1');
    }
    if ($visualBoards && getenv('PERF_ISOLATED_STAND') !== '1') {
        throw new RuntimeException('Для визуальных досок требуется подтверждение PERF_ISOLATED_STAND=1');
    }
    if ($autoJournals && getenv('PERF_ISOLATED_STAND') !== '1') {
        throw new RuntimeException('Для авто требуется подтверждение PERF_ISOLATED_STAND=1');
    }

    if ($workspaces && getenv('PERF_ISOLATED_STAND') !== '1') {
        throw new RuntimeException('Для рабочих пространств требуется подтверждение PERF_ISOLATED_STAND=1');
    }

    $db = DatabaseManager::getInstance();
    foreach ([
        'users', 'notes', 'tasks', 'user_files', 'dialogs', 'user_to_dialogs', 'messages',
        'calendar_events', 'notification_events', 'notifications',
    ] as $table) {
        requireTable($db, $table);
    }
    if ($visualBoards) {
        requireTable($db, 'visual_boards');
        requireTable($db, 'visual_board_objects');
        require_once $root . '/modules/boards/services/BoardObjectService.php';
        $boardStats = ['boards' => 0, 'objects' => 0];
    }
    if ($autoJournals) {
        foreach (['auto_vehicles', 'auto_fuel_systems', 'auto_refuels', 'auto_maintenance'] as $table) {
            requireTable($db, $table);
        }
        $autoStats = ['vehicles'=>0, 'fuel_systems'=>0, 'refuels'=>0, 'maintenance'=>0];
    }

    if ($workspaces) {
        foreach (['project_workspaces', 'project_workspace_members', 'project_workspace_links', 'mutation_commands'] as $table) {
            requireTable($db, $table);
        }
        require_once $root . '/modules/workspaces/WorkspaceService.php';
        require_once $root . '/modules/notes/NotesCalendarLinkProvider.php';
        $capabilities = new ModuleCapabilityRegistry();
        $capabilities->register('notes', 'workspace.notes.calendar-links', new NotesCalendarLinkProvider($db));
        $capabilities->seal();
        $workspaceService = new WorkspaceService($db, $capabilities);
        $workspaceStats = ['spaces' => 0, 'note_links' => 0];
    }

    $users = $db->fetchAll(
        'SELECT id, uid, username, property FROM users '
        . 'WHERE LEFT(username, :prefix_length) = :prefix AND is_active = 1 '
        . 'ORDER BY id ASC LIMIT ' . $maxUsers,
        [':prefix_length' => strlen($prefix), ':prefix' => $prefix]
    );
    if ($users === []) {
        throw new RuntimeException('Сначала создайте синтетических пользователей через prepare-users.php');
    }

    foreach ($users as $user) {
        $property = json_decode((string) ($user['property'] ?? ''), true);
        if (!is_array($property) || ($property['performance_fixture'] ?? false) !== true) {
            throw new RuntimeException('Найден пользователь с perf-префиксом без признака performance_fixture: ' . (string) $user['username']);
        }
    }

    if ($large !== null && count($users) < 3) {
        throw new RuntimeException('Для крупных реестров нужны владелец, участник и посторонний синтетический пользователь');
    }

    $stats = [
        'users' => count($users),
        'notes' => 0,
        'tasks' => 0,
        'files' => 0,
        'messages' => 0,
        'calendar' => 0,
        'notifications' => 0,
    ];
    $savedService = new MessengerSavedService($db);
    $messenger = new MessengerService($db);

    foreach ($users as $userIndex => $user) {
        $userId = (int) $user['id'];
        $userUid = (string) $user['uid'];
        $username = (string) $user['username'];

        // Обычный набор не меняется. Лишь первые два владельца получают
        // увеличенный объём; остальные остаются контрольной группой.
        $userTargets = $targets;
        if ($large !== null && $userIndex < 2) {
            $hot = $large === 'ci' ? [80, 40][$userIndex] : [1000, 500][$userIndex];
            foreach ($userTargets as $key => $target) {
                $userTargets[$key] = max($target, $hot);
            }
        }
        $db->beginTransaction();
        try {
            $stats['notes'] += ensureNotes($db, $userId, $userUid, $username, $userTargets['notes']);
            $stats['tasks'] += ensureTasks($db, $userId, $userUid, $username, $userTargets['tasks']);
            $stats['files'] += ensureFiles($db, $userId, $userUid, $username, $userTargets['files']);
            $stats['calendar'] += ensureCalendar($db, $userId, $userUid, $username, $userTargets['calendar'], $userIndex);
            $stats['notifications'] += ensureNotifications($db, $userId, $userUid, $username, $userTargets['notifications']);
            if ($visualBoards) {
                foreach (ensureVisualBoards($db, $userId, $userUid) as $key => $count) {
                    $boardStats[$key] += $count;
                }
            }
            if ($autoJournals) {
                foreach (ensureAutoJournals($db, $userId, $userUid) as $key => $count) $autoStats[$key] += $count;
            }
            $db->endTransaction(true);
        } catch (Throwable $e) {
            $db->endTransaction(false);
            throw $e;
        }

        // WorkspaceService manages its own transaction and checks the owner and linked note.
        if ($workspaces) {
            foreach (ensureWorkspace($workspaceService, $userId, $userUid, $username) as $key => $count) {
                $workspaceStats[$key] += $count;
            }
        }

        $dialog = $savedService->getOrCreate($userUid);
        $dialogUid = (string) ($dialog['uid'] ?? '');
        if ($dialogUid === '') {
            throw new RuntimeException('Не удалось получить saved-диалог для ' . $username);
        }
        $existingMessages = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM messages m INNER JOIN dialogs d ON d.id = m.dialog_id '
            . 'WHERE d.uid = :dialog_uid AND m.from_user_id = :user_id AND m.is_deleted = 0',
            [':dialog_uid' => $dialogUid, ':user_id' => $userId]
        );
        for ($index = $existingMessages + 1; $index <= $userTargets['messages']; $index++) {
            $messenger->sendMessage(
                $userUid,
                $dialogUid,
                'Нагрузочное сообщение ' . $index . ' пользователя ' . $username . '. Текст предназначен только для эталонного performance-стенда.'
            );
            $stats['messages']++;
        }
    }

    if ($large !== null) {
        $extra = ensureLargeRegistries($db, $users, $prefix, $large);
        echo 'Крупные реестры: ' . json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    }

    echo "Репрезентативный набор данных подготовлен.\n";
    echo 'Пользователей: ' . $stats['users'] . PHP_EOL;
    echo 'Добавлено заметок: ' . $stats['notes'] . PHP_EOL;
    echo 'Добавлено задач: ' . $stats['tasks'] . PHP_EOL;
    echo 'Добавлено файловых записей: ' . $stats['files'] . PHP_EOL;
    echo 'Добавлено сообщений: ' . $stats['messages'] . PHP_EOL;
    echo 'Добавлено событий Calendar: ' . $stats['calendar'] . PHP_EOL;
    echo 'Добавлено уведомлений: ' . $stats['notifications'] . PHP_EOL;
    if ($visualBoards) {
        echo 'Добавлено визуальных досок: ' . $boardStats['boards'] . PHP_EOL;
        echo 'Добавлено объектов досок: ' . $boardStats['objects'] . PHP_EOL;
    }
    if ($workspaces) {
        echo 'Добавлено в Рабочие пространства: ' . json_encode($workspaceStats, JSON_THROW_ON_ERROR) . PHP_EOL;
    }
    if ($autoJournals) {
        echo 'Добавлено в журнал Авто: ' . json_encode($autoStats, JSON_THROW_ON_ERROR) . PHP_EOL;
    }
    echo "Повторный запуск безопасен: уже существующие детерминированные записи не дублируются.\n";
    DatabaseManager::resetInstance();
    exit(0);
} catch (Throwable $e) {
    DatabaseManager::resetInstance();
    fwrite(STDERR, 'Ошибка подготовки нагрузочного набора данных: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

/** @param array<string,mixed> $options */
function positiveOption(array $options, string $name, int $default, int $max): int
{
    $value = isset($options[$name]) ? (int) $options[$name] : $default;
    if ($value < 1 || $value > $max) {
        throw new InvalidArgumentException($name . ' должен быть в диапазоне 1..' . $max);
    }
    return $value;
}

function requireTable(DatabaseManager $db, string $table): void
{
    $exists = (int) $db->fetchValue(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
        [':table' => (new DatabasePrefix())->name($table)]
    );
    if ($exists !== 1) {
        throw new RuntimeException('На стенде отсутствует обязательная таблица: ' . $table);
    }
}

function stableHex(string $seed, int $length): string
{
    return substr(hash('sha256', $seed), 0, $length);
}

/** UID вычисляется так же, как в load-runner; учетная запись уже проверена как performance_fixture. */
function ensureWorkspace(WorkspaceService $service, int $userId, string $userUid, string $username): array
{
    $uid = stableHex('performance:workspace:' . $username, 32);
    $name = 'perf-workspace-' . $username;
    $noteUid = stableHex('performance:note:' . $userUid . ':1', 32);
    $created = $service->create($userId, $uid, $name, 'perf-workspace-create:' . $uid);
    $linked = $service->changeResourceLink($userId, $uid, 'note', $noteUid, true, 1, 'perf-workspace-note:' . $uid);
    $space = $service->showWorkspace($userId, $uid);
    $page = $service->resourceLinkPage($userId, $uid);
    if (($created['success'] ?? false) !== true || ($linked['success'] ?? false) !== true
        || $space['name'] !== $name || $space['role'] !== 'owner' || $space['state'] !== 'active'
        || !in_array($noteUid, array_column($page['items'], 'uid'), true)) {
        throw new RuntimeException('Неполный нагрузочный набор Рабочих пространств: ' . $username);
    }
    return ['spaces' => empty($created['replayed']) ? 1 : 0, 'note_links' => empty($linked['replayed']) ? 1 : 0];
}

/** Добавляем только детерминированные записи, не редактируем уже существующий холст. */
function ensureVisualBoards(DatabaseManager $db, int $userId, string $userUid): array
{
    $stats = ['boards' => 0, 'objects' => 0];
    for ($i = 1; $i <= 8; ++$i) {
        $boardUid = stableHex("visual-board:$userUid:$i", 32);
        $title = sprintf('perf-board-%02d', $i);
        $board = ORM::fromTable($db, 'visual_boards', 'b', 'b.owner_user_id', 'b.title', 'b.lifecycle_state')
            ->where('b.uid', '=', $boardUid)->firstRowForUpdate();
        if ($board === null) {
            ORM::insertRow($db, 'visual_boards', [
                'uid' => $boardUid, 'owner_user_id' => $userId, 'title' => $title,
            ]);
            ++$stats['boards'];
        } elseif ((int) $board['owner_user_id'] !== $userId || $board['title'] !== $title
            || $board['lifecycle_state'] !== 'active') {
            throw new RuntimeException('Обнаружена изменённая фикстура визуальной доски; перезапись запрещена');
        }
        $objectUids = array_map(static fn (int $j) => stableHex("visual-object:$boardUid:$j", 32), range(0, 11));
        $known = array_column(ORM::fromTable($db, 'visual_board_objects', 'o', 'o.uid')
            ->where('o.board_uid', '=', $boardUid)->whereGroup(static function (ORM $query) use ($objectUids): void {
                foreach ($objectUids as $uid) $query->whereOR('o.uid', '=', $uid);
            })->limit(12)->rows(), 'uid');
        foreach ($objectUids as $j => $uid) {
            if (in_array($uid, $known, true)) continue;
            $payload = BoardObjectService::normalize([
                'uid' => $uid, 'type' => $j % 2 ? 'text' : 'sticky',
                'color' => $j % 2 ? 'blue' : 'yellow',
                'x' => ($j % 4) * 144, 'y' => intdiv($j, 4) * 96, 'width' => 128, 'height' => 80,
                'text' => sprintf('Синтетический объект %02d', $j + 1), 'bold' => false, 'italic' => false,
                'layer' => $j,
            ]);
            ORM::insertRow($db, 'visual_board_objects', [
                'board_uid' => $boardUid, 'uid' => $uid,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            ++$stats['objects'];
        }
    }
    return $stats;
}

function ensureAutoJournals(DatabaseManager $db, int $userId, string $userUid): array
{
    $stats = ['vehicles'=>0, 'fuel_systems'=>0, 'refuels'=>0, 'maintenance'=>0];
    $uid = stableHex("auto-journal:$userUid", 32);
    $title = 'perf-auto-report';
    $row = static function (string $table, string $uid, string ...$columns) use ($db): ?array {
        return ORM::fromTable($db, $table, 'f', ...$columns)->where('f.uid', '=', $uid)->firstRowForUpdate();
    };
    $vehicle = $row('auto_vehicles', $uid, 'f.id', 'f.owner_user_id', 'f.title', 'f.archived');
    if ($vehicle === null) {
        ORM::insertRow($db, 'auto_vehicles', [
            'uid'=>$uid, 'owner_user_id'=>$userId, 'title'=>$title, 'usage_mode'=>'personal',
            'time_zone'=>'Europe/Moscow', 'currency_code'=>'RUB',
        ]);
        $vehicle = $row('auto_vehicles', $uid, 'f.id');
        ++$stats['vehicles'];
    } elseif ((int)$vehicle['owner_user_id'] !== $userId || $vehicle['title'] !== $title || (int)$vehicle['archived'] !== 0) {
        throw new RuntimeException('Обнаружена изменённая фикстура Авто; перезапись запрещена');
    }
    $vehicleId = (int)$vehicle['id'];
    foreach (['gasoline'=>'Бензин','lpg'=>'Пропан'] as $type => $fuelTitle) {
        $fuelUid = stableHex("$uid:$type", 32);
        $fuel = $row('auto_fuel_systems', $fuelUid, 'f.id', 'f.vehicle_id');
        if ($fuel === null) {
            ORM::insertRow($db, 'auto_fuel_systems', ['uid'=>$fuelUid,'vehicle_id'=>$vehicleId,'fuel_type'=>$type,
                'fuel_unit'=>'l','title'=>$fuelTitle,'started_at'=>'2026-09-30 21:00:00','actor_user_id'=>$userId]);
            $fuel = $row('auto_fuel_systems', $fuelUid, 'f.id');
            ++$stats['fuel_systems'];
        } elseif ((int)$fuel['vehicle_id'] !== $vehicleId) {
            throw new RuntimeException('Другая машина использует идентификатор испытательной топливной системы');
        }
        $gas = $type === 'gasoline';
        foreach ([2,8,15,22] as $i => $day) {
            $entry = stableHex("$fuelUid:fill:$day", 32);
            if ($row('auto_refuels', $entry, 'f.id') !== null) continue;
            ORM::insertRow($db, 'auto_refuels', [
                'uid'=>$entry,'fuel_system_id'=>(int)$fuel['id'],'actor_user_id'=>$userId,
                'occurred_at'=>sprintf('2026-10-%02d %02d:00:00', $day, $gas ? 9 : 12),
                'quantity_milli'=>$i === 1 ? 18000 : 35000,'fuel_unit'=>'l','cost_amount'=>$gas ? '1620.00' : '945.00',
                'currency_code'=>'RUB','odometer_m'=>50000000 + $i * 230000 + ($gas ? 0 : 24000),
                'trip_m'=>$gas ? null : 140000,'distance_basis'=>'known_fuel','reset_confirmed'=>$gas ? 0 : 1,
                'is_full'=>$i === 1 ? 0 : 1,
            ]);
            ++$stats['refuels'];
        }
    }
    $service = stableHex("$uid:service", 32);
    if ($row('auto_maintenance', $service, 'f.id') === null) {
        ORM::insertRow($db, 'auto_maintenance', [
            'uid'=>$service,'vehicle_id'=>$vehicleId,'actor_user_id'=>$userId,
            'kind'=>'service','title'=>'Синтетическое ТО','occurred_at'=>'2026-10-27 09:00:00',
            'odometer_m'=>50850000,'cost_amount'=>'4200.00','currency_code'=>'RUB',
        ]);
        ++$stats['maintenance'];
    }
    return $stats;
}

function stableUuid(string $seed): string
{
    $hex = hash('sha256', $seed);
    return substr($hex, 0, 8) . '-'
        . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-8' . substr($hex, 17, 3) . '-'
        . substr($hex, 20, 12);
}

function ensureNotes(DatabaseManager $db, int $userId, string $userUid, string $username, int $target): int
{
    $created = 0;
    for ($index = 1; $index <= $target; $index++) {
        $uid = stableHex('performance:note:' . $userUid . ':' . $index, 32);
        if ((int) $db->fetchValue('SELECT COUNT(*) FROM notes WHERE uid = :uid', [':uid' => $uid]) > 0) {
            continue;
        }
        $plain = 'Нагрузочная заметка ' . $index . ' пользователя ' . $username . '. '
            . str_repeat('Репрезентативный текст для измерения списков, поиска и хранения. ', 24);
        $db->execute(
            'INSERT INTO notes (uid,user_id,notename,content,content_type,is_encrypted,created_note,updated_note,is_deleted,is_profile_public) '
            . "VALUES (:uid,:user_id,:name,:content,'text',1,:created_at,:updated_at,0,0)",
            [
                ':uid' => $uid,
                ':user_id' => $userId,
                ':name' => 'Performance заметка ' . str_pad((string) $index, 3, '0', STR_PAD_LEFT),
                ':content' => CryptMethods::encrypt($plain, $uid),
                ':created_at' => date('Y-m-d H:i:s', time() - ($index * 3600)),
                ':updated_at' => date('Y-m-d H:i:s', time() - ($index * 120)),
            ]
        );
        $created++;
    }
    return $created;
}

function ensureTasks(DatabaseManager $db, int $userId, string $userUid, string $username, int $target): int
{
    $created = 0;
    $statuses = ['pending', 'studying', 'in_progress', 'review', 'completed'];
    $priorities = ['low', 'medium', 'high', 'urgent'];
    for ($index = 1; $index <= $target; $index++) {
        $uid = stableHex('performance:task:' . $userUid . ':' . $index, 32);
        if ((int) $db->fetchValue('SELECT COUNT(*) FROM tasks WHERE uid = :uid', [':uid' => $uid]) > 0) {
            continue;
        }
        $status = $statuses[($index - 1) % count($statuses)];
        $completedAt = $status === 'completed' ? date('Y-m-d H:i:s', time() - 3600) : null;
        $db->execute(
            'INSERT INTO tasks (uid,user_id,title,description,status,priority,due_date,completed_at,is_deleted,is_profile_public,created_at,updated_at) '
            . 'VALUES (:uid,:user_id,:title,:description,:status,:priority,:due_date,:completed_at,0,0,:created_at,:updated_at)',
            [
                ':uid' => $uid,
                ':user_id' => $userId,
                ':title' => 'Performance задача ' . str_pad((string) $index, 3, '0', STR_PAD_LEFT),
                ':description' => 'Синтетическая задача пользователя ' . $username . ' для нагрузочного стенда.',
                ':status' => $status,
                ':priority' => $priorities[($index - 1) % count($priorities)],
                ':due_date' => date('Y-m-d H:i:s', time() + (($index - 5) * 86400)),
                ':completed_at' => $completedAt,
                ':created_at' => date('Y-m-d H:i:s', time() - ($index * 1800)),
                ':updated_at' => date('Y-m-d H:i:s', time() - ($index * 90)),
            ]
        );
        $created++;
    }
    return $created;
}

function ensureFiles(DatabaseManager $db, int $userId, string $userUid, string $username, int $target): int
{
    $created = 0;
    for ($index = 1; $index <= $target; $index++) {
        $uid = stableHex('performance:file:' . $userUid . ':' . $index, 40);
        if ((int) $db->fetchValue('SELECT COUNT(*) FROM user_files WHERE uid = :uid', [':uid' => $uid]) > 0) {
            continue;
        }
        $folder = $index % 6 === 0;
        $db->execute(
            'INSERT INTO user_files (uid,user_id,parent_id,name,type,mime_type,size,path,extension,is_deleted,is_profile_public,created_at,updated_at) '
            . 'VALUES (:uid,:user_id,NULL,:name,:type,:mime_type,:size,NULL,:extension,0,0,:created_at,:updated_at)',
            [
                ':uid' => $uid,
                ':user_id' => $userId,
                ':name' => $folder
                    ? 'Performance папка ' . str_pad((string) $index, 3, '0', STR_PAD_LEFT)
                    : 'performance-' . $username . '-' . str_pad((string) $index, 3, '0', STR_PAD_LEFT) . '.txt',
                ':type' => $folder ? 'folder' : 'document',
                ':mime_type' => $folder ? null : 'text/plain',
                ':size' => $folder ? 0 : 4096 + ($index * 317),
                ':extension' => $folder ? null : 'txt',
                ':created_at' => date('Y-m-d H:i:s', time() - ($index * 2400)),
                ':updated_at' => date('Y-m-d H:i:s', time() - ($index * 150)),
            ]
        );
        $created++;
    }
    return $created;
}

function ensureCalendar(
    DatabaseManager $db,
    int $userId,
    string $userUid,
    string $username,
    int $target,
    int $userIndex
): int {
    $created = 0;
    for ($index = 1; $index <= $target; $index++) {
        $uid = stableUuid('performance:calendar:' . $userUid . ':' . $index);
        if ((int) $db->fetchValue('SELECT COUNT(*) FROM calendar_events WHERE uid = :uid', [':uid' => $uid]) > 0) {
            continue;
        }
        $start = time() + ((($index - 4) * 86400) + (($userIndex % 8) * 900));
        $db->execute(
            'INSERT INTO calendar_events '
            . '(uid,owner_user_id,title,description,location,is_all_day,timezone,starts_at_utc,ends_at_utc,recurrence_rule,status) '
            . "VALUES (:uid,:user_id,:title,:description,:location,0,'UTC',:starts_at,:ends_at,NULL,'active')",
            [
                ':uid' => $uid,
                ':user_id' => $userId,
                ':title' => 'Performance событие ' . str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                ':description' => 'Синтетическое календарное событие пользователя ' . $username . '.',
                ':location' => 'Нагрузочный стенд',
                ':starts_at' => gmdate('Y-m-d H:i:s', $start),
                ':ends_at' => gmdate('Y-m-d H:i:s', $start + 3600),
            ]
        );
        $created++;
    }
    return $created;
}

function ensureNotifications(DatabaseManager $db, int $userId, string $userUid, string $username, int $target): int
{
    $created = 0;
    for ($index = 1; $index <= $target; $index++) {
        $key = 'performance:' . stableHex($userUid . ':' . $index, 32);
        $event = $db->fetchOne(
            'SELECT id FROM notification_events WHERE event_name = :event_name AND idempotency_key = :key LIMIT 1',
            [':event_name' => 'performance.fixture', ':key' => $key]
        );
        if (!$event) {
            $db->execute(
                'INSERT INTO notification_events '
                . '(event_name,event_version,idempotency_key,source_name,category,importance,occurred_at,payload_json) '
                . "VALUES ('performance.fixture',1,:key,'performance','system',:importance,:occurred_at,:payload)",
                [
                    ':key' => $key,
                    ':importance' => $index % 7 === 0 ? 'high' : 'normal',
                    ':occurred_at' => date('Y-m-d H:i:s', time() - ($index * 600)),
                    ':payload' => json_encode(['fixture' => true, 'index' => $index], JSON_THROW_ON_ERROR),
                ]
            );
            $eventId = (int) $db->getPdo()->lastInsertId();
        } else {
            $eventId = (int) $event['id'];
        }
        $exists = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM notifications WHERE event_id = :event_id AND recipient_user_id = :user_id',
            [':event_id' => $eventId, ':user_id' => $userId]
        );
        if ($exists > 0) {
            continue;
        }
        $db->execute(
            'INSERT INTO notifications (event_id,recipient_user_id,title,body,target_path,read_at,created_at) '
            . 'VALUES (:event_id,:user_id,:title,:body,:target_path,:read_at,:created_at)',
            [
                ':event_id' => $eventId,
                ':user_id' => $userId,
                ':title' => 'Performance уведомление ' . $index,
                ':body' => 'Синтетическое уведомление пользователя ' . $username . ' для измерения центра уведомлений.',
                ':target_path' => '/calendar/',
                ':read_at' => $index % 3 === 0 ? date('Y-m-d H:i:s', time() - 60) : null,
                ':created_at' => date('Y-m-d H:i:s', time() - ($index * 600)),
            ]
        );
        $created++;
    }
    return $created;
}


/**
 * SQL-набор для чтения планов, а не имитация разрешённых бизнес-команд.
 * Только выделенная БД: не меняет лимиты ролей, права и рабочие записи.
 * Папки не занимают байты хранилища, зашифрованные сообщения не отправляются
 * через транспорт, наряды остаются черновиками.
 */
function ensureLargeRegistries(DatabaseManager $db, array $users, string $prefix, string $mode): array
{
    $owner = (int) $users[0]['id'];
    $member = (int) $users[1]['id'];
    $uid = $users[0]['uid'];
    $count = $mode === 'ci' ? 80 : 1000;
    $boardCount = $mode === 'ci' ? 4 : 60;
    $groupCount = $mode === 'ci' ? 3 : 40;
    $tag = 'Performance plans ' . $prefix;
    $stats = ['boards' => 0, 'board_items' => 0, 'shares' => 0, 'folder_children' => 0,
        'global_nodes' => 0, 'groups' => 0, 'group_messages' => 0, 'defects' => 0, 'permits' => 0];

    $db->beginTransaction();
    try {
        $space = (int) $db->fetchValue("SELECT id FROM file_spaces WHERE uid='global' AND is_archived=0");
        if ($space < 1) {
            throw new RuntimeException('Не установлена схема общего файлового каталога');
        }
        $folder = planRow($db,
            "SELECT id FROM user_files WHERE uid=? AND user_id=? AND type='folder' AND is_deleted=0",
            [stableHex('performance:plan:folder:' . $uid, 40), $owner],
            "INSERT INTO user_files(uid,user_id,name,type) VALUES (?,?,?,'folder')",
            [stableHex('performance:plan:folder:' . $uid, 40), $owner, $tag . 'folder']);

        for ($b = 1; $b <= $boardCount; ++$b) {
            $boardUid = stableHex('performance:plan:board:' . $uid . ':' . $b, 32);
            $board = planRow($db, 'SELECT id FROM task_boards WHERE uid=? AND owner_user_id=?',
                [$boardUid, $owner], 'INSERT INTO task_boards(uid,owner_user_id,name,audience) VALUES (?,?,?,?)',
                [$boardUid, $owner, $tag . 'board ' . $b, 'members']);
            planRow($db, 'SELECT id FROM task_board_members WHERE board_id=? AND user_id=?',
                [$board, $member], 'INSERT INTO task_board_members(board_id,user_id,role) VALUES (?,?,?)',
                [$board, $member, 'member']);
            $stats['boards']++;
            // Одна крупная доска, остальные — обычные небольшие доски.
            $itemCount = $b === 1 ? $count : 3;
            for ($i = 1; $i <= $itemCount; ++$i) {
                $itemUid = stableHex('performance:plan:item:' . $boardUid . ':' . $i, 32);
                $status = ['pending','studying','in_progress','review','completed'][($i - 1) % 5];
                planRow($db, 'SELECT id FROM task_board_items WHERE uid=? AND board_id=? AND creator_user_id=?',
                    [$itemUid, $board, $owner],
                    'INSERT INTO task_board_items(uid,board_id,creator_user_id,title,status,completed_at) VALUES (?,?,?,?,?,?)',
                    [$itemUid, $board, $owner, $tag . 'item ' . $i, $status, $status === 'completed' ? gmdate('Y-m-d H:i:s') : null]);
                $stats['board_items']++;
            }
        }
        // Чужая закрытая доска не должна появляться в выборке владельца.
        $outside = (int) $users[2]['id'];
        $outsideUid = stableHex('performance:plan:outside:' . $users[2]['uid'], 32);
        planRow($db, 'SELECT id FROM task_boards WHERE uid=? AND owner_user_id=?', [$outsideUid, $outside],
            "INSERT INTO task_boards(uid,owner_user_id,name,audience) VALUES (?,?,?,'members')",
            [$outsideUid, $outside, $tag . 'outside']);

        for ($i = 1; $i <= $count; ++$i) {
            $fileUid = stableHex('performance:plan:child:' . $uid . ':' . $i, 40);
            $child = planRow($db, 'SELECT id FROM user_files WHERE uid=? AND user_id=? AND parent_id=?',
                [$fileUid, $owner, $folder],
                "INSERT INTO user_files(uid,user_id,parent_id,name,type) VALUES (?,?,?,?,'folder')",
                [$fileUid, $owner, $folder, $tag . 'child ' . str_pad((string) $i, 5, '0', STR_PAD_LEFT)]);
            $token = hash('sha256', 'performance:plan:share:' . $fileUid);
            planRow($db, 'SELECT id FROM file_shares WHERE share_token=? AND owner_user_id=? AND file_id=?',
                [$token, $owner, $child],
                'INSERT INTO file_shares(file_id,owner_user_id,share_token,created_at,is_active) VALUES (?,?,?,?,?)',
                [$child, $owner, $token, gmdate('Y-m-d H:i:s', time() - $i * 60), $i % 5 === 0 ? 0 : 1]);
            $nodeUid = stableHex('performance:plan:global:' . $uid . ':' . $i, 32);
            planRow($db, 'SELECT id FROM file_space_nodes WHERE uid=? AND space_id=? AND created_by=?',
                [$nodeUid, $space, $owner],
                "INSERT INTO file_space_nodes(uid,space_id,node_type,name,created_by,updated_by) VALUES (?,?,'folder',?,?,?)",
                [$nodeUid, $space, $tag . 'node ' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), $owner, $owner]);
            $stats['shares']++;
            $stats['folder_children']++;
            $stats['global_nodes']++;
        }

        for ($g = 1; $g <= $groupCount; ++$g) {
            $groupUid = stableUuid('performance:plan:group:' . $uid . ':' . $g);
            $group = planRow($db, "SELECT id FROM dialogs WHERE uid=? AND created_by=? AND type='group'",
                [$groupUid, $owner],
                "INSERT INTO dialogs(uid,type,name,created_by) VALUES (?,'group',?,?)", [$groupUid, $tag . $g, $owner]);
            foreach ([$owner => 'owner', $member => 'member'] as $actor => $role) {
                planRow($db, 'SELECT id FROM user_to_dialogs WHERE dialog_id=? AND user_id=? AND is_deleted=0',
                    [$group, $actor], 'INSERT INTO user_to_dialogs(dialog_id,user_id,role) VALUES (?,?,?)',
                    [$group, $actor, $role]);
            }
            $stats['groups']++;
            $messageCount = $g === 1 ? $count : 3;
            for ($i = 1; $i <= $messageCount; ++$i) {
                $messageUid = stableUuid('performance:plan:message:' . $groupUid . ':' . $i);
                $sender = $i % 2 === 0 ? $owner : $member;
                $existing = $db->fetchValue('SELECT id FROM messages WHERE uid=? AND dialog_id=? AND from_user_id=?',
                    [$messageUid, $group, $sender]);
                if (!$existing) {
                    $db->execute('INSERT INTO messages(uid,dialog_id,from_user_id,message,created_at,updated_at) VALUES (?,?,?,?,?,?)',
                        [$messageUid, $group, $sender, \App\Helpers\MessengerCrypto::encrypt($tag . 'message ' . $i, $messageUid),
                            gmdate('Y-m-d H:i:s', time() - $i * 60), gmdate('Y-m-d H:i:s', time() - $i * 60)]);
                }
                $stats['group_messages']++;
            }
        }

        // Разные объекты/службы и статусы дефектов; идентификаторы команд
        // детерминированы и принадлежат только синтетическому владельцу.
        $objects = [];
        $services = [];
        for ($i = 1; $i <= 4; ++$i) {
            $areaName = $tag . 'area ' . $i;
            $area = planRow($db, 'SELECT id FROM defect_areas WHERE name=?', [$areaName],
                'INSERT INTO defect_areas(name) VALUES (?)', [$areaName]);
            $category = planRow($db, 'SELECT id FROM defect_object_categories WHERE area_id=? AND name=?', [$area, $tag . 'category'],
                'INSERT INTO defect_object_categories(area_id,name) VALUES (?,?)', [$area, $tag . 'category']);
            $objects[] = planRow($db, 'SELECT id FROM defect_objects WHERE category_id=? AND name=?', [$category, $tag . 'object'],
                'INSERT INTO defect_objects(category_id,name) VALUES (?,?)', [$category, $tag . 'object']);
            $services[] = planRow($db, 'SELECT id FROM defect_services WHERE name=?', [$tag . 'service ' . $i],
                'INSERT INTO defect_services(name) VALUES (?)', [$tag . 'service ' . $i]);
        }
        $org = planRow($db, 'SELECT id FROM work_permit_organizations WHERE name=?', [$tag . 'organization'],
            'INSERT INTO work_permit_organizations(name) VALUES (?)', [$tag . 'organization']);
        $department = planRow($db, 'SELECT id FROM work_permit_departments WHERE organization_id=? AND name=?', [$org, $tag . 'department'],
            'INSERT INTO work_permit_departments(organization_id,name) VALUES (?,?)', [$org, $tag . 'department']);
        $facility = planRow($db, 'SELECT id FROM work_permit_facilities WHERE organization_id=? AND name=?', [$org, $tag . 'facility'],
            'INSERT INTO work_permit_facilities(organization_id,name) VALUES (?,?)', [$org, $tag . 'facility']);
        for ($i = 1; $i <= $count; ++$i) {
            $command = 'perf_' . hash('sha256', 'performance:plan:defect:' . $uid . ':' . $i);
            $object = $objects[($i - 1) % 4];
            $service = $services[($i - 1) % 4];
            $defect = planRow($db, 'SELECT id FROM defects WHERE creation_command_id=? AND registered_by_user_id=?',
                [$command, $owner],
                'INSERT INTO defects(object_id,description,priority,discovered_at,due_at,registered_by_name,registered_by_user_id,creation_command_id,creation_request_hash) VALUES (?,?,?,?,?,?,?,?,?)',
                [$object, $tag . 'defect ' . $i, ['normal','important','first','urgent'][($i - 1) % 4],
                    gmdate('Y-m-d H:i:s', time() - $i * 3600), gmdate('Y-m-d H:i:s', time() + ($i % 30 - 15) * 86400),
                    $tag, $owner, $command, hash('sha256', $command)]);
            if (!$db->fetchValue('SELECT defect_id FROM defect_responsible_services WHERE defect_id=? AND service_id=?', [$defect, $service])) {
                $db->execute('INSERT INTO defect_responsible_services(defect_id,service_id) VALUES (?,?)', [$defect, $service]);
            }
            planRow($db, "SELECT id FROM defect_history WHERE entity_type='defect' AND entity_id=? AND event_type='created' AND command_id=?",
                [$defect, $command],
                "INSERT INTO defect_history(entity_type,entity_id,event_type,actor_user_id,command_id,payload_json,created_at) VALUES ('defect',?,'created',?,?,'{}',UTC_TIMESTAMP())",
                [$defect, $owner, $command]);
            $stats['defects']++;
            $permitCommand = 'perf_' . hash('sha256', 'performance:plan:permit:' . $uid . ':' . $i);
            $permit = planRow($db, 'SELECT id FROM work_permit_documents WHERE creation_command_id=? AND created_by_user_id=?',
                [$permitCommand, $owner],
                "INSERT INTO work_permit_documents(kind,state,organization,subdivision,facility,work_description,organization_id,department_id,facility_id,created_by_user_id,creation_command_id,creation_request_hash,created_at) VALUES (?,'draft',?,?,?,?,?,?,?,?,?,?,?)",
                [$i % 2 === 0 ? 'permit' : 'order', $tag . 'organization', $tag . 'department', $tag . 'facility',
                    $tag . 'permit ' . $i, $org, $department, $facility, $owner, $permitCommand,
                    hash('sha256', $permitCommand), gmdate('Y-m-d H:i:s', time() - ($i % 60) * 86400)]);
            planRow($db, "SELECT id FROM work_permit_history WHERE document_id=? AND event_type='created' AND version=1",
                [$permit], "INSERT INTO work_permit_history(document_id,actor_user_id,event_type,version) VALUES (?,?,'created',1)",
                [$permit, $owner]);
            $stats['permits']++;
        }
        $db->endTransaction(true);
        return $stats;
    } catch (Throwable $e) {
        $db->endTransaction(false);
        throw $e;
    }
}

/** Создаём только отсутствующую запись. Коллизия чужого ключа приводит к отказу. */
function planRow(DatabaseManager $db, string $select, array $key, string $insert, array $values): int
{
    $existing = $db->fetchValue($select, $key);
    if ($existing !== null && (int) $existing > 0) {
        return (int) $existing;
    }
    $db->execute($insert, $values);
    $id = (int) $db->lastInsertId();
    if ($id < 1) {
        throw new RuntimeException('Не создана запись диагностического набора');
    }
    return $id;
}
