<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/CliRuntime.php';
$root = \Core\CliRuntime::loadEnvironment();
\Core\CliRuntime::registerAutoloader($root);
require_once $root . '/core/Config.php';

use App\Services\FileShareService;
use App\Services\LicenseModuleEntitlementService;
use App\Services\LicenseService;
use Core\CliRuntime;
use Core\Config;
use Core\DatabaseManager;
use Core\DatabasePrefix;
use Core\LocalControlPlaneContext;
use Core\ModuleLifecycleStore;
use Core\ModuleManifest;
use Core\ModuleRegistry;
use Core\ORM;
use Core\PrivateStoragePath;
use Core\UpdateApplyOperationLock;
use Core\UpdateStepCheckpoint;
use Core\Version;
use Modules\Calendar\CalendarCapability;
use Modules\Notes\NotesCalendarLinkProvider;
use Modules\Tasks\TasksCalendarLinkProvider;

/** @param list<string> $args */
function controlHasFlag(array $args, string $flag): bool
{
    return in_array($flag, $args, true);
}

/** @param list<string> $args */
function controlOptionValue(array $args, string $name): ?string
{
    $prefix = $name . '=';
    foreach ($args as $arg) {
        if (str_starts_with($arg, $prefix)) {
            return substr($arg, strlen($prefix));
        }
    }
    return null;
}

/** @param array<string,mixed> $payload */
function controlEmit(array $payload, bool $json): void
{
    if ($json) {
        CliRuntime::writeJson($payload, true);
        return;
    }

    if (isset($payload['license']) && is_array($payload['license'])) {
        $license = $payload['license'];
        echo 'ID установки: ' . (string) ($license['installation_id'] ?? '') . PHP_EOL;
        echo 'Лицензия: ' . (string) ($license['code'] ?? 'неизвестно') . PHP_EOL;
        echo 'Действительна: ' . (!empty($license['valid']) ? 'да' : 'нет') . PHP_EOL;
        if (!empty($license['license_id'])) {
            echo 'ID лицензии: ' . (string) $license['license_id'] . PHP_EOL;
        }
        return;
    }

    if (isset($payload['modules']) && is_array($payload['modules'])) {
        foreach ($payload['modules'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            echo sprintf(
                "%-12s задано=%-11s фактически=%-11s версия=%s%s\n",
                (string) ($row['module_id'] ?? ''),
                (string) ($row['configured_state'] ?? ''),
                (string) ($row['effective_state'] ?? ''),
                (string) ($row['installed_version'] ?? ''),
                empty($row['last_error']) ? '' : ' ошибка=' . (string) $row['last_error']
            );
        }
        return;
    }

    if (isset($payload['module']) && is_array($payload['module'])) {
        $row = $payload['module'];
        echo sprintf(
            "%s: задано=%s фактически=%s\n",
            (string) ($row['module_id'] ?? ''),
            (string) ($row['configured_state'] ?? ''),
            (string) ($row['effective_state'] ?? '')
        );
    }
}

function controlUsage(): void
{
    echo "Использование:\n";
    echo "  php bin/control.php license status [--json]\n";
    echo "  php bin/control.php license activate --stdin [--json]\n";
    echo "  php bin/control.php license activate --token-file=/защищённый/путь/license.txt [--json]\n";
    echo "  php bin/control.php license clear --yes [--json]\n";
    echo "  php bin/control.php modules list [--json]\n";
    echo "  php bin/control.php modules install <module-id> [--json]\n";
    echo "  php bin/control.php modules enable <module-id> [--json]\n";
    echo "  php bin/control.php modules disable <module-id> [--json]\n";
    echo "  php bin/control.php search calendar-draft --owner=N --generation=N [--restart] [--json]\n";
    echo "  php bin/control.php search notes-draft --owner=N --generation=N [--restart] [--json]\n";
    echo "  php bin/control.php search tasks-draft --owner=N --generation=N [--restart] [--json]\n";
    echo "  php bin/control.php search files-draft --owner=N --generation=N [--restart] [--json]\n";
    echo "  Команда выполняет один шаг непубличного черновика; повторяйте её с теми же параметрами до сверки.\n";
    echo "  php bin/control.php search calendar-publish --owner=N --generation=N --yes [--json]\n";
    echo "  php bin/control.php search notes-publish --owner=N --generation=N --yes [--json]\n";
    echo "  php bin/control.php search tasks-publish --owner=N --generation=N --yes [--json]\n";
    echo "  Публикует проверенное поколение завершённого черновика, не переключая рабочий поиск.\n";
}

$args = array_values(array_slice($argv, 1));
$json = controlHasFlag($args, '--json');
$area = strtolower((string) ($args[0] ?? ''));
$action = strtolower((string) ($args[1] ?? ''));

if ($area === '' || $action === '' || controlHasFlag($args, '--help')) {
    controlUsage();
    exit($area === '' || $action === '' ? 2 : 0);
}

try {
    $context = LocalControlPlaneContext::forCli();

    if ($area === 'license') {
        $service = new LicenseService();

        if ($action === 'status') {
            $result = ['status' => 'ok', 'license' => $service->status()];
        } elseif ($action === 'activate') {
            $fromStdin = controlHasFlag($args, '--stdin');
            $tokenFile = controlOptionValue($args, '--token-file');
            if ($fromStdin === ($tokenFile !== null)) {
                throw new RuntimeException('Выберите ровно один источник токена: --stdin или --token-file=PATH');
            }

            if ($fromStdin) {
                $token = stream_get_contents(STDIN);
                if (!is_string($token)) {
                    throw new RuntimeException('Не удалось прочитать лицензионный токен из STDIN');
                }
            } else {
                $resolved = realpath((string) $tokenFile);
                if ($resolved === false || !is_file($resolved) || !is_readable($resolved) || is_link((string) $tokenFile)) {
                    throw new RuntimeException('Файл лицензионного токена отсутствует, недоступен или небезопасен');
                }
                $token = file_get_contents($resolved);
                if (!is_string($token)) {
                    throw new RuntimeException('Не удалось прочитать файл лицензионного токена');
                }
            }

            $result = ['status' => 'ok', 'license' => $service->activateFromControlPlane($context, $token)];
        } elseif ($action === 'clear') {
            if (!controlHasFlag($args, '--yes')) {
                throw new RuntimeException('Для очистки лицензии установки требуется явное подтверждение --yes');
            }
            $result = ['status' => 'ok', 'license' => $service->clearFromControlPlane($context)];
        } else {
            throw new RuntimeException('Неизвестное действие лицензии; используйте status, activate или clear');
        }

        controlEmit($result, $json);
        exit(0);
    }

    if ($area === 'modules') {
        $db = DatabaseManager::getInstance();
        $registry = ModuleRegistry::boot(
            $root . '/modules',
            Version::VERSION,
            new ModuleLifecycleStore(
                $db,
                new LicenseModuleEntitlementService(),
            )
        );

        if ($action === 'list') {
            $result = [
                'status' => 'ok',
                'modules' => array_values($registry->lifecycle()),
            ];
        } elseif (in_array($action, ['install', 'enable', 'disable'], true)) {
            $moduleId = trim((string) ($args[2] ?? ''));
            if ($moduleId === '') {
                throw new RuntimeException('Требуется идентификатор модуля');
            }
            $target = match ($action) {
                'install' => 'installed',
                'enable' => 'enabled',
                'disable' => 'disabled',
            };
            $result = [
                'status' => 'ok',
                'module' => $registry->transitionLifecycle($moduleId, $target),
            ];
        } else {
            throw new RuntimeException('Неизвестное действие модулей; используйте list, install, enable или disable');
        }

        controlEmit($result, $json);
        exit(0);
    }

    if ($area === 'search' && in_array($action, ['calendar-draft', 'calendar-publish', 'notes-draft', 'notes-publish', 'tasks-draft', 'tasks-publish', 'files-draft'], true)) {
        $module = explode('-', $action, 2)[0];
        $label = ucfirst($module);
        $draftAction = $module . '-draft';
        $owner = filter_var(controlOptionValue($args, '--owner'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $generation = filter_var(controlOptionValue($args, '--generation'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($owner === false || $generation === false) {
            throw new InvalidArgumentException('Укажите положительные --owner и --generation');
        }
        $restart = controlHasFlag($args, '--restart');
        if ($restart && $action !== $draftAction) {
            throw new InvalidArgumentException('--restart допустим только для команды перестроения');
        }
        if ($action !== $draftAction && !controlHasFlag($args, '--yes')) {
            throw new RuntimeException('Для публикации поколения ' . $label . ' требуется явное подтверждение --yes');
        }
        CliRuntime::admitBackground($root, $json, false);
        $db = DatabaseManager::getInstance();
        $manifest = ModuleManifest::fromFile($root . '/modules/' . $module . '/module.json', $module);
        $lifecycle = ORM::fromTable($db, 'module_lifecycle', 'm', 'm.effective_state')
            ->where('m.module_id', '=', $module)->firstRow();
        if (($lifecycle['effective_state'] ?? null) !== 'enabled'
            || !(new LicenseModuleEntitlementService())->isEntitled($manifest)) {
            throw new RuntimeException($label . ' должен быть включён и разрешён лицензией');
        }
        $provider = require $root . '/modules/' . $module . '/runtime.php';
        if ($module === 'calendar') {
            $calendar = $provider->capabilities()['workspace.calendar'] ?? null;
            if (!$calendar instanceof CalendarCapability) {
                throw new RuntimeException('Calendar не предоставил capability');
            }
            $advance = fn (array $state, bool $restart): array => $calendar->advanceSearchMetadataDraft($db, $owner, $generation, $state, $restart);
            $verify = fn (): string => $calendar->verifySearchMetadataDraftSnapshot($db, $owner, $generation);
            $publish = fn (): string => $calendar->publishSearchMetadataDraft($db, $owner, $generation);
        } elseif ($module === 'tasks') {
            $tasks = $provider->capabilities()['workspace.search.tasks'] ?? null;
            if (!$tasks instanceof TasksCalendarLinkProvider) {
                throw new RuntimeException('Tasks не предоставил capability');
            }
            $advance = fn (array $state, bool $restart): array => $tasks->advanceSearchMetadataDraft($owner, $generation, $state, $restart);
            $verify = fn (): string => $tasks->verifySearchMetadataDraftSnapshotWithRevision($owner, $generation)['status'];
            $publish = fn (): string => $tasks->publishSearchMetadataDraft($owner, $generation);
        } elseif ($module === 'files') {
            $files = new FileShareService($db);
            $advance = fn (array $state, bool $restart): array => $files->advanceSearchMetadataDraft($owner, $generation, $state, $restart);
            $verify = fn (): string => $files->verifySearchMetadataDraftSnapshotWithRevision($owner, $generation)['status'];
        } else {
            $notes = $provider->capabilities()['workspace.search.notes'] ?? null;
            if (!$notes instanceof NotesCalendarLinkProvider) {
                throw new RuntimeException('Notes не предоставил capability');
            }
            $advance = fn (array $state, bool $restart): array => $notes->advanceSearchMetadataDraft($owner, $generation, $state, $restart);
            $verify = fn (): string => $notes->verifySearchMetadataDraftSnapshotWithRevision($owner, $generation)['status'];
            $publish = fn (): string => $notes->publishSearchMetadataDraft($owner, $generation);
        }
        $connection = Config::$db_connection;
        $identity = hash('sha256', json_encode([
            $module . '-search-draft-v1', $connection['driver'], $connection['hostname'],
            (string) $connection['port'], $connection['database'], (new DatabasePrefix())->prefix,
            $owner, $generation,
        ], JSON_THROW_ON_ERROR));
        $storage = new PrivateStoragePath($root);
        $lock = new UpdateApplyOperationLock($storage->root(), $draftAction . '-' . $identity);
        try {
            $checkpoint = new UpdateStepCheckpoint($storage->child($draftAction . '-' . $identity . '.json'), $identity);
            $state = $checkpoint->read();
            if ($action !== $draftAction) {
                // Контрольная точка подтверждает завершение прохода, но не свежесть данных.
                // Публикация самостоятельно выполняет новую сверку и проверяет ревизию/ACL.
                $status = $state === ['phase' => 'verify']
                    ? $publish()
                    : 'not_ready';
                $phase = $state['phase'] ?? 'init';
            } else {
                if (!$restart && $state === ['phase' => 'verify']) {
                    $result = ['state' => $state,
                        'verification' => $verify()];
                } else {
                    if (!$db->beginTransaction()) {
                        throw new RuntimeException('Не удалось начать транзакцию черновика ' . $label);
                    }
                    try {
                        $result = $advance($restart ? [] : $state, $restart);
                        $db->endTransaction(true);
                    } catch (Throwable $e) {
                        $db->endTransaction(false);
                        throw $e;
                    }
                }
                if ($result['state'] !== $state) {
                    $checkpoint->write($result['state']);
                }
                $status = $result['verification'] ?? 'continue';
                $phase = $result['state']['phase'];
            }
        } finally {
            $lock->release();
        }
        if ($json) {
            CliRuntime::writeJson(['status' => $status, 'phase' => $phase]);
        } else {
            echo match ($status) {
                'continue' => 'Черновик: шаг сохранён. Повторите команду с теми же параметрами.',
                'matched' => 'Черновик совпал с источником на момент сверки. Поиск не переключён.',
                'different' => 'Черновик не совпал с источником. Поиск не переключён. Для неопубликованного поколения можно повторить ' . $draftAction . ' с --restart.',
                'too_large' => 'Размер черновика превышает безопасную границу сверки. Поиск не переключён.',
                'published' => 'Проверенное поколение опубликовано. Поиск не переключён.',
                'unchanged' => 'Это поколение уже опубликовано на текущей ревизии. Поиск не переключён.',
                'not_ready' => 'Черновик не завершён. Повторяйте ' . $draftAction . ' до сверки.',
                'stale' => 'Ревизия изменилась во время публикации. Указатель не изменён.',
                'no_state' => 'Нет состояния индекса владельца. Указатель не изменён.',
            } . PHP_EOL;
        }
        exit(in_array($status, ['continue', 'matched', 'published', 'unchanged'], true) ? 0 : 4);
    }

    throw new RuntimeException('Неизвестная область управления; используйте license, modules или search');
} catch (Throwable $e) {
    CliRuntime::fail($e, $json, 'control_plane_error');
}
