<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/CliRuntime.php';
\Core\CliRuntime::assertCliHidden();

if ($argc === 2 && $argv[1] === '--help') {
    echo "Аварийный возврат защитной копии операторского восстановления.\n"
        . "Остановите приложение и фоновые процессы; сохраните внешнюю копию.\n"
        . "php bin/recover-admin-backup.php --transaction=restore-... --confirm\n";
    exit(0);
}
if ($argc !== 3 || !str_starts_with($argv[1], '--transaction=') || $argv[2] !== '--confirm') {
    fwrite(STDERR, "Укажите точный идентификатор прерванной операции и --confirm.\n");
    exit(2);
}
$root = \Core\CliRuntime::projectRoot();
try {
    \Core\CliRuntime::loadEnvironment($root);
    require_once $root . '/app/services/MaintenanceModeService.php';
    require_once $root . '/modules/admin/services/AdminBackupService.php';
    $result = (new \App\Services\AdminBackupService())->recoverInterrupted(substr($argv[1], 14));
    echo 'Защитная копия восстановлена: ' . $result['safety_id'] . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Аварийное восстановление не завершено. Проверьте режим обслуживания и серверный журнал. Тип ошибки: '
        . get_debug_type($error) . PHP_EOL);
    exit(1);
}
