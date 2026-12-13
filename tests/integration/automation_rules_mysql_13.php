<?php

declare(strict_types=1);

use App\Services\AutomationRuleService;
use Core\DatabaseManager;
use Core\DatabaseOwnership;
use Core\InstallerDatabaseService;
use Core\ModuleRegistry;
use Core\ModuleRuntimeLoader;
use Core\Version;

$root = dirname(__DIR__, 2);
$name = (string) getenv('DBNAME');
if ($name !== 'notes_automation_test') {
    throw new RuntimeException('An isolated notes_automation_test database is required');
}
define('SITEPATH', $root);
require_once $root . '/core/RuntimeAutoloader.php';
Core\RuntimeAutoloader::register($root);

function ruleAssert(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

function ruleReject(callable $run, int $status): void
{
    try {
        $run();
    } catch (DomainException $error) {
        ruleAssert($error->getCode() === $status, 'Unexpected domain status');
        return;
    } catch (InvalidArgumentException $error) {
        ruleAssert($status === 422, 'Unexpected input rejection');
        return;
    }
    throw new RuntimeException('Expected an exception');
}

$installer = new InstallerDatabaseService();
$host = (string) getenv('DBHOST');
$port = (int) (getenv('DBPORT') ?: 3306);
$user = (string) getenv('DBUSER');
$pass = (string) getenv('DBPASS');
$pdo = $installer->connect($host, $port, $name, $user, $pass);
ruleAssert($installer->existingTables($pdo) === [], 'Use a fresh namespace');
$files = DatabaseOwnership::fromPackageRoot($root)->schemaFiles();
$installer->importSchemas($host, $port, $name, $user, $pass, array_map(fn ($path) => "$root/$path", $files));
$schema = 'database/migrations/20261213_automation_rules.sql';
ruleAssert(in_array($schema, DatabaseOwnership::fromPackageRoot($root)->migrationFiles(), true), 'Upgrade must own rules migration');
$installer->importSchemas($host, $port, $name, $user, $pass, ["$root/$schema"]); // Safe on repeat.
ruleAssert(in_array('automation_rules', $installer->existingTables($pdo), true), 'Installer creates the rule table');

$fixture = $pdo->prepare("INSERT INTO users (uid, username, email, password_hash) VALUES (UUID(), ?, ?, 'fixture')");
$ids = [];
foreach (['owner', 'other', 'narrow', 'blocked'] as $label) {
    $fixture->execute([$label . '-automation', $label . '@automation.example.test']);
    $ids[$label] = (int) $pdo->lastInsertId();
}
$pdo->exec("DELETE FROM user_roles WHERE user_id IN (" . implode(",", $ids) . ")");
$role = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE code = ?');
$role->execute([$ids['owner'], 'user']);
$role->execute([$ids['other'], 'superadmin']);
$role->execute([$ids['blocked'], 'user']);
$pdo->exec("UPDATE users SET is_active = 0, account_status = 'blocked' WHERE id = " . $ids['blocked']);

$registry = ModuleRegistry::discover($root . '/modules', Version::VERSION);
$db = DatabaseManager::forConnection($pdo);
$service = new AutomationRuleService($db, ModuleRuntimeLoader::boot($registry, ['calendar', 'tasks']));
$definition = ['event' => 'calendar.reminder_due', 'condition' => 'tasks.status_is', 'action' => 'tasks.complete_personal'];
$owner = $ids['owner'];
$other = $ids['other'];
$rule = $service->create($owner, $definition);
$id = $rule['id'];
ruleAssert($rule['owner_user_id'] === $owner && $rule['scope'] === 'personal' && $rule['valid'], 'Owner and scope are server-bound');
ruleAssert($service->check($owner, $id) === $rule, 'Validation must read the stored rule without executing it');
ruleAssert($service->listing($owner)['rules'] === [$rule] && $service->listing($other)['rules'] === [], 'Lists are owner scoped');
ruleReject(fn () => $service->check($other, $id), 404);
ruleReject(fn () => $service->disable($other, $id), 404);
ruleReject(fn () => $service->create($other, $definition + ['owner_user_id' => $owner]), 422);
ruleReject(fn () => $service->create($owner, $definition + ['scope' => 'shared']), 422);
ruleReject(fn () => $service->create($owner, $definition + ['callable' => 'test']), 422);
ruleReject(fn () => $service->create($owner, array_replace($definition, ['action' => 'calendar.reminder_due'])), 403);
ruleReject(fn () => $service->create($ids['narrow'], $definition), 403);
ruleReject(fn () => $service->listing($ids['blocked']), 401);
ruleReject(fn () => $service->create(0, $definition), 401);
ruleAssert($service->check($owner, $id)['enabled'], 'Rejected operations must not change the original rule');

$calendarOnly = new AutomationRuleService($db, ModuleRuntimeLoader::boot($registry, ['calendar']));
ruleAssert(!$calendarOnly->check($owner, $id)['valid'], 'Unloaded module invalidates the stored rule');
ruleReject(fn () => $calendarOnly->create($owner, $definition), 403);
$pdo->exec('DELETE FROM user_roles WHERE user_id = ' . $owner);
ruleAssert(!$service->check($owner, $id)['valid'], 'Current permission revocation invalidates the rule');
ruleAssert($service->listing($owner)['catalog'] === ['events' => [], 'conditions' => [], 'actions' => []],
    'Revocation also removes all descriptors from the owner catalogue');
$disabled = $service->disable($owner, $id);
ruleAssert(!$disabled['enabled'] && !$disabled['valid'] && $service->disable($owner, $id) === $disabled,
    'Owner can stop a now-invalid rule; repeat is harmless');
$role->execute([$owner, 'user']);
ruleAssert(!$service->check($owner, $id)['valid'], 'Returning permissions does not reactivate the rule');

for ($i = 0; $i < 50; $i++) {
    $service->create($owner, array_replace($definition, ['condition' => null]));
}
$page = $service->listing($owner);
ruleAssert(count($page['rules']) === 50 && $page['next_before'] !== null, 'A full page has a cursor when more exist');
$last = $service->listing($owner, $page['next_before']);
ruleAssert($last['rules'] === [$disabled] && $last['next_before'] === null, 'Cursor does not repeat rows');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM automation_rules')->fetchColumn() === 51, 'Only accepted rules were inserted');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0, 'No action executed');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM notification_events')->fetchColumn() === 0, 'No event emitted');
echo "Automation rule contract: OK (prefix " . (getenv('DBPREFIX') ?: 'empty') . ")\n";
