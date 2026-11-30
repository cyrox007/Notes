<?php

declare(strict_types=1);

// Инвентаризация кандидатов, а не доказательство полной совместимости.
// Токены исключают совпадения в комментариях и строковых литералах.
$root = dirname(__DIR__, 2);
$paths = ['index.php', 'install.php', 'core.php'];
foreach (['app', 'core', 'modules', 'bin', 'ws_server'] as $directory) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && !$file->isLink() && $file->getExtension() === 'php') {
            $paths[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        }
    }
}
sort($paths);
$functions = [
    'curl_close', 'curl_share_close', 'imagedestroy', 'finfo_close',
    'mysqli_ping', 'mysqli_kill', 'mysqli_refresh', 'mysqli_execute', 'lcg_value',
    'utf8_encode', 'utf8_decode',
];
$review = ['fgetcsv', 'fputcsv', 'str_getcsv', 'openssl_pkey_derive', 'setaccessible', 'ping'];
$findings = 0;
$forbidden = 0;
foreach ($paths as $path) {
    $source = file_get_contents($root . '/' . $path);
    if ($source === false) {
        fwrite(STDERR, 'Не удалось прочитать ' . $path . PHP_EOL);
        exit(1);
    }
    $tokens = array_values(array_filter(token_get_all($source), static fn ($token) =>
        !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
    ));
    foreach ($tokens as $index => $token) {
        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
            || ($tokens[$index + 1] ?? null) !== '(') {
            continue;
        }
        $name = strtolower(ltrim($token[1], '\\'));
        $previous = $tokens[$index - 1] ?? null;
        $isMethod = is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true);
        $isDeclaration = is_array($previous) && $previous[0] === T_FUNCTION;
        if ($isDeclaration) {
            continue;
        }
        if (!$isMethod && in_array($name, $functions, true)) {
            echo 'Устаревший вызов: ' . $path . ':' . $token[2] . ' ' . $name . PHP_EOL;
            $forbidden++;
        } elseif (in_array($name, $review, true)) {
            echo 'Проверить сигнатуру/получателя: ' . $path . ':' . $token[2] . ' ' . $name . PHP_EOL;
            $findings++;
        }
    }
}
echo 'Проверено файлов: ' . count($paths) . '; кандидатов: ' . $findings
    . '; прямых устаревших вызовов: ' . $forbidden . PHP_EOL;
if ($forbidden > 0) {
    exit(1);
}
