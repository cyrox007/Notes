<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/RuntimeAutoloader.php';
\Core\RuntimeAutoloader::register($root);
require_once $root . '/modules/auto/runtime.php';
require_once $root . '/modules/files/FilesCalendarLinkProvider.php';
require_once $root . '/modules/files/services/FileShareService.php';

use Core\DatabaseManager;
use Core\PrefixPDO;
use Modules\Auto\Services\VehicleService;

function checkAuto(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

function rejectAuto(int $expected, callable $call): void
{
    try { $call(); }
    catch (InvalidArgumentException $error) {
        checkAuto($expected === 422, 'Ошибка валидации: ' . $error->getMessage());
        return;
    } catch (DomainException $error) {
        checkAuto($error->getCode() === $expected, 'Неожиданный отказ: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Ожидался отказ ' . $expected);
}

$database = getenv('TEST_DB_NAME') ?: '';
checkAuto(str_contains($database, 'test'), 'Нужна одноразовая база');
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('TEST_DB_HOST') ?: '127.0.0.1',
    (int) (getenv('TEST_DB_PORT') ?: 3306), $database);
require_once $root . '/app/services/notifications/NotificationService.php';
require_once $root . '/app/services/notifications/DatabaseNotificationStore.php';
$fresh = file_get_contents($root . '/database/auto_schema.sql');
$migration = file_get_contents($root . '/database/migrations/20261204_auto_vehicle_cards.sql');
$refuelsMigration = file_get_contents($root . '/database/migrations/20261204_auto_refuels.sql');
$maintenanceMigration = file_get_contents($root . '/database/migrations/20261204_auto_maintenance.sql');
$integrationsMigration = file_get_contents($root . '/database/migrations/20261204_auto_integrations.sql');
$odometerMigration = file_get_contents($root . '/database/migrations/20261204_auto_odometer.sql');
$forecastMigration = file_get_contents($root . '/database/migrations/20261204_auto_fuel_forecast.sql');
$preferenceMigration = file_get_contents($root . '/database/migrations/20261204_auto_fuel_preference.sql');
$refuelLinksMigration = file_get_contents($root . '/database/migrations/20261204_auto_refuel_links.sql');
checkAuto($fresh === $migration . "\n" . $refuelsMigration . $maintenanceMigration . $integrationsMigration . $odometerMigration . $forecastMigration . $preferenceMigration . $refuelLinksMigration, 'Расхождение схемы и миграции');
foreach (['', 'auto_'] as $prefix) {
    putenv('DBPREFIX=' . $prefix);
    $pdo = new PrefixPDO($dsn, getenv('TEST_DB_USER') ?: 'workspace', getenv('TEST_DB_PASS') ?: 'workspace',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT DEFAULT 1,account_status VARCHAR(20) DEFAULT 'active',deletion_requested_at DATETIME NULL,anonymized_at DATETIME NULL);
        CREATE TABLE roles(id INT PRIMARY KEY,code VARCHAR(32));
        CREATE TABLE permissions(id INT AUTO_INCREMENT PRIMARY KEY,code VARCHAR(96) UNIQUE,module_id VARCHAR(64),description TEXT);
        CREATE TABLE user_roles(user_id INT,role_id INT);
        CREATE TABLE role_permissions(role_id INT,permission_id INT,UNIQUE KEY(role_id,permission_id));
        INSERT INTO roles VALUES(1,'user'),(2,'guest'); INSERT INTO users(id) VALUES(1),(2),(3),(4),(5);
        INSERT INTO user_roles VALUES(1,1),(2,1),(3,1),(4,1),(5,2)");
    $pdo->exec($prefix === '' ? $fresh : $migration . $refuelsMigration . $maintenanceMigration . $integrationsMigration . $odometerMigration . $forecastMigration . $preferenceMigration . $refuelLinksMigration);
    $pdo->exec(file_get_contents($root . '/database/migrations/20261017_mutation_commands.sql'));
    $db = DatabaseManager::forConnection($pdo);
    $service = new VehicleService($db);
    $uid = str_repeat('a',32);
    $personal = str_repeat('b',32);
    $add = ['action'=>'create','command_id'=>'auto-create-001','expected_version'=>0,
        'title'=>'Автопарк №1', 'time_zone'=>'Europe/Moscow','currency_code'=>'RUB','usage_mode'=>'fleet'];
    $run = function (int $user, string $action, int $version, array $fields = []) use ($service, $uid): array {
        return $service->command($user,$uid,['action'=>$action,
            'command_id'=>'auto-' . $action . '-' . $version, 'expected_version'=>$version] + $fields);
    };
    checkAuto($service->command(1,$uid,$add)['version'] === 1 && $service->command(1,$uid,$add)['replayed'],
        'Создание и повтор команды');
    $service->command(1,$personal,array_replace($add,['command_id'=>'auto-create-002','usage_mode'=>'personal','title'=>'Личная']));
    $pdo->exec($migration);
    checkAuto(count($service->listing(1,false)['items']) === 2, 'Повтор миграции и несколько машин');
    checkAuto($service->searchCandidateIds(1,'автопарк',50) === [$uid]
        && $service->searchCandidateIds(2,'автопарк',50) === []
        && $service->resolveSearchResults(2,[$uid]) === [], 'Поиск ограничен текущими правами на машину');
    checkAuto($service->readVehicleMetadata(1, $uid) === ['uid'=>$uid, 'title'=>'Автопарк №1'],
        'Внешнее чтение не включает журналы и внутренние поля');
    rejectAuto(404, fn () => $service->readVehicleMetadata(2, $uid));
    rejectAuto(404, fn () => $service->readVehicleMetadata(1, str_repeat('f', 32)));
    rejectAuto(403, fn () => $service->readVehicleMetadata(5, $uid));
    rejectAuto(403, fn () => $service->searchCandidateIds(5,'автопарк',50));
    rejectAuto(422, fn () => $service->searchCandidateIds(1,'автопарк',51));
    rejectAuto(422, fn () => $service->resolveSearchResults(1,[123]));
    rejectAuto(404, fn () => $service->show(2,$uid));
    rejectAuto(403, fn () => $service->show(5,$uid));
    rejectAuto(403, fn () => $run(1,'assign',1,['user_id'=>5,'role'=>'driver']));
    checkAuto($run(1,'assign',1,['user_id'=>2,'role'=>'driver'])['version'] === 2, 'Назначение водителя');
    checkAuto($service->show(2,$uid)['role'] === 'driver' && !isset($service->show(2,$uid)['assignments'])
        && array_column($service->listing(2,false)['items'],'uid') === [$uid],
        'Водитель видит только назначенную машину');
    checkAuto($service->readVehicleMetadata(2, $uid) === ['uid'=>$uid, 'title'=>'Автопарк №1'],
        'Внешнее чтение переиспользует действующее назначение водителя');
    rejectAuto(404, fn () => $service->readVehicleMetadata(2, $personal));
    checkAuto($service->searchCandidateIds(2,'автопарк',1) === [$uid]
        && $service->resolveSearchResults(2,[$uid,$personal]) === [$uid => [
            'uid'=>$uid, 'title'=>'Автопарк №1', 'href'=>'/auto/?vehicle='.$uid,
        ]], 'Поиск отдаёт только название доступной машины и точную ссылку');
    $driverCandidates = $service->searchCandidateIds(2,'автопарк',50);
    rejectAuto(403, fn () => $run(2,'rename',2,['title'=>'Вмешательство']));
    rejectAuto(409, fn () => $run(1,'archive',1));
    checkAuto($run(1,'assign',2,['user_id'=>3,'role'=>'manager','can_view_finance'=>true])['version'] === 3,
        'Управляющий назначен отдельно от водителя');
    checkAuto($run(3,'rename',3,['title'=>'Автопарк обновлён %_'])['version'] === 4, 'Управляющий правит карточку');
    checkAuto($service->resolveSearchResults(2,$driverCandidates,'Автопарк №1') === []
        && isset($service->resolveSearchResults(2,$driverCandidates,'%_')[$uid]),
        'Разрешение UID машины применяет тот же буквальный запрос');
    checkAuto($service->searchCandidateIds(2,'%_',50) === [$uid]
        && $service->searchCandidateIds(1,'%A',50) === []
        && $service->resolveSearchResults(2,$driverCandidates)[$uid]['title'] === 'Автопарк обновлён %_',
        'Символы поиска буквальные, название перечитывается');
    checkAuto($run(1,'archive',4)['version'] === 5 && $service->listing(2,false)['items'] === []
        && $service->show(2,$uid)['vehicle']['archived'], 'Архив сохраняет чтение для текущих участников');
    rejectAuto(404, fn () => $service->readVehicleMetadata(2, $uid));
    checkAuto($service->searchCandidateIds(2,'автопарк',50) === []
        && $service->resolveSearchResults(2,$driverCandidates) === [], 'Архив не попадает в общий поиск');

    rejectAuto(409, fn () => $run(3,'rename',5,['title'=>'Архив']));
    checkAuto($run(1,'revoke',5,['user_id'=>2])['version'] === 6, 'Отзыв возможен в архиве');
    rejectAuto(404, fn () => $service->show(2,$uid));
    checkAuto($run(1,'restore',6)['version'] === 7, 'Восстановление не сбрасывает историю');
    checkAuto($service->resolveSearchResults(2,$driverCandidates) === []
        && $service->searchCandidateIds(1,'автопарк',50) === [$uid], 'Отозванное назначение не оживает при восстановлении');

    rejectAuto(404, fn () => $service->show(2,$uid));
    rejectAuto(403, fn () => $run(3,'assign',7,['user_id'=>4,'role'=>'manager']));
    checkAuto($run(3,'assign',7,['user_id'=>4,'role'=>'driver'])['version'] === 8, 'Управляющий назначает только водителя');
    checkAuto(array_column($service->show(3,$uid)['assignments'],'user_id') === [4],
        'Управляющему доступен список только назначенных водителей');
    $history = $service->show(4,$uid)['history'];
    checkAuto(in_array('renamed', array_column($history,'event_type'), true)
        && !in_array('revoked',array_column($history,'event_type'),true),
        'Новый водитель видит полезную историю машины, но не закрытый список назначений');
    $pdo->exec("UPDATE users SET is_active=0 WHERE id=4");
    rejectAuto(403, fn () => $service->show(4,$uid));
    rejectAuto(404, fn () => $service->show(3,$personal));
    checkAuto(count($service->show(1,$uid)['history']) === 8, 'История сохраняет каждое разрешённое действие ровно один раз');
    $fuel = new \Modules\Auto\Services\FuelJournalService($db);
    $system = str_repeat('c',32);
    $addSystem = ['action'=>'add_system','uid'=>$system,'command_id'=>'auto-fuel-system-001',
        'at'=>'2026-12-01T10:00','fuel_type'=>'lpg','fuel_unit'=>'l','title'=>'Пропановый контур'];
    rejectAuto(403,fn () => $fuel->change(4,$uid,$addSystem));
    checkAuto($fuel->change(1,$uid,$addSystem)['uid'] === $system
       && $fuel->change(1,$uid,$addSystem)['replayed'], 'Повтор настройки не создаёт вторую систему');
    $pdo->exec("UPDATE users SET is_active=1 WHERE id=4");
    rejectAuto(403,fn () => $fuel->change(4,$uid,array_replace($addSystem,['command_id'=>'auto-fuel-driver-test'])));
    $record = ['action'=>'refuel','system_uid'=>$system,'distance_basis'=>'fuel_only','reset_confirmed'=>true,
        'trip_km'=>'80','odometer_km'=>'10000','at'=>'2026-12-01T11:00','quantity'=>'40','cost'=>'950.50',
        'is_full'=>true,'uid'=>str_repeat('d',32),'command_id'=>'auto-refuel-001'];
    checkAuto($fuel->change(4,$uid,$record)['uid'] === str_repeat('d',32), 'Водитель добавляет свою заправку');
    $fill2 = array_replace($record, ['at'=>'2026-12-02T11:00','quantity'=>'10','trip_km'=>'100',
        'odometer_km'=>'10100','is_full'=>false,'uid'=>str_repeat('e',32),'command_id'=>'auto-refuel-002']);
    $fill3 = array_replace($record, ['at'=>'2026-12-03T11:00','quantity'=>'28','trip_km'=>'250',
        'odometer_km'=>'10350','uid'=>str_repeat('f',32),'command_id'=>'auto-refuel-003']);
    $fuel->change(4,$uid,$fill2);
    $fuel->change(4,$uid,$fill3);
    checkAuto($fuel->change(4,$uid,$fill3)['replayed'], 'Повтор заправки возвращает квитанцию');
    $driver = $fuel->listing(4,$uid,$system);
    $ownerFuel = $fuel->listing(1,$uid,$system);
    checkAuto(count($driver['refuels']) === 3 && !array_key_exists('cost_amount',$driver['refuels'][0])
        && $driver['cycle']['rate_l_100km'] === 10.86 && $driver['cycle']['quality'] === 'measured'
        && $ownerFuel['refuels'][0]['cost_amount'] !== null, 'LPG и независимое право финансов');
    rejectAuto(404,fn () => $fuel->listing(2,$uid,$system));
    rejectAuto(404,fn () => $fuel->listing(1,$personal,$system));
    $badOdo = array_replace($record,['at'=>'2026-12-04T11:00','odometer_km'=>'10150',
        'uid'=>str_repeat('0',32),'command_id'=>'auto-refuel-bad-odo']);
    rejectAuto(409,fn () => $fuel->change(4,$uid,$badOdo));
    rejectAuto(422,fn () => $fuel->change(1,$uid,array_replace($addSystem,['uid'=>str_repeat('1',32),
        'fuel_type'=>'cng','command_id'=>'auto-fuel-bad-unit'])));
    $maintenance = new \Modules\Auto\Services\MaintenanceJournalService($db);
    $work = ['uid'=>str_repeat('3',32), 'command_id'=>'auto-maint-001', 'kind'=>'lpg_service',
        'title'=>'Заменён фильтр ГБО', 'at'=>'2026-12-01T12:00', 'odometer_km'=>'10010',
        'due_odometer_km'=>'10320', 'due_on'=>'2026-12-04', 'cost'=>'1200,5'];
    $pdo->exec($maintenanceMigration);
    rejectAuto(404, fn () => $maintenance->record(2,$uid,$work));
    checkAuto($maintenance->record(4,$uid,$work)['uid'] === $work['uid']
        && $maintenance->record(4,$uid,$work)['replayed'], 'Повтор записи ТО идемпотентен');
    $driverWork = $maintenance->listing(4,$uid,0)['entries'][0];
    $managerWork = $maintenance->listing(3,$uid,0)['entries'][0];
    checkAuto($driverWork['kind'] === 'lpg_service' && (int)$driverWork['actor_user_id'] === 4
        && !array_key_exists('cost_amount',$driverWork) && !array_key_exists('currency_code',$driverWork)
        && (float)$managerWork['cost_amount'] === 1200.5 && $driverWork['due_by_distance']
        && $driverWork['due_by_date'], 'Раздельный доступ к сумме, автор и оба срока');
    checkAuto($maintenance->listing(1,$personal,0)['entries'] === [], 'Работы одного автомобиля не переносятся в другой');
    rejectAuto(422, fn () => $maintenance->record(1,$uid,array_replace($work,['uid'=>str_repeat('4',32),
        'command_id'=>'auto-maint-bad-date','due_on'=>'2026-02-31'])));
    rejectAuto(409, fn () => $fuel->change(4,$uid,array_replace($record, ['at'=>'2026-12-01T12:05',
        'odometer_km'=>'10005','uid'=>str_repeat('5',32),'command_id'=>'auto-refuel-v-maint'])));
    rejectAuto(409, fn () => $maintenance->record(4,$uid,array_replace($work, ['at'=>'2026-12-01T12:05',
        'odometer_km'=>'10005','uid'=>str_repeat('6',32),'command_id'=>'auto-maint-v-fuel'])));
    checkAuto(count($maintenance->listing(1,$uid,0)['entries']) === 1
        && count($fuel->listing(1,$uid,$system)['refuels']) === 3, 'Нет дублей расходов и заправок');
    $historyBefore = [
        $fuel->listing(1,$uid,$system)['refuels'],
        $maintenance->listing(1,$uid,0)['entries'],
    ];
    rejectAuto(422, fn () => $fuel->change(4,$uid,array_replace($record,[
        'uid'=>str_repeat('91',16),'command_id'=>'auto-negative-refuel-odo','odometer_km'=>'-1',
    ])));
    rejectAuto(422, fn () => $maintenance->record(4,$uid,array_replace($work,[
        'uid'=>str_repeat('92',16),'command_id'=>'auto-negative-work-odo','odometer_km'=>'-1',
    ])));
    rejectAuto(422, fn () => $fuel->change(1,$uid,array_replace($addSystem,[
        'uid'=>str_repeat('93',16),'command_id'=>'auto-invalid-unit-history','fuel_type'=>'lpg','fuel_unit'=>'kg',
    ])));
    checkAuto($maintenance->record(4,$uid,$work)['replayed'], 'После отказа старую команду можно безопасно повторить');
    checkAuto([
        $fuel->listing(1,$uid,$system)['refuels'],
        $maintenance->listing(1,$uid,0)['entries'],
    ] === $historyBefore, 'Неверные единицы, отрицательный одометр и повтор не меняют существующую историю');

    $report = new \Modules\Auto\Services\VehicleReportService($db);
    $reportNow = new DateTimeImmutable('2026-12-04T20:00:00Z');
    $ownerReport = $report->listing(1,$uid,'2026-12-01','2026-12-03',$reportNow);
    checkAuto($ownerReport['odometer']['distance_m'] === 350000
        && $ownerReport['finance']['total']['known_total'] === '4052.0000'
        && $ownerReport['fuels'][0]['measured_cycle_cost_per_100km'] === '543.14',
        'Отчёт объединяет только текущий автомобиль и ровно один раз учитывает расходы');
    $driverReport = $report->listing(4,$uid,'2026-12-01','2026-12-03',$reportNow);
    checkAuto(!isset($driverReport['finance']) && !isset($driverReport['fuels'][0]['expenses'])
        && $driverReport['fuels'][0]['cycle']['rate_l_100km'] === 10.86,
        'Водитель видит пробег и расход, а не суммы или коэффициент стоимости');
    checkAuto($report->listing(1,$personal,'2026-12-01','2026-12-03',$reportNow)['odometer']['samples'] === 0,
        'Отчёт не смешивает автомобили');
    rejectAuto(404, fn () => $report->listing(2,$uid,'2026-12-01','2026-12-03',$reportNow));
    rejectAuto(422, fn () => $report->listing(1,$uid,'2025-12-01','2026-12-03',$reportNow));
    rejectAuto(422, fn () => $report->listing(1,$uid,'2026-12-03','2026-12-02',$reportNow));
    // The test double below cannot catch a mismatch between real Files search and resolution.
    $pdo->exec(file_get_contents($root . '/database/file_manager_schema.sql'));
    $pdo->exec("INSERT INTO permissions(code,module_id,description) VALUES('files.use','files','Тест');
        INSERT INTO role_permissions(role_id,permission_id) SELECT 1,id FROM permissions WHERE code='files.use';
        INSERT INTO user_files(id,uid,user_id,name,type,path,extension,is_deleted) VALUES
        (71,'real-receipt-owner',1,'Чек контрольный','file','/fixture/receipt.txt','txt',0),
        (72,'real-receipt-other',4,'Чек контрольный чужой','file','/fixture/foreign.txt','txt',0),
        (73,'real-receipt-deleted',1,'Чек контрольный удалённый','file','/fixture/deleted.txt','txt',1)");
    $realFiles = new \Modules\Files\FilesCalendarLinkProvider($db, exactFileHref:true);
    $genericFiles = new \Modules\Files\FilesCalendarLinkProvider($db);
    $realSources = new \Core\ModuleCapabilityRegistry();
    $realSources->register('files','workspace.files.resource-links',$realFiles);
    $realAutoReceipts = new \Modules\Auto\Services\JournalLinkService($db,$realSources,refuel:true);
    $searchReceipt = $realAutoReceipts->listing(1,$uid,$record['uid'],'file','Чек контрольный')['items'];
    checkAuto(count($searchReceipt) === 1 && $searchReceipt[0]['uid'] === 'real-receipt-owner'
        && $searchReceipt[0]['href'] === '/files/get/71/',
        'Поиск чека через настоящий Files должен вернуть прямую ссылку только на свой действующий файл');
    checkAuto($genericFiles->listCalendarLinkTargets(1,'Чек контрольный')[0]['href'] === '/files/',
        'Общий контракт поиска файлов не меняется');

    $sources = new \Core\ModuleCapabilityRegistry();
    $fileSource = new class implements \Core\WorkspaceCalendarLinkTargetProvider {
        public bool $revoked = false;
        public function listCalendarLinkTargets(int $userId, string $query = '', int $limit = 20): array {
            return array_values($this->resolveCalendarLinkTargets($userId, ['fixture-file']));
        }
        public function resolveCalendarLinkTarget(int $userId, string $uid): array {
            return $this->resolveCalendarLinkTargets($userId, [$uid])[$uid]
                ?? throw new DomainException('Нет доступа к файлу',404);
        }
        public function resolveCalendarLinkTargets(int $userId, array $uids): array {
            if ($this->revoked || $userId !== 1 || !in_array('fixture-file',$uids,true)) return [];
            return ['fixture-file'=>['uid'=>'fixture-file','title'=>'Закрытый чек','subtitle'=>'','href'=>'/files/get/71/']];
        }
    };
    $eventSource = new class implements \Core\WorkspaceCalendarLinkTargetProvider {
        public function listCalendarLinkTargets(int $userId, string $query = '', int $limit = 20): array {
            return array_values($this->resolveCalendarLinkTargets($userId, ['fixture-event']));
        }
        public function resolveCalendarLinkTarget(int $userId, string $uid): array {
            return $this->resolveCalendarLinkTargets($userId, [$uid])[$uid]
                ?? throw new DomainException('Нет доступа к событию',404);
        }
        public function resolveCalendarLinkTargets(int $userId, array $uids): array {
            if (!in_array($userId, [1,4],true) || !in_array('fixture-event',$uids,true)) return [];
            return ['fixture-event'=>['uid'=>'fixture-event','title'=>'Обслуживание','subtitle'=>'','href'=>'/calendar/']];
        }
    };
    $sources->register('files','workspace.files.resource-links',$fileSource);
    $sources->register('calendar','workspace.calendar.calendar-links',$eventSource);
    $links = new \Modules\Auto\Services\JournalLinkService($db,$sources);
    $attach = ['action'=>'add','kind'=>'file','target_uid'=>'fixture-file','command_id'=>'auto-link-file-1'];
    $receipts = new \Modules\Auto\Services\JournalLinkService($db,$sources,refuel:true);
    $receiptCommand = array_replace($attach,['command_id'=>'auto-refuel-file-1']);
    rejectAuto(403,fn () => $receipts->change(4,$uid,$record['uid'],$receiptCommand));
    rejectAuto(404,fn () => $receipts->listing(1,$personal,$record['uid'],null));
    rejectAuto(404,fn () => $receipts->listing(1,$uid,$work['uid'],null));
    rejectAuto(422,fn () => $receipts->change(1,$uid,$record['uid'],array_replace($receiptCommand,['kind'=>'event'])));
    checkAuto(count($receipts->listing(1,$uid,$record['uid'],'file')['items']) === 1,
        'Заправка ищет только доступные файлы по существующему провайдеру');
    checkAuto(!$receipts->change(1,$uid,$record['uid'],$receiptCommand)['replayed']
        && $receipts->change(1,$uid,$record['uid'],$receiptCommand)['replayed'],
        'Чек привязывается к заправке один раз');
    $items = $receipts->listing(1,$uid,$record['uid'],null);
    checkAuto($items['kinds'] === ['file'] && count($items['items']) === 1
        && $receipts->listing(4,$uid,$record['uid'],null)['items'] === []
        && $fuel->listing(3,$uid,null)['can_view_finance'] && $receipts->listing(3,$uid,$record['uid'],null)['items'] === []
        && $receipts->listing(3,$uid,$record['uid'],null)['items'] === []
        && $links->listing(1,$uid,$work['uid'],null)['items'] === [],
        'Чеки изолированы по записи и не выдаются без права расходов и исходного Files');
    $fileSource->revoked = true;
    checkAuto($receipts->listing(1,$uid,$record['uid'],null)['items'] === [],
        'Отзыв исходного Files скрывает имя и адрес чека');
    $fileSource->revoked = false;
    $receipts->change(1,$uid,$record['uid'],array_replace($receiptCommand,['action'=>'remove','command_id'=>'auto-refuel-file-remove']));
    checkAuto($receipts->listing(1,$uid,$record['uid'],null)['items'] === [] && !$fileSource->revoked,
        'Удаляется только ссылка на файл, не сам файл');
    $receipts->change(1,$uid,$record['uid'],array_replace($receiptCommand,['command_id'=>'auto-refuel-file-2']));
    $pdo->exec($refuelLinksMigration);
    checkAuto(count($receipts->listing(1,$uid,$record['uid'],null)['items']) === 1,
        'Повтор миграции сохраняет ссылку');
    rejectAuto(403,fn () => $links->change(4,$uid,$work['uid'],$attach));
    rejectAuto(404,fn () => $links->listing(1,$personal,$work['uid'],null));
    checkAuto(count($links->listing(1,$uid,$work['uid'],'file')['items']) === 1,'Поиск через Files');
    checkAuto(!$links->change(1,$uid,$work['uid'],$attach)['replayed']
        && $links->change(1,$uid,$work['uid'],$attach)['replayed'],'Повтор не дублирует связь');
    $links->change(4,$uid,$work['uid'],['action'=>'add','kind'=>'event','target_uid'=>'fixture-event',
        'command_id'=>'auto-link-event-1']);
    checkAuto(array_column($links->listing(4,$uid,$work['uid'],null)['items'],'kind') === ['event']
        && count($links->listing(1,$uid,$work['uid'],null)['items']) === 2,'Права проверяются на обеих сторонах');
    $fileSource->revoked=true;
    checkAuto($receipts->listing(1,$uid,$record['uid'],null)['items'] === [],'Отзыв права Files скрывает чек заправки');
    checkAuto(array_column($links->listing(1,$uid,$work['uid'],null)['items'],'kind') === ['event'],
        'После отзыва Files не выдаёт имя или адрес чека');
    $links->change(1,$uid,$work['uid'],array_replace($attach,['action'=>'remove','command_id'=>'auto-unlink-file-1']));
    $fileSource->revoked=false;
    checkAuto(count($links->listing(1,$uid,$work['uid'],null)['items']) === 1,'Отвязка удаляет только ссылку');
    $disabledLinks = new \Modules\Auto\Services\JournalLinkService($db,new \Core\ModuleCapabilityRegistry());
    checkAuto($disabledLinks->listing(1,$uid,$work['uid'],null)['items'] === [],'Авто работает без источников');

    // Одноразовые сроки проверяются на фиксированном времени без внешнего канала доставки.
    $later = array_replace($work,['uid'=>str_repeat('8',32),'command_id'=>'auto-maint-date-1','kind'=>'service',
        'title'=>'Проверка по календарю','due_odometer_km'=>'','due_on'=>'2026-12-05']);
    $maintenance->record(1,$uid,$later);
    $pdo->exec(file_get_contents($root . '/database/notifications_schema.sql'));
    $pdo->exec("INSERT INTO notification_subscriptions (user_id, category, email_enabled)
        VALUES (1, 'auto.maintenance', 1)");
    $pdo->exec("INSERT INTO notification_channel_configs (channel, owner_user_id, owner_scope, label, enabled, config_json)
        VALUES ('email', 1, 1, 'Изолированный тест', 1, JSON_OBJECT())");
    $reminder = new \Modules\Auto\Services\MaintenanceReminderService($db,
        new \App\Services\Notifications\NotificationService(
            new \App\Services\Notifications\DatabaseNotificationStore($db)));
    $early = new DateTimeImmutable('2026-12-03T18:00:00Z');
    $near = new DateTimeImmutable('2026-12-04T20:59:00Z');
    $afterLocalMidnight = new DateTimeImmutable('2026-12-04T21:00:00Z');
    checkAuto($reminder->run(20,$early) === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === 1,
        'Пробег перешёл порог раньше календарного срока');
    $pdo->exec($integrationsMigration);
    checkAuto($reminder->run(20,$near) === 0 && $reminder->run(20,$afterLocalMidnight) === 1
        && $reminder->run(20,$afterLocalMidnight) === 0, 'Локальная дата, повтор и миграция не дублируют уведомления');
    $notices = $pdo->query("SELECT e.event_name, e.category, e.payload_json,
        n.recipient_user_id, n.title, n.body, n.target_path
        FROM notification_events e JOIN notifications n ON n.event_id = e.id
        ORDER BY e.id")->fetchAll(PDO::FETCH_ASSOC);
    checkAuto(count($notices) === 2
        && (int) $pdo->query('SELECT COUNT(*) FROM notification_events')->fetchColumn() === 2,
        'Общее хранилище сохраняет ровно одно событие и уведомление на срок');
    foreach ($notices as $notice) {
        checkAuto((int) $notice['recipient_user_id'] === 1
            && $notice['target_path'] === '/auto/?vehicle=' . $uid
            && $notice['event_name'] === 'auto.maintenance_due'
            && $notice['category'] === 'auto.maintenance'
            && json_decode($notice['payload_json'], true, 512, JSON_THROW_ON_ERROR) === []
            && $notice['title'] === 'Наступил срок обслуживания автомобиля'
            && $notice['body'] === 'Откройте автомобильный журнал, чтобы проверить срок.',
            'Только владелец, внутренний переход и никаких данных журнала');
    }
    checkAuto((int) $pdo->query('SELECT COUNT(*) FROM notification_delivery_jobs')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM notification_delivery_attempts')->fetchColumn() === 0,
        'Даже с включённой почтой напоминания ТО не попадают во внешнюю очередь');
    $retire = ['action'=>'retire_system','uid'=>$system,'at'=>'2026-12-04T12:00','command_id'=>'auto-retire-001'];
    $fuel->change(1,$uid,$retire);
    checkAuto(count($fuel->listing(4,$uid,$system)['refuels']) === 3, 'Снятие ГБО не стирает историю');
    rejectAuto(409,fn () => $fuel->change(4,$uid,array_replace($record,['at'=>'2026-12-05T11:00',
        'uid'=>str_repeat('2',32),'command_id'=>'auto-refuel-closed'])));
    $run(1,'archive',8);
    rejectAuto(409, fn () => $maintenance->record(4,$uid,array_replace($work,
        ['uid'=>str_repeat('7',32),'command_id'=>'auto-maint-archived'])));
    checkAuto(count($maintenance->listing(4,$uid,0)['entries']) === 2, 'Архив не стирает обслуживание');
    rejectAuto(403, fn () => $links->change(1,$uid,$work['uid'],$attach));
    checkAuto(!$receipts->listing(1,$uid,$record['uid'],null)['can_edit'],'Архив не позволяет редактировать чек');
    rejectAuto(403,fn () => $receipts->change(1,$uid,$record['uid'],$receiptCommand));
    $run(1,'revoke',9,['user_id'=>4]);
    rejectAuto(404,fn () => $receipts->listing(4,$uid,$record['uid'],null));
    rejectAuto(404, fn () => $maintenance->listing(4,$uid,0));
    rejectAuto(404, fn () => $links->listing(4,$uid,$work['uid'],null));
    $transfer = new \Modules\Auto\Services\VehicleTransferService($db);
    rejectAuto(404, fn () => $transfer->export(4,$uid));
    rejectAuto(403, fn () => $transfer->export(3,$uid));
    $bundle = $transfer->export(1,$uid);
    checkAuto($bundle['vehicle']['archived'] && count($bundle['refuels']) === 3 && count($bundle['maintenance']) === 2
        && !isset($bundle['vehicle']['uid'],$bundle['refuels'][0]['uid'],$bundle['refuels'][0]['actor_user_id'])
        && !isset($bundle['maintenance'][0]['links'],$bundle['refuels'][0]['links']),
        'Переносит содержимое и архив, но не права, авторов и внешние ссылки');
    $contents = json_encode($bundle,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $plan = $transfer->preview(1,$contents);
    checkAuto($plan['refuels'] === 3 && $plan['maintenance'] === 2 && $plan['sha256'] === hash('sha256',$contents),
        'Предпросмотр привязан к точным байтам');
    rejectAuto(422, fn () => $transfer->import(1,$contents . ' ',$plan['sha256']));
    $copy = $transfer->import(1,$contents,$plan['sha256']);
    checkAuto($copy['uid'] !== $uid && !$copy['replayed']
        && $transfer->import(1,$contents,$plan['sha256'])['uid'] === $copy['uid'],
        'Перенос создаёт только одну новую машину, повтор не дублирует данные');
    $exportedAgain = $transfer->export(1,$copy['uid']);
    checkAuto($exportedAgain === $bundle && count($service->show(1,$copy['uid'])['assignments']) === 0,
        'Повторный экспорт сохраняет данные; назначения не наследуются');
    rejectAuto(404, fn () => $transfer->export(3,$copy['uid']));
    checkAuto(count($maintenance->listing(1,$uid,0)['entries']) === 2 && count($service->show(1,$copy['uid'])['history']) === 1,
        'Оригинал не изменён; у копии только собственное событие создания');
    // Отдельная машина для коррекции, замены, старых сроков и переносимой истории.
    $odoUid = str_repeat('b1',16);
    $odoSystem = str_repeat('b2',16);
    $odoEntry = str_repeat('b3',16);
    $odoWork = str_repeat('b4',16);
    $service->command(1,$odoUid,array_replace($add,['command_id'=>'odo-create','title'=>'Проверка одометра']));
    $service->command(1,$odoUid,['action'=>'assign','expected_version'=>1,'command_id'=>'odo-driver-a','user_id'=>4,'role'=>'driver']);
    $service->command(1,$odoUid,['action'=>'assign','expected_version'=>2,'command_id'=>'odo-driver-b','user_id'=>2,'role'=>'driver']);
    $systemInput = ['action'=>'add_system','uid'=>$odoSystem,'at'=>'2026-11-30T09:00','fuel_type'=>'gasoline',
        'fuel_unit'=>'l','title'=>'Бензин','command_id'=>'odo-fuel-system'];
    $fuel->change(1,$odoUid,$systemInput);
    $oldFill = ['action'=>'refuel','uid'=>$odoEntry,'system_uid'=>$odoSystem,'at'=>'2026-12-01T10:00',
        'quantity'=>'40','odometer_km'=>'1000','distance_basis'=>'fuel_only','is_full'=>true,'command_id'=>'odo-old-fill'];
    $fuel->change(4,$odoUid,$oldFill);
    $maintenance->record(1,$odoUid,array_replace($work,['uid'=>$odoWork,'at'=>'2026-12-01T12:00',
        'command_id'=>'odo-old-work','odometer_km'=>'1010','due_odometer_km'=>'1200','due_on'=>'']));
    $correction = ['action'=>'correct_refuel','entry_uid'=>$odoEntry,'odometer_km'=>'1005','reason'=>'Исправлена цифра',
        'expected_version'=>3,'command_id'=>'odo-correct-fill'];
    rejectAuto(403,fn () => $service->changeOdometer(2,$odoUid,$correction));
    rejectAuto(404,fn () => $service->changeOdometer(4,$odoUid,array_replace($correction,['entry_uid'=>$record['uid']])));
    rejectAuto(409,fn () => $service->changeOdometer(4,$odoUid,array_replace($correction,['odometer_km'=>'1011'])));
    checkAuto($service->changeOdometer(4,$odoUid,$correction)['version'] === 4
        && $service->changeOdometer(4,$odoUid,$correction)['replayed'],
        'Автор исправляет свою запись один раз; проверка обоих журналов');
    $history = $service->odometerHistory(1,$odoUid,0)['items'];
    checkAuto(count($history) === 1 && (int)$history[0]['actor_user_id'] === 4
        && (int)$history[0]['old_odometer_m'] === 1000000 && (int)$history[0]['new_odometer_m'] === 1005000
        && $history[0]['reason'] === 'Исправлена цифра'
        && !isset($service->odometerHistory(2,$odoUid,0)['items'][0]['reason']),
        'История сохраняет автора и показания; причину видит не любой читатель');
    $replacement = ['action'=>'replace_odometer','expected_version'=>4,'command_id'=>'odo-replace',
        'at'=>'2026-12-02T10:00','old_odometer_km'=>'1015','odometer_km'=>'50','reason'=>'Заменён прибор'];
    rejectAuto(403,fn () => $service->changeOdometer(4,$odoUid,$replacement));
    rejectAuto(409,fn () => $service->changeOdometer(1,$odoUid,array_replace($replacement,['expected_version'=>3])));
    checkAuto($service->changeOdometer(1,$odoUid,$replacement)['version'] === 5
        && (int)$maintenance->listing(1,$odoUid,0)['odometer_m'] === 50000,
        'Показание новой эпохи сразу становится текущим');
    $newFill = array_replace($oldFill,['uid'=>str_repeat('b5',16),'at'=>'2026-12-02T11:00',
        'odometer_km'=>'1250','command_id'=>'odo-new-fill']);
    $fuel->change(4,$odoUid,$newFill);
    checkAuto($fuel->listing(1,$odoUid,$odoSystem)['cycle']['rate_l_100km'] === null
        && $report->listing(1,$odoUid,'2026-12-01','2026-12-03',$reportNow)['odometer']['odometer_replaced'],
        'Даже увеличение числа после замены не замыкает старый цикл и не даёт ложного пробега');
    $oldWork = $maintenance->listing(1,$odoUid,0)['entries'][0];
    checkAuto($oldWork['due_distance_previous_odometer'] && !$oldWork['due_by_distance']
        && $reminder->run(20,$afterLocalMidnight) === 0,'Порог старого счётчика не отправляет ложного напоминания');
    $fuel->change(4,$odoUid,array_replace($newFill,['uid'=>str_repeat('b6',16),'at'=>'2026-12-03T11:00',
        'odometer_km'=>'1650','command_id'=>'odo-new-fill-2']));
    checkAuto($fuel->listing(1,$odoUid,$odoSystem)['cycle']['rate_l_100km'] === 10.0,
        'Между двумя новыми полными заправками расход снова измеряется');
    $pdo->exec($odometerMigration);
    checkAuto(count($service->odometerHistory(1,$odoUid,0)['items']) === 2,'Повтор миграции не меняет историю');
    $service->command(1,$odoUid,['action'=>'revoke','expected_version'=>5,'command_id'=>'odo-driver-revoke','user_id'=>4]);
    rejectAuto(404,fn () => $service->changeOdometer(4,$odoUid,$correction));
    rejectAuto(404,fn () => $service->odometerHistory(4,$odoUid,0));
    $odoBundle = $transfer->export(1,$odoUid);
    checkAuto($odoBundle['version'] === 2 && count($odoBundle['odometer_events']) === 2
        && $odoBundle['odometer_events'][0]['entry_ref'] === 1
        && !isset($odoBundle['odometer_events'][0]['actor_user_id'],$odoBundle['odometer_events'][0]['entry_uid']),
        'История переносит локальные ссылки и не раскрывает исходного автора или внутренний UID');
    $odoContents = json_encode($odoBundle,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $odoCopy = $transfer->import(1,$odoContents,hash('sha256',$odoContents));
    checkAuto($transfer->export(1,$odoCopy['uid']) === $odoBundle
        && (int)$service->show(1,$odoCopy['uid'])['vehicle']['version'] === 3,
        'Импорт сохраняет историю, эпохи и версии новой машины без назначения старых участников');
    // Прогноз по текущему счётчику с настройками и переносом.
    $settings = ['action'=>'set_forecast','uid'=>$odoSystem,'expected_version'=>0,'command_id'=>'odo-range-1',
        'capacity_l'=>'40','rate_low'=>'8','rate_high'=>'12','refuel_uid'=>'','level_low_l'=>'','level_high_l'=>''];
    rejectAuto(403,fn () => $fuel->change(2,$odoUid,$settings));
    rejectAuto(404,fn () => $fuel->change(1,$personal,$settings));
    checkAuto($fuel->change(1,$odoUid,$settings)['version'] === 1
        && $fuel->change(1,$odoUid,$settings)['replayed'],'Настройка бака версионируется и не дублируется');
    $onFull = $fuel->listing(2,$odoUid,$odoSystem)['forecast'];
    checkAuto($onFull['lower_km'] === 333 && $onFull['upper_km'] === 500
        && $onFull['source'] === 'manual_rate','Водитель видит оценку без доступа к расходам');
    rejectAuto(409,fn () => $fuel->change(1,$odoUid,array_replace($settings,['command_id'=>'odo-range-stale'])));
    $manualLevel = array_replace($settings,['expected_version'=>1,'command_id'=>'odo-range-2','refuel_uid'=>str_repeat('b6',16),
        'level_low_l'=>'12','level_high_l'=>'15']);
    rejectAuto(409,fn () => $fuel->change(1,$odoUid,array_replace($manualLevel,['refuel_uid'=>$odoEntry])));
    rejectAuto(422,fn () => $fuel->change(1,$odoUid,array_replace($manualLevel,['level_high_l'=>'41'])));
    checkAuto($fuel->change(1,$odoUid,$manualLevel)['version'] === 2,'Ручной остаток привязан к своей опорной записи');
    $fuel->change(2,$odoUid,array_replace($newFill,['uid'=>str_repeat('b7',16),'at'=>'2026-12-03T12:00',
        'odometer_km'=>'1700','quantity'=>'2','is_full'=>false,'command_id'=>'odo-range-partial']));
    $afterTopUp = $fuel->listing(1,$odoUid,$odoSystem)['forecast'];
    checkAuto($afterTopUp['lower_km'] === 66 && $afterTopUp['upper_km'] === 163,
        'Доливка увеличивает остаток после учёта участка до неё');
    $pdo->exec($forecastMigration);
    $rangeBundle = $transfer->export(1,$odoUid);
    checkAuto($rangeBundle['version'] === 3 && $rangeBundle['fuel_forecasts'][0]['level_refuel'] === 3,
        'Параметры переносятся по локальному номеру заправки, без внешнего UID');
    $rangeJson = json_encode($rangeBundle,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $rangeCopy = $transfer->import(1,$rangeJson,hash('sha256',$rangeJson));
    $copySystem = $fuel->listing(1,$rangeCopy['uid'],null)['systems'][0]['uid'];
    checkAuto($transfer->export(1,$rangeCopy['uid']) === $rangeBundle
        && $fuel->listing(1,$rangeCopy['uid'],$copySystem)['forecast'] === $afterTopUp,
        'Перенос v3 сохраняет тот же рассчитанный диапазон и опорную заправку');
    // Выбор в двухтопливной машине не переписывает журналы или расход.
    $gas = str_repeat('b8',16);
    $future = str_repeat('b9',16);
    $fuel->change(1,$odoUid,array_replace($systemInput,['uid'=>$gas,'fuel_type'=>'lpg','title'=>'Пропан',
        'command_id'=>'odo-pref-propane']));
    $fillGas = array_replace($oldFill,['uid'=>str_repeat('ba',16),'system_uid'=>$gas,'at'=>'2026-12-03T13:00',
        'odometer_km'=>'1700','quantity'=>'7','command_id'=>'odo-pref-refuel']);
    $fuel->change(2,$odoUid,$fillGas);
    // One owner, two cars: the fuel selector and reports must not share journals.
    $personalFuel = str_repeat('be',16);
    $fuel->change(1,$personal,array_replace($systemInput,[
        'uid'=>$personalFuel,'command_id'=>'auto-personal-gasoline-system',
    ]));
    foreach ([['bf','2026-12-01T10:00','2000','35','100'],['c1','2026-12-03T10:00','2400','32','80']] as
            [$entry,$at,$distance,$litres,$cost]) {
        $fuel->change(1,$personal,array_replace($oldFill,[
            'uid'=>str_repeat($entry,16),'system_uid'=>$personalFuel,'at'=>$at,'odometer_km'=>$distance,
            'quantity'=>$litres,'cost'=>$cost,'command_id'=>'auto-personal-gasoline-'.$entry,
        ]));
    }
    checkAuto(array_column($fuel->listing(1,$personal,null)['systems'],'fuel_type') === ['gasoline']
        && array_column($fuel->listing(1,$odoUid,null)['systems'],'fuel_type') === ['lpg','gasoline'],
        'В одном аккаунте у одной машины только бензин, у другой — бензин и пропан');
    rejectAuto(404, fn () => $fuel->listing(1,$personal,$gas));
    rejectAuto(404, fn () => $fuel->listing(1,$odoUid,$personalFuel));
    $personalFuelReport = $report->listing(1,$personal,'2026-12-01','2026-12-03',$reportNow);
    $dualFuelReport = $report->listing(1,$odoUid,'2026-12-01','2026-12-03',$reportNow);
    checkAuto(array_column($personalFuelReport['fuels'],'uid') === [$personalFuel]
        && $personalFuelReport['fuels'][0]['refuels'] === 2
        && $personalFuelReport['fuels'][0]['cycle']['rate_l_100km'] === 8.0
        && $personalFuelReport['odometer']['distance_m'] === 400000
        && $personalFuelReport['finance']['total']['known_total'] === '180.0000'
        && count($dualFuelReport['fuels']) === 2
        && array_intersect([$odoSystem,$gas],array_column($dualFuelReport['fuels'],'uid')) === [$odoSystem,$gas],
        'Отчёты двух машин не смешивают заправки, пробег или расходы');
    $fuel->change(1,$odoUid,array_replace($systemInput,['uid'=>$future,'fuel_type'=>'cng','fuel_unit'=>'kg',
        'at'=>'2091-01-01T10:00','title'=>'Будущий метан','command_id'=>'odo-pref-future']));
    $preference = ['action'=>'set_preferences','uid'=>$odoUid,'expected_version'=>0,'command_id'=>'odo-pref-set',
        'primary_uid'=>$gas,'secondary_uid'=>$odoSystem];
    rejectAuto(403,fn () => $fuel->change(2,$odoUid,$preference));
    rejectAuto(404,fn () => $fuel->change(1,$odoUid,array_replace($preference,['primary_uid'=>$system])));
    rejectAuto(409,fn () => $fuel->change(1,$odoUid,array_replace($preference,['primary_uid'=>$future])));
    rejectAuto(422,fn () => $fuel->change(1,$odoUid,array_replace($preference,['primary_uid'=>$odoSystem])));
    checkAuto($fuel->change(1,$odoUid,$preference)['version'] === 1 && $fuel->change(1,$odoUid,$preference)['replayed'],
        'Выбор контуров версионируется и повторяется без изменений');
    $driverPreference = $fuel->listing(2,$odoUid,null)['fuel_preference'];
    checkAuto($driverPreference['primary_uid'] === $gas && $driverPreference['secondary_uid'] === $odoSystem
        && count($fuel->listing(2,$odoUid,$gas)['refuels']) === 1
        && $fuel->listing(2,$odoUid,$odoSystem)['forecast'] === $afterTopUp,
        'Участник видит две отдельные системы и неизменный прогноз бензина');
    rejectAuto(409, fn () => $fuel->change(1,$odoUid,array_replace($preference,['command_id'=>'odo-pref-stale'])));
    $fuel->change(1,$odoUid,['action'=>'retire_system','uid'=>$gas,'at'=>'2026-12-04T09:00','command_id'=>'odo-pref-retire']);
    checkAuto($fuel->listing(1,$odoUid,null)['fuel_preference']['primary_uid'] === null
        && $fuel->listing(1,$odoUid,null)['fuel_preference']['secondary_uid'] === $odoSystem
        && count($fuel->listing(1,$odoUid,$gas)['refuels']) === 1,
        'Снятие ГБО исключает его из текущего выбора, но сохраняет старую запись и бензиновый контур');
    $pdo->exec($preferenceMigration);
    $v4 = $transfer->export(1,$odoUid);
    checkAuto($v4['version'] === 4 && $v4['fuel_preferences'] === ['primary_ref'=>2,'secondary_ref'=>1],
        'Переносит выбор и историю по локальным номерам контуров');
    $v4json = json_encode($v4,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $prefCopy = $transfer->import(1,$v4json,hash('sha256',$v4json));
    $copyPref = $fuel->listing(1,$prefCopy['uid'],null)['fuel_preference'];
    checkAuto($transfer->export(1,$prefCopy['uid']) === $v4 && $copyPref['primary_uid'] === null
        && $copyPref['secondary_uid'] !== null && $copyPref['secondary_uid'] !== $odoSystem,
        'Копия сохраняет выбор в собственных контурах, не восстанавливает снятый в активные');
    $clear = array_replace($preference,['expected_version'=>1,'command_id'=>'odo-pref-clear','primary_uid'=>null,'secondary_uid'=>'']);
    $fuel->change(1,$odoUid,$clear);
    checkAuto($fuel->listing(1,$odoUid,null)['fuel_preference']['secondary_uid'] === null
        && $transfer->export(1,$odoUid)['version'] === 3,'После очистки выбор не требуется для переноса');

    // Метан в единицах чека и пропан остаются независимыми даже в одном отчёте.
    $meters = str_repeat('71',16);
    $kilos = str_repeat('72',16);
    foreach ([[$meters,'m3','Метан в м³'],[$kilos,'kg','Метан в кг']] as [$cngUid,$unit,$title]) {
        $fuel->change(1,$odoUid,array_replace($systemInput,['uid'=>$cngUid,'fuel_type'=>'cng',
            'fuel_unit'=>$unit,'title'=>$title,'command_id'=>'cng-system-'.$unit]));
    }
    foreach ([
        [$meters,'2026-12-03T14:00','12,375','1700','73'],
        [$kilos,'2026-12-03T15:00','8,125','1700','74'],
        [$meters,'2026-12-03T16:00','7,625','1750','75'],
    ] as [$cngUid,$time,$quantity,$odometer,$suffix]) {
        $refuelCng = array_replace($oldFill,['uid'=>str_repeat($suffix,16),'system_uid'=>$cngUid,
            'at'=>$time,'odometer_km'=>$odometer,'quantity'=>$quantity,'is_full'=>true,
            'trip_km'=>'','distance_basis'=>'fuel_only','command_id'=>'cng-refuel-'.$suffix]);
        checkAuto(!$fuel->change(1,$odoUid,$refuelCng)['replayed'] && $fuel->change(1,$odoUid,$refuelCng)['replayed'],
            'Повтор команды CNG не дублирует запись');
    }
    foreach ([[$meters,'m3',2,20000,15.25],[$kilos,'kg',1,8125,null]] as [$cngUid,$unit,$number,$total,$rate]) {
        $cngJournal = $fuel->listing(1,$odoUid,$cngUid);
        checkAuto(count($cngJournal['refuels']) === $number
            && array_unique(array_column($cngJournal['refuels'],'fuel_unit')) === [$unit]
            && array_sum(array_column($cngJournal['refuels'],'quantity_milli')) === $total
            && ($cngJournal['cycle']['rate_per_100km'] ?? null) === $rate
            && ($cngJournal['cycle']['rate_unit'] ?? null) === ($rate !== null ? $unit : null)
            && $cngJournal['cycle']['rate_l_100km'] === null && $cngJournal['forecast']['lower_km'] === null,
            'Журнал рассчитывает метан в исходной единице только после закрытия цикла, без прогноза');
    }
    $byFuel = array_column($report->listing(1,$odoUid,'2026-12-03','2026-12-03',$reportNow)['fuels'],null,'uid');
    checkAuto($byFuel[$meters]['filled_milli'] === 20000 && $byFuel[$meters]['fuel_unit'] === 'm3'
        && $byFuel[$kilos]['filled_milli'] === 8125 && $byFuel[$kilos]['fuel_unit'] === 'kg'
        && $byFuel[$meters]['cycle']['rate_per_100km'] === 15.25 && $byFuel[$meters]['cycle']['rate_unit'] === 'm3'
        && $byFuel[$gas]['filled_milli'] === 7000 && $byFuel[$gas]['fuel_unit'] === 'l',
        'Отчёт не смешивает объёмы метана в м³ и кг с литрами пропана');
    $cngBundle = $transfer->export(1,$odoUid);
    $cngJson = json_encode($cngBundle,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $cngCopy = $transfer->import(1,$cngJson,hash('sha256',$cngJson));
    checkAuto($transfer->export(1,$cngCopy['uid']) === $cngBundle,
        'Перенос сохраняет обе исходные единицы и точное количество');
    // Один автомобиль: категории ГБО и обычные расходы не подменяют друг друга.
    $categoryVehicle = str_repeat('90',16);
    $service->command(1,$categoryVehicle,array_replace($add,[
        'command_id'=>'auto-maint-category-car','usage_mode'=>'personal','title'=>'Проверка категорий',
    ]));
    $categoryEntries = [];
    foreach (['lpg_install','lpg_tune','lpg_service','lpg_repair','lpg_inspection',
        'service','repair','part','expense'] as $index => $kind) {
        $entryUid = str_repeat(sprintf('%02x',0xa0 + $index),16);
        $categoryEntries[$entryUid] = $kind;
        $entry = ['uid'=>$entryUid,'command_id'=>'auto-maint-kind-'.$kind,'kind'=>$kind,
            'title'=>'Профиль категории '.$kind,'at'=>sprintf('2026-12-01T10:%02d',$index),
            'odometer_km'=>(string)(1000 + $index),'cost'=>'10.50'];
        checkAuto(!$maintenance->record(1,$categoryVehicle,$entry)['replayed']
            && $maintenance->record(1,$categoryVehicle,$entry)['replayed'],
            'Повтор категории не создаёт дубликат');
    }
    $savedKinds = array_column($maintenance->listing(1,$categoryVehicle,0)['entries'],'kind','uid');
    ksort($categoryEntries);
    ksort($savedKinds);
    checkAuto($savedKinds === $categoryEntries, 'Категории ГБО и обычные расходы сохранены раздельно');

    // Retrofit after a year must not reclassify or overwrite the gasoline/maintenance history.
    $retrofit = str_repeat('d1',16);
    $retrofitPetrol = str_repeat('d2',16);
    $retrofitLpg = str_repeat('d3',16);
    $service->command(1,$retrofit,array_replace($add,['command_id'=>'auto-retrofit-car',
        'usage_mode'=>'personal','title'=>'ГБО через год']));
    $fuel->change(1,$retrofit,array_replace($systemInput,['uid'=>$retrofitPetrol,
        'at'=>'2025-12-01T09:00','command_id'=>'auto-retrofit-petrol']));
    $fuel->change(1,$retrofit,array_replace($oldFill,['uid'=>str_repeat('d4',16),
        'system_uid'=>$retrofitPetrol,'at'=>'2025-12-01T10:00','odometer_km'=>'1000',
        'command_id'=>'auto-retrofit-old-refuel']));
    $maintenance->record(1,$retrofit,['uid'=>str_repeat('d5',16),'command_id'=>'auto-retrofit-old-service',
        'kind'=>'service','title'=>'ТО на бензине','at'=>'2025-12-01T11:00','odometer_km'=>'1010','cost'=>'100']);
    $beforeRetrofit = [
        $fuel->listing(1,$retrofit,$retrofitPetrol)['refuels'],
        $maintenance->listing(1,$retrofit,0)['entries'],
        $report->listing(1,$retrofit,'2025-12-01','2025-12-01',$reportNow),
    ];
    $fuel->change(1,$retrofit,array_replace($systemInput,['uid'=>$retrofitLpg,'fuel_type'=>'lpg',
        'at'=>'2026-12-01T09:00','title'=>'Пропан','command_id'=>'auto-retrofit-lpg']));
    $maintenance->record(1,$retrofit,['uid'=>str_repeat('d6',16),'command_id'=>'auto-retrofit-install',
        'kind'=>'lpg_install','title'=>'Установка ГБО','at'=>'2026-12-01T10:00','odometer_km'=>'2000','cost'=>'200']);
    $fuel->change(1,$retrofit,array_replace($oldFill,['uid'=>str_repeat('d7',16),'system_uid'=>$retrofitLpg,
        'at'=>'2026-12-01T11:00','odometer_km'=>'2001','quantity'=>'18','command_id'=>'auto-retrofit-lpg-refuel']));
    $afterRetrofit = $maintenance->listing(1,$retrofit,0)['entries'];
    checkAuto(count($afterRetrofit) === 2 && $afterRetrofit[0]['kind'] === 'lpg_install'
        && [$fuel->listing(1,$retrofit,$retrofitPetrol)['refuels'], [$afterRetrofit[1]],
            $report->listing(1,$retrofit,'2025-12-01','2025-12-01',$reportNow)] === $beforeRetrofit
        && count($fuel->listing(1,$retrofit,$retrofitLpg)['refuels']) === 1,
        'Установка ГБО через год не изменяет записи бензина, прежнее ТО и отчёт исходного периода');

    echo 'Авто: карточки, права, отзыв, история, архив, журнал заправок и повтор — ' . ($prefix ?: 'без префикса') . PHP_EOL;
}
