<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/DatabaseManager.php';
require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationEvent.php';
require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationStore.php';
require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationService.php';
require_once dirname(__DIR__, 2) . '/modules/tasks/services/TaskOverdueReminderPublisher.php';

use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationStore;
use App\Services\Notifications\NotificationService;
use Core\DatabaseManager;
use Modules\Tasks\TaskOverdueReminderPublisher;

class OverdueStore implements NotificationStore
{
    public array $events = [];
    public function persist(NotificationEvent $event): array
    {
        $this->events[$event->idempotencyKey] = $event;
        return ['event_id' => 1, 'notification_ids' => [1]];
    }
}
function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$name = (string) (getenv('TEST_DB_NAME') ?: '');
verify($name !== '' && str_contains($name, 'test'), 'Нужна отдельная тестовая БД');
$db = DatabaseManager::forConnection(new PDO(
    'mysql:host=' . (getenv('TEST_DB_HOST') ?: '127.0.0.1') . ';dbname=' . $name . ';charset=utf8mb4',
    getenv('TEST_DB_USER') ?: 'workspace', getenv('TEST_DB_PASS') ?: 'workspace',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
));
foreach ([
    "CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT DEFAULT 1,account_status VARCHAR(20) DEFAULT 'active',deletion_requested_at DATETIME NULL,anonymized_at DATETIME NULL)",
    "CREATE TABLE roles(id INT PRIMARY KEY,code VARCHAR(32))",
    "CREATE TABLE permissions(id INT PRIMARY KEY,code VARCHAR(96))",
    "CREATE TABLE user_roles(user_id INT,role_id INT)",
    "CREATE TABLE role_permissions(role_id INT,permission_id INT)",
    "CREATE TABLE task_user_preferences(user_id INT PRIMARY KEY,timezone VARCHAR(64))",
    "CREATE TABLE task_morning_digest_settings(user_id INT PRIMARY KEY,enabled TINYINT DEFAULT 0,repeat_interval_days TINYINT UNSIGNED NULL DEFAULT NULL)",
    "CREATE TABLE tasks(id INT PRIMARY KEY,uid CHAR(32),user_id INT,title VARCHAR(255),due_date DATETIME,status VARCHAR(24) DEFAULT 'pending',is_deleted TINYINT DEFAULT 0,archived_at DATETIME NULL)",
    "CREATE TABLE task_reminders(id INT PRIMARY KEY,task_id INT,reminder_time DATETIME,is_sent TINYINT DEFAULT 0,sent_at DATETIME NULL)"
] as $sql) $db->execute($sql);
try {
    $db->execute("INSERT INTO users(id) VALUES(11),(12)");
    $db->execute("INSERT INTO roles VALUES(1,'user')");
    $db->execute("INSERT INTO permissions VALUES(1,'tasks.use')");
    $db->execute("INSERT INTO user_roles VALUES(11,1),(12,1)");
    $db->execute("INSERT INTO role_permissions VALUES(1,1)");
    $db->execute("INSERT INTO task_user_preferences VALUES(11,'Europe/Amsterdam'),(12,'Europe/Amsterdam')");
    $db->execute("INSERT INTO task_morning_digest_settings (user_id,enabled) VALUES(11,1),(12,0)");
    $db->execute("INSERT INTO tasks(id,uid,user_id,title,due_date,status) VALUES
        (1,'11111111111111111111111111111111',11,'Просрочена','2026-10-20 12:00:00','pending'),
        (2,'22222222222222222222222222222222',11,'Завершена','2026-10-20 12:00:00','completed'),
        (3,'33333333333333333333333333333333',12,'Без согласия','2026-10-20 12:00:00','pending'),
        (4,'44444444444444444444444444444444',11,'Сегодня','2026-10-22 12:00:00','pending')");
    $store = new OverdueStore();
    $publisher = new TaskOverdueReminderPublisher($db, new NotificationService($store));
    $instant = new DateTimeImmutable('2026-10-22 07:20:00+00:00');
    verify($publisher->run($instant,1)['published'] === 1, 'Не опубликовано напоминание');
    verify(count($store->events) === 1, 'Повтор или чужой получатель');
    verify($publisher->run($instant,1)['published'] === 1 && count($store->events) === 1,
        'Повторный запуск создал дубликаты ключей');
    verify($publisher->run(new DateTimeImmutable('2026-10-22 10:00:00+00:00'))['published'] === 0,
        'Напоминание опубликовано вне окна');
    $db->execute("UPDATE tasks SET status='completed' WHERE id=1");
    verify($publisher->run(new DateTimeImmutable('2026-10-23 07:20:00+00:00'))['published'] === 1,
        'После завершения старой задачи новая просроченная задача должна напоминать');
    verify(count($store->events) === 2, 'Завершённая задача получила повторное уведомление');
    verify(!isset($store->events['tasks:overdue:11:11111111111111111111111111111111:2026-10-23']),
        'Для завершённой задачи создано уведомление на следующий день');
    $db->execute("UPDATE task_morning_digest_settings SET repeat_interval_days=3 WHERE user_id=11");
    $db->execute("UPDATE tasks SET status='pending' WHERE id=1");
    verify($publisher->run(new DateTimeImmutable('2026-10-24 07:20:00+00:00'),1)['published'] === 1,
        'Повтор раз в три дня должен прийти на четвёртый день просрочки');
    verify($publisher->run(new DateTimeImmutable('2026-10-25 08:20:00+00:00'),1)['published'] === 0,
        'Повтор раз в три дня не должен приходить ежедневно');
    $db->execute("UPDATE task_morning_digest_settings SET repeat_interval_days=0 WHERE user_id=11");
    verify($publisher->run(new DateTimeImmutable('2026-10-26 08:20:00+00:00'))['published'] === 0,
        'Явное отключение повторов проигнорировано');
    $db->execute("UPDATE task_morning_digest_settings SET enabled=0,repeat_interval_days=1 WHERE user_id=11");
    verify($publisher->run(new DateTimeImmutable('2026-10-27 08:20:00+00:00'))['published'] === 2,
        'Независимые повторы должны работать без утренней сводки');
    $db->execute("DELETE FROM user_roles WHERE user_id=11");
    verify($publisher->run(new DateTimeImmutable('2026-10-28 08:20:00+00:00'))['published'] === 0,
        'Отозванное tasks.use запрещает публикацию');
    // Синтетическая нагрузка: у каждого получателя одна короткая страница задач.
    $db->execute('UPDATE task_morning_digest_settings SET repeat_interval_days=0 WHERE user_id=11');
    for ($id = 100; $id < 120; ++$id) {
        $db->execute('INSERT INTO users(id) VALUES(:id)', [':id' => $id]);
        $db->execute('INSERT INTO user_roles VALUES(:id,1)', [':id' => $id]);
        $db->execute("INSERT INTO task_user_preferences VALUES(:id,'Europe/Amsterdam')", [':id' => $id]);
        $db->execute('INSERT INTO task_morning_digest_settings(user_id,enabled,repeat_interval_days) VALUES(:id,0,1)', [':id' => $id]);
        $db->execute("INSERT INTO tasks(id,uid,user_id,title,due_date) VALUES(:id,:uid,:user,'Тест','2026-10-20 12:00:00')",
            [':id' => $id, ':uid' => sprintf('%032d', $id), ':user' => $id]);
    }
    $profileStore = new OverdueStore();
    $profilePublisher = new TaskOverdueReminderPublisher($db, new NotificationService($profileStore));
    $before = $db->getQueryStats()['total_queries'];
    $profile = $profilePublisher->run($instant, 100);
    $queries = $db->getQueryStats()['total_queries'] - $before;
    verify($profile === ['users' => 20, 'published' => 20] && count($profileStore->events) === 20,
        'Профиль должен обработать ровно 20 задач двадцати получателей');
    verify($queries === 43, 'Профиль коротких страниц: ожидалось 43 SQL, получено ' . $queries);
    foreach (range(100, 119) as $id) {
        $key = 'tasks:overdue:' . $id . ':' . sprintf('%032d', $id) . ':2026-10-22';
        verify(($profileStore->events[$key]->recipientUserIds ?? []) === [$id], 'Неверный получатель напоминания');
    }
    echo "Профиль напоминаний: 20 получателей, {$queries} SQL (ранее 63 по исходному алгоритму)\n";
    $db->execute('UPDATE task_morning_digest_settings SET repeat_interval_days=0 WHERE user_id BETWEEN 101 AND 119');
    foreach ([200, 201] as $id) {
        $db->execute("INSERT INTO tasks(id,uid,user_id,title,due_date) VALUES(:id,:uid,100,'Тест','2026-10-20 12:00:00')",
            [':id' => $id, ':uid' => sprintf('%032d', $id)]);
    }
    $tailStore = new OverdueStore();
    $tailPublisher = new TaskOverdueReminderPublisher($db, new NotificationService($tailStore));
    $before = $db->getQueryStats()['total_queries'];
    $tail = $tailPublisher->run($instant, 2);
    $queries = $db->getQueryStats()['total_queries'] - $before;
    verify($tail === ['users' => 1, 'published' => 3] && count($tailStore->events) === 3 && $queries === 6,
        'Полная страница и неполный хвост должны обработаться без пропуска и лишнего SQL');
    $db->execute('DELETE FROM user_roles WHERE user_id=100');
    verify($tailPublisher->run($instant, 2)['published'] === 0, 'Отзыв прав должен применяться при следующем проходе');
    echo "Профиль страниц: 3 задачи, {$queries} SQL, отзыв прав подтверждён\n";
    echo "Напоминания Tasks: календарный день, согласие, завершение, права и повторобезопасность проверены\n";
} finally {
    foreach (['task_reminders','tasks','task_morning_digest_settings','task_user_preferences','role_permissions','user_roles','permissions','roles','users'] as $name) {
        $db->execute('DROP TABLE IF EXISTS ' . $name);
    }
}
