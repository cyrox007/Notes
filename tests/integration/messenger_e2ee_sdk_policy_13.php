<?php

declare(strict_types=1);

use App\Services\MessengerE2eeSdkPolicy;
use App\Controllers\MessengerE2eeRelayController;
use App\Controllers\MessengerE2eeMediaController;
use Core\Request;

$root = dirname(__DIR__, 2);
require_once $root . '/core/Request.php';
require_once $root . '/core/Controller.php';
require_once $root . '/modules/messenger/services/MessengerE2eeSdkPolicy.php';
require_once $root . '/modules/messenger/controllers/MessengerE2eeRelayController.php';
require_once $root . '/modules/messenger/controllers/MessengerE2eeMediaController.php';

function checkSdk(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

session_start();
$_SESSION['user_id'] = 1;
checkSdk(MessengerE2eeSdkPolicy::bundleReady(), 'Нет проверенной установленной поставки');
unset($_SERVER['HTTP_X_NOTES_E2EE_SDK']);
$stale = new Request();
checkSdk(!MessengerE2eeSdkPolicy::acceptsClient($stale), 'Устаревший клиент не должен быть принят');
$_SERVER['HTTP_X_NOTES_E2EE_SDK'] = '18.9.0';
checkSdk(!MessengerE2eeSdkPolicy::acceptsClient(new Request()), 'Старая версия должна быть отклонена');
$_SERVER['HTTP_X_NOTES_E2EE_SDK'] = MessengerE2eeSdkPolicy::VERSION;
checkSdk(MessengerE2eeSdkPolicy::acceptsClient(new Request()), 'Потерян доступ исправленной версии');

// Точные обработчики HTTP без обращения к БД: старый клиент отклоняется до сервисной операции.
foreach ([[MessengerE2eeRelayController::class, 'participants', [$stale]],
          [MessengerE2eeMediaController::class, 'upload', [$stale]],
          [MessengerE2eeMediaController::class, 'download', [$stale, 'fixture']]] as [$class, $method, $args]) {
    ob_start();
    ob_start(); // имитация буфера штатного базового контроллера
    $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $controller->$method(...$args);
    unset($controller);
    $answer = json_decode((string) ob_get_clean(), true);
    checkSdk(http_response_code() === 426 && ($answer['message'] ?? null) === MessengerE2eeSdkPolicy::RELOAD_MESSAGE,
        'Старый HTTP-клиент не получил барьер обновления');
}

$fixture = sys_get_temp_dir() . '/notes-sdk-policy-' . bin2hex(random_bytes(8));
mkdir($fixture . '/pkg', 0700, true);
$files = ['index.mjs', 'pkg/matrix_sdk_crypto_wasm_bg.js', 'pkg/matrix_sdk_crypto_wasm_bg.wasm', 'LICENSE', 'MANIFEST.json'];
try {
    foreach ($files as $file) {
        checkSdk(copy($root . '/modules/messenger/crypto/sdk/' . $file, $fixture . '/' . $file), 'Не создана тестовая копия');
    }
    checkSdk(MessengerE2eeSdkPolicy::bundleReady($fixture), 'Не принята проверенная копия');
    foreach (array_slice($files, 0, 4) as $file) {
        checkSdk(MessengerE2eeSdkPolicy::assetMatches($file, $fixture), 'Неверно отклонён исходный файл');
    }
    // Профиль без межзапросного кеша: полное чтение четырёх файлов,
    // один потоковый хеш на файл. Не нагрузочная проверка.
    $bytes = 0;
    foreach (array_slice($files, 0, 4) as $file) $bytes += filesize($fixture . '/' . $file);
    $times = [];
    $memoryBefore = memory_get_usage();
    for ($i = 0; $i < 5; $i++) {
        $started = hrtime(true);
        checkSdk(MessengerE2eeSdkPolicy::bundleReady($fixture), 'Корректный комплект перестал приниматься');
        $times[] = (hrtime(true)-$started)/1000000;
    }
    $memoryGrowth = memory_get_usage() - $memoryBefore;
    sort($times);
    printf("SDK profile: 5 checks, %d bytes/check, median %.2f ms, min %.2f ms, max %.2f ms, memory delta %d bytes\\n",
        $bytes, $times[2], $times[0], $times[4], $memoryGrowth);
    // Сравнение с точным контрольным кодом до исправления (отдельный PHP-процесс).
    $historical = getenv('E2EE_OLD_POLICY');
    if (is_string($historical) && is_file($historical)) {
        $code = 'require ' . var_export($historical, true) . '; $times=[]; for($i=0;$i<5;$i++){'
            . '$start=hrtime(true); if(!\\App\\Services\\MessengerE2eeSdkPolicy::bundleReady(' . var_export($fixture,true)
            . '))exit(1); $times[]=(hrtime(true)-$start)/1000000;} sort($times); printf("Исторический профиль 430a: median %.3f ms, min %.3f ms, max %.3f ms\\n",$times[2],$times[0],$times[4]);';
        passthru(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $status);
        checkSdk($status === 0, 'Контрольная политика не запущена');
    }
    foreach (array_slice($files, 0, 4) as $file) {
        $path = $fixture . '/' . $file;
        $backup = $root . '/modules/messenger/crypto/sdk/' . $file;
        unlink($path);
        checkSdk(!MessengerE2eeSdkPolicy::bundleReady($fixture), 'Принят неполный комплект: ' . $file);
        checkSdk(copy($backup, $path), 'Не восстановлен файл');
        $mtime = filemtime($path);
        $size = filesize($path);
        $handle = fopen($path, 'r+b');
        $byte = fread($handle, 1);
        rewind($handle);
        fwrite($handle, chr(ord($byte) ^ 1));
        fclose($handle);
        touch($path, $mtime);
        clearstatcache(true, $path);
        checkSdk(filesize($path) === $size && filemtime($path) === $mtime, 'Неверная фикстура подмены');
        if ($file === 'pkg/matrix_sdk_crypto_wasm_bg.wasm' && is_string($historical) && is_file($historical)) {
            $code = 'require ' . var_export($historical,true) . '; exit(\\App\\Services\\MessengerE2eeSdkPolicy::bundleReady('
                . var_export($fixture,true) . ') ? 0 : 1);';
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $out, $status);
            checkSdk($status === 0, 'Не воспроизведена ложная готовность в контрольном SHA');
            echo "Контрольный 430a: повреждённый WASM прежнего размера и mtime признан готовым; новый код отклоняет.\n";
        }
        checkSdk(!MessengerE2eeSdkPolicy::bundleReady($fixture), 'Принята подмена с прежними stat: ' . $file);
        checkSdk(!MessengerE2eeSdkPolicy::assetMatches('index.mjs', $fixture), 'Выдан файл из повреждённого комплекта');
        // Независимый процесс проверяет тот же комплект, не наследуя успешный результат.
        $code = 'require ' . var_export($root . '/modules/messenger/services/MessengerE2eeSdkPolicy.php', true)
            . '; exit(\\App\\Services\\MessengerE2eeSdkPolicy::bundleReady(' . var_export($fixture, true) . ') ? 1 : 0);';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $out, $status);
        checkSdk($status === 0, 'Другой PHP-процесс принял повреждённый комплект');
        checkSdk(copy($backup, $path), 'Не восстановлен файл');
        checkSdk(MessengerE2eeSdkPolicy::bundleReady($fixture), 'Не восстановлена готовность');
    }
    $oldFixture = getenv('RUNNER_TEMP') . '/notes-e2ee-upgrade/18.9.0/package/pkg/matrix_sdk_crypto_wasm_bg.js';
    if (is_file($oldFixture)) {
        copy($oldFixture, $fixture . '/pkg/matrix_sdk_crypto_wasm_bg.js');
        checkSdk(!MessengerE2eeSdkPolicy::bundleReady($fixture), 'Принят смешанный комплект');
        copy($root . '/modules/messenger/crypto/sdk/pkg/matrix_sdk_crypto_wasm_bg.js', $fixture . '/pkg/matrix_sdk_crypto_wasm_bg.js');
    }
    $manifest = json_decode((string) file_get_contents($fixture . '/MANIFEST.json'), true);
    $manifest['version'] = '18.9.0';
    file_put_contents($fixture . '/MANIFEST.json', json_encode($manifest));
    checkSdk(!MessengerE2eeSdkPolicy::bundleReady($fixture), 'Принят старый MANIFEST');
} finally {
    foreach ($files as $file) {
        if (is_file($fixture . '/' . $file)) unlink($fixture . '/' . $file);
    }
    rmdir($fixture . '/pkg');
    rmdir($fixture);
}
session_destroy();
echo "[OK] Версия исправленного SDK, старый HTTP-клиент, несовместимый JS и MANIFEST\n";
