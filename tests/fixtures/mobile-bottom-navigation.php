<?php
declare(strict_types=1);

// Только синтетическое представление: настоящая PHP-разметка сайдбара
// получает два набора разрешений; БД/сессии не заменяются этой фикстурой.
$route = $argv[1] ?? 'main';
$limited = ($argv[2] ?? '') === 'limited';
$routes = [
    'main' => '/', 'workspace_search' => '/search/', 'notes' => '/notes/', 'tasks' => '/tasks/',
    'boards' => '/boards/', 'workspaces' => '/workspaces/', 'auto_vehicles_page' => '/auto/',
    'calendar' => '/calendar/', 'defects' => '/defects/', 'work_permits' => '/work-permits/',
    'files' => '/files/', 'messenger' => '/messenger/', 'profile' => '/profile/',
    'adminpanel' => '/admin/', 'admin_settings' => '/admin/settings/', 'system_license' => '/license/',
];
$view = new class($routes) {
    public function __construct(private array $routes) {}
    public function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
    public function route(string $name): string { return '/workspace' . $this->routes[$name]; }
};
$workspaceAccess = array_fill_keys(['notes','tasks','boards','workspaces','auto','calendar','defects','work_permits',
    'files','messenger','profile','admin','license_manage'], true);
if ($limited) {
    foreach (['notes','boards','auto','messenger','admin','license_manage'] as $key) unset($workspaceAccess[$key]);
}
$workspace_route_name = $route;
$base_url = '/workspace';
$version = '1.3';
require dirname(__DIR__, 2) . '/app/views/^shared/sidebar/index.php';
