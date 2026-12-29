<?php
// Emit a private MySQL option file, never credentials on stdout or argv.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
$stage = 'loading database configuration';
$diagnostic = '';
$errorFile = null;
$exitCode = 0;
try {
    if ($argc !== 3 && $argc !== 5) throw new RuntimeException();
    ob_start();
    require $argv[1] . '/api/includes/key.php';
    ob_end_clean();
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $name) {
        if (!defined($name) || !is_string(constant($name))) throw new RuntimeException();
        if ($name !== 'DB_PASS' && constant($name) === '') throw new RuntimeException();
    }
    if ($argv[2] === '--check') exit(0);
    function optionValue($value) {
        if (strpos($value, "\0") !== false) throw new RuntimeException();
        return '"' . strtr($value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . '"';
    }
    $options = ['host' => DB_HOST, 'user' => DB_USER, 'password' => DB_PASS];
    if (defined('DB_PORT')) $options['port'] = (string) DB_PORT;
    if (defined('DB_SOCKET')) $options['socket'] = (string) DB_SOCKET;
    $contents = "[client]\n";
    foreach ($options as $key => $value) $contents .= "$key=" . optionValue($value) . "\n";
    $stage = 'creating private MySQL option file';
    $file = fopen($argv[2], 'x');
    if (!$file || fwrite($file, $contents) !== strlen($contents)) throw new RuntimeException();
    fclose($file);
    if ($argc === 5) {
        $stage = 'starting mysqldump';
        if (!function_exists('proc_open')) {
            $diagnostic = '; PHP proc_open is unavailable or disabled';
            throw new RuntimeException();
        }
        $errorFile = $argv[2] . '.stderr';
        $errorHandle = fopen($errorFile, 'x');
        if (!$errorHandle) throw new RuntimeException();
        $stage = 'selecting database export scope';
        $events = getenv('BACKUP_DB_EVENTS') ?: '0';
        $routines = getenv('BACKUP_DB_ROUTINES') ?: '0';
        if (!in_array($events, ['0', '1'], true) || !in_array($routines, ['0', '1'], true)) {
            $diagnostic = '; BACKUP_DB_EVENTS and BACKUP_DB_ROUTINES must be 0 or 1';
            throw new RuntimeException();
        }
        echo 'Database export: tables, views, triggers; events=' . ($events === '1' ? 'included' : 'excluded')
            . '; routines=' . ($routines === '1' ? 'included' : 'excluded') . ".\n";
        $stage = 'starting mysqldump';
        $process = proc_open([
            $argv[3], '--defaults-file=' . $argv[2], '--no-tablespaces',
            '--single-transaction', '--quick', '--triggers',
            $events === '1' ? '--events' : '--skip-events',
            $routines === '1' ? '--routines' : '--skip-routines',
            '--comments', '--dump-date', '--databases', DB_NAME,
        ], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $argv[4], 'w'],
            2 => $errorHandle], $pipes);
        fclose($errorHandle);
        if (!is_resource($process)) throw new RuntimeException();
        $stage = 'running mysqldump';
        $status = proc_close($process);
        if ($status !== 0) {
            $diagnostic = '; exit status ' . $status;
            $stderr = file_get_contents($errorFile, false, null, 0, 65536);
            // Only fixed descriptions and numeric error codes reach the terminal.
            // Never print client messages: they may contain credentials or SQL data.
            if (preg_match('/(?:Got error:|ERROR)\s*(\d{3,5})\b/i', $stderr, $match)) {
                $diagnostic .= '; MySQL error ' . $match[1];
            }
            foreach ([
                'access denied' => 'database access or privilege denied',
                'unknown option' => 'client does not support a requested option',
                'unknown variable' => 'client does not support a requested option',
                "couldn't execute" => 'a database metadata query failed',
                "can't connect" => 'cannot connect to the configured database',
                'unknown mysql server host' => 'database hostname could not be resolved',
                'command not found' => 'mysqldump executable was not found',
                'permission denied' => 'operating system permission denied',
            ] as $needle => $description) {
                if (stripos($stderr, $needle) !== false) $diagnostic .= '; ' . $description;
            }
            foreach (['routines', 'events', 'triggers', 'column_statistics', 'tablespaces', 'gtid_purged'] as $feature) {
                if (stripos($stderr, $feature) !== false) $diagnostic .= '; mentions ' . $feature;
            }
            throw new RuntimeException();
        }
    }
} catch (Throwable $error) {
    while (ob_get_level()) ob_end_clean();
    fwrite(STDERR, "backup-db: failed while $stage$diagnostic (raw diagnostics suppressed)\n");
    $exitCode = 1;
} finally {
    if ($errorFile !== null && is_file($errorFile)) unlink($errorFile);
}
exit($exitCode);
