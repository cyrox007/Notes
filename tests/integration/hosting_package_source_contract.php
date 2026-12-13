<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$workflowPath = $root . '/.github/workflows/hosting-package.yml';

function hostingPackageAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] hosting package source contract: {$message}\n");
        exit(1);
    }
}

hostingPackageAssert(is_file($workflowPath), 'hosting-package.yml is missing');
$workflow = file_get_contents($workflowPath);
hostingPackageAssert(is_string($workflow), 'hosting-package.yml cannot be read');
$workflow = str_replace("\r\n", "\n", $workflow);

$moduleSocket = 'modules/messenger/socket/NativeMessengerServer.php';
$legacySocket = 'app/socket/NativeMessengerServer.php';

hostingPackageAssert(
    substr_count($workflow, $moduleSocket) >= 2,
    'release packaging must build and inspect the module-owned Messenger socket runtime'
);
hostingPackageAssert(
    !str_contains($workflow, 'test -f "$ROOT/' . $legacySocket . '"'),
    'release packaging still requires the removed pre-isolation Messenger socket path'
);
hostingPackageAssert(
    !str_contains($workflow, "grep -F '{$legacySocket}'"),
    'release bundle inspection still expects the removed pre-isolation Messenger socket path'
);
hostingPackageAssert(
    str_contains($workflow, 'test ! -e "$ROOT/' . $legacySocket . '"'),
    'release packaging does not assert that the pre-isolation Messenger socket path stays absent'
);
hostingPackageAssert(
    str_contains($workflow, "grep -R -F 'Workerman\\\\' modules/messenger/socket ws_server core.php"),
    'vendor-free runtime scan does not inspect the module-owned Messenger socket runtime'
);

hostingPackageAssert(
    str_contains($workflow, "permissions:\n  contents: write"),
    'релизный workflow должен иметь право публикации только после проверки тега и пакета'
);
hostingPackageAssert(
    str_contains($workflow, 'workflow_dispatch:')
        && str_contains($workflow, 'version:')
        && str_contains($workflow, 'EXPECTED_VERSION=')
        && str_contains($workflow, 'test "$VERSION" = "$EXPECTED_VERSION"'),
    'manual release-candidate build must use the exact application release version'
);
hostingPackageAssert(
    str_contains($workflow, 'Record immutable bundle checksum')
        && str_contains($workflow, 'sha256sum "$BUNDLE_FILE"')
        && str_contains($workflow, 'BUNDLE_CHECKSUM=')
        && str_contains($workflow, 'SOURCE_SHA_FILE=')
        && str_contains($workflow, 'BUNDLE_SOURCE_SHA='),
    'release packaging must record the exact ZIP SHA-256 and source SHA beside the workflow artifact'
);

hostingPackageAssert(
    !str_contains($workflow, 'bootstrap-1.0.2-updater.php')
        && !str_contains($workflow, 'UPDATE_102_BOOTSTRAP=')
        && !str_contains($workflow, 'UPDATE_102_BOOTSTRAP_CHECKSUM='),
    'новые релизы не должны публиковать устаревший bootstrap 1.0.2 отдельными assets'
);
hostingPackageAssert(
    str_contains($workflow, 'bootstrap-1.0.9-updater.php')
        && str_contains($workflow, 'UPDATE_109_BOOTSTRAP=')
        && str_contains($workflow, 'UPDATE_109_BOOTSTRAP_CHECKSUM=')
        && str_contains($workflow, '${{ env.UPDATE_109_BOOTSTRAP }}')
        && str_contains($workflow, '${{ env.UPDATE_109_BOOTSTRAP_CHECKSUM }}'),
    'релиз не публикует точечный bootstrap совместимости updater 1.0.9'
);
hostingPackageAssert(
    str_contains($workflow, "--exclude 'tests'")
        && str_contains($workflow, "--exclude 'tools'"),
    'customer release bundle must exclude tests and internal tooling'
);
hostingPackageAssert(
    str_contains($workflow, 'Customer bundle must not contain tests/ or internal tools/'),
    'release ZIP inspection must reject tests or internal tools'
);

hostingPackageAssert(
    substr_count($workflow, 'bin/update_retention.php') >= 3
        && substr_count($workflow, 'core/UpdateArtifactCleaner.php') >= 3,
    '1.0.4 release bundle must lint, require and inspect updater retention runtime'
);

hostingPackageAssert(
    str_contains($workflow, 'gh release create "$TAG"')
        && str_contains($workflow, '--verify-tag')
        && str_contains($workflow, '--notes-file "$NOTES"')
        && str_contains($workflow, 'if: startsWith(github.ref, \'refs/tags/v\')'),
    'публичный GitHub Release должен создаваться только для проверенного тега и из уже собранного пакета'
);
hostingPackageAssert(
    !str_contains($workflow, 'gh release upload'),
    'существующий GitHub Release не должен незаметно перезаписываться'
);

foreach ([
    "--exclude '.env'",
    "--exclude 'vendor'",
    "--exclude 'tests'",
    "--exclude 'tools'",
    "--exclude '*.license-secret'",
    "--exclude '*.update-secret'",
    'Проверить соответствие тега версии приложения',
    'EXPECTED_TAG="v$(php -r',
] as $marker) {
    hostingPackageAssert(
        str_contains($workflow, $marker),
        "release package safety marker is missing: {$marker}"
    );
}

$rcBuilder = file_get_contents($root . '/tools/release/build-rc-package.py');
hostingPackageAssert(is_string($rcBuilder), 'local RC builder is missing');
foreach (['manifest.webmanifest', 'service-worker.js',
    'docs/OPERATIONS.md', 'docs/ADMIN_BACKUP_RESTORE.md', 'docs/updates/1.2-notification-one-time-actions.md',
    'docs/updates/1.2-tasks-notification-e2e-acceptance.md'] as $pwaFile) {
    hostingPackageAssert(
        str_contains($rcBuilder, "'" . $pwaFile . "'"),
        "RC allowlist must include {$pwaFile}"
    );
}
foreach ([
    'manifest.webmanifest',
    'service-worker.js',
    'docs/OPERATIONS.md',
    'docs/updates/1.2-notification-one-time-actions.md',
    'docs/updates/1.2-tasks-notification-e2e-acceptance.md',
    'bin/notifications_worker.php',
    'app/services/notifications/NotificationDeliveryRuntime.php',
    'app/services/notifications/NotificationActionTokenStore.php',
    'modules/tasks/views/notification-confirm.php',
    'modules/tasks/assets/notification-action-preview.js',
    'database/migrations/20261021_notification_action_tokens.sql',
    'database/migrations/20261201_notification_sms_quota.sql',
] as $notificationFile) {
    hostingPackageAssert(
        is_file($root . '/' . $notificationFile)
            && str_contains($workflow, 'test -f "$ROOT/' . $notificationFile . '"')
            && str_contains($workflow, "grep -F '" . $notificationFile . "'"),
        "notification package must contain and inspect {$notificationFile}"
    );
}

foreach ([
    'docs/ADMIN_BACKUP_RESTORE.md',
    'modules/admin/controllers/AdminBackupController.php',
    'modules/admin/services/RoleManagementService.php',
    'modules/admin/views/backups.php',
    'modules/admin/views/notifications.php',
    'modules/admin/assets/style.css',
    'modules/admin/assets/admin-updates.js',
    'assets/js/navigation.js',
    'assets/js/update-web-runner.js',
    'bin/recover-admin-backup.php',
] as $adminFile) {
    hostingPackageAssert(
        is_file($root . '/' . $adminFile)
            && str_contains($workflow, 'test -f "$ROOT/' . $adminFile . '"')
            && str_contains($workflow, "grep -F '" . $adminFile . "'"),
        "Пакет администрирования должен содержать и проверять {$adminFile}"
    );
}

foreach ([
    'core/ScopedApiRead.php',
    'app/middlewares/ApiCredentialRateLimit.php',
    'modules/workspaces/controllers/WorkspaceApiController.php',
    'modules/workspaces/WorkspaceRuntimeProvider.php',
    'modules/tasks/services/TaskApiTokenService.php',
    'docs/api/openapi-v1.json',
    'docs/api/tasks-v1-read.md',
    'docs/OPERATIONS.md',
] as $file) {
    hostingPackageAssert(is_file($root . '/' . $file) && str_contains($workflow, $file),
        'Не проверяется файл публичного API в пакете: ' . $file);
    if (str_starts_with($file, 'docs/')) {
        hostingPackageAssert(str_contains($rcBuilder, "'" . $file . "'"),
            'RC-сборщик не включает документацию API: ' . $file);
    }
}
hostingPackageAssert(str_contains($workflow, 'unzip -p "$BUNDLE" "${BUNDLE_NAME%.zip}/$file" | cmp - "$file"'),
    'Содержимое файлов API должно совпадать с исходниками кандидата');

fwrite(STDOUT, "[OK] hosting package source contract\n");
