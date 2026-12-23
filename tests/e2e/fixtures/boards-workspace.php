<?php
declare(strict_types=1);

// Render the production module template. Browser tests replace only the HTTP data boundary.
$view = new class {
    public function e(string|int $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function route(string $name, array $params = []): string
    {
        if (isset($params['uid'])) {
            return '/api/boards/' . $params['uid'] . '/' . $name;
        }

        return '/api/' . $name;
    }

    public function csrfInput(): string
    {
        return '<input type="hidden" name="csrf_token" value="local-fixture">';
    }

    public function moduleAsset(string $module, string $file): string
    {
        return '/modules/' . $module . '/assets/' . $file;
    }

    public function layout(string $view, array $data, string $content): string
    {
        return '<!doctype html><html lang="ru"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<link rel="stylesheet" href="/assets/css/workspace.css">'
            . '<link rel="stylesheet" href="/app/views/core/common.css">'
            . '<link rel="stylesheet" href="/app/views/footer.css">'
            . '<link rel="stylesheet" href="' . $this->e($data['module_styles'][0]) . '"></head>'
            . '<body><div class="wrapper"><div class="wrapper__content">'
            . '<header class="navbar" style="min-height:var(--ui-header)">Workspace Organizer</header>'
            . '<main class="content-wrapper" id="main-content">' . $content . '</main>'
            . '<footer class="main-footer">Workspace Organizer</footer></div></div></body></html>';
    }
};
$viewer_id = 1;
require dirname(__DIR__, 3) . '/modules/boards/views/index.php';
