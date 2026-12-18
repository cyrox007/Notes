<?php

declare(strict_types=1);

use Core\UpdateRollbackCodeRestorer;

$root = dirname(__DIR__, 2);
require_once $root . '/core/UpdateRollbackCodeRestorer.php';

function fileRollbackAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$message}\n");
        exit(1);
    }
}

function fileRollbackWrite(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Не удалось создать каталог тестового файла');
    }
    if (file_put_contents($path, $content) !== strlen($content)) {
        throw new RuntimeException('Не удалось записать тестовый файл');
    }
}

function fileRollbackRemove(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        @unlink($path);
        return;
    }

    foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
        fileRollbackRemove($path . DIRECTORY_SEPARATOR . $item);
    }
    @rmdir($path);
}

$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'notes-file-rollback-' . bin2hex(random_bytes(6));
$live = $temp . DIRECTORY_SEPARATOR . 'live';
$backup = $temp . DIRECTORY_SEPARATOR . 'backup';
$transactionId = 'rollback-file-001';

try {
    fileRollbackAssert(mkdir($live, 0755, true), 'Не удалось создать live-tree');
    fileRollbackAssert(mkdir($backup . DIRECTORY_SEPARATOR . 'code', 0700, true), 'Не удалось создать backup');

    $sourceFiles = [
        'bin/update_apply.php' => "<?php echo 'old updater';\n",
        'core/Old.php' => "<?php echo 'old core';\n",
        'legacy.php' => "<?php echo 'legacy';\n",
    ];

    $entries = [];
    $bytes = 0;
    foreach ($sourceFiles as $relative => $content) {
        $path = $backup . DIRECTORY_SEPARATOR . 'code' . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        fileRollbackWrite($path, $content);
        @chmod($path, 0644);
        $size = strlen($content);
        $entries[] = [
            'path' => $relative,
            'sha256' => hash('sha256', $content),
            'size' => $size,
            'mode' => 0644,
        ];
        $bytes += $size;
    }

    $codeManifest = [
        'schema' => 1,
        'files' => count($entries),
        'bytes' => $bytes,
        'excluded_roots' => ['.git', 'vendor', 'cache', 'compile', 'uploads', 'notes-private-storage', '.logs'],
        'entries' => $entries,
    ];
    $codeBytes = json_encode(
        $codeManifest,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    ) . PHP_EOL;
    fileRollbackWrite($backup . DIRECTORY_SEPARATOR . 'code-manifest.json', $codeBytes);

    $backupManifest = [
        'schema' => 1,
        'transaction_id' => $transactionId,
        'created_at' => time(),
        'application_root' => realpath($live),
        'code' => [
            'path' => 'code',
            'manifest' => 'code-manifest.json',
            'manifest_sha256' => hash('sha256', $codeBytes),
            'files' => count($entries),
            'bytes' => $bytes,
        ],
        'database' => [],
    ];
    fileRollbackWrite(
        $backup . DIRECTORY_SEPARATOR . 'backup.json',
        json_encode(
            $backupManifest,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ) . PHP_EOL
    );

    fileRollbackWrite($live . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'update_apply.php', "<?php echo 'broken updater';\n");
    fileRollbackWrite($live . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'New.php', "<?php echo 'new core';\n");
    fileRollbackWrite($live . DIRECTORY_SEPARATOR . 'new.php', "<?php echo 'new release';\n");

    fileRollbackWrite($live . DIRECTORY_SEPARATOR . '.env', "SECRET=survives\n");
    fileRollbackWrite($live . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'user.bin', "user-data\n");
    fileRollbackWrite($live . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'vendor-update' . DIRECTORY_SEPARATOR . 'private.key', "must-survive\n");

    mkdir($live . '/modules/defects/services', 0755, true);
    mkdir($live . '/uploads/empty', 0755, true);
    mkdir($live . '/tools/vendor-update/empty', 0755, true);
    $result = null;
    $pauses = 0;
    for ($attempt = 0; $attempt < 30 && $result === null; ++$attempt) {
        try {
            $result = (new UpdateRollbackCodeRestorer($live))->restore(
                $transactionId, $backup, new Core\UpdateStepBudget(1)
            );
        } catch (Core\UpdateStepPending $pause) {
            ++$pauses;
        }
    }
    fileRollbackAssert($result !== null && $pauses >= 3, 'Откат не продолжился после сохранённых шагов');

    fileRollbackAssert(($result['file_level'] ?? false) === true, 'Rollback не подтвердил пофайловый режим');
    fileRollbackAssert(($result['candidate_required'] ?? true) === false, 'Rollback не должен зависеть от candidate');
    fileRollbackAssert(($result['restored_files'] ?? 0) === 3, 'Rollback подтвердил неверное число файлов');

    foreach ($sourceFiles as $relative => $content) {
        $path = $live . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        fileRollbackAssert(is_file($path) && file_get_contents($path) === $content, 'Не восстановлен файл: ' . $relative);
    }

    fileRollbackAssert(!file_exists($live . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'New.php'), 'Не удалён target-only core/New.php');
    fileRollbackAssert(!file_exists($live . DIRECTORY_SEPARATOR . 'new.php'), 'Не удалён target-only new.php');
    fileRollbackAssert(file_get_contents($live . DIRECTORY_SEPARATOR . '.env') === "SECRET=survives\n", '.env изменён rollback');
    fileRollbackAssert(file_get_contents($live . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'user.bin') === "user-data\n", 'Пользовательский файл изменён rollback');
    fileRollbackAssert(file_get_contents($live . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'vendor-update' . DIRECTORY_SEPARATOR . 'private.key') === "must-survive\n", 'Приватный vendor-update файл изменён rollback');

    fileRollbackAssert(!is_dir($live . '/modules/defects'), 'Empty target module survived rollback');
    fileRollbackAssert(is_dir($live . '/uploads/empty'), 'Preserved empty upload directory was removed');
    fileRollbackAssert(is_dir($live . '/tools/vendor-update/empty'), 'Preserved empty private directory was removed');
    $restorerSource = file_get_contents($root . '/core/UpdateRollbackCodeRestorer.php');
    fileRollbackAssert(is_string($restorerSource) && str_contains($restorerSource, 'UpdateFileMutator'), 'Rollback не использует пофайловый mutator');
    fileRollbackAssert(!str_contains($restorerSource, 'failed-release'), 'Rollback всё ещё содержит quarantine целого release-каталога');
    fileRollbackAssert(!str_contains($restorerSource, '@rename($live'), 'Rollback всё ещё переименовывает live entry верхнего уровня');

    if (PHP_OS_FAMILY === 'Windows') {
        $lockLive = $temp . '/locked-live';
        $lockedFile = $lockLive . '/index.php';
        $input = $temp . '/replacement';
        $untouched = $lockLive . '/.index.php.update-old-deadbeefcafe-aabbccdd';
        $replacement = "<?php echo 'restored bytes';\n";
        fileRollbackWrite($lockedFile, 'held bytes');
        fileRollbackWrite($input, $replacement);
        fileRollbackWrite($untouched, 'unrelated file');
        $handle = fopen($lockedFile, 'rb');
        fileRollbackAssert(is_resource($handle), 'Cannot hold the Windows file open');
        try {
            $mutator = new Core\UpdateFileMutator($lockLive, []);
            $mutator->replaceVerified($input, 'index.php', strlen($replacement), hash_file('sha256', $input), 0644, $transactionId);
            $files = $mutator->releaseFiles();
            fileRollbackAssert(array_keys($files) === [basename($untouched), 'index.php'], 'Windows pending delete polluted live verification');
            fileRollbackAssert($files['index.php']['sha256'] === hash('sha256', $replacement), 'Restored file hash mismatch');
            fileRollbackAssert(file_get_contents($untouched) === 'unrelated file', 'Unrelated update-old-like file was changed');
            fileRollbackAssert(stream_get_contents($handle) === 'held bytes', 'Open reader lost its original bytes');

            $deleted = $lockLive . '/obsolete.php';
            fileRollbackWrite($deleted, 'still readable after removal');
            $deletedHandle = fopen($deleted, 'rb');
            fileRollbackAssert(is_resource($deletedHandle), 'Cannot hold the Windows deletion target open');
            try {
                $mutator->delete('obsolete.php', $transactionId);
                fileRollbackAssert($mutator->releaseFiles() === $files, 'Pending deletion polluted live verification');
                fileRollbackAssert(stream_get_contents($deletedHandle) === 'still readable after removal', 'Open deleted file was truncated');
            } finally {
                fclose($deletedHandle);
            }
        } finally {
            fclose($handle);
        }
    }

    echo "[OK] Пофайловый rollback: восстановление, удаление target-only файлов и сохранение mutable-путей\n";
} finally {
    fileRollbackRemove($temp);
}
