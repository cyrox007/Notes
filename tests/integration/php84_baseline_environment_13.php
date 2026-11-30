<?php

declare(strict_types=1);

// Проверка реального окружения нового профиля, без изменения установки.
$errors = [];

if (PHP_VERSION_ID < 80400) {
    $errors[] = 'Для испытаний линии 1.3 требуется PHP 8.4 или новее.';
}

foreach (['mysqli', 'pdo_mysql', 'mbstring', 'ctype', 'fileinfo', 'sodium', 'openssl', 'zlib', 'gd'] as $extension) {
    if (!extension_loaded($extension)) {
        $errors[] = 'Не загружено обязательное расширение: ' . $extension;
    }
}

foreach (['getenv', 'putenv', 'flock', 'rename', 'session_start', 'proc_open'] as $function) {
    if (!function_exists($function)) {
        $errors[] = 'Недоступна функция испытательной среды: ' . $function;
    }
}

if (!defined('PASSWORD_ARGON2ID')) {
    $errors[] = 'Недоступен алгоритм Argon2id.';
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}

echo 'Окружение испытаний 1.3: PHP ' . PHP_VERSION . ', ' . PHP_OS_FAMILY . PHP_EOL;
