<?php

declare(strict_types=1);

namespace Core;

use RuntimeException;

require_once __DIR__ . '/UpdateCommandRunner.php';

/**
 * Исполнитель внутренних команд обновлятора в отдельном процессе.
 *
 * Оркестрация и переходы транзакции остаются в UpdateApplyCommand. Этот класс
 * отвечает только за proc_open, ограниченный сбор вывода и timeout процесса.
 */
final class UpdateProcessRunner implements UpdateCommandRunner
{
    private const int MAX_CAPTURE_BYTES = 1048576;
    private const int READ_CHUNK_BYTES = 65536;
    // Бюджет произведённого вывода Windows. Сам приёмник физически
    // сохраняет не более MAX_CAPTURE_BYTES на канал.
    private const int TEMP_OUTPUT_LIMIT_BYTES = 8388608;
    private const int TEMP_TOTAL_LIMIT_BYTES = 16777216;
    private const int TEMP_DISK_RESERVE_BYTES = 134217728;
    private const int TEMP_SAMPLE_INTERVAL_MICROSECONDS = 10000;
    private const int TEMP_LIMIT_EXIT_CODE = 125;
    private const int STALE_OUTPUT_SECONDS = 86400;

    public static function available(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }

        $disabled = array_filter(
            array_map('trim', explode(',', (string) ini_get('disable_functions')))
        );

        return !in_array('proc_open', $disabled, true)
            && function_exists('proc_get_status')
            && function_exists('proc_close');
    }

    /**
     * @param list<string> $command
     * @return array{code:int,stdout:string,stderr:string}
     */
    public function run(array $command, string $cwd, int $timeoutSeconds): array
    {
        if (!self::available()) {
            throw new RuntimeException('Запуск дочерних процессов недоступен в текущем PHP');
        }
        if ($command === []) {
            throw new RuntimeException('Команда обновлятора не может быть пустой');
        }
        if ($timeoutSeconds < 1) {
            throw new RuntimeException('Timeout команды обновлятора должен быть положительным');
        }

        // На Windows каналы proc_open нередко остаются блокирующими даже
        // после stream_set_blocking(false). Чтение по очереди может навсегда
        // заблокировать stdout и stderr друг другом.
        if (PHP_OS_FAMILY === 'Windows') {
            return $this->runWithTemporaryFiles($command, $cwd, $timeoutSeconds);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, $cwd, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Не удалось запустить внутреннюю команду обновлятора');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;
        $exit = -1;

        while (true) {
            // Читаем небольшими порциями, а не весь накопленный буфер канала.
            // Даже если дочерняя команда печатает гигабайты, память PHP
            // ограничена размером порции и сохранёнными первыми 1 МиБ.
            self::readChunk($pipes[1], $stdout);
            self::readChunk($pipes[2], $stderr);

            $status = proc_get_status($process);
            if (!($status['running'] ?? false)) {
                $exit = (int) ($status['exitcode'] ?? -1);
                break;
            }

            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process);
                usleep(200_000);

                $status = proc_get_status($process);
                if ($status['running'] ?? false) {
                    proc_terminate($process, 9);
                }

                $exit = 124;
                break;
            }

            usleep(50_000);
        }

        // После завершения ребёнка в каналах ещё могут оставаться данные.
        // Дочитываем их до пустого чтения даже после достижения лимита.
        self::drain($pipes[1], $stdout);
        self::drain($pipes[2], $stderr);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $closeCode = proc_close($process);
        if (!$timedOut && $exit < 0 && is_int($closeCode)) {
            $exit = $closeCode;
        }

        return ['code' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Windows: PowerShell/.NET читает оба канала параллельно, а файлы
     * принадлежат только ограниченному приёмнику, не дочерней команде.
     * Максимум записываемых данных — 1 МиБ на поток и 64 байта статуса.
     * Отсутствие безопасного приёмника не разрешает старую прямую запись.
     *
     * @param list<string> $command
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runWithTemporaryFiles(
        array $command,
        string $cwd,
        int $timeoutSeconds,
        ?string $bridgeExecutable = null
    ): array {
        $temporaryDirectory = self::temporaryOutputDirectory();
        $bridgeExecutable ??= self::windowsBridgeExecutable();
        $lockPath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'notes-up-bounded.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new RuntimeException('Небезопасный файл блокировки вывода обновлятора');
        }
        $lock = @fopen($lockPath, 'c+b');
        if (!is_resource($lock)) {
            throw new RuntimeException('Не удалось открыть блокировку вывода обновлятора');
        }
        $paths = [];
        $process = null;
        $control = null;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Другой процесс уже собирает вывод обновлятора');
            }
            // После аварии удаляем только свои новые файлы под блокировкой.
            // Если осиротевший приёмник ещё держит файл на Windows, отказываем.
            self::removeBoundedTemporaryOutput($temporaryDirectory);
            self::removeStaleTemporaryOutput($temporaryDirectory);
            self::assertTemporaryDiskReserve($temporaryDirectory);
            foreach (['out', 'err', 'status'] as $kind) {
                $paths[$kind] = self::createTemporaryOutputFile(
                    $temporaryDirectory, 'notes-up-bounded-' . $kind . '-'
                );
            }
            $bridge = self::windowsBridgeCommand($bridgeExecutable, $command, $cwd, $timeoutSeconds, $paths);
            $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = @proc_open($bridge, [
                0 => ['pipe', 'r'],
                1 => ['file', $nullDevice, 'w'],
                2 => ['file', $nullDevice, 'w'],
            ], $pipes, $cwd, null, ['bypass_shell' => true]);
            if (!is_resource($process)) {
                throw new RuntimeException('Не удалось запустить ограниченный приёмник вывода обновлятора');
            }
            $control = $pipes[0] ?? null;
            if (!is_resource($control)) {
                throw new RuntimeException('Не удалось открыть управляющий канал приёмника вывода');
            }

            // Тайм-аут самой команды контролирует приёмник. Родитель также
            // ограничивает время запуска и завершения приёмника.
            $deadline = microtime(true) + $timeoutSeconds + 10;
            $limitReason = null;
            $timedOut = false;
            while (true) {
                $limitReason = self::temporaryOutputLimitReason($paths['out'], $paths['err'], $temporaryDirectory);
                $status = proc_get_status($process);
                if ($limitReason !== null || microtime(true) >= $deadline) {
                    $timedOut = $limitReason === null;
                    if ($status['running'] ?? false) {
                        self::stopBridge($process, $control);
                    }
                    break;
                }
                if (!($status['running'] ?? false)) {
                    break;
                }
                usleep(self::TEMP_SAMPLE_INTERVAL_MICROSECONDS);
            }

            $exit = (int) ($status['exitcode'] ?? -1);
            if (is_resource($control)) {
                fclose($control);
                $control = null;
            }
            $closeCode = proc_close($process);
            $process = null;
            $limitReason ??= self::temporaryOutputLimitReason($paths['out'], $paths['err'], $temporaryDirectory);
            if ($limitReason !== null) {
                return ['code' => self::TEMP_LIMIT_EXIT_CODE, 'stdout' => '', 'stderr' => $limitReason];
            }
            if ($timedOut) {
                return ['code' => 124, 'stdout' => '', 'stderr' => 'Истёк тайм-аут приёмника вывода обновлятора'];
            }
            $marker = @file_get_contents($paths['status'], false, null, 0, 65);
            if (($exit < 0 ? $closeCode : $exit) !== 0 || !is_string($marker)) {
                throw new RuntimeException('Ограниченный приёмник вывода обновлятора завершился ошибкой');
            }
            if ($marker === 'limit') {
                return ['code' => self::TEMP_LIMIT_EXIT_CODE, 'stdout' => '',
                    'stderr' => 'Превышен безопасный бюджет временного вывода обновлятора'];
            }
            if ($marker === 'timeout') {
                return ['code' => 124, 'stdout' => '', 'stderr' => 'Истёк тайм-аут команды обновлятора'];
            }
            if (preg_match('/^exit:(-?[0-9]{1,10})$/D', $marker, $match) !== 1) {
                throw new RuntimeException('Ограниченный приёмник вывода обновлятора не подтвердил завершение');
            }

            return [
                'code' => (int) $match[1],
                'stdout' => self::readTemporaryOutput($paths['out']),
                'stderr' => self::readTemporaryOutput($paths['err']),
            ];
        } finally {
            if (is_resource($process)) {
                self::stopBridge($process, $control);
                proc_close($process);
            }
            if (is_resource($control)) {
                fclose($control);
            }
            foreach ($paths as $path) {
                @unlink($path);
            }
            fclose($lock);
        }
    }

    /** Закрытие управляющего pipe отменяет команду и при падении PHP-родителя. */
    private static function stopBridge($process, &$control): void
    {
        if (is_resource($control)) {
            fclose($control);
            $control = null;
        }
        $deadline = microtime(true) + 2;
        do {
            if (!(proc_get_status($process)['running'] ?? false)) {
                return;
            }
            usleep(self::TEMP_SAMPLE_INTERVAL_MICROSECONDS);
        } while (microtime(true) < $deadline);

        self::terminateProcess($process, true);
    }

    private static function windowsBridgeExecutable(): string
    {
        $systemRoot = getenv('SystemRoot') ?: getenv('WINDIR');
        $path = is_string($systemRoot) && $systemRoot !== ''
            ? rtrim($systemRoot, '/\\') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe' : '';
        if ($path === '' || !is_file($path)) {
            throw new RuntimeException('Для безопасного вывода обновлятора требуется Windows PowerShell 5.1');
        }
        return $path;
    }

    /** Экранирование аргументов Windows CRT без командной оболочки. */
    private static function quoteWindowsArgument(string $argument): string
    {
        if (str_contains($argument, "\0")) {
            throw new RuntimeException('Недопустимый аргумент команды обновлятора');
        }
        $quoted = '"';
        $slashes = 0;
        for ($i = 0, $length = strlen($argument); $i < $length; ++$i) {
            $char = $argument[$i];
            if ($char === '\\') {
                ++$slashes;
                continue;
            }
            $quoted .= str_repeat('\\', $char === '"' ? 2 * $slashes + 1 : $slashes) . $char;
            $slashes = 0;
        }
        return $quoted . str_repeat('\\', 2 * $slashes) . '"';
    }

    /** @param list<string> $command @param array<string,string> $paths @return list<string> */
    private static function windowsBridgeCommand(
        string $executable, array $command, string $cwd, int $timeoutSeconds, array $paths
    ): array {
        $payload = base64_encode(json_encode([
            'program' => $command[0],
            'arguments' => implode(' ', array_map(self::quoteWindowsArgument(...), array_slice($command, 1))),
            'cwd' => $cwd,
            'timeout' => $timeoutSeconds,
            'capture' => self::MAX_CAPTURE_BYTES,
            'limit' => self::TEMP_OUTPUT_LIMIT_BYTES,
            'total' => self::TEMP_TOTAL_LIMIT_BYTES,
            'chunk' => self::READ_CHUNK_BYTES,
            'paths' => $paths,
        ], JSON_THROW_ON_ERROR));

        // Скрипт встроен в подписываемый PHP-файл: без компилятора,
        // внешних библиотек, временного скрипта и интерполяции аргументов.
        $script = str_replace('__PAYLOAD__', $payload, <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$p = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('__PAYLOAD__')) | ConvertFrom-Json
$files = @($null,$null,$null)
$child = $null
$started = $false
$marker = 'bridge_error'
try {
    $paths = @($p.paths.out,$p.paths.err,$p.paths.status)
    for ($i = 0; $i -lt 3; $i++) {
        $files[$i] = [IO.File]::Open($paths[$i],[IO.FileMode]::Open,[IO.FileAccess]::Write,[IO.FileShare]::Read)
        $files[$i].SetLength(0)
    }
    $control = [Console]::OpenStandardInput()
    $controlBuffer = [byte[]]::new(1)
    $cancel = $control.ReadAsync($controlBuffer,0,1)
    if ($cancel.IsCompleted) { throw 'cancelled' }
    $start = [Diagnostics.ProcessStartInfo]::new()
    $start.FileName = $p.program
    $start.Arguments = $p.arguments
    $start.WorkingDirectory = $p.cwd
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardInput = $true
    $start.RedirectStandardOutput = $true
    $start.RedirectStandardError = $true
    $child = [Diagnostics.Process]::new()
    $child.StartInfo = $start
    $started = $child.Start()
    if (!$started) { throw 'start' }
    $clock = [Diagnostics.Stopwatch]::StartNew()
    $child.StandardInput.Close()
    $streams = @($child.StandardOutput.BaseStream,$child.StandardError.BaseStream)
    $buffers = @($null,$null)
    $reads = @($null,$null)
    $done = @($false,$false)
    $counts = @(0L,0L)
    $captured = @(0L,0L)
    for ($i = 0; $i -lt 2; $i++) {
        $buffers[$i] = [byte[]]::new([int]$p.chunk)
        $reads[$i] = $streams[$i].ReadAsync($buffers[$i],0,$buffers[$i].Length)
    }
    $quietSince = $null
    :capture while ($true) {
        if ($cancel.IsCompleted) { $marker = 'cancelled'; break }
        $progress = $false
        for ($i = 0; $i -lt 2; $i++) {
            if ($done[$i] -or !$reads[$i].IsCompleted) { continue }
            $n = $reads[$i].GetAwaiter().GetResult()
            if ($n -eq 0) { $done[$i] = $true; continue }
            $progress = $true
            $counts[$i] += $n
            if ($counts[$i] -gt $p.limit -or ($counts[0]+$counts[1]) -gt $p.total) {
                $marker = 'limit'
                break capture
            }
            $remaining = [long]$p.capture - $captured[$i]
            if ($remaining -gt 0) {
                $keep = [int][Math]::Min([long]$n,$remaining)
                $files[$i].Write($buffers[$i],0,$keep)
                $captured[$i] += $keep
            }
            $reads[$i] = $streams[$i].ReadAsync($buffers[$i],0,$buffers[$i].Length)
        }
        if ($child.HasExited) {
            if ($done[0] -and $done[1]) { $marker = 'exit:' + $child.ExitCode; break }
            if ($progress -or $null -eq $quietSince) { $quietSince = $clock.ElapsedMilliseconds }
            if (($clock.ElapsedMilliseconds - $quietSince) -ge 500) {
                $marker = 'exit:' + $child.ExitCode
                break
            }
        }
        if ($clock.ElapsedMilliseconds -ge ([long]$p.timeout * 1000)) {
            $marker = 'timeout'
            break
        }
        if (!$progress) { Start-Sleep -Milliseconds 5 }
    }
} catch {
    $marker = 'bridge_error'
} finally {
    if ($started) {
        try {
            if (!$child.HasExited) {
                $child.Kill()
                if (!$child.WaitForExit(1000)) { $marker = 'bridge_error' }
            }
        } catch { $marker = 'bridge_error' }
    }
    for ($i = 0; $i -lt 2; $i++) {
        if ($null -ne $files[$i]) {
            try { $files[$i].Dispose() } catch { $marker = 'bridge_error' }
        }
    }
    if ($null -eq $files[2]) { exit 1 }
    try {
        $bytes = [Text.Encoding]::ASCII.GetBytes($marker)
        $files[2].Write($bytes,0,$bytes.Length)
        $files[2].Dispose()
    } catch { exit 1 }
}
exit 0
POWERSHELL);
        // EncodedCommand требует UTF-16LE. Скрипт и payload — только ASCII.
        if (preg_match('/[^\x00-\x7F]/', $script) === 1) {
            throw new RuntimeException('Некорректная кодировка приёмника вывода обновлятора');
        }
        $encoded = base64_encode(implode("\0", str_split($script)) . "\0");
        if (strlen($encoded) > 28000) {
            throw new RuntimeException('Команда обновлятора превышает безопасную длину Windows');
        }
        return [$executable, '-NoLogo', '-NoProfile', '-NonInteractive', '-EncodedCommand', $encoded];
    }

    private static function removeBoundedTemporaryOutput(string $directory): void
    {
        $files = glob($directory . DIRECTORY_SEPARATOR . 'notes-up-bounded-*');
        if ($files === false) {
            throw new RuntimeException('Не удалось проверить оставшийся вывод обновлятора');
        }
        foreach ($files as $path) {
            if (preg_match('/^notes-up-bounded-(?:out|err|status)-[a-f0-9]{20}$/D', basename($path)) !== 1) {
                continue;
            }
            if (!is_file($path) || is_link($path) || !@unlink($path)) {
                throw new RuntimeException('Не удалось безопасно очистить предыдущий вывод обновлятора');
            }
        }
    }

    /**
     * Windows может обрезать prefix в tempnam до трёх символов.
     * Создаём файл с полным предсказуемым префиксом и случайным суффиксом.
     * Эксклюзивный режим x не позволяет открыть существующий файл.
     */
    private static function createTemporaryOutputFile(string $directory, string $prefix): string
    {
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $path = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR
                . $prefix . bin2hex(random_bytes(10));
            $handle = @fopen($path, 'x');
            if (is_resource($handle)) {
                fclose($handle);
                return $path;
            }
        }

        throw new RuntimeException('Не удалось создать защищённый временный файл обновлятора');
    }

    /** @param resource $process */
    private static function terminateProcess($process, bool $urgent = false): void
    {
        // При исчерпании бюджета нельзя ещё 200 мс записывать вывод на диск.
        if ($urgent) {
            proc_terminate($process, 9);
            usleep(10_000);
            if (!(proc_get_status($process)['running'] ?? false)) {
                return;
            }
        }

        proc_terminate($process);
        usleep($urgent ? 20_000 : 200_000);
        if (proc_get_status($process)['running'] ?? false) {
            proc_terminate($process, 9);
        }
    }

    /**
     * Оператор может выделить временным файлам отдельный том с квотой ОС.
     * Само задание каталога квотой не является; отсутствие каталога — отказ,
     * а не молчаливый возврат к системному разделу.
     */
    private static function temporaryOutputDirectory(): string
    {
        $configured = getenv('NOTES_UPDATER_TEMP_DIRECTORY');
        $directory = is_string($configured) && trim($configured) !== ''
            ? trim($configured) : sys_get_temp_dir();

        if (!is_dir($directory) || is_link($directory) || !is_writable($directory)) {
            throw new RuntimeException('Временный каталог обновлятора недоступен или небезопасен');
        }
        $resolved = realpath($directory);
        if (!is_string($resolved) || $resolved === '') {
            throw new RuntimeException('Не удалось проверить временный каталог обновлятора');
        }
        if (PHP_OS_FAMILY === 'Windows'
            && preg_match('~^[A-Za-z]:[\\\\/]~', $resolved) !== 1) {
            throw new RuntimeException('Каталог обновлятора должен находиться на локальном диске Windows');
        }
        return $resolved;
    }

    private static function assertTemporaryDiskReserve(string $directory): void
    {
        $free = @disk_free_space($directory);
        if (!is_int($free) && !is_float($free)) {
            throw new RuntimeException('Не удалось проверить свободное место временного каталога обновлятора');
        }
        if ($free < self::TEMP_DISK_RESERVE_BYTES + self::TEMP_TOTAL_LIMIT_BYTES) {
            throw new RuntimeException(
                'Недостаточно свободного места для ограниченного вывода обновлятора'
            );
        }
    }

    private static function temporaryOutputLimitReason(
        string $stdoutPath,
        string $stderrPath,
        string $temporaryDirectory
    ): ?string {
        clearstatcache(true, $stdoutPath);
        clearstatcache(true, $stderrPath);
        $stdoutSize = @filesize($stdoutPath);
        $stderrSize = @filesize($stderrPath);
        if (!is_int($stdoutSize) || !is_int($stderrSize)) {
            return 'Не удалось определить размер временного вывода обновлятора';
        }

        if (
            $stdoutSize > self::MAX_CAPTURE_BYTES
            || $stderrSize > self::MAX_CAPTURE_BYTES
        ) {
            return 'Превышен безопасный бюджет временного вывода обновлятора';
        }

        $free = @disk_free_space($temporaryDirectory);
        if (!is_int($free) && !is_float($free)) {
            return 'Не удалось проверить остаток места на диске обновлятора';
        }
        if ($free < self::TEMP_DISK_RESERVE_BYTES) {
            return 'Свободное место временного каталога обновлятора ниже безопасного остатка';
        }

        return null;
    }

    /**
     * Удаляем остатки только своих файлов старше суток.
     * Файлы недавно запущенных параллельных команд не затрагиваются.
     */
    private static function removeStaleTemporaryOutput(string $directory): void
    {
        foreach (['notes-up-out-', 'notes-up-err-'] as $prefix) {
            foreach (glob(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $prefix . '*') ?: [] as $path) {
                $name = basename($path);
                if (
                    preg_match('/^notes-up-(?:out|err)-[a-z0-9._-]{6,24}$/i', $name) !== 1
                    || !is_file($path)
                    || is_link($path)
                ) {
                    continue;
                }
                clearstatcache(true, $path);
                $mtime = @filemtime($path);
                if (is_int($mtime) && $mtime < time() - self::STALE_OUTPUT_SECONDS) {
                    @unlink($path);
                }
            }
        }
    }

    private static function readTemporaryOutput(string $path): string
    {
        $content = @file_get_contents($path, false, null, 0, self::MAX_CAPTURE_BYTES);
        if (!is_string($content)) {
            throw new RuntimeException('Не удалось прочитать вывод дочерней команды обновлятора');
        }

        return $content;
    }

    /**
     * Прочитать только ограниченную порцию, независимо от скорости вывода.
     *
     * @param resource $stream
     */
    private static function readChunk($stream, string &$output): string
    {
        $chunk = stream_get_contents($stream, self::READ_CHUNK_BYTES);
        if (!is_string($chunk) || $chunk === '') {
            return '';
        }

        self::capture($output, $chunk);
        return $chunk;
    }

    /** @param resource $stream */
    private static function drain($stream, string &$output): void
    {
        while (self::readChunk($stream, $output) !== '') {
            // Освобождаем pipe даже если лимит сохранения вывода достигнут.
        }
    }

    /**
     * Ограничиваем объём сохранённого вывода, продолжая читать канал процесса.
     * Это предотвращает переполнение памяти и блокировку дочернего процесса.
     */
    private static function capture(string &$output, string $chunk): void
    {
        $remaining = self::MAX_CAPTURE_BYTES - strlen($output);
        if ($remaining <= 0 || $chunk === '') {
            return;
        }

        $output .= substr($chunk, 0, $remaining);
    }

    /** @param array{code:int,stdout:string,stderr:string} $result */
    public function failureDetails(array $result): string
    {
        $details = trim($result['stderr']) !== '' ? trim($result['stderr']) : trim($result['stdout']);
        return $details !== '' ? $details : 'код завершения ' . $result['code'];
    }
}
