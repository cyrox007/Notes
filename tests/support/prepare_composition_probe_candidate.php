<?php

declare(strict_types=1);

// Исключительно одноразовый кандидат CI, не модуль поставляемого продукта.
$target = realpath($argv[1] ?? '');
if (getenv('CI') !== 'true' || $target !== '/tmp/workspace-1200-1300/workspace-organizer-v1.3.0-alpha.1'
    || getenv('UPGRADE_TRANSITION') !== 'add' || is_dir($target . '/modules/composition-probe')) {
    throw new RuntimeException('Недопустимый каталог стендового кандидата.');
}
function writeProbe(string $path, string $bytes): void
{
    $file = fopen($path, 'xb');
    if ($file === false) {
        throw new RuntimeException('Не удалось создать файл стендового модуля.');
    }
    try {
        if (fwrite($file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Не удалось записать файл стендового модуля.');
        }
    } finally {
        fclose($file);
    }
}
$module = $target . '/modules/composition-probe';
if (!mkdir($module, 0700)) {
    throw new RuntimeException('Не удалось создать каталог стендового модуля.');
}
$migration = '20261130_composition_probe.sql';
$schema = 'database/composition_probe_schema.sql';
$ddl = "CREATE TABLE composition_probe_items (id INT NOT NULL PRIMARY KEY, label VARCHAR(100) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n";
$sql = $ddl . "INSERT INTO composition_probe_items (id,label) VALUES (1,'Контроль добавления');\n";
$metadata = [
    'schema' => 1, 'id' => 'composition-probe', 'name' => 'Стендовый модуль',
    'version' => '1.0.0', 'core' => ['min' => '1.3.0-alpha.1', 'max_exclusive' => '2.0.0'],
    'dependencies' => [], 'capabilities' => ['workspace.composition-probe'],
    'package' => ['bundled' => true, 'default_enabled' => false, 'required' => false],
    'license' => ['feature' => null],
    'runtime' => ['mode' => 'isolated', 'entrypoint' => 'runtime.php'],
    'storage_namespaces' => [],
    'database' => ['tables' => ['composition_probe_items'], 'schemas' => [$schema],
        'migrations' => ['database/migrations/' . $migration]],
    'background' => ['account_purge_guard' => 'none', 'retention_cleanup' => 'none'],
];
writeProbe($module . '/module.json', json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
writeProbe($module . '/runtime.php', <<<'PHP'
<?php

declare(strict_types=1);

return new class implements \Core\ModuleRuntimeProvider {
    public function moduleId(): string { return 'composition-probe'; }
    public function boot(): void {}
    public function capabilities(): array { return ['workspace.composition-probe' => new \stdClass()]; }
    public function registerRoutes(\Core\Router $router): void {}
};
PHP
);
writeProbe($target . '/' . $schema, $ddl);
writeProbe($target . '/database/migrations/' . $migration, $sql);
$path = $target . '/database/migrations/manifest.json';
$manifest = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
$manifest['migrations'][] = $migration;
if (file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL, LOCK_EX) === false) {
    throw new RuntimeException('Не удалось дополнить реестр миграций кандидата.');
}
