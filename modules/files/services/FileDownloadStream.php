<?php

declare(strict_types=1);

namespace App\Services\Files;

use Core\MobileRequestDiagnostics;
use DomainException;

/** Передача уже разрешённого локального файла без mmap-выдачи одним большим блоком. */
final class FileDownloadStream
{
    public static function supportsRasterPreview(string $mime, int $bytes): bool
    {
        return $bytes >= 1 && $bytes <= 20 * 1024 * 1024
            && in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'], true);
    }

    /** @return resource */
    public static function open(string $path)
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new DomainException('Файл недоступен', 404);
        }

        return $stream;
    }

    /** @param resource $stream */
    public static function send($stream): void
    {
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
                if (class_exists(MobileRequestDiagnostics::class, false) && MobileRequestDiagnostics::active()) {
                    MobileRequestDiagnostics::sessionClosed();
                }
            }
            while (!feof($stream) && !connection_aborted()) {
                $chunk = fread($stream, 64 * 1024);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                // Базовый Controller держит буфер до деструктора. Выдаём из
                // него каждый блок, не закрывая буфер чужого жизненного цикла.
                if (ob_get_level() > 0) {
                    ob_flush();
                }
            }
        } finally {
            fclose($stream);
        }
    }
}
