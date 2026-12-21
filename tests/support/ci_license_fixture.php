<?php

declare(strict_types=1);

use App\Services\LicenseVerifier;

/**
 * Устанавливает временную лицензию только для CI в текущую тестовую базу.
 *
 * Пара ключей подписи существует только в памяти runner. В рабочую копию CI
 * добавляется временный ОТКРЫТЫЙ ключ, поэтому проверка лицензии остаётся
 * полностью включённой во время браузерных и HTTP-тестов с изменением данных.
 * Закрытый ключ production не читается, не копируется и никуда не передаётся.
 */
function workspaceEnsureCiLicense(bool $prepareMobilePair = false): void
{
    static $done = false;
    if ($done) {
        return;
    }

    if (!extension_loaded('sodium')) {
        throw new RuntimeException('Для временной CI-лицензии требуется расширение sodium');
    }

    $root = dirname(__DIR__, 2);
    $env = workspaceCiLicenseEnvironment($root);
    $pairPath = $prepareMobilePair ? workspaceCiMobileLicensePairPath($env) : null;
    if ($env['DBNAME'] === '') {
        return;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $env['DBHOST'],
        $env['DBPORT'],
        $env['DBNAME']
    );

    try {
        $connectionClass = PDO::class;
        if (is_file($root . '/core/PrefixPDO.php')) {
            require_once $root . '/core/PrefixPDO.php';
            $connectionClass = Core\PrefixPDO::class;
        }
        $pdo = new $connectionClass(
            $dsn,
            $env['DBUSER'],
            $env['DBPASS'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    } catch (Throwable) {
        return;
    }

    $settingsExists = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables"
        . " WHERE table_schema = DATABASE() AND table_name = 'system_settings'"
    )->fetchColumn();
    if ($settingsExists !== 1) {
        return;
    }

    require_once $root . '/app/services/LicenseVerifier.php';

    $keyId = 'ci-e2e-ephemeral';
    $registryPath = $root . '/config/license_trusted_keys.php';
    $lockPath = sys_get_temp_dir() . '/workspace-ci-license-'
        . hash('sha256', $root . '|' . $env['DBNAME']) . '.lock';
    $lock = fopen($lockPath, 'c+');
    if ($lock === false) {
        throw new RuntimeException('Не удалось создать блокировку временной CI-лицензии');
    }

    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Не удалось заблокировать подготовку временной CI-лицензии');
        }

        $keys = require $registryPath;
        if (!is_array($keys)) {
            throw new RuntimeException('Реестр доверенных ключей лицензии должен возвращать массив');
        }

        $existing = $pdo->prepare(
            'SELECT setting_value FROM system_settings WHERE setting_key = :key LIMIT 1'
        );
        $existing->execute([':key' => 'workspace_license_token']);
        $existingToken = trim((string) ($existing->fetchColumn() ?: ''));

        if (
            !$prepareMobilePair
            && isset($keys[$keyId])
            && is_string($keys[$keyId])
            && str_starts_with($existingToken, LicenseVerifier::TOKEN_PREFIX . '.' . $keyId . '.')
        ) {
            $done = true;
            return;
        }

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        try {
            $publicKey = sodium_crypto_sign_publickey($keypair);
            $publicEncoded = LicenseVerifier::base64UrlEncode($publicKey);
            $installationId = workspaceCiLicenseUuid();
            if ($prepareMobilePair) {
                $existing->execute([':key' => 'installation_id']);
                $previousId = (string) $existing->fetchColumn();
                if (preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di', $previousId) === 1) {
                    $installationId = $previousId;
                }
            }

            $payload = [
                'v' => LicenseVerifier::PAYLOAD_VERSION,
                'license_id' => 'lic-ci-e2e-ephemeral',
                'installation_id' => $installationId,
                'issued_at' => time() - 5,
                'expires_at' => null,
                'edition' => 'ci',
                'features' => [
                    'workspace.notes',
                    'workspace.tasks',
                    'workspace.calendar',
                    'workspace.files',
                    'workspace.messenger',
                    'workspace.profile',
                    'workspace.admin',
                ],
            ];
            if (getenv('E2E_ENABLE_WORKSPACE_SEARCH') === '1') {
                array_push($payload['features'], 'workspace.auto', 'workspace.boards', 'workspace.workspaces');
            }
            // Только явный тестовый стенд включает новый модуль.
            if (getenv('E2E_ENABLE_DEFECTS') === '1') {
                $payload['features'][] = 'workspace.defects';
            }
            if (getenv('E2E_ENABLE_WORK_PERMITS') === '1') {
                $payload['features'][] = 'workspace.work-permits';
            }
            $sign = static function (array $claims, #[SensitiveParameter] string $key) use ($keyId): string {
                $json = json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $signedBytes = LicenseVerifier::TOKEN_PREFIX . '.' . $keyId . '.' . LicenseVerifier::base64UrlEncode($json);
                return $signedBytes . '.' . LicenseVerifier::base64UrlEncode(sodium_crypto_sign_detached($signedBytes, $key));
            };
            $token = $sign($payload, $secretKey);
            $verifier = new LicenseVerifier([$keyId => $publicEncoded]);
            if (empty($verifier->verify($token, $installationId)['valid'])) {
                throw new RuntimeException('Временная CI-лицензия не прошла самопроверку');
            }

            $pair = null;
            if ($pairPath !== null) {
                $removed = ['workspace.auto', 'workspace.boards'];
                if (array_diff($removed, $payload['features'])) {
                    throw new RuntimeException('Полная лицензия фикстуры должна включать Доски и Авто');
                }
                $restricted = $payload;
                $restricted['features'] = array_values(array_diff($payload['features'], $removed));
                $restrictedToken = $sign($restricted, $secretKey);
                if (empty($verifier->verify($restrictedToken, $installationId)['valid'])) {
                    throw new RuntimeException('Ограниченная CI-лицензия не прошла самопроверку');
                }
                $pair = ['full' => $token, 'restricted' => $restrictedToken];
            }

            // Изменяется только одноразовая рабочая копия runner. Боевой открытый
            // корневой ключ остаётся на месте, закрытый CI-ключ на диск не записывается.
            $keys[$keyId] = $publicEncoded;
            $registry = "<?php\n\ndeclare(strict_types=1);\n\n"
                . "/** Наложение CI: боевые открытые ключи и один временный тестовый открытый ключ. */\n"
                . 'return ' . var_export($keys, true) . ";\n";
            $temporaryRegistry = $registryPath . '.ci-' . getmypid() . '.tmp';
            if (file_put_contents($temporaryRegistry, $registry, LOCK_EX) === false) {
                throw new RuntimeException('Не удалось записать временное наложение реестра доверенных ключей CI');
            }
            if (!rename($temporaryRegistry, $registryPath)) {
                @unlink($temporaryRegistry);
                throw new RuntimeException('Не удалось активировать временное наложение реестра доверенных ключей CI');
            }

            $upsert = $pdo->prepare(
                "INSERT INTO system_settings"
                . " (setting_key,setting_value,setting_type,category,description,is_editable)"
                . " VALUES (:key,:value,'string','licensing',:description,0)"
                . " ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),"
                . " updated_at = CURRENT_TIMESTAMP"
            );
            $upsert->execute([
                ':key' => 'installation_id',
                ':value' => $installationId,
                ':description' => 'Временный идентификатор установки CI',
            ]);
            $upsert->execute([
                ':key' => 'workspace_license_token',
                ':value' => $token,
                ':description' => 'Временный подписанный токен лицензии CI',
            ]);

            if ($pair !== null) {
                // На диске только два подписанных тестовых токена. Общий ключ
                // создаётся до запуска HTTP и далее не меняется между запросами.
                workspaceWriteCiMobileLicensePair($pairPath, $pair);
            }
            $done = true;
        } finally {
            sodium_memzero($secretKey);
            sodium_memzero($keypair);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** @param array{DBHOST:string,DBPORT:string,DBNAME:string} $env */
function workspaceCiMobileLicensePairPath(array $env): string
{
    $prefix = (string) getenv('DBPREFIX');
    $runnerTemp = getenv('RUNNER_TEMP');
    $temp = is_string($runnerTemp) && $runnerTemp !== '' ? realpath($runnerTemp) : false;
    if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || $temp === false || !is_dir($temp)
        || $env['DBHOST'] !== '127.0.0.1' || $env['DBNAME'] !== 'ajax_browser_lifecycle'
        || $env['DBPORT'] !== '3306' || !in_array($prefix, ['', 'test_'], true)) {
        throw new RuntimeException('Пара тестовых лицензий допускается только на одноразовом runner CI');
    }
    return $temp . '/s08-mobile-license-pair-' . ($prefix ?: 'default') . '.json';
}

function workspaceWriteCiMobileLicensePair(string $path, #[SensitiveParameter] array $pair): void
{
    $temporary = tempnam(dirname($path), 's08-lic-');
    if ($temporary === false) {
        throw new RuntimeException('Не удалось создать файл временных лицензий CI');
    }
    try {
        if (!chmod($temporary, 0600)
            || file_put_contents($temporary, json_encode($pair, JSON_THROW_ON_ERROR), LOCK_EX) === false
            || !rename($temporary, $path)) {
            throw new RuntimeException('Не удалось зафиксировать временные лицензии CI');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

/** @return array{DBHOST:string,DBPORT:string,DBUSER:string,DBPASS:string,DBNAME:string} */
function workspaceCiLicenseEnvironment(string $root): array
{
    $values = [
        'DBHOST' => '127.0.0.1',
        'DBPORT' => '3306',
        'DBUSER' => 'root',
        'DBPASS' => '',
        'DBNAME' => '',
    ];

    $envFile = $root . '/.env';
    if (is_file($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            if (!array_key_exists($name, $values)) {
                continue;
            }
            $values[$name] = trim(trim($value), "\"'");
        }
    }

    foreach (array_keys($values) as $name) {
        $runtime = getenv($name);
        if (is_string($runtime) && $runtime !== '') {
            $values[$name] = $runtime;
        }
    }

    return $values;
}

function workspaceCiLicenseUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);

    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );
}

if (
    PHP_SAPI === 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__
) {
    $prepareMobilePair = in_array('--mobile-pair', $argv ?? [], true);
    $pair = $prepareMobilePair ? workspaceCiMobileLicensePairPath(workspaceCiLicenseEnvironment(dirname(__DIR__, 2))) : null;
    if ($pair !== null && (is_file($pair) || is_link($pair)) && !unlink($pair)) {
        throw new RuntimeException('Не удалось удалить прежнюю временную фикстуру');
    }
    workspaceEnsureCiLicense($prepareMobilePair);
    if ($pair !== null && !is_file($pair)) {
        throw new RuntimeException('Пара CI-лицензий не подготовлена');
    }
    fwrite(STDOUT, "[OK] временная CI-лицензия активирована при наличии тестовой базы\n");
}
