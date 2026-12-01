<?php
declare(strict_types=1);
namespace Core {
    class Controller {}
    class Request {public function session(string $key,mixed $default=null): mixed {return $GLOBALS['viewer'];}}
    class DatabaseManager {
        public \PDO $pdo;
        public static self $instance;
        public static function getInstance(): self {return self::$instance;}
        public function fetchAll(string $q,array $p=[]): array {$s=$this->pdo->prepare($q);$s->execute($p);return $s->fetchAll(\PDO::FETCH_ASSOC);}
        public function fetchOne(string $q,array $p=[]): ?array {return $this->fetchAll($q,$p)[0]??null;}
        public function fetchValue(string $q,array $p=[]): mixed {$row=$this->fetchOne($q,$p);return $row===null?null:reset($row);}
        public function execute(string $q,array $p=[]): void {$s=$this->pdo->prepare($q);$s->execute($p);}
    }
}
namespace App\Helpers {class CryptMethods {public static function decrypt(string $value,string $uid): string {if($uid!=='note')throw new \RuntimeException('Wrong key');return substr($value,7);}}}
namespace {
    $r=dirname(__DIR__,2);
    require $r.'/core/ProfileContentProvider.php';
    require $r.'/core/WorkspaceFileProvider.php';
    require $r.'/core/ModuleCapabilityRegistry.php';
    require $r.'/modules/files/services/FileShareService.php';
    require $r.'/modules/files/FilesCapability.php';
    require $r.'/modules/files/controllers/FileController.php';
    require $r.'/modules/profile/services/ProfilePublicationService.php';
    require $r.'/core/WorkspaceNoteCreator.php';
    require $r.'/core/WorkspaceTaskCreator.php';
    require $r.'/core/AccountDeactivationGuard.php';
    require $r.'/app/services/PermissionService.php';
    require $r.'/modules/notes/NotesCapability.php';
    require $r.'/modules/notes/controllers/NoteAttachmentController.php';
    require $r.'/modules/notes/controllers/NoteShareController.php';
    require $r.'/modules/tasks/TasksCapability.php';
    require $r.'/modules/tasks/controllers/TaskController.php';
    $db=new \Core\DatabaseManager();\Core\DatabaseManager::$instance=$db;
    $db->pdo=new PDO('sqlite::memory:');$db->pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->pdo->exec("CREATE TABLE users(id INTEGER,is_active INTEGER,username TEXT,account_status TEXT);
      INSERT INTO users VALUES(1,1,'viewer','active'),(2,1,'owner','active');
      CREATE TABLE roles(id INTEGER,code TEXT);
      INSERT INTO roles VALUES(1,'user');
      CREATE TABLE permissions(id INTEGER,code TEXT);
      INSERT INTO permissions VALUES(1,'notes.use'),(2,'tasks.use'),(3,'files.use');
      CREATE TABLE user_roles(user_id INTEGER,role_id INTEGER);
      INSERT INTO user_roles VALUES(1,1),(2,1);
      CREATE TABLE role_permissions(role_id INTEGER,permission_id INTEGER);
      INSERT INTO role_permissions VALUES(1,1),(1,2),(1,3);
      CREATE TABLE user_files(id INTEGER,uid TEXT,user_id INTEGER,parent_id INTEGER,name TEXT,extension TEXT,type TEXT,size INTEGER,updated_at TEXT,is_profile_public INTEGER,is_deleted INTEGER,mime_type TEXT,path TEXT);
      INSERT INTO user_files VALUES(1,'folder',2,NULL,'Folder','','folder',0,'2026-01-01',0,0,'',''),(2,'file',2,1,'File','txt','document',4,'2026-01-01',1,0,'text/plain','');
      CREATE TABLE shared_notes(note_id INTEGER,owner_id INTEGER,shared_with_user_id INTEGER,share_token TEXT,access_type TEXT,is_active INTEGER,expires_at TEXT);
      INSERT INTO shared_notes VALUES(1,2,NULL,'token','view',1,NULL);
      CREATE TABLE notes(id INTEGER,uid TEXT,user_id INTEGER,notename TEXT,content TEXT,is_encrypted INTEGER,is_deleted INTEGER,is_profile_public INTEGER,content_type TEXT,created_note TEXT,updated_note TEXT);
      INSERT INTO notes VALUES(1,'note',2,'Title','cipher:<script>unsafe</script>',1,0,1,'text','2026-01-01','2026-01-01');
      CREATE TABLE tasks(id INTEGER,uid TEXT,user_id INTEGER,title TEXT,description TEXT,status TEXT,priority TEXT,due_date TEXT,is_deleted INTEGER,is_profile_public INTEGER,updated_at TEXT);
      INSERT INTO tasks VALUES(1,'task',2,'Task','Description','in_progress','medium',NULL,0,1,'2026-01-01');
      CREATE TABLE subtasks(task_id INTEGER,title TEXT,is_completed INTEGER,sort_order INTEGER,id INTEGER);
      INSERT INTO subtasks VALUES(1,'Step',1,0,1);
      CREATE TABLE note_attachments(note_id INTEGER,file_uid TEXT,file_name TEXT,is_deleted INTEGER,id INTEGER);
      INSERT INTO note_attachments VALUES(1,'attachment','a.txt',0,1),(99,'private','private.txt',0,2);");
    $GLOBALS['viewer']=1;$request=new \Core\Request();
    foreach(['notes'=>new \App\Controllers\NoteShareController(),'tasks'=>new \App\Controllers\TaskController()] as $table=>$controller){
      $uid=$table==='notes'?'note':'task';
      $call=static function()use($controller,$request,$uid){http_response_code(200);ob_start();$controller->published($request,$uid);$json=ob_get_clean();return [http_response_code(),json_decode($json,true,512,JSON_THROW_ON_ERROR)];};
      [$status,$data]=$call();if($status!==200||!isset($data['content']))throw new \RuntimeException('Published content missing');
      if($table==='notes'&&($data['content']!=='<script>unsafe</script>'||count($data['attachments'])!==1))throw new \RuntimeException('Decryption or attachment isolation failed');
      if($table==='tasks'&&count($data['subtasks'])!==1)throw new \RuntimeException('Subtasks missing');
      foreach(['is_profile_public'=>0,'is_deleted'=>1] as $column=>$value){$db->pdo->exec("UPDATE $table SET $column=$value");[$status,$data]=$call();if($status!==404||isset($data['content']))throw new \RuntimeException('Hidden/deleted content exposed');$db->pdo->exec("UPDATE $table SET $column=".(1-$value));}
      foreach([0,999] as $viewer){$GLOBALS['viewer']=$viewer;[$status,$data]=$call();if($status!==404)throw new \RuntimeException('Unauthenticated viewer accepted');}$GLOBALS['viewer']=1;
      foreach([1,2] as $id){$db->pdo->exec("UPDATE users SET is_active=0 WHERE id=$id");[$status]=$call();if($status!==404)throw new \RuntimeException('Inactive user accepted');$db->pdo->exec("UPDATE users SET is_active=1 WHERE id=$id");}
    }
    $cap = new \Modules\Notes\NotesCapability();
    $attachmentController = new \App\Controllers\NoteAttachmentController();
    $noteController = new \App\Controllers\NoteShareController();
    $check = static function (bool $ok, string $label): void {
        if (!$ok) throw new \RuntimeException($label);
    };
    $deny = static function (callable $call) use ($check): void {
        http_response_code(200); ob_start();
        try { $call(); $body = ob_get_contents(); } finally { ob_end_clean(); }
        $check(http_response_code() === 404 && !str_contains($body, 'unsafe'), 'Закрытый объект выдан');
    };
    $check($cap->resolveSharedNote('token', true)['id'] === 1, 'Действующая ссылка недоступна');
    $check(!array_key_exists('content', $cap->resolveSharedNote('token')), 'Для вложения загружен лишний текст');
    $check(count($cap->publicProfileItems(2, 10)) === 1, 'Публикация отсутствует в профиле');
    $deny(fn () => $attachmentController->sharedDownload($request, 'token', 'private'));
    $deny(fn () => $attachmentController->publishedDownload($request, 'note', 'private'));

    foreach ([
        ["UPDATE users SET account_status='blocked' WHERE id=2", "UPDATE users SET account_status='active' WHERE id=2"],
        ["DELETE FROM user_roles WHERE user_id=2", "INSERT INTO user_roles VALUES(2,1)"],
        ["UPDATE notes SET is_deleted=1 WHERE id=1", "UPDATE notes SET is_deleted=0 WHERE id=1"],
    ] as [$change, $restore]) {
        $db->pdo->exec($change);
        $check($cap->resolveSharedNote('token') === null, 'Закрытая общая заметка доступна');
        $check($cap->publicProfileItems(2, 10) === [], 'Закрытая заметка видна в профиле');
        $deny(fn () => $noteController->published($request, 'note'));
        $deny(fn () => $attachmentController->publishedDownload($request, 'note', 'attachment'));
        $deny(fn () => $attachmentController->sharedDownload($request, 'token', 'attachment'));
        $db->pdo->exec($restore);
    }
    foreach ([
        ["UPDATE shared_notes SET owner_id=1", "UPDATE shared_notes SET owner_id=2"],
        ["UPDATE shared_notes SET is_active=0", "UPDATE shared_notes SET is_active=1"],
        ["UPDATE shared_notes SET access_type='edit'", "UPDATE shared_notes SET access_type='view'"],
        ["UPDATE shared_notes SET expires_at='2000-01-01'", "UPDATE shared_notes SET expires_at=NULL"],
    ] as [$change, $restore]) {
        $db->pdo->exec($change);
        $check($cap->resolveSharedNote('token') === null, 'Недействительная ссылка принята');
        $deny(fn () => $attachmentController->sharedDownload($request, 'token', 'attachment'));
        $db->pdo->exec($restore);
    }
    $db->pdo->exec('DELETE FROM user_roles WHERE user_id=1');
    $deny(fn () => $noteController->published($request, 'note'));
    $deny(fn () => $attachmentController->publishedDownload($request, 'note', 'attachment'));
    $db->pdo->exec('INSERT INTO user_roles VALUES(1,1)');
    $db->pdo->exec('DELETE FROM user_roles WHERE user_id=2');
    $cap->setProfileVisibility(2, 'note', false);
    try {
        $cap->setProfileVisibility(2, 'note', true);
        throw new \RuntimeException('Публикация без notes.use разрешена');
    } catch (\InvalidArgumentException) {}
    $db->pdo->exec('INSERT INTO user_roles VALUES(2,1)');
    $cap->setProfileVisibility(2, 'note', true);
    $check($cap->resolvePublishedNote(1, 'note') !== null, 'Доступ не восстановился');


    $tasks = new \Modules\Tasks\TasksCapability($db);
    $taskController = new \App\Controllers\TaskController();
    $check(count($tasks->publicProfileItems(2, 10)) === 1, 'Задача отсутствует в профиле');
    $check(count($tasks->resolvePublishedTask(1, 'task')['subtasks']) === 1, 'Подзадачи недоступны');
    foreach ([1, 2] as $actor) {
        $db->pdo->exec("UPDATE users SET account_status='blocked' WHERE id=$actor");
        $deny(fn () => $taskController->published($request, 'task'));
        $db->pdo->exec("UPDATE users SET account_status='active' WHERE id=$actor");
        $db->pdo->exec("DELETE FROM user_roles WHERE user_id=$actor");
        $deny(fn () => $taskController->published($request, 'task'));
        if ($actor === 2) {
            $check($tasks->publicProfileItems(2, 10) === [], 'Задача без права видна в профиле');
            $tasks->setProfileVisibility(2, 'task', false);
            try {
                $tasks->setProfileVisibility(2, 'task', true);
                throw new \RuntimeException('Публикация задачи без tasks.use разрешена');
            } catch (\InvalidArgumentException) {}
        }
        $db->pdo->exec("INSERT INTO user_roles VALUES($actor,1)");
    }
    $tasks->setProfileVisibility(2, 'task', true);
    $check($tasks->resolvePublishedTask(1, 'task') !== null, 'Доступ к задаче не восстановлен');


    $registry = new \Core\ModuleCapabilityRegistry();
    $registry->register('notes', 'workspace.notes', $cap);
    $registry->register('tasks', 'workspace.tasks', $tasks);
    $files = new \Modules\Files\FilesCapability();
    $registry->register('files', 'workspace.files', $files);
    $registry->seal();
    $publications = new \App\Services\ProfilePublicationService($registry);
    $shares = new \App\Services\FileShareService($db);
    $check(array_map('count', $publications->publicItems(2, 1)) === ['notes'=>1,'tasks'=>1,'files'=>1], 'Не показаны разрешённые публикации');
    $check($shares->resolvePublishedFile('file', 1)['id'] == 2, 'Разрешённый файл недоступен');
    $check(count($files->listWorkspaceFiles(2, 'File')) === 1, 'Поиск доступного файла не работает');
    $check($files->listWorkspaceFiles(1, 'File') === [], 'Поиск раскрыл чужой файл');
    $db->pdo->exec("INSERT INTO roles VALUES(2,'limited'); INSERT INTO role_permissions VALUES(2,2); UPDATE user_roles SET role_id=2 WHERE user_id=1");
    $check(array_map('count', $publications->publicItems(2, 1)) === ['notes'=>0,'tasks'=>1,'files'=>0], 'Заголовки раскрыты посетителю без права модуля');
    $fileController = new \App\Controllers\FileController();
    http_response_code(200); ob_start(); $fileController->publishedFile($request, 'file'); $body=ob_get_clean();
    $check(http_response_code() === 403 && $body === '', 'Файл выдан посетителю без права');
    $db->pdo->exec('UPDATE user_roles SET role_id=1 WHERE user_id=1');
    foreach ([
        ["UPDATE user_files SET is_deleted=1 WHERE id=1", "UPDATE user_files SET is_deleted=0 WHERE id=1"],
        ["UPDATE user_files SET user_id=1 WHERE id=1", "UPDATE user_files SET user_id=2 WHERE id=1"],
        ["UPDATE user_files SET parent_id=1 WHERE id=1", "UPDATE user_files SET parent_id=NULL WHERE id=1"],
        ["UPDATE user_roles SET role_id=2 WHERE user_id=2", "UPDATE user_roles SET role_id=1 WHERE user_id=2"],
    ] as [$change,$restore]) {
        $db->pdo->exec($change);
        $check($files->publicProfileItems(2, 10) === [], 'Скрытый файл попал в список публикаций');
        try {
            $check($files->listWorkspaceFiles(2, 'File') === [], 'Поиск раскрыл недоступный файл');
        } catch (\DomainException $error) {
            $check($error->getCode() === 403, 'Неожиданный отказ поиска');
        }
        try {
            $files->exportWorkspaceFile(2, 'file');
            throw new \RuntimeException('Экспорт недоступного файла разрешён');
        } catch (\DomainException $error) {
            $check(in_array($error->getCode(), [403,404], true), 'Неожиданный отказ экспорта');
        }
        $check($publications->publicItems(2, 1)['files'] === [], 'Скрытый файл попал в профиль');
        $deny(fn () => $fileController->publishedFile($request, 'file'));
        $db->pdo->exec($restore);
    }
    $db->pdo->exec('UPDATE user_roles SET role_id=2 WHERE user_id=2');
    $files->setProfileVisibility(2, 'file', false);
    try {
        $files->setProfileVisibility(2, 'file', true);
        throw new \RuntimeException('Публикация файла без разрешения принята');
    } catch (\InvalidArgumentException) {}
    $db->pdo->exec('UPDATE user_roles SET role_id=1 WHERE user_id=2');
    $files->setProfileVisibility(2, 'file', true);
    $check(count($files->publicProfileItems(2, 10)) === 1, 'Доступ к публикации не восстановлен');
    echo "Проверены публикации заметок, задач и файлов, права владельца и посетителя, вложения и цепочка папок.\n";
}
