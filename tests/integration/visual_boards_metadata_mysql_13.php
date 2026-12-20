<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/RuntimeAutoloader.php';
\Core\RuntimeAutoloader::register($root);
require_once $root . '/modules/boards/services/BoardAccessService.php';
require_once $root . '/modules/boards/services/BoardObjectService.php';
require_once $root . '/modules/boards/services/BoardDiscussionService.php';
require_once $root . '/modules/boards/services/BoardHistoryService.php';
require_once $root . '/modules/boards/services/BoardMetadataService.php';

use Core\DatabaseManager;
use Core\PrefixPDO;
use Modules\Boards\Services\BoardMetadataService;

function checkBoard(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function rejectBoard(int $expected, callable $call): void
{
    try { $call(); }
    catch (InvalidArgumentException $error) {
        checkBoard($expected === 422, 'Неожиданная ошибка проверки: ' . $error->getMessage());
        return;
    } catch (DomainException $error) {
        checkBoard($error->getCode() === $expected, 'Неожиданный отказ: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException("Ожидался отказ $expected");
}

$database = getenv('TEST_DB_NAME') ?: '';
checkBoard(str_contains($database, 'test'), 'Нужна одноразовая база');
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('TEST_DB_HOST') ?: '127.0.0.1',
    (int) (getenv('TEST_DB_PORT') ?: 3306), $database);
$fresh = file_get_contents($root . '/database/boards_schema.sql');
$migration = file_get_contents($root . '/database/migrations/20261203_boards_metadata.sql');
$accessMigration = file_get_contents($root . '/database/migrations/20261203_boards_sharing.sql');
$objectsMigration = file_get_contents($root . '/database/migrations/20261203_boards_objects.sql');
$presenceMigration = file_get_contents($root . '/database/migrations/20261204_boards_presence.sql');
$discussionMigration = file_get_contents($root . '/database/migrations/20261204_boards_discussions.sql');
$historyMigration = file_get_contents($root . '/database/migrations/20261204_boards_history.sql');
checkBoard($fresh === $migration . "\n" . $accessMigration . "\n" . $objectsMigration . "\n" . $presenceMigration . "\n" . $discussionMigration . "\n" . $historyMigration, 'Расхождение новой установки и миграции');
foreach (['', 'boards_'] as $prefix) {
    putenv('DBPREFIX=' . $prefix);
    $pdo = new PrefixPDO($dsn, getenv('TEST_DB_USER') ?: 'workspace', getenv('TEST_DB_PASS') ?: 'workspace',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT DEFAULT 1,account_status VARCHAR(20) DEFAULT 'active',deletion_requested_at DATETIME DEFAULT NULL,anonymized_at DATETIME DEFAULT NULL);
        CREATE TABLE system_settings(setting_key VARCHAR(64) PRIMARY KEY,setting_value TEXT NOT NULL);
        INSERT INTO system_settings VALUES('installation_id','bead0000-0000-4000-8000-000000000022');
        CREATE TABLE roles(id INT PRIMARY KEY,code VARCHAR(32));
        CREATE TABLE permissions(id INT AUTO_INCREMENT PRIMARY KEY,code VARCHAR(96) UNIQUE,module_id VARCHAR(64),description TEXT);
        CREATE TABLE user_roles(user_id INT,role_id INT);
        CREATE TABLE role_permissions(role_id INT,permission_id INT,UNIQUE KEY(role_id,permission_id));
        INSERT INTO roles VALUES(1,'user'),(2,'guest'); INSERT INTO users(id) VALUES(1),(2),(3),(4);
        INSERT INTO user_roles VALUES(1,1),(2,1),(3,2),(4,1)");
    try {
        $pdo->exec($prefix === '' ? $fresh : $migration . $accessMigration . $objectsMigration . $presenceMigration . $discussionMigration . $historyMigration);
        $pdo->exec(file_get_contents($root . '/database/notifications_schema.sql'));
        $pdo->exec(file_get_contents($root . '/database/migrations/20261017_mutation_commands.sql'));
        $db = DatabaseManager::forConnection($pdo);
        $service = new BoardMetadataService($db);
        $uid = str_repeat('a',32);
        $copy = str_repeat('b',32);
        $other = str_repeat('c',32);
        $add = fn() => $service->change(1,$uid,'create','boards-create-001',title:'План 100%');
        checkBoard($add()['version'] === 1 && $add()['replayed'] === true, 'Повтор создания не идемпотентен');
        $pdo->exec($migration);
        checkBoard($service->show(1,$uid)['title'] === 'План 100%' &&
            (int) $db->fetchValue("SELECT COUNT(*) FROM permissions WHERE code='boards.use'") === 1, 'Повтор схемы испортил запись');
        $service->change(2,$other,'create','boards-create-002',title:'План другого');
        rejectBoard(404, fn() => $service->show(2,$uid));
        rejectBoard(404, fn() => $service->change(2,$uid,'rename','boards-foreign-001',1,'Чужая'));
        rejectBoard(404, fn() => $service->change(1,$uid,'duplicate','boards-copy-collision',1,copyUid:$other));
        rejectBoard(403, fn() => $service->show(3,$uid));
        checkBoard(array_column($service->listing(1,'active','%')['items'],'uid') === [$uid]
            && $service->listing(2,'active','%')['items'] === [], 'Поиск раскрывает чужие строки или трактует % как шаблон');
        $target = ['uid'=>$uid,'title'=>'План 100%','subtitle'=>'Визуальная доска','href'=>'/boards/?board='.$uid];
        checkBoard($service->listCalendarLinkTargets(1,'%',1) === [$target]
            && $service->listCalendarLinkTargets(2,'%',1) === [], 'Поставщик досок не соблюдает права поиска');
        $beforeQuery = Core\ORM::getQueryStats();
        $batch = $service->resolveCalendarLinkTargets(1,[$uid,$other,$uid,str_repeat('f',32)]);
        checkBoard($batch === [$uid=>$target] && Core\ORM::getQueryStats() === $beforeQuery + 1,
            'Пакет целей добавил запросы на каждую доску или раскрыл закрытую цель');
        rejectBoard(404,fn () => $service->resolveCalendarLinkTarget(2,$uid));
        $searchCapability = Core\WorkspaceSearchProvider::CAPABILITY_PREFIX . 'boards';
        $manifest = json_decode(file_get_contents($root . '/modules/boards/module.json'), true, flags: JSON_THROW_ON_ERROR);
        require_once $root . '/modules/boards/BoardsRuntimeProvider.php';
        $provider = (new Modules\Boards\BoardsRuntimeProvider())->capabilities()[$searchCapability];
        $searchRegistry = new Core\ModuleCapabilityRegistry();
        checkBoard(in_array($searchCapability,$manifest['capabilities'],true)
            && $provider instanceof Core\WorkspaceSearchProvider, 'Поиск не объявлен в контракте модуля');
        $searchRegistry->register('boards',$searchCapability,$provider);
        $searchRegistry->seal();
        checkBoard($searchRegistry->require($searchCapability,Core\WorkspaceSearchProvider::class) === $provider,
            'Поставщик не доступен через платформенный реестр');
        checkBoard($service->searchCandidateIds(1,'%',1) === [$uid]
            && $service->searchCandidateIds(2,'План 100%',10) === [], 'Нарушена буквальность или приватность поиска');
        checkBoard($service->resolveSearchResults(1,[$uid,$other,$uid]) === [
            $uid=>['uid'=>$uid,'title'=>'План 100%','href'=>'/boards/?board='.$uid],
        ], 'Поиск вернул постороннюю доску, дубликат или лишнее поле');
        rejectBoard(403,fn () => $service->searchCandidateIds(3,'План',1));
        rejectBoard(422,fn () => $service->searchCandidateIds(1,' ',1));
        rejectBoard(422,fn () => $service->searchCandidateIds(1,str_repeat('x',101),1));
        rejectBoard(422,fn () => $service->searchCandidateIds(1,'План',51));
        rejectBoard(422,fn () => $service->resolveSearchResults(1,array_fill(0,51,$uid)));

        rejectBoard(403,fn () => $service->listCalendarLinkTargets(3));
        rejectBoard(403,fn () => $service->resolveCalendarLinkTargets(3,[$uid]));
        rejectBoard(422,fn () => $service->resolveCalendarLinkTargets(1,array_fill(0,101,$uid)));
        rejectBoard(422,fn () => $service->resolveCalendarLinkTargets(1,[$uid,'not-a-board']));

        $rename = $service->change(1,$uid,'rename','boards-rename-001',1,'Новый план');
        checkBoard($rename['version'] === 2, 'Переименование не повышает версию');
        checkBoard($service->resolveSearchResults(1, [$uid], '%') === []
            && $service->resolveSearchResults(1, [$uid], 'новый план')[$uid]['title'] === 'Новый план',
            'Разрешение UID должно исключить старое буквальное совпадение после переименования');
        $conflict = fn() => $service->change(1,$uid,'archive','boards-stale-001',1);
        checkBoard($conflict()['current_version'] === 2 && $conflict()['replayed'], 'Потерян конфликт или его повтор');
        $duplicate = fn() => $service->change(1,$uid,'duplicate','boards-copy-001',2,copyUid:$copy);
        checkBoard($duplicate()['uid'] === $copy && $duplicate()['replayed']
            && $service->show(1,$copy)['title'] === 'Новый план'
            && $service->show(1,$uid)['version'] === 2, 'Копирование изменило источник или имя');
        checkBoard($service->change(1,$uid,'archive','boards-archive-001',2)['state'] === 'archived', 'Архив не установлен');
        checkBoard($service->listCalendarLinkTargets(1,'Новый план') === [
            ['uid'=>$copy,'title'=>'Новый план','subtitle'=>'Визуальная доска','href'=>'/boards/?board='.$copy],
        ] && $service->resolveCalendarLinkTarget(1,$uid)['subtitle'] === 'Архивная доска',
            'Поиск включает архив или ломает ранее сохранённую ссылку');
        checkBoard($service->searchCandidateIds(1,'Новый план',1) === [$copy]
            && $service->resolveSearchResults(1,[$uid]) === [], 'Архив не должен возвращаться через старого кандидата');
        rejectBoard(409, fn() => $service->change(1,$uid,'rename','boards-archive-read-only',3,'Нет'));
        rejectBoard(409, fn() => $service->change(1,$uid,'duplicate','boards-archive-duplicate',3,copyUid:str_repeat('d',32)));
        $delete = fn() => $service->change(1,$uid,'delete','boards-delete-001',3);
        checkBoard($delete()['state'] === 'deleted' && $delete()['replayed'], 'Мягкое удаление или повтор не сохранены');
        checkBoard(!in_array($uid,array_column($service->listing(1,'active')['items'],'uid'),true)
            && array_column($service->listing(1,'deleted')['items'],'uid') === [$uid], 'Корзина смешана со списком');
        rejectBoard(404,fn () => $service->resolveCalendarLinkTarget(1,$uid));
        checkBoard($service->change(1,$uid,'restore','boards-restore-001',4)['state'] === 'archived'
            && $service->change(1,$uid,'restore','boards-unarchive-001',5)['state'] === 'active',
            'Восстановление не сохранило прежнее состояние');
        $pdo->exec($accessMigration);
        $guest = new BoardMetadataService(DatabaseManager::forConnection(new PrefixPDO($dsn,
            getenv('TEST_DB_USER') ?: 'workspace', getenv('TEST_DB_PASS') ?: 'workspace')));
        $invite = fn (int $revision, string $key, string $role='viewer') =>
            $service->change(1,$uid,'invite',$key,$revision,subject:2,role:$role);
        rejectBoard(404, fn () => $service->change(1,$uid,'invite','denied-disabled-boards',6,subject:3,role:'viewer'));
        $invite(6,'share-viewer-first');
        rejectBoard(404,fn () => $guest->resolveCalendarLinkTarget(2,$uid));
        rejectBoard(404, fn () => $guest->sync(2,$uid,[4,5],[]));
        checkBoard($service->sync(1,$uid,null,[]) === ['version'=>7,'state'=>'active','peers'=>[]],
            'Присутствие не должно раскрывать приглашённых или повышать версию');
        $incoming = $guest->invitations(2,1)['items'][0];
        checkBoard($guest->invitations(4,1)['items'] === [], 'Раскрыто чужое приглашение');
        rejectBoard(404, fn () => $guest->change(4,$uid,'accept','forbidden-accept',7,invitation:$incoming['invite_uid']));
        rejectBoard(404, fn () => $guest->show(2,$uid));
        $invite(7,'share-viewer-replace');
        rejectBoard(404, fn () => $guest->change(2,$uid,'accept','replaced-accept',8,invitation:$incoming['invite_uid']));
        $incoming = $guest->invitations(2,1)['items'][0];
        $stale = fn () => $guest->change(2,$uid,'accept','stale-accept-boards',7,invitation:$incoming['invite_uid']);
        checkBoard($stale()['error'] === 'version_conflict' && $stale()['replayed'], 'Потерян конфликт версии приглашения');
        $accept = fn () => $guest->change(2,$uid,'accept','share-accept-viewer',8,invitation:$incoming['invite_uid']);
        checkBoard($accept()['version'] === 9 && $accept()['replayed'], 'Потерян идемпотентный приём приглашения');
        checkBoard($guest->invitations(2,1)['items'] === [] && $guest->show(2,$uid)['access_role'] === 'viewer'
            && !isset($guest->show(2,$uid)['members']), 'Некорректная проекция прав/реестра');
        checkBoard(in_array($uid,array_column($guest->listing(2,'active')['items'],'uid'),true),'Общая доска не видна');
        checkBoard($guest->resolveCalendarLinkTarget(2,$uid)['href'] === '/boards/?board='.$uid
            && array_column($guest->listCalendarLinkTargets(2,'Новый план'),'uid') === [$uid],
            'Принятое приглашение не открыло ссылку на доску');
        $guestSearch = $guest->searchCandidateIds(2,'Новый план',2);
        checkBoard($guestSearch === [$uid] && isset($guest->resolveSearchResults(2,$guestSearch)[$uid]),
            'Активная общая доска не найдена');
        $combinedRegistry = new Core\ModuleCapabilityRegistry();
        $combinedRegistry->register('boards',$searchCapability,$guest);
        $combinedRegistry->seal();
        $combinedSearch = new Core\WorkspaceSearchService($combinedRegistry);
        checkBoard($combinedSearch->search(2,'Новый план','boards') === ['items'=>[
            ['module'=>'boards','uid'=>$uid,'title'=>'Новый план','href'=>'/boards/?board='.$uid],
        ],'has_more'=>false,'partial'=>false], 'Общий сервис не показал доступную доску');
        rejectBoard(403, fn () => $guest->change(2,$uid,'rename','denied-viewer-edit',9,'Нет'));
        rejectBoard(404, fn () => $guest->change(2,$uid,'revoke_member','denied-viewer-access',9,subject:1));
        $ack = $guest->sync(2,$uid,[40,-50],[]);
        checkBoard($ack['version'] === 9 && $ack['peers'] === [['user_id'=>1,'cursor'=>null,'selection'=>[]]],
            'Участник не видит владельца или видит самого себя');
        $presence = $service->sync(1,$uid,null,[]);
        checkBoard($presence['peers'] === [['user_id'=>2,'cursor'=>[40,-50],'selection'=>[]]],
            'Курсор не передан между соединениями');
        rejectBoard(422, fn () => $guest->sync(2,$uid,[40,2000000],[]));
        rejectBoard(422, fn () => $guest->sync(2,$uid,null,['invalid']));
        rejectBoard(422, fn () => $guest->sync(2,$uid,null,array_fill(0,21,str_repeat('1',32))));
        checkBoard($guest->sync(2,$other,null,[])['peers'] === []
            && $service->sync(1,$uid,null,[])['peers'] === [],'Присутствие из другой доски раскрыто');
        $guest->sync(2,$uid,[40,-50],[]);
        $db->execute("UPDATE visual_board_presence SET expires_at='2000-01-01' WHERE user_id=2");
        checkBoard($service->sync(1,$uid,null,[])['peers'] === [],'Истёкший курсор по-прежнему виден');
        $guest->sync(2,$uid,[40,-50],[]);
        $pdo->exec($presenceMigration);
        $service->change(1,$uid,'revoke_member','share-revoke-viewer',9,subject:2);
        checkBoard($guest->resolveCalendarLinkTargets(2,[$uid]) === [] && $guest->listCalendarLinkTargets(2,'Новый план') === [],
            'Отзыв доступа не убрал цель и её заголовок');
        checkBoard($guest->resolveSearchResults(2,$guestSearch) === []
            && $guest->searchCandidateIds(2,'Новый план',2) === [], 'Старый кандидат раскрыл название после отзыва');
        checkBoard($combinedSearch->search(2,'Новый план','boards') === ['items'=>[],'has_more'=>false,'partial'=>false],
            'Общий сервис раскрыл доску после отзыва');
        rejectBoard(404, fn () => $guest->sync(2,$uid,null,[]));
        checkBoard($service->sync(1,$uid,null,[])['peers'] === [],'Курсор остался виден после отзыва');
        rejectBoard(404, $accept);
        rejectBoard(404, fn () => $guest->show(2,$uid));
        $invite(10,'share-editor-third','editor');
        $editor = $guest->invitations(2,1)['items'][0];
        $guest->change(2,$uid,'accept','share-accept-editor',11,invitation:$editor['invite_uid']);
        checkBoard($service->sync(1,$uid,null,[])['peers'] === [],'Новое приглашение воскресило прежнее присутствие');
        rejectBoard(404, $accept);
        $guest->change(2,$uid,'rename','editor-rename-allowed',12,'Общий план');
        checkBoard($service->show(1,$uid)['title'] === 'Общий план', 'Редактирование не применено');
        checkBoard($service->show(1,$copy)['members'] === [], 'Копия должна быть личной');
        $postShareCopy = str_repeat('e',32);
        $service->change(1,$uid,'duplicate','copy-shared-board',13,copyUid:$postShareCopy);
        checkBoard($service->show(1,$postShareCopy)['members'] === [], 'Доступ скопирован с общей доски');
        rejectBoard(404, fn () => $guest->show(2,$postShareCopy));
        $service->change(1,$postShareCopy,'delete','trash-shared-copy',1);
        $service->change(1,$uid,'delete','share-delete-board',13);
        rejectBoard(404, fn () => $guest->show(2,$uid));
        checkBoard(!in_array($uid,array_column($guest->listing(2,'deleted')['items'],'uid'),true),'Корзина раскрыта');
        $service->change(1,$uid,'restore','share-restore-board',14);
        $service->change(1,$uid,'invite','share-expiring-invite',15,subject:4,role:'commenter');
        $expired = $guest->invitations(4,1)['items'][0];
        $db->execute("UPDATE visual_board_invitations SET expires_at='2000-01-01' WHERE user_id=4");
        checkBoard($guest->invitations(4,1)['items'] === [], 'Просроченное приглашение видно');
        rejectBoard(404, fn () => $guest->change(4,$uid,'accept','expired-accept',16,invitation:$expired['invite_uid']));
        checkBoard($service->show(1,$uid)['members'][0]['role'] === 'editor', 'Повтор миграции испортил членство');
        $pdo->exec($objectsMigration);
        $boardVersion = static fn () => $service->show(1,$uid)['version'];
        $a = ['uid'=>str_repeat('1',32),'type'=>'sticky','color'=>'yellow','x'=>-418,'y'=>265,'width'=>160,'height'=>96,
            'text'=>"План\nДокумент",'bold'=>true,'italic'=>false];
        $b = array_replace($a,['uid'=>str_repeat('2',32),'type'=>'ellipse','text'=>'Другая','x'=>320]);
        $wire = ['uid'=>str_repeat('3',32),'type'=>'connector','color'=>'blue','from'=>$a['uid'],'to'=>$b['uid']];
        $version = $boardVersion();
        $put = fn () => $guest->change(2,$uid,'object_save','object-save-first',$version,object:$a);
        checkBoard($put()['object_uid'] === $a['uid'] && $put()['replayed'], 'Потерян повтор редактирования холста');
        checkBoard($service->show(1,$uid)['objects'] == [$a], 'Сохранение объекта не совпало с проекцией');
        checkBoard($service->change(1,$uid,'object_save','object-stale-first',$version,object:$b)['error'] === 'version_conflict',
            'Устаревший редактор перезаписал объект');
        rejectBoard(422, fn () => $service->change(1,$uid,'object_save','object-cross-link',$boardVersion(),object:$wire));
        $service->change(1,$uid,'object_save','object-save-second',$boardVersion(),object:$b);
        rejectBoard(422, fn () => $guest->change(2,$other,'object_save','object-foreign-anchors',1,object:$wire));
        $service->change(1,$uid,'object_save','object-save-wire',$boardVersion(),object:$wire);
        checkBoard($guest->show(2,$uid)['objects'] == [$a,$b,$wire], 'Редактор не получил граф объектов');
        $boardObjects = static fn () => $service->show(1,$uid)['objects'];
        $group = str_repeat('4',32);
        $stroke = ['uid'=>str_repeat('5',32),'type'=>'stroke','color'=>'ink','points'=>[[-100,200],[10,230],[20,250]],'layer'=>1];
        $updates = [$a+['rotation'=>30,'group'=>$group,'locked'=>true,'layer'=>2],$b+['group'=>$group,'layer'=>3],$stroke];
        $revision = $boardVersion();
        $batch = fn () => $guest->change(2,$uid,'object_batch','editor-transform-batch',$revision,objectBatch:$updates);
        checkBoard($batch()['version'] === $revision+1 && $batch()['replayed'] && count($boardObjects()) === 4,
            'Пакет не сохранился одной версией или не повторился безопасно');
        checkBoard($boardObjects()[0]['rotation'] === 30 && $boardObjects()[0]['group'] === $group && $boardObjects()[3] == $stroke,
            'Поворот, группа или штрих не сохранились');
        $prior = $boardObjects();
        $revision = $boardVersion();
        rejectBoard(409, fn () => $guest->change(2,$uid,'object_batch','editor-locked-rollback',$revision,
            objectBatch:[array_replace($prior[1],['x'=>123]),array_replace($prior[0],['x'=>456,'locked'=>false])]));
        checkBoard($boardVersion() === $revision && $boardObjects() === $prior,'Неудачный пакет изменил доску частично');
        rejectBoard(409, fn () => $service->change(1,$uid,'object_remove','editor-locked-remove',$revision,objectUid:$a['uid']));
        rejectBoard(422, fn () => $guest->change(2,$uid,'object_save','editor-invalid-stroke',$revision,
            object:array_replace($stroke,['points'=>array_fill(0,129,[1,1])])));
        rejectBoard(422, fn () => $guest->change(2,$uid,'object_batch','editor-duplicate-uids',$revision,objectBatch:[$stroke,$stroke]));
        $service->change(1,$uid,'object_batch','editor-unlock',$revision,objectBatch:[array_replace($prior[0],['locked'=>false])]);
        rejectBoard(422, fn () => $service->change(1,$uid,'object_batch','editor-foreign-connector',$boardVersion(),
            objectBatch:[$b,array_replace($wire,['to'=>str_repeat('6',32)])]));
        checkBoard(($boardObjects()[1]['group'] ?? null) === $group,'Ошибка связи не откатила предыдущую запись');
        $service->change(1,$uid,'object_batch','editor-reset-original',$boardVersion(),objectBatch:[$a,$b]);
        $service->change(1,$uid,'object_remove','editor-remove-stroke',$boardVersion(),objectUid:$stroke['uid']);
        $frame = ['uid'=>str_repeat('7',32),'type'=>'frame','color'=>'blue','x'=>10,'y'=>12,
            'width'=>3000,'height'=>2000,'text'=>'  План <2027>  ','rotation'=>15,'layer'=>2];
        $area = array_replace($frame,['uid'=>str_repeat('8',32),'type'=>'area','text'=>'Черновики','layer'=>1]);
        $revision = $boardVersion();
        rejectBoard(422, fn () => $guest->change(2,$uid,'object_save','region-blank-name',$revision,
            object:array_replace($frame,['text'=>'    '])));
        rejectBoard(422, fn () => $guest->change(2,$uid,'object_save','region-invalid-size',$revision,
            object:array_replace($frame,['width'=>10001])));
        $guest->change(2,$uid,'object_batch','region-create',$revision,objectBatch:[$frame,$area]);
        $savedRegions = array_slice($boardObjects(),3);
        checkBoard($savedRegions == [array_replace($frame,['text'=>'План <2027>']),$area],'Не сохранены фрейм и область');
        rejectBoard(422, fn () => $guest->change(2,$uid,'object_save','region-not-anchor',$boardVersion(),
            object:array_replace($wire,['from'=>$frame['uid']])));
        $service->change(1,$uid,'object_remove','region-remove-area',$boardVersion(),objectUid:$area['uid']);
        $service->change(1,$uid,'object_remove','region-remove-frame',$boardVersion(),objectUid:$frame['uid']);
        checkBoard($boardObjects() == [$a,$b,$wire],'Удаление пространственной области изменило её содержимое');

        $registry = new Core\ModuleCapabilityRegistry();
        $registry->register('files','workspace.files.board-links',new class implements Core\WorkspaceCalendarLinkTargetProvider {
            public function listCalendarLinkTargets(int $userId, string $query = '', int $limit = 20): array
            { return array_values($this->resolveCalendarLinkTargets($userId,['privateImage','global:17'])); }
            public function resolveCalendarLinkTarget(int $userId, string $uid): array
            { return $this->resolveCalendarLinkTargets($userId,[$uid])[$uid] ?? throw new DomainException('Недоступен',404); }
            public function resolveCalendarLinkTargets(int $userId, array $uids): array
            {
                $all = ['global:17'=>['uid'=>'global:17','title'=>'Общий файл','subtitle'=>'4 Б','href'=>'/files/spaces/global/download/17/']];
                if ($userId === 1) $all['privateImage'] = ['uid'=>'privateImage','title'=>'Личное изображение','subtitle'=>'16 Б',
                    'href'=>'/files/get/6/','preview_href'=>'/files/get/6/'];
                return array_intersect_key($all,array_fill_keys($uids,true));
            }
        });
        $files = new BoardMetadataService($db,$registry);
        $image = ['uid'=>str_repeat('9',32),'type'=>'image','color'=>'blue','x'=>10,'y'=>12,
            'width'=>300,'height'=>200,'file_ref'=>'privateImage'];
        $link = array_replace($image,['uid'=>str_repeat('0',32),'type'=>'link','file_ref'=>'global:17']);
        rejectBoard(422, fn () => $service->change(1,$uid,'object_save','file-module-disabled',$boardVersion(),object:$image));
        rejectBoard(422, fn () => $files->change(2,$uid,'object_save','file-other-owner',$boardVersion(),object:$image));
        rejectBoard(422, fn () => $files->change(1,$uid,'object_save','file-url-denied',$boardVersion(),
            object:array_replace($image,['file_ref'=>'https://example.test/image.png'])));
        rejectBoard(422, fn () => $files->change(1,$uid,'object_save','file-image-type-denied',$boardVersion(),
            object:array_replace($image,['file_ref'=>'global:17'])));
        $files->change(1,$uid,'object_batch','file-attach-allowed',$boardVersion(),objectBatch:[$image,$link]);
        $owned = array_slice($files->show(1,$uid)['objects'],3);
        $editor = array_slice($files->show(2,$uid)['objects'],3);
        checkBoard($owned[0]['file']['title'] === 'Личное изображение' && !isset($editor[0]['file_ref']) && !isset($editor[0]['file'])
            && $editor[1]['file']['title'] === 'Общий файл','Доска раскрыла недоступный файл или потеряла общий');
        $fileBackup = $files->forExport(1,$uid,'backup');
        checkBoard(is_string($fileBackup['files_scope']) && $files->previewImport(1,$fileBackup)['file_count'] === 2
            && !isset($fileBackup['objects'][3]['file'])
            && !str_contains(json_encode($fileBackup,JSON_THROW_ON_ERROR),'files/get/6'),
            'Копия не проверила ссылки или раскрыла URL закрытого файла');
        rejectBoard(403,fn () => $files->forExport(2,$uid,'backup'));
        checkBoard(!isset($files->forExport(2,$uid,'png')['objects'][3]['file_ref']), 'Графический экспорт раскрыл закрытую ссылку');
        rejectBoard(422,fn () => $files->previewImport(2,$fileBackup));
        $unavailableImport = str_repeat('7',32);
        rejectBoard(422,fn () => $service->change(1,$unavailableImport,'import_board','boards-copy-recheck-files',
            backup:$fileBackup,previewHash:$files->previewImport(1,$fileBackup)['expected_hash']));
        rejectBoard(404,fn () => $service->show(1,$unavailableImport));

        rejectBoard(422,fn () => $files->previewImport(1,array_replace($fileBackup,['files_scope'=>str_repeat('f',64)])));
        $filePoint = $files->change(1,$uid,'checkpoint_create','boards-history-file-point',$boardVersion())['version'];
        $uncreated = str_repeat('7',32);
        rejectBoard(422, fn () => $service->change(1,$uid,'checkpoint_copy','boards-history-file-denied',$filePoint,
            copyUid:$uncreated,checkpointVersion:$filePoint));
        rejectBoard(404, fn () => $service->show(1,$uncreated));
        checkBoard($boardVersion() === $filePoint && !str_contains(json_encode($guest->history(2,$uid,null),JSON_THROW_ON_ERROR),'privateImage'),
            'Точка обошла проверку прав на файл или изменила доску при отказе');
        $files->change(1,$uid,'object_remove','file-detach-image',$boardVersion(),objectUid:$image['uid']);
        $files->change(1,$uid,'object_remove','file-detach-link',$boardVersion(),objectUid:$link['uid']);
        $sources = [];
        foreach ([
            'note'=>['notes','calendar-links','/notes/linked-note/edit'],
            'task'=>['tasks','calendar-links','/tasks/'],
            'event'=>['calendar','calendar-links','/calendar/'],
        ] as $kind=>[$module,$capability,$href]) {
            $sources[$kind] = new class('linked-'.$kind,$href) implements Core\WorkspaceCalendarLinkTargetProvider {
                public bool $enabled = true;
                public function __construct(private string $uid, public string $href) {}
                public function listCalendarLinkTargets(int $userId, string $query = '', int $limit = 20): array
                { return array_values($this->resolveCalendarLinkTargets($userId,[$this->uid])); }
                public function resolveCalendarLinkTarget(int $userId, string $uid): array
                { return $this->resolveCalendarLinkTargets($userId,[$uid])[$uid] ?? throw new DomainException('Недоступен',404); }
                public function resolveCalendarLinkTargets(int $userId, array $uids): array
                {
                    if ($userId !== 1 || !$this->enabled || !in_array($this->uid,$uids,true)) return [];
                    return [$this->uid=>['uid'=>$this->uid,'title'=>'Только владелец: '.$this->uid,'subtitle'=>'Служебное',
                        'href'=>$this->href,'internal'=>'Не экспортировать']];
                }
            };
            $registry->register($module,'workspace.'.$module.'.'.$capability,$sources[$kind]);
        }
        $cards = [];
        foreach (['note'=>'linked-note','task'=>'linked-task','event'=>'linked-event','file'=>'global:17'] as $kind=>$source) {
            $cards[] = ['uid'=>hash('md5','board-card-'.$kind),'type'=>'resource','color'=>'blue','x'=>10,'y'=>12,
                'width'=>240,'height'=>76,'resource_kind'=>$kind,'resource_uid'=>$source];
        }
        checkBoard($files->resourceTargets(2,'note','')['items'] === []
            && $service->resourceTargets(1,'note','')['items'] === [],'Поиск показал закрытую цель или отключённый модуль');
        checkBoard($files->resourceTargets(1,'task','')['items'][0]['href'] === '/tasks/?task=linked-task'
            && $files->resourceTargets(1,'event','')['items'][0]['href'] === '/calendar/?event=linked-event',
            'Карточки задачи и события потеряли навигацию к исходному объекту');
        rejectBoard(422,fn () => $files->resourceTargets(1,'unknown',''));
        rejectBoard(422,fn () => $files->change(2,$uid,'object_save','resource-editor-denied',$boardVersion(),object:$cards[0]));
        rejectBoard(422,fn () => $files->change(1,$uid,'object_save','resource-client-label',$boardVersion(),object:$cards[0]+['title'=>'Подмена']));
        $sources['note']->href = '//outside.invalid/';
        rejectBoard(422,fn () => $files->change(1,$uid,'object_save','resource-route-denied',$boardVersion(),object:$cards[0]));
        $sources['note']->href = '/notes/linked-note/edit';
        $files->change(1,$uid,'object_batch','resource-add-cards',$boardVersion(),objectBatch:$cards);
        $ownerCards = array_slice($files->show(1,$uid)['objects'],3);
        $guestCards = array_slice($files->forExport(2,$uid,'svg')['objects'],3);
        checkBoard(count($ownerCards) === 4 && $ownerCards[0]['resource']['title'] === 'Только владелец: linked-note'
            && !isset($ownerCards[0]['resource']['internal']) && $guestCards[3]['resource']['title'] === 'Общий файл',
            'Доступные карточки не разрешены или раскрыли метаданные вне контракта');
        foreach (array_slice($guestCards,0,3) as $card) {
            checkBoard($card['type'] === 'resource' && !isset($card['resource'],$card['resource_kind'],$card['resource_uid']),
                'Закрытая карточка раскрыла исходный объект');
        }
        $resourceBackup = $files->forExport(1,$uid,'backup');
        $resourcePreview = $files->previewImport(1,$resourceBackup);
        checkBoard($resourcePreview['resource_count'] === 4 && is_string($resourceBackup['files_scope'])
            && !isset($resourceBackup['objects'][3]['resource']), 'Копия сохранила проекцию вместо ссылки');
        $cardPoint = $files->change(1,$uid,'checkpoint_create','resource-checkpoint',$boardVersion())['version'];
        $sources['note']->enabled = false;
        checkBoard(!isset($files->show(1,$uid)['objects'][3]['resource_uid']) && $boardVersion() === $cardPoint,
            'Отзыв прав на исходник не скрыл карточку без команды доски');
        rejectBoard(422,fn () => $files->forExport(1,$uid,'backup'));
        rejectBoard(422,fn () => $files->previewImport(1,$resourceBackup));
        rejectBoard(422,fn () => $files->change(1,$uncreated,'import_board','resource-recheck-import',
            backup:$resourceBackup,previewHash:$resourcePreview['expected_hash']));
        rejectBoard(422,fn () => $files->change(1,$uid,'checkpoint_copy','resource-recheck-history',$cardPoint,
            copyUid:$uncreated,checkpointVersion:$cardPoint));
        rejectBoard(404,fn () => $files->show(1,$uncreated));
        foreach ($cards as $i=>$card) {
            $files->change(1,$uid,'object_remove','resource-remove-'.$i,$boardVersion(),objectUid:$card['uid']);
        }
        $terminator = array_replace($a,['uid'=>str_repeat('a',32),'type'=>'terminator','text'=>'Старт']);
        $dataNode = array_replace($a,['uid'=>str_repeat('b',32),'type'=>'data','text'=>'Ввод данных']);
        $topic = array_replace($a,['uid'=>str_repeat('c',32),'type'=>'topic','text'=>'Тема']);
        $branch = array_replace($wire,['uid'=>str_repeat('d',32),'from'=>$topic['uid'],'to'=>$dataNode['uid'],'caption'=>'  Да <1>  ']);
        $revision = $boardVersion();
        rejectBoard(422, fn () => $guest->change(2,$uid,'object_batch','diagram-long-caption',$revision,
            objectBatch:[$terminator,$dataNode,$topic,array_replace($branch,['caption'=>str_repeat('а',81)])]));
        checkBoard($boardVersion() === $revision && count($boardObjects()) === 3,'Некорректный шаблон сохранился частично');
        $template = fn () => $guest->change(2,$uid,'object_batch','diagram-create-template',$revision,
            objectBatch:[$branch,$terminator,$dataNode,$topic]);
        checkBoard($template()['version'] === $revision+1 && $template()['replayed'],'Шаблон не сохранился атомарно / не повторился безопасно');
        $diagram = array_slice($boardObjects(),3);
        checkBoard(array_column($diagram,'type') === ['terminator','data','topic','connector']
            && $diagram[3]['caption'] === 'Да <1>' && $diagram[3]['from'] === $topic['uid'],'Типы фигур, подпись или связь потеряны');
        $service->change(1,$uid,'object_remove','diagram-topic-remove',$boardVersion(),objectUid:$topic['uid']);
        $service->change(1,$uid,'object_remove','diagram-start-remove',$boardVersion(),objectUid:$terminator['uid']);
        $service->change(1,$uid,'object_remove','diagram-data-remove',$boardVersion(),objectUid:$dataNode['uid']);
        checkBoard($boardObjects() == [$a,$b,$wire],'Удаление темы оставило зависимую связь');
        $snapshot = $boardObjects();
        $revision = $boardVersion();
        rejectBoard(422, fn () => $guest->change(2,$uid,'object_patch','patch-same-uid',$revision,
            objectBatch:[$a],removeUids:[$a['uid']]));
        rejectBoard(404, fn () => $guest->change(2,$uid,'object_patch','patch-missing-uid',$revision,
            objectBatch:[],removeUids:[$a['uid'],str_repeat('f',32)]));
        checkBoard($boardObjects() === $snapshot && $boardVersion() === $revision,'Ошибочная отмена изменила часть графа');
        $undo = fn () => $guest->change(2,$uid,'object_patch','patch-remove-subgraph',$revision,
            objectBatch:[],removeUids:[$a['uid'],$wire['uid']]);
        checkBoard($undo()['version'] === $revision+1 && $undo()['replayed'] && count($boardObjects()) === 1,
            'Отмена группы не сохранилась одной версией или повторила запись');
        $redo = fn () => $guest->change(2,$uid,'object_patch','patch-restore-subgraph',$revision+1,
            objectBatch:[$wire,$a],removeUids:[]);
        checkBoard($redo()['version'] === $revision+2 && count($boardObjects()) === 3,'Повтор не восстановил привязанную связь');
        checkBoard($guest->change(2,$uid,'object_patch','patch-stale',$revision,
            objectBatch:[$a],removeUids:[])['error'] === 'version_conflict' && count($boardObjects()) === 3,
            'Устаревшая отмена перезаписала новую версию');
        // Restore the original order for the pre-existing board-copy contract.
        $service->change(1,$uid,'object_patch','patch-fixture-reorder',$boardVersion(),
            objectBatch:[],removeUids:[$b['uid'],$wire['uid']]);
        $service->change(1,$uid,'object_batch','patch-fixture-restore',$boardVersion(),objectBatch:[$b,$wire]);
        $objectCopy = str_repeat('f',32);
        $service->change(1,$uid,'duplicate','object-clone-board',$boardVersion(),copyUid:$objectCopy);
        checkBoard($service->show(1,$objectCopy)['objects'] == [$a,$b,$wire], 'Копия потеряла объекты или связь');
        rejectBoard(404, fn () => $guest->show(2,$objectCopy));
        $thread = str_repeat('4',32);
        $rev = $boardVersion();
        $opened = fn () => $guest->change(2,$uid,'thread_open','boards-thread-open',$rev,thread:$thread,
            anchor:$a['uid'],comment:'Тест <img src=x>');
        checkBoard($opened()['version'] === $rev+1 && $opened()['replayed'],'Создание обсуждения не идемпотентно');
        rejectBoard(404, fn () => $guest->discussions(4,$uid,$thread,1));
        rejectBoard(404, fn () => $guest->discussions(2,$other,$thread,1));
        rejectBoard(422, fn () => $guest->change(2,$uid,'thread_reply','boards-empty-reply',$boardVersion(),
            thread:$thread,comment:'  '));
        $reply = fn () => $service->change(1,$uid,'thread_reply','boards-owner-reply',$rev+1,
            thread:$thread,comment:"Первый\nответ");
        checkBoard($reply()['version'] === $rev+2 && $reply()['replayed'],'Повторил ответ или потерял версию');
        $discussion = $guest->discussions(2,$uid,$thread,1);
        checkBoard($discussion['thread']['body'] === 'Тест <img src=x>' && count($discussion['replies']) === 1,
            'Содержимое или повтор обсуждения потерян');
        $guest->change(2,$uid,'thread_resolve','boards-thread-close',$boardVersion(),thread:$thread);
        checkBoard($service->discussions(1,$uid,$thread,1)['thread']['resolved_at'] !== null,'Обсуждение не закрыто');
        rejectBoard(409, fn () => $service->change(1,$uid,'thread_reply','boards-closed-reply',$boardVersion(),thread:$thread,comment:'Нет'));
        $service->change(1,$uid,'thread_reopen','boards-thread-reopen',$boardVersion(),thread:$thread);
        $db->execute("INSERT INTO notification_subscriptions(user_id,category,enabled,email_enabled) VALUES(2,'boards.discussions',1,1)");
        $db->execute("INSERT INTO notification_channel_configs(channel,label,config_json,enabled) VALUES('email','Test','{}',1)");
        $service->change(1,$uid,'thread_reply','boards-notify-private',$boardVersion(),thread:$thread,comment:'Текст не выносить');
        checkBoard((int) $db->fetchValue("SELECT COUNT(*) FROM notifications WHERE target_path LIKE '/boards/%'") === 5
            && (int) $db->fetchValue("SELECT COUNT(*) FROM notifications WHERE body LIKE '%Текст не выносить%'") === 0
            && (int) $db->fetchValue('SELECT COUNT(*) FROM notification_delivery_jobs') === 0,
            'Неверные адресаты, повтор либо внешняя очередь обсуждения');
        $pdo->exec($discussionMigration);
        $pointBase = $boardVersion();
        $makePoint = fn () => $service->change(1,$uid,'checkpoint_create','boards-history-point',$pointBase);
        $point = $makePoint()['version'];
        $pdo->exec($historyMigration);
        checkBoard($point === $pointBase + 1 && $makePoint()['replayed']
            && array_column($service->history(1,$uid,null)['checkpoints'],'version') === [$point,$cardPoint,$filePoint],
            'Точка восстановления потеряна при повторе команды или миграции');
        $audited = $guest->history(2,$uid,null);
        checkBoard($audited['checkpoints'] === [] && array_keys($audited['items'][0]) === ['version','author_id','action','created_at']
            && !str_contains(json_encode($audited,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),'Текст не выносить')
            && $audited['next_before'] !== null
            && $audited['next_before'] > $guest->history(2,$uid,$audited['next_before'])['items'][0]['version'],
            'Журнал раскрыл содержимое, не ограничил точки по роли или не разделил страницы');
        rejectBoard(403, fn () => $guest->history(3,$uid,null));
        rejectBoard(404, fn () => $guest->change(2,$uid,'checkpoint_create','boards-history-not-owner',$boardVersion()));
        $restored = str_repeat('0',32);
        $guest->change(2,$uid,'object_save','boards-history-later-edit',$point,object:array_replace($a,['x'=>$a['x']+1]));
        checkBoard($service->change(1,$uid,'checkpoint_copy','boards-history-stale',$point,copyUid:$restored,
            checkpointVersion:$point)['error'] === 'version_conflict','Устаревшая команда восстановления принята');
        rejectBoard(404, fn () => $service->show(1,$restored));
        checkBoard($service->history(1,$uid,null)['items'][0]['author_id'] === 2,'Потерян автор изменения');
        $liveVersion = $boardVersion();
        $restorePoint = fn () => $service->change(1,$uid,'checkpoint_copy','boards-history-recover',$liveVersion,
            copyUid:$restored,checkpointVersion:$point);
        checkBoard($restorePoint()['uid'] === $restored && $restorePoint()['replayed']
            && $service->show(1,$restored)['objects'] == [$a,$b,$wire]
            && $service->show(1,$uid)['objects'][0]['x'] === $a['x']+1
            && $service->discussions(1,$restored,null,1)['items'] === [],
            'Точка не восстановилась как независимый холст или затёрла более свежие данные');
        rejectBoard(404, fn () => $guest->show(2,$restored));
        for ($v=1; $v<=12; $v++) $service->change(1,$restored,'checkpoint_create','boards-point-cap-'.str_pad((string) $v,3,'0',STR_PAD_LEFT),$v);
        checkBoard(array_column($service->history(1,$restored,null)['checkpoints'],'version') === range(13,4),
            'Граница хранения точек не применена');
        for ($v=13; $v<=205; $v++) $service->change(1,$restored,'rename','boards-event-cap-'.str_pad((string) $v,3,'0',STR_PAD_LEFT),$v,'Журнал');
        checkBoard((int) $db->fetchValue('SELECT COUNT(*) FROM visual_board_events WHERE board_uid=:board',[':board'=>$restored]) === 200,
            'Журнал превысил границу хранения');
        $guest->change(2,$uid,'object_save','boards-history-restore-fixture',$boardVersion(),object:$a);
        $service->change(1,$uid,'revoke_member','object-revoke-editor',$boardVersion(),subject:2);
        rejectBoard(404, fn () => $guest->history(2,$uid,null));
        rejectBoard(404, $put);
        rejectBoard(404, fn () => $guest->discussions(2,$uid,$thread,1));
        $service->change(1,$uid,'thread_reply','boards-notify-revoked',$boardVersion(),thread:$thread,comment:'После отзыва');
        checkBoard((int) $db->fetchValue("SELECT COUNT(*) FROM notifications WHERE target_path LIKE '/boards/%'") === 5,
            'Отозванный участник получил уведомление');
        $invite($boardVersion(),'object-share-viewer');
        $ticket = $guest->invitations(2,1)['items'][0]['invite_uid'];
        $guest->change(2,$uid,'accept','object-accept-viewer',$boardVersion(),invitation:$ticket);
        checkBoard(count($guest->show(2,$uid)['objects']) === 3,'Просмотр не показал объекты');
        rejectBoard(403, fn () => $guest->change(2,$uid,'thread_reply','boards-viewer-reply',$boardVersion(),
            thread:$thread,comment:'Нельзя'));
        rejectBoard(403, fn () => $guest->change(2,$uid,'object_batch','editor-viewer-batch',$boardVersion(),objectBatch:[$a]));
        rejectBoard(403, fn () => $guest->change(2,$uid,'object_remove','object-viewer-remove',$boardVersion(),objectUid:$a['uid']));
        $service->change(1,$uid,'archive','object-archive-board',$boardVersion());
        checkBoard(count($guest->show(2,$uid)['objects']) === 3,'Архив не показал объекты');
        rejectBoard(409, fn () => $service->change(1,$uid,'object_remove','object-archive-remove',$boardVersion(),objectUid:$a['uid']));
        checkBoard($guest->sync(2,$uid,null,[]) === ['version'=>$boardVersion(),'state'=>'archived','peers'=>[]],
            'В архивной доске видно живое присутствие');
        $service->change(1,$uid,'restore','object-restore-board',$boardVersion());
        $service->change(1,$uid,'object_remove','object-remove-shape',$boardVersion(),objectUid:$a['uid']);
        checkBoard($service->show(1,$uid)['objects'] == [$b] && count($service->show(1,$objectCopy)['objects']) === 3,
            'Удаление потеряло независимую копию или оставило висячий соединитель');
        checkBoard(count($service->discussions(1,$uid,$thread,1)['replies']) === 3,'Удаление объекта уничтожило обсуждение');
        $service->change(1,$uid,'invite','discussion-commenter-invite',$boardVersion(),subject:4,role:'commenter');
        $inviteCommenter = $guest->invitations(4,1)['items'][0]['invite_uid'];
        $guest->change(4,$uid,'accept','discussion-commenter-accept',$boardVersion(),invitation:$inviteCommenter);
        $matrixVersion = $boardVersion();
        checkBoard(array_map(fn ($id) => $guest->show($id,$uid)['access_role'],[1,2,4]) === ['owner','viewer','commenter']
            && !isset($guest->show(4,$uid)['members']) && $guest->history(4,$uid,null)['checkpoints'] === [],
            'Проекции прав роли не совпадают с выданным доступом');
        rejectBoard(422, fn () => $service->change(1,$uid,'invite','role-owner-not-assignable',$matrixVersion,subject:3,role:'owner'));
        rejectBoard(403, fn () => $guest->change(4,$uid,'rename','role-commenter-no-rename',$matrixVersion,'Недоступно'));
        rejectBoard(403, fn () => $guest->change(4,$uid,'object_remove','role-commenter-no-object',$matrixVersion,objectUid:$b['uid']));
        rejectBoard(404, fn () => $guest->change(4,$uid,'invite','role-commenter-no-invite',$matrixVersion,subject:2,role:'editor'));
        rejectBoard(404, fn () => $guest->change(2,$uid,'archive','role-viewer-no-archive',$matrixVersion));
        rejectBoard(404, fn () => $guest->change(4,$uid,'checkpoint_create','role-commenter-no-checkpoint',$matrixVersion));
        checkBoard($boardVersion() === $matrixVersion && $boardObjects() == [$b],'Отказы изменили холст или версию');
        rejectBoard(403,fn () => $guest->change(4,$uid,'thread_resolve','discussion-alien-close',$boardVersion(),thread:$thread));
        $own = str_repeat('5',32);
        $guest->change(4,$uid,'thread_open','discussion-own-open',$boardVersion(),thread:$own,anchor:$b['uid'],comment:'Моя ветка');
        $guest->change(4,$uid,'thread_resolve','discussion-own-close',$boardVersion(),thread:$own);
        checkBoard($guest->discussions(4,$uid,$own,1)['thread']['resolved_at'] !== null,'Комментатор не закрыл собственную ветку');
        rejectBoard(404,fn () => $guest->change(4,$uid,'thread_open','discussion-missing-anchor',$boardVersion(),
            thread:str_repeat('6',32),anchor:$a['uid'],comment:'Больше нет'));
        $service->change(1,$uid,'revoke_member','role-revoke-viewer',$boardVersion(),subject:2);
        $service->change(1,$uid,'invite','role-assign-editor',$boardVersion(),subject:2,role:'editor');
        $editorTicket = $guest->invitations(2,1)['items'][0]['invite_uid'];
        $guest->change(2,$uid,'accept','role-accept-editor',$boardVersion(),invitation:$editorTicket);
        $editorVersion = $boardVersion();
        rejectBoard(404, fn () => $guest->change(2,$uid,'invite','role-editor-no-invite',$editorVersion,subject:4,role:'editor'));
        rejectBoard(404, fn () => $guest->change(2,$uid,'revoke_member','role-editor-no-revoke',$editorVersion,subject:4));
        rejectBoard(404, fn () => $guest->change(2,$uid,'archive','role-editor-no-archive',$editorVersion));
        checkBoard($guest->show(2,$uid)['access_role'] === 'editor' && $boardVersion() === $editorVersion,
            'Смена роли не применилась или редактор получил управление');
        $guest->change(2,$uid,'rename','role-editor-rename',$editorVersion,'Обновлено редактором');
        checkBoard($service->show(1,$uid)['title'] === 'Обновлено редактором','Редактор не смог изменить доску');
        $service->change(1,$uid,'object_batch','boards-export-shape-graph',$boardVersion(),objectBatch:[$a,$wire]);
        $export = $service->forExport(1,$uid,'backup');
        $preview = $service->previewImport(1,$export);
        $imported = str_repeat('6',32);
        rejectBoard(404, fn () => $service->show(1,$imported));
        rejectBoard(422, fn () => $service->change(1,$imported,'import_board','boards-copy-wrong-hash',
            backup:array_replace($export,['title'=>'Изменено после проверки']),previewHash:$preview['expected_hash']));
        rejectBoard(422, fn () => $service->previewImport(1,array_replace($export,['objects'=>[$wire]])));
        rejectBoard(422, fn () => $service->previewImport(1,array_replace($export,['version'=>2])));
        $import = fn () => $service->change(1,$imported,'import_board','boards-copy-import-once',backup:$export,previewHash:$preview['expected_hash']);
        $sourceBeforeImport = $service->show(1,$uid);
        checkBoard($preview['object_count'] === 3 && $import()['uid'] === $imported && $import()['replayed']
            && $service->show(1,$imported)['objects'] === $export['objects']
            && $service->show(1,$imported)['members'] === []
            && $service->show(1,$uid) === $sourceBeforeImport,
            'Импорт не сохранил холст, изменил источник или повторил создание');
        rejectBoard(404,fn () => $guest->forExport(2,$imported,'svg'));
        $service->change(1,$uid,'delete','object-trash-board',$boardVersion());
        checkBoard(!isset($service->show(1,$uid)['objects']), 'Корзина раскрыла холст');
        rejectBoard(404, fn () => $service->resolveCalendarLinkTarget(1,$uid));
        checkBoard($service->resolveSearchResults(1,[$uid]) === [], 'Корзина раскрыла старого кандидата');
        rejectBoard(404, fn () => $guest->show(2,$uid));
        $pdo->exec("UPDATE users SET is_active=0,account_status='deactivated' WHERE id=1");
        rejectBoard(403, $add);
        checkBoard((int) $db->fetchValue('SELECT COUNT(*) FROM visual_boards WHERE owner_user_id=1') === 6, 'Деактивация уничтожила доску');
        $pdo->exec('DELETE FROM notifications WHERE recipient_user_id=2');
        $pdo->exec('DELETE FROM users WHERE id=2');
        checkBoard((int) $db->fetchValue('SELECT COUNT(*) FROM visual_board_presence WHERE user_id=2') === 0, 'Каскад не удалил присутствие');
        checkBoard((int) $db->fetchValue('SELECT COUNT(*) FROM visual_boards WHERE owner_user_id=2') === 0, 'Каскад физического purge не сработал');
        echo '[OK] Личные/общие визуальные доски, приглашения, отзыв, изоляция, версии и политика аккаунта; DBPREFIX=' . $prefix . PHP_EOL;
    } finally {
        foreach (['notification_sms_quota','notification_action_tokens','notification_receipt_attestations','notification_push_subscriptions','notification_runtime_state','notification_delivery_attempts','notification_delivery_jobs','notification_channel_configs','notification_subscriptions','notifications','notification_events','visual_board_events','visual_board_checkpoints','visual_board_replies','visual_board_threads','visual_board_presence','visual_board_objects','visual_board_invitations','visual_board_members','visual_boards','mutation_commands','role_permissions','user_roles','permissions','roles','users','system_settings'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
