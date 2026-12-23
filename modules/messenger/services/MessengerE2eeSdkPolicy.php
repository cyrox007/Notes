<?php

declare(strict_types=1);

namespace App\Services;

use Core\Request;

/** Барьер совместимости поставки SDK и уже открытых страниц, не аттестация клиента. */
final class MessengerE2eeSdkPolicy
{
    public const VERSION = '19.3.1';
    public const RELOAD_MESSAGE = 'Защищённый режим требует актуального SDK. Обновите страницу приложения.';

    /** @return array<string,mixed>|null */
    private static function pinned(): ?array
    {
        $path = dirname(__DIR__) . '/crypto/sdk-pins.json';
        $raw = is_readable($path) ? file_get_contents($path) : false;
        $pins = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($pins) && ($pins['version'] ?? null) === self::VERSION ? $pins : null;
    }

    public static function bundleReady(?string $folder = null): bool
    {
        $folder ??= dirname(__DIR__) . '/crypto/sdk';
        clearstatcache(true);
        $pins = self::pinned();
        $path = $folder . '/MANIFEST.json';
        $raw = is_readable($path) ? file_get_contents($path) : false;
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        if ($pins === null || !is_array($manifest)
            || ($manifest['package'] ?? null) !== ($pins['package'] ?? null)
            || ($manifest['version'] ?? null) !== self::VERSION
            || ($manifest['integrity'] ?? null) !== ($pins['integrity'] ?? null)
            || ($manifest['registry'] ?? null) !== ($pins['registry'] ?? null)
            || ($manifest['sha256'] ?? null) !== ($pins['sha256'] ?? null)) {
            return false;
        }
        foreach ($pins['sha256'] as $name => $hash) {
            $path = $folder . '/' . $name;
            // Содержимое может измениться при прежнем размере и mtime.
            // Проверяем потоково, без межзапросного кеша и накопления в памяти.
            if (!is_file($path) || !is_readable($path)
                || hash_file('sha256', $path) !== $hash) {
                return false;
            }
        }
        return true;
    }

    public static function acceptsClient(Request $request): bool
    {
        return $request->server('HTTP_X_NOTES_E2EE_SDK', '') === self::VERSION
            && self::bundleReady();
    }

    public static function assetMatches(string $name, ?string $folder = null): bool
    {
        $folder ??= dirname(__DIR__) . '/crypto/sdk';
        $hash = self::pinned()['sha256'][$name] ?? null;
        // Готовность подтверждает все файлы, повторное хеширование не нужно.
        return is_string($hash) && self::bundleReady($folder);
    }
}
