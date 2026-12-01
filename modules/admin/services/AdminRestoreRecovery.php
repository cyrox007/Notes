<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

require_once dirname(__DIR__, 3) . '/core/Version.php';

/** Внешняя точка возврата оператора. Не зависит от состояния БД. */
final class AdminRestoreRecovery
{
    public function __construct(private readonly string $root) {}

    public function locked(callable $operation): mixed
    {
        $path = $this->root . '/.operator-restore.lock';
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Небезопасный файл блокировки восстановления');
        }
        $old = umask(0077);
        $handle = fopen($path, 'c');
        umask($old);
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть блокировку восстановления');
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Другое восстановление ещё выполняется');
            }
            return $operation();
        } finally {
            fclose($handle);
        }
    }

    /** Сохраняется до первого изменения БД; файл не перезаписывается. */
    public function record(string $transaction, string $safety): void
    {
        $path = $this->path($transaction);
        $hash = $this->manifestHash($safety);
        $bytes = json_encode([
            'schema' => 1, 'transaction' => $transaction, 'safety_id' => $safety,
            'manifest_sha256' => $hash, 'version' => \Core\Version::VERSION_CODE,
            'database_identity' => $this->databaseIdentity(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $old = umask(0077);
        $handle = @fopen($path, 'xb');
        umask($old);
        if ($handle === false) {
            throw new RuntimeException('Не удалось создать журнал аварийного восстановления');
        }
        try {
            if (fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle)
                || (function_exists('fsync') && !fsync($handle))) {
                throw new RuntimeException('Не удалось сохранить журнал аварийного восстановления');
            }
        } finally {
            fclose($handle);
        }
        $this->safetyId($transaction);
    }

    public function safetyId(string $transaction): string
    {
        $path = $this->path($transaction);
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Нет подтверждённого журнала защитного снимка');
        }
        $raw = file_get_contents($path, false, null, 0, 8193);
        if (!is_string($raw) || strlen($raw) > 8192) {
            throw new RuntimeException('Повреждён журнал защитного снимка');
        }
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['schema'] ?? null) !== 1
            || ($data['transaction'] ?? null) !== $transaction
            || ($data['version'] ?? null) !== \Core\Version::VERSION_CODE
            || ($data['database_identity'] ?? null) !== $this->databaseIdentity()
            || !is_string($data['safety_id'] ?? null)
            || !is_string($data['manifest_sha256'] ?? null)
            || !hash_equals($data['manifest_sha256'], $this->manifestHash($data['safety_id']))) {
            throw new RuntimeException('Журнал не соответствует установке или защитному снимку');
        }
        return $data['safety_id'];
    }

    public function forget(string $transaction): void
    {
        $path = $this->path($transaction);
        if (is_file($path) && !is_link($path)) {
            @unlink($path);
        }
    }

    private function path(string $transaction): string
    {
        if (preg_match('/^restore-[a-f0-9]{20}$/D', $transaction) !== 1) {
            throw new RuntimeException('Недопустимый идентификатор восстановления');
        }
        return $this->root . '/.recovery-' . $transaction . '.json';
    }

    private function manifestHash(string $id): string
    {
        if (preg_match('/^safety-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}$/D', $id) !== 1) {
            throw new RuntimeException('Недопустимый идентификатор защитной копии');
        }
        $dir = $this->root . '/' . $id;
        $path = $dir . '/operator.json';
        if (is_link($dir) || is_link($path) || !is_file($path)) {
            throw new RuntimeException('Защитная копия недоступна');
        }
        $hash = hash_file('sha256', $path);
        if (!is_string($hash)) {
            throw new RuntimeException('Не удалось проверить защитную копию');
        }
        return $hash;
    }

    private function databaseIdentity(): string
    {
        return hash('sha256', json_encode([
            getenv('DBHOST') ?: 'localhost', getenv('DBPORT') ?: '3306',
            getenv('DBNAME') ?: '', getenv('DBUSER') ?: '', (string) getenv('DBPREFIX'),
        ], JSON_THROW_ON_ERROR));
    }
}
