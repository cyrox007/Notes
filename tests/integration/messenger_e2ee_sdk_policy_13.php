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
    file_put_contents($fixture . '/pkg/matrix_sdk_crypto_wasm_bg.js', 'не тот файл');
    checkSdk(!MessengerE2eeSdkPolicy::assetMatches('pkg/matrix_sdk_crypto_wasm_bg.js', $fixture), 'Принят несогласованный JS');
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
