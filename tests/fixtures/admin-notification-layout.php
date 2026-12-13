<?php
declare(strict_types=1);
$view = new class {
    public function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    public function route(string $name): string
    {
        return match ($name) {
            'admin_audit' => '/admin/audit',
            'adminpanel' => '/admin/modules',
            default => '/admin/notifications/' . $name,
        };
    }
    public function csrfInput(): string { return '<input type="hidden" name="csrf_token" value="fixture">'; }
    public function moduleAsset(string $module, string $file): string { return '/modules/' . $module . '/assets/' . $file; }
    public function layout(string $name, array $data, string $content): string
    {
        return json_encode(['content' => $content, 'styles' => $data['module_styles']], JSON_THROW_ON_ERROR);
    }
};
$mode = $argv[1] ?? 'notifications';
if (in_array($mode, ['audit', 'audit-empty'], true)) {
    $auditRows = $mode === 'audit' ? [[
        'occurred_at' => '2026-12-13 09:00:00', 'actor_username' => str_repeat('qa_', 16),
        'actor_id' => 42, 'module_id' => 'admin', 'action' => str_repeat('fixture_', 14),
        'transport' => 'http', 'outcome' => 'failure', 'status_code' => 403,
        'details' => ['ref' => str_repeat('x', 120)],
    ]] : [];
    $auditFilters = ['q' => 'fixture', 'module_id' => 'admin', 'outcome' => 'failure'];
    if ($mode === 'audit-empty') $auditFilters['error'] = 'Проверка ошибки фильтра';
    $pagination = ['page' => 1, 'limit' => 20, 'total' => count($auditRows), 'total_pages' => 1];
    require dirname(__DIR__, 2) . '/modules/admin/views/audit.php';
    return;
}

$notification_settings = [
    'last_http_run' => null,
    'jobs' => [[
        'id' => 42, 'created_at' => '2026-12-13 09:00:00', 'channel' => 'smtp',
        'state' => 'failed', 'attempts' => 1, 'last_result_code' => str_repeat('fixture_', 16),
        'guidance' => 'Проверьте настройки канала.',
    ]],
];
$receipt_review = ['attention' => [[
    'id' => 42, 'channel' => 'smtp', 'receipt_state' => 'not_received',
    'state' => 'failed', 'attempts' => 1, 'updated_utc' => '2026-12-13 09:00:00',
]]];
$receipt_inspection = [
    'status' => 'ok', 'job_id' => 42, 'channel' => 'smtp', 'queue_state' => 'failed',
    'recipient_receipt_status' => 'not_received', 'created_utc' => '2026-12-13 09:00:00',
    'attempts_total' => 1, 'history' => [[
        'number' => 1, 'state' => 'failed', 'code' => 'fixture', 'at_utc' => '2026-12-13 09:00:00',
    ]],
];
$external_channels = [[
    'channel' => 'telegram', 'owner_user_id' => 42, 'settings' => ['chat_id' => '123456789'],
    'enabled' => false,
]];
require dirname(__DIR__, 2) . '/modules/admin/views/notifications.php';
