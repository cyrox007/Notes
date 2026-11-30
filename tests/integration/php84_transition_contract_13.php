<?php

declare(strict_types=1);

use Core\UpdatePackageStager;
use Core\Version;

$root = dirname(__DIR__, 2);
require_once $root . '/core/Version.php';
require_once $root . '/core/UpdatePackageStager.php';

function transitionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
}

transitionAssert(PHP_VERSION_ID >= 80400, 'Проверка требует PHP 8.4+.');
transitionAssert(Version::VERSION === '1.3.0-alpha.1'
    && Version::VERSION_CODE === 13000 && Version::isAlpha(), 'Неверная идентичность разработки.');
$policy = json_decode((string) file_get_contents($root . '/.github/release-readiness.json'), true, 32, JSON_THROW_ON_ERROR);
transitionAssert(($policy['version'] ?? '') === Version::VERSION
    && ($policy['ready'] ?? null) === false
    && ($policy['stable_release_authorized'] ?? null) === false, 'Разработка не должна публиковаться автоматически.');

$manifest = ['version_code' => Version::VERSION_CODE, 'min_source_version_code' => 12000, 'requires_php' => '8.4.0'];
$stager = new UpdatePackageStager($root);
$stager->assertCompatibility($manifest, 12000, PHP_VERSION);
$rejected = false;
try {
    $stager->assertCompatibility($manifest, 12000, '8.3.99');
} catch (RuntimeException $error) {
    $rejected = str_contains($error->getMessage(), '8.4.0');
}
transitionAssert($rejected, 'Целевой пакет должен отклоняться до изменения установки на PHP 8.3.');

foreach (['index.php', 'install.php', 'ws_server/server.php', 'core.php'] as $path) {
    $source = (string) file_get_contents($root . '/' . $path);
    $guard = strpos($source, 'PHP_VERSION_ID < 80400');
    $include = strpos($source, 'require_once');
    transitionAssert($guard !== false && ($include === false || $guard < $include),
        'Проверка PHP должна предшествовать загрузке приложения: ' . $path);
}
echo 'Идентичность 1.3, барьер публикации и совместимость пакета подтверждены.' . PHP_EOL;
