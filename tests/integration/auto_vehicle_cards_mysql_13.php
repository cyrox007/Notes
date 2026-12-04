<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/RuntimeAutoloader.php';
\Core\RuntimeAutoloader::register($root);
require_once $root . '/modules/auto/runtime.php';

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
$fresh = file_get_contents($root . '/database/auto_schema.sql');
$migration = file_get_contents($root . '/database/migrations/20261204_auto_vehicle_cards.sql');
$refuelsMigration = file_get_contents($root . '/database/migrations/20261204_auto_refuels.sql');
$maintenanceMigration = file_get_contents($root . '/database/migrations/20261204_auto_maintenance.sql');
checkAuto($fresh === $migration . "\n" . $refuelsMigration . $maintenanceMigration, 'Расхождение схемы и миграции');
foreach (['', 'auto_'] as $prefix) {
    putenv('DBPREFIX=' . $prefix);
    $pdo = new PrefixPDO($dsn, getenv('TEST_DB_USER') ?: 'workspace', getenv('TEST_DB_PASS') ?: 'workspace',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT DEFAULT 1,account_status VARCHAR(20) DEFAULT 'active');
        CREATE TABLE roles(id INT PRIMARY KEY,code VARCHAR(32));
        CREATE TABLE permissions(id INT AUTO_INCREMENT PRIMARY KEY,code VARCHAR(96) UNIQUE,module_id VARCHAR(64),description TEXT);
        CREATE TABLE user_roles(user_id INT,role_id INT);
        CREATE TABLE role_permissions(role_id INT,permission_id INT,UNIQUE KEY(role_id,permission_id));
        INSERT INTO roles VALUES(1,'user'),(2,'guest'); INSERT INTO users(id) VALUES(1),(2),(3),(4),(5);
        INSERT INTO user_roles VALUES(1,1),(2,1),(3,1),(4,1),(5,2)");
    $pdo->exec($prefix === '' ? $fresh : $migration . $refuelsMigration . $maintenanceMigration);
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
    rejectAuto(404, fn () => $service->show(2,$uid));
    rejectAuto(403, fn () => $service->show(5,$uid));
    rejectAuto(403, fn () => $run(1,'assign',1,['user_id'=>5,'role'=>'driver']));
    checkAuto($run(1,'assign',1,['user_id'=>2,'role'=>'driver'])['version'] === 2, 'Назначение водителя');
    checkAuto($service->show(2,$uid)['role'] === 'driver' && !isset($service->show(2,$uid)['assignments'])
        && array_column($service->listing(2,false)['items'],'uid') === [$uid],
        'Водитель видит только назначенную машину');
    rejectAuto(403, fn () => $run(2,'rename',2,['title'=>'Вмешательство']));
    rejectAuto(409, fn () => $run(1,'archive',1));
    checkAuto($run(1,'assign',2,['user_id'=>3,'role'=>'manager','can_view_finance'=>true])['version'] === 3,
        'Управляющий назначен отдельно от водителя');
    checkAuto($run(3,'rename',3,['title'=>'Автопарк обновлён'])['version'] === 4, 'Управляющий правит карточку');
    checkAuto($run(1,'archive',4)['version'] === 5 && $service->listing(2,false)['items'] === []
        && $service->show(2,$uid)['vehicle']['archived'], 'Архив сохраняет чтение для текущих участников');
    rejectAuto(409, fn () => $run(3,'rename',5,['title'=>'Архив']));
    checkAuto($run(1,'revoke',5,['user_id'=>2])['version'] === 6, 'Отзыв возможен в архиве');
    rejectAuto(404, fn () => $service->show(2,$uid));
    checkAuto($run(1,'restore',6)['version'] === 7, 'Восстановление не сбрасывает историю');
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
        'due_odometer_km'=>'10320', 'due_on'=>'2026-12-03', 'cost'=>'1200,5'];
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
    $retire = ['action'=>'retire_system','uid'=>$system,'at'=>'2026-12-04T12:00','command_id'=>'auto-retire-001'];
    $fuel->change(1,$uid,$retire);
    checkAuto(count($fuel->listing(4,$uid,$system)['refuels']) === 3, 'Снятие ГБО не стирает историю');
    rejectAuto(409,fn () => $fuel->change(4,$uid,array_replace($record,['at'=>'2026-12-05T11:00',
        'uid'=>str_repeat('2',32),'command_id'=>'auto-refuel-closed'])));
    $run(1,'archive',8);
    rejectAuto(409, fn () => $maintenance->record(4,$uid,array_replace($work,
        ['uid'=>str_repeat('7',32),'command_id'=>'auto-maint-archived'])));
    checkAuto(count($maintenance->listing(4,$uid,0)['entries']) === 1, 'Архив не стирает обслуживание');
    $run(1,'revoke',9,['user_id'=>4]);
    rejectAuto(404, fn () => $maintenance->listing(4,$uid,0));
    echo 'Авто: карточки, права, отзыв, история, архив, журнал заправок и повтор — ' . ($prefix ?: 'без префикса') . PHP_EOL;
}
