<?php

declare(strict_types=1);

namespace App\Services;

use Core\Environment;
use Core\PrivateStorageResolver;
use DomainException;
use RuntimeException;
use Throwable;

/** Bounded, installation-local queue for bounded HTTP work. */
final class HeavyJobQueue
{
    private const LIMIT = 64;
    private const LIFETIME = 900;

    public function __construct(private readonly string $directory)
    {
        if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))) {
            throw new RuntimeException('Каталог фоновых отчётов недоступен');
        }
    }

    public static function forInstallation(): self
    {
        $resolver = new PrivateStorageResolver();
        $configured = trim((string) Environment::get('PRIVATE_STORAGE_PATH'));
        $root = $configured !== '' ? $configured : $resolver->candidate();
        return new self($resolver->explicitCandidate(rtrim($root, '/\\') . '/defect-report-jobs'));
    }

    public function enqueue(int $actor, array $filters, int $after, int $limit): string
    {
        if ($actor < 1 || $after < 0 || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Некорректные параметры фонового отчёта');
        }
        foreach ($filters as $value) {
            if (!is_scalar($value) || strlen((string) $value) > 100) {
                throw new \InvalidArgumentException('Некорректный фильтр фонового отчёта');
            }
        }
        return $this->enqueueJob($actor, 'report', compact('filters', 'after', 'limit'));
    }

    public function enqueueImport(int $actor, string $kind, string $contents, ?string $hash): string
    {
        if ($actor < 1 || !in_array($kind, ['import-preview', 'import-apply'], true)
            || strlen($contents) < 1 || strlen($contents) > 524288
            || ($kind === 'import-apply' && (!is_string($hash) || !hash_equals(hash('sha256', $contents), $hash)))) {
            throw new \InvalidArgumentException('Некорректный файл импорта или изменившийся хэш');
        }
        return $this->enqueueJob($actor, $kind, ['contents' => base64_encode($contents), 'hash' => $hash]);
    }

    public function enqueueOperation(int $actor, string $kind, array $payload): string
    {
        if ($actor < 1 || !in_array($kind, ['permit-pdf', 'files-acl'], true)) {
            throw new \InvalidArgumentException('Некорректное фоновое задание');
        }
        return $this->enqueueJob($actor, $kind, $payload);
    }

    private function enqueueJob(int $actor, string $kind, array $payload): string
    {
        $key = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $lock = $this->lock('queue');
        if ($lock === null) {
            throw new DomainException('Очередь отчётов занята', 429);
        }
        try {
            $paths = $this->paths();
            $active = 0;
            foreach ($paths as $path) {
                $job = $this->read($path);
                if ($job['expires'] <= time()) {
                    unlink($path);
                    continue;
                }
                ++$active;
                if ($job['actor'] === $actor && $kind === 'permit-pdf' && ($job['kind'] ?? '') === $kind
                    && $job['state'] === 'ready' && ($job['key'] ?? '') === $key) {
                    return $job['id'];
                }
                if ($job['actor'] === $actor && $job['state'] === 'queued') {
                    if (($job['kind'] ?? 'report') === $kind && $this->payload($job) === $payload) {
                        return $job['id'];
                    }
                    throw new DomainException('Для пользователя уже поставлен отчёт', 429);
                }
            }
            if ($active >= self::LIMIT) {
                throw new DomainException('Очередь отчётов заполнена', 429);
            }
            $id = bin2hex(random_bytes(16));
            $this->write($this->path($id), [
                'id' => $id, 'actor' => $actor, 'state' => 'queued', 'expires' => time() + self::LIFETIME,
                'kind' => $kind, 'payload' => $payload, 'key' => $key,
            ]);
            return $id;
        } finally {
            fclose($lock);
        }
    }

    public function status(int $actor, string $id, string $group = 'report'): array
    {
        $path = $this->path($id);
        $job = is_file($path) ? $this->read($path) : null;
        if ($job === null || $job['actor'] !== $actor || $job['expires'] <= time()
            || ($group === 'import' ? !str_starts_with($job['kind'] ?? 'report', 'import-') : ($job['kind'] ?? 'report') !== $group)) {
            throw new DomainException('Отчёт не найден', 404);
        }
        return ['state' => $job['state'], ($group === 'report' ? 'report' : 'result') => $job['report'] ?? null];
    }

    /** @param callable(int,string,array):array $process */
    public function runOne(callable $process): bool
    {
        $lock = $this->lock('worker');
        if ($lock === null) {
            return false;
        }
        try {
            $paths = $this->paths();
            usort($paths, static fn (string $a, string $b): int => (filemtime($a) ?: 0) <=> (filemtime($b) ?: 0));
            foreach ($paths as $path) {
                if (!is_file($path)) {
                    continue;
                }
                $job = $this->read($path);
                if ($job['state'] !== 'queued' || $job['expires'] <= time()) {
                    continue;
                }
                try {
                    $job['report'] = $process($job['actor'], $job['kind'] ?? 'report', $this->payload($job));
                    $job['state'] = 'ready';
                } catch (Throwable $error) {
                    $job['state'] = 'failed';
                    error_log('Defect report job failed: ' . $error::class);
                }
                unset($job['payload'], $job['filters'], $job['after'], $job['limit']);
                $job['expires'] = time() + self::LIFETIME;
                $this->write($path, $job);
                return true;
            }
            return false;
        } finally {
            fclose($lock);
        }
    }

    private function payload(array $job): array
    {
        // Accept reports queued by the previous release.
        return $job['payload'] ?? ['filters' => $job['filters'], 'after' => $job['after'], 'limit' => $job['limit']];
    }

    private function path(string $id): string
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
            throw new DomainException('Отчёт не найден', 404);
        }
        return $this->directory . '/' . $id . '.json';
    }

    private function paths(): array
    {
        return glob($this->directory . '/' . str_repeat('[a-f0-9]', 32) . '.json') ?: [];
    }

    /** @return resource|null */
    private function lock(string $name)
    {
        $handle = fopen($this->directory . '/' . $name . '.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException('Блокировка очереди недоступна');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    private function read(string $path): array
    {
        if (is_link($path)) {
            throw new RuntimeException('Недопустимый файл отчёта');
        }
        $data = file_get_contents($path, false, null, 0, 4194305);
        if (!is_string($data) || strlen($data) > 4194304) {
            throw new RuntimeException('Не удалось прочитать отчёт');
        }
        return json_decode($data, true, 32, JSON_THROW_ON_ERROR);
    }

    private function write(string $path, array $job): void
    {
        $bytes = json_encode($job, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($bytes) > 4194304) {
            unset($job['report']);
            $job['state'] = 'failed';
            $bytes = json_encode($job, JSON_THROW_ON_ERROR);
        }
        $temp = tempnam($this->directory, '.report-');
        if ($temp === false) {
            throw new RuntimeException('Не удалось создать файл отчёта');
        }
        try {
            if (file_put_contents($temp, $bytes) !== strlen($bytes) || !rename($temp, $path)) {
                throw new RuntimeException('Не удалось сохранить отчёт');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
