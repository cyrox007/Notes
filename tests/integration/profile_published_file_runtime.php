<?php
declare(strict_types=1);

namespace Core {
    class Controller {}
    class Request {
        public function session(string $key, mixed $default=null): mixed {
            return $GLOBALS['scenario'] === 'anonymous' ? 0 : 1;
        }
    }
    class DatabaseManager {
        public \PDO $pdo;
        public static self $instance;
        public static function getInstance(): self { return self::$instance; }
        public function fetchAll(string $q, array $p=[]): array {
            $s=$this->pdo->prepare($q); $s->execute($p); return $s->fetchAll(\PDO::FETCH_ASSOC);
        }
        public function fetchOne(string $q, array $p=[]): ?array { return $this->fetchAll($q,$p)[0]??null; }
        public function fetchValue(string $q, array $p=[]): mixed {
            $row=$this->fetchOne($q,$p); return $row===null?null:reset($row);
        }
    }
}
namespace {
    if (isset($argv[1])) {
        $GLOBALS['scenario']=$case=$argv[1];
        define('SITEPATH',$argv[2].'/site');
        putenv('PRIVATE_STORAGE_PATH='.$argv[2]);
        $root=dirname(__DIR__,2);
        require $root.'/app/services/PermissionService.php';
        require $root.'/modules/files/services/FileShareService.php';
        require $root.'/modules/files/controllers/FileController.php';
        $db=new \Core\DatabaseManager(); \Core\DatabaseManager::$instance=$db;
        $db->pdo=new PDO('sqlite::memory:');
        $db->pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $db->pdo->exec("CREATE TABLE users(id INTEGER,is_active INTEGER,account_status TEXT);
            INSERT INTO users VALUES(1,1,'active'),(2,1,'active');
            CREATE TABLE roles(id INTEGER,code TEXT);
            INSERT INTO roles VALUES(1,'user');
            CREATE TABLE permissions(id INTEGER,code TEXT);
            INSERT INTO permissions VALUES(1,'files.use');
            CREATE TABLE role_permissions(role_id INTEGER,permission_id INTEGER);
            INSERT INTO role_permissions VALUES(1,1);
            CREATE TABLE user_roles(user_id INTEGER,role_id INTEGER);
            INSERT INTO user_roles VALUES(1,1),(2,1);
            CREATE TABLE user_files(id INTEGER,uid TEXT,user_id INTEGER,parent_id INTEGER,name TEXT,extension TEXT,type TEXT,mime_type TEXT,size INTEGER,path TEXT,is_profile_public INTEGER,is_deleted INTEGER);
            INSERT INTO user_files VALUES(1,'parent',2,NULL,'folder','','folder','',0,'',0,0)");
        $stmt=$db->pdo->prepare("INSERT INTO user_files VALUES(2,'published',2,1,'report','txt','document','text/plain',14,:path,1,0)");
        $stmt->execute([':path'=>$argv[2].'/file.txt']);
        $changes=[
            'private'=>'UPDATE user_files SET is_profile_public=0 WHERE id=2',
            'revoked'=>'UPDATE user_files SET is_profile_public=0 WHERE id=2',
            'deleted'=>'UPDATE user_files SET is_deleted=1 WHERE id=2',
            'folder'=>"UPDATE user_files SET type='folder' WHERE id=2",
            'inactive'=>'UPDATE users SET is_active=0 WHERE id=2',
            'blocked'=>"UPDATE users SET account_status='blocked' WHERE id=2",
            'owner-revoked'=>'DELETE FROM user_roles WHERE user_id=2',
            'viewer-revoked'=>'DELETE FROM user_roles WHERE user_id=1',
            'deleted-parent'=>'UPDATE user_files SET is_deleted=1 WHERE id=1',
            'foreign-parent'=>'UPDATE user_files SET user_id=1 WHERE id=1',
            'cyclic-parent'=>'UPDATE user_files SET parent_id=1 WHERE id=1',
        ];
        if (isset($changes[$case])) $db->pdo->exec($changes[$case]);
        (new \App\Controllers\FileController())->publishedFile(new \Core\Request(),'published');
        echo 'STATUS:'.http_response_code(); exit;
    }
    $dir=sys_get_temp_dir().'/notes-public-file-test-'.bin2hex(random_bytes(6));
    mkdir($dir); file_put_contents($dir.'/file.txt','PUBLIC CONTENT');
    try {
        $cases=['published'=>'PUBLIC CONTENT','private'=>'STATUS:404','revoked'=>'STATUS:404',
            'deleted'=>'STATUS:404','folder'=>'STATUS:404','inactive'=>'STATUS:404','blocked'=>'STATUS:404',
            'owner-revoked'=>'STATUS:404','viewer-revoked'=>'STATUS:403','anonymous'=>'STATUS:403',
            'deleted-parent'=>'STATUS:404','foreign-parent'=>'STATUS:404','cyclic-parent'=>'STATUS:404'];
        foreach ($cases as $case=>$expected) {
            $p=proc_open([PHP_BINARY,__FILE__,$case,$dir],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($p)) throw new \RuntimeException('Не удалось запустить сценарий: '.$case);
            $output=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]); $code=proc_close($p);
            if ($code!==0 || !str_contains($output,$expected)) throw new \RuntimeException($case.': '.$output.$error);
            if ($case!=='published' && str_contains($output,'PUBLIC CONTENT')) throw new \RuntimeException('Раскрыто содержимое закрытого файла');
        }
        echo "Проверена реальная выдача опубликованного файла и отказ в 12 закрытых сценариях\n";
    } finally { unlink($dir.'/file.txt'); rmdir($dir); }
}
