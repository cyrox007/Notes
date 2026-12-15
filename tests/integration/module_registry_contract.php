<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/Version.php';
require_once $root . '/core/ModuleManifest.php';
require_once $root . '/core/ModuleRegistry.php';
require_once $root . '/core/ModuleRuntimeProvider.php';
require_once $root . '/core/ModuleCapabilityRegistry.php';
require_once $root . '/core/ModuleRuntimeLoader.php';
require_once $root . '/core/Router.php';

use Core\ModuleRegistry;
use Core\ModuleRuntimeLoader;
use Core\Router;
use Core\Version;

function moduleAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Module registry contract failed: {$message}\n");
        exit(1);
    }
}

/** @param list<string> $dependencies */
function writeFixture(
    string $root,
    string $id,
    array $dependencies = [],
    ?string $capability = null,
    array $core = ['min' => '0.13.0-alpha', 'max_exclusive' => '2.0.0'],
    array $automation = [],
): void {
    $dir = $root . '/' . $id;
    if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create fixture directory {$dir}");
    }

    $capability ??= 'fixture.' . $id;
    file_put_contents($dir . '/module.json', json_encode([
        'schema' => 1,
        'id' => $id,
        'name' => ucfirst($id),
        'version' => '0.13.0',
        'core' => $core,
        'dependencies' => $dependencies,
        'capabilities' => [$capability],
        ...($automation === [] ? [] : ['automation' => $automation]),
        'package' => ['bundled' => false, 'default_enabled' => true],
        'license' => ['feature' => 'fixture.' . $id],
        'runtime' => ['mode' => 'isolated', 'entrypoint' => 'runtime.php'],
        'storage_namespaces' => [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

    $provider = <<<'PHP'
<?php
return new class('__ID__', '__CAP__') implements \Core\ModuleRuntimeProvider {
    public function __construct(private string $id, private string $capability) {}
    public function moduleId(): string { return $this->id; }
    public function boot(): void { $GLOBALS['moduleBoots'][] = $this->id; }
    public function capabilities(): array {
        return [$this->capability => new class($this->id) {
            public function __construct(public string $providerId) {}
        }];
    }
    public function registerRoutes(\Core\Router $router): void { $GLOBALS['moduleRoutes'][] = $this->id; }
};
PHP;
    file_put_contents(
        $dir . '/runtime.php',
        str_replace(['__ID__', '__CAP__'], [$id, $capability], $provider)
    );
}

function removeFixtureTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() && !$entry->isLink()
            ? rmdir($entry->getPathname())
            : unlink($entry->getPathname());
    }
    rmdir($path);
}

$registry = ModuleRegistry::discover($root . '/modules', Version::VERSION);
$expected = ['admin', 'auto', 'boards', 'calendar', 'defects', 'files', 'messenger', 'notes', 'profile', 'tasks', 'work-permits', 'workspaces'];
$defaultModules = ['admin', 'calendar', 'files', 'messenger', 'notes', 'profile', 'tasks'];
$isolated = $expected;

moduleAssert(array_keys($registry->all()) === $expected, 'bundled module manifest set drifted');
moduleAssert($registry->defaultComposition() === $defaultModules, 'default bundled composition drifted');

foreach ($registry->all() as $id => $manifest) {
    moduleAssert($manifest->id() === $id, "manifest id mismatch for {$id}");
    moduleAssert(
        $manifest->required() === ($id === 'admin'),
        "{$id} required-system flag drifted"
    );
    moduleAssert(strlen($manifest->integrityHash()) === 64, "{$id} manifest has no SHA-256 integrity hash");
    moduleAssert($manifest->licenseFeature() !== null, "{$id} has no entitlement feature");
    moduleAssert($manifest->isCompatibleWithCore(Version::VERSION), "{$id} is incompatible with current core");
    moduleAssert($manifest->runtimeMode() === 'isolated', "{$id} must remain physically isolated");
    moduleAssert($manifest->runtimeEntrypoint() === 'runtime.php', "{$id} isolated entrypoint drifted");
}

moduleAssert(
    $registry->get('calendar')->automation()['events'] === ['calendar.reminder_due' => 'calendar.use'],
    'Calendar catalogue does not match the existing reminder event'
);
moduleAssert(
    $registry->get('tasks')->automation() === [
        'events' => ['tasks.board_completed' => 'tasks.use', 'tasks.personal_completed' => 'tasks.use'],
        'conditions' => ['tasks.status_is' => 'tasks.use'],
        'actions' => ['tasks.complete_personal' => 'tasks.use', 'tasks.create_personal' => 'tasks.use', 'tasks.notify_board_member' => 'tasks.use'],
    ],
    'Tasks catalogue drifted'
);

moduleAssert(
    $registry->get('files')->automation()['events'] === ['files.personal_uploaded' => 'files.use'],
    'Files catalogue must expose the personal upload event'
);

moduleAssert(
    $registry->get('auto')->automation()['events'] === ['auto.maintenance_due' => 'auto.use'],
    'Auto catalogue must expose the existing maintenance reminder'
);

moduleAssert(
    $registry->get('boards')->automation()['events'] === ['boards.task_card_color_changed' => 'boards.use'],
    'Boards catalogue must expose task card color transitions'
);

moduleAssert($registry->resolveComposition(['defects']) === ['defects'], 'Defects composition failed');
moduleAssert($registry->resolveComposition(['auto']) === ['auto'], 'Auto must be independently composable');
moduleAssert($registry->resolveComposition(['calendar']) === ['calendar'], 'Calendar composition failed');
moduleAssert($registry->resolveComposition(['notes']) === ['notes'], 'Notes composition failed');
moduleAssert($registry->resolveComposition(['tasks']) === ['tasks'], 'Tasks composition failed');
moduleAssert($registry->resolveComposition(['profile']) === ['profile'], 'Profile composition failed');
moduleAssert($registry->resolveComposition(['messenger']) === ['messenger'], 'Messenger composition failed');
moduleAssert($registry->resolveComposition($expected) === $expected, 'isolated composition order drifted');

$tmp = sys_get_temp_dir() . '/workspace-module-contract-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
try {
    writeFixture($tmp, 'beta', automation: [
        'events' => [
            ['name' => 'ready', 'permission' => 'beta.use'],
            ['name' => 'changed', 'permission' => 'beta.use'],
        ],
    ]);
    writeFixture($tmp, 'alpha', ['beta'], automation: [
        'conditions' => [['name' => 'status_is', 'permission' => 'alpha.use']],
        'actions' => [['name' => 'set_status', 'permission' => 'alpha.write']],
    ]);
    writeFixture($tmp, 'gamma', automation: [
        'events' => [['name' => 'declared_only', 'permission' => 'gamma.use']],
    ]);
    $fixtures = ModuleRegistry::discover($tmp, Version::VERSION);
    $composition = $fixtures->resolveComposition(['alpha']);
    moduleAssert($composition === ['beta', 'alpha'], 'dependency must load before consumer');

    $GLOBALS['moduleBoots'] = [];
    $GLOBALS['moduleRoutes'] = [];
    $runtime = ModuleRuntimeLoader::boot($fixtures, $composition);
    moduleAssert(array_keys($runtime->providers()) === ['beta', 'alpha'], 'provider load order drifted');
    moduleAssert($GLOBALS['moduleBoots'] === ['beta', 'alpha'], 'provider boot order drifted');

    moduleAssert(
        $runtime->automationCatalog(['alpha.use', 'beta.use', 'gamma.use', 'alpha.write']) === [
            'events' => ['beta.changed' => 'beta.use', 'beta.ready' => 'beta.use'],
            'conditions' => ['alpha.status_is' => 'alpha.use'],
            'actions' => ['alpha.set_status' => 'alpha.write'],
        ],
        'catalog must list only loaded providers, in stable order'
    );
    moduleAssert(
        $runtime->automationCatalog(['alpha.use']) === [
            'events' => [], 'conditions' => ['alpha.status_is' => 'alpha.use'], 'actions' => [],
        ],
        'read permission must not expose write actions'
    );
    moduleAssert(
        $runtime->automationCatalog([]) === ['events' => [], 'conditions' => [], 'actions' => []],
        'no permissions must return an empty catalog'
    );

    $capabilities = $runtime->capabilities();
    moduleAssert($capabilities->isSealed(), 'capability registry must seal after boot');
    moduleAssert(
        $capabilities->providers() === ['fixture.alpha' => 'alpha', 'fixture.beta' => 'beta'],
        'capability ownership drifted'
    );
    $alpha = $capabilities->require('fixture.alpha');
    moduleAssert(($alpha->providerId ?? null) === 'alpha', 'capability lookup returned wrong provider');
    moduleAssert($capabilities->providerModuleId('fixture.beta') === 'beta', 'provider ownership lookup failed');

    foreach ([
        'missing capability' => static fn () => $capabilities->require('fixture.missing'),
        'type mismatch' => static fn () => $capabilities->require('fixture.alpha', DateTimeInterface::class),
        'mutation after seal' => static fn () => $capabilities->register('alpha', 'fixture.late', new stdClass()),
    ] as $label => $operation) {
        $rejected = false;
        try {
            $operation();
        } catch (RuntimeException) {
            $rejected = true;
        }
        moduleAssert($rejected, "{$label} must fail closed");
    }

    $runtime->registerRoutes(Router::getInstance());
    moduleAssert($GLOBALS['moduleRoutes'] === ['beta', 'alpha'], 'route provider order drifted');
    $path = $tmp . '/alpha/module.json';
    $manifest = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    $descriptor = ['name' => 'set_status', 'permission' => 'alpha.write'];
    foreach ([
        'unknown kind' => ['executors' => [$descriptor]],
        'executable field' => ['actions' => [$descriptor + ['handler' => 'phpinfo']]],
        'foreign permission' => ['actions' => [['name' => 'set_status', 'permission' => 'beta.use']]],
        'duplicate id' => ['actions' => [$descriptor, $descriptor]],
        'qualified input' => ['actions' => [['name' => 'beta.ready', 'permission' => 'alpha.write']]],
        'object instead of list' => ['actions' => ['key' => $descriptor]],
        'null' => null,
    ] as $label => $invalid) {
        $manifest['automation'] = $invalid;
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
        $rejected = false;
        try {
            ModuleRegistry::discover($tmp, Version::VERSION);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        moduleAssert($rejected, "invalid automation declaration must fail closed: {$label}");
    }

} finally {
    unset($GLOBALS['moduleBoots'], $GLOBALS['moduleRoutes']);
    removeFixtureTree($tmp);
}

$tmp = sys_get_temp_dir() . '/workspace-module-required-policy-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
try {
    writeFixture($tmp, 'external');
    $manifestPath = $tmp . '/external/module.json';
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);
    $manifest['package']['required'] = true;
    file_put_contents(
        $manifestPath,
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
    );

    $rejected = false;
    try {
        ModuleRegistry::discover($tmp, Version::VERSION);
    } catch (RuntimeException) {
        $rejected = true;
    }
    moduleAssert($rejected, 'сторонний модуль не должен самостоятельно становиться обязательным');
} finally {
    removeFixtureTree($tmp);
}

$tmp = sys_get_temp_dir() . '/workspace-module-negative-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
try {
    writeFixture($tmp, 'alpha', [], 'fixture.shared');
    writeFixture($tmp, 'beta', [], 'fixture.shared');
    $duplicates = ModuleRegistry::discover($tmp, Version::VERSION);
    $rejected = false;
    try {
        ModuleRuntimeLoader::boot($duplicates, ['alpha', 'beta']);
    } catch (RuntimeException) {
        $rejected = true;
    }
    moduleAssert($rejected, 'duplicate active capability providers must fail closed');
} finally {
    removeFixtureTree($tmp);
}

$tmp = sys_get_temp_dir() . '/workspace-module-drift-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
try {
    writeFixture($tmp, 'alpha', [], 'fixture.declared');
    $runtimePath = $tmp . '/alpha/runtime.php';
    file_put_contents(
        $runtimePath,
        str_replace('fixture.declared', 'fixture.undeclared', (string) file_get_contents($runtimePath))
    );
    $fixtures = ModuleRegistry::discover($tmp, Version::VERSION);
    $rejected = false;
    try {
        ModuleRuntimeLoader::boot($fixtures, ['alpha']);
    } catch (RuntimeException) {
        $rejected = true;
    }
    moduleAssert($rejected, 'runtime capability exports must match manifest declarations');
} finally {
    removeFixtureTree($tmp);
}

$tmp = sys_get_temp_dir() . '/workspace-module-entrypoint-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
try {
    writeFixture($tmp, 'alpha');
    $manifestPath = $tmp . '/alpha/module.json';
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);

    unset($manifest['runtime']['entrypoint']);
    file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    $rejected = false;
    try {
        ModuleRegistry::discover($tmp, Version::VERSION);
    } catch (RuntimeException) {
        $rejected = true;
    }
    moduleAssert($rejected, 'isolated module without entrypoint must fail closed');

    $manifest['runtime']['entrypoint'] = '../escape.php';
    file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    $rejected = false;
    try {
        ModuleRegistry::discover($tmp, Version::VERSION);
    } catch (RuntimeException) {
        $rejected = true;
    }
    moduleAssert($rejected, 'entrypoint traversal must fail closed');
} finally {
    removeFixtureTree($tmp);
}

$tmp = sys_get_temp_dir() . '/workspace-module-cycle-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
try {
    writeFixture($tmp, 'alpha', ['beta']);
    writeFixture($tmp, 'beta', ['alpha']);
    $rejected = false;
    try {
        ModuleRegistry::discover($tmp, Version::VERSION);
    } catch (RuntimeException) {
        $rejected = true;
    }
    moduleAssert($rejected, 'dependency cycle must fail closed');
} finally {
    removeFixtureTree($tmp);
}

$tmp = sys_get_temp_dir() . '/workspace-module-core-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
try {
    writeFixture($tmp, 'future', [], 'fixture.future', ['min' => '99.0.0', 'max_exclusive' => '100.0.0']);
    $future = ModuleRegistry::discover($tmp, Version::VERSION)->get('future');
    moduleAssert(!$future->isCompatibleWithCore(Version::VERSION), 'future module unexpectedly compatible');
    $rejected = false;
    try {
        $future->assertCompatibleWithCore(Version::VERSION);
    } catch (RuntimeException) {
        $rejected = true;
    }
    moduleAssert($rejected, 'explicit compatibility assertion must fail closed');
} finally {
    removeFixtureTree($tmp);
}

echo "Module registry contract: OK\n";
