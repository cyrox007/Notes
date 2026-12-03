<?php

declare(strict_types=1);

namespace Core;

use RuntimeException;

final class SecurityHeaders
{
    private static ?string $nonce = null;
    private static bool $applied = false;

    public static function nonce(): string
    {
        if (self::$nonce === null) {
            // 144 random bits; standard base64 is valid for CSP nonce-source and
            // 18 bytes avoids padding characters.
            self::$nonce = base64_encode(random_bytes(18));
        }

        return self::$nonce;
    }

    public static function policy(): string
    {
        $nonce = self::nonce();
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $isMessengerPage = is_string($path)
            && preg_match('~(?:^|/)messenger/?$~D', $path) === 1;
        // Движок E2EE использует WebAssembly только на странице Messenger.
        // Не разрешаем произвольный eval JavaScript и не расширяем CSP
        // остальных страниц, страниц ошибок или чужих путей.
        $wasm = $isMessengerPage ? " 'wasm-unsafe-eval'" : '';

        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'self'",
            "form-action 'self'",
            "connect-src 'self' ws: wss:",
            "script-src 'self' 'nonce-{$nonce}'{$wasm}",
            "script-src-attr 'none'",
            "style-src 'self' 'nonce-{$nonce}'",
            "style-src-attr 'none'",
            "font-src 'self' data:",
            "img-src 'self' data: blob:",
            "media-src 'self' blob:",
            "worker-src 'self' blob:",
        ]);
    }

    public static function apply(): void
    {
        if (self::$applied) {
            return;
        }

        if (headers_sent($file, $line)) {
            throw new RuntimeException("Cannot apply security headers after output at {$file}:{$line}");
        }

        header('Content-Security-Policy: ' . self::policy());
        header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');
        header('Referrer-Policy: no-referrer');
        // Динамическая страница/API не должны переживать отзыв доступа в HTTP-кэше.
        header('Cache-Control: private, no-store, max-age=0');
        self::$applied = true;
    }
}
