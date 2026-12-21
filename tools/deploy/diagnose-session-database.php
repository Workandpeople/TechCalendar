<?php

declare(strict_types=1);

// Standalone log inspection: no Laravel bootstrap, SQL connection, HTTP request or file write.
final class SessionDatabaseLogDiagnostic
{
    public static function inspect(string $contents): array
    {
        $results = [];
        foreach (preg_split('/(?=^\[\d{4}-\d{2}-\d{2} )/m', $contents) ?: [] as $entry) {
            if (! preg_match('/^\[(2026-11-25 [0-9:]{8})\] [A-Za-z0-9_.-]+\.ERROR:/', $entry, $date)
                || ! str_contains($entry, 'QueryException')) {
                continue;
            }
            $normalised = str_replace('\\\\', '\\', $entry);
            $fact = ['logged_at' => $date[1], 'session_handler' => str_contains($normalised, 'Illuminate\\Session\\DatabaseSessionHandler')
                || str_contains($normalised, '/Session/DatabaseSessionHandler.php'),
                'sqlstate' => null, 'mysql_errno' => null];
            if (preg_match('/SQLSTATE\[([A-Z0-9]{5})\]/', $entry, $state)) {
                $fact['sqlstate'] = $state[1];
            }
            foreach (['/SQLSTATE\[[A-Z0-9]{5}\](?::\s*)?\s*\[(\d{3,5})\]/',
                '/SQLSTATE\[[A-Z0-9]{5}\]:\s*[^\r\n:]{1,80}:\s*(\d{3,5})\b/'] as $pattern) {
                if (preg_match($pattern, $entry, $errno)) {
                    $fact['mysql_errno'] = (int) $errno[1];
                    break;
                }
            }
            $fact['category'] = match ($fact['mysql_errno']) {
                2006 => 'server_gone_away', 2013 => 'connection_lost', 2002, 2003 => 'connection_unavailable',
                1040 => 'too_many_connections', 1045 => 'authentication_refused', 1049 => 'unknown_database',
                1146 => 'missing_table', 1054 => 'unknown_column', 1205 => 'lock_timeout', 1213 => 'deadlock',
                1021, 1114 => 'storage_or_table_full', default => 'unclassified',
            };
            $fact['reconnect_attempted'] = str_contains($entry, 'tryAgainIfCausedByLostConnection');
            preg_match_all('~\b(app/[A-Za-z0-9_/.-]+\.php)(?:\(([0-9]+)\)|:([0-9]+))~', $entry, $frames, PREG_SET_ORDER);
            $fact['application_frames'] = array_slice(array_values(array_unique(array_map(
                static fn (array $frame): string => $frame[1].':'.($frame[2] ?: $frame[3]), $frames
            ))), 0, 6);
            $results[] = $fact;
        }

        return $results;
    }

    public static function collect(): array
    {
        $files = array_filter(glob('/var/www/cofrac2/storage/logs/laravel*.log') ?: [],
            static fn ($path) => ! is_link($path) && is_file($path) && is_readable($path));
        usort($files, static fn ($left, $right) => filemtime($right) <=> filemtime($left));
        $errors = [];
        $read = 0;
        foreach (array_slice($files, 0, 3) as $path) {
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                continue;
            }
            $size = fstat($handle)['size'];
            fseek($handle, max(0, $size - 4 * 1024 * 1024));
            $contents = fread($handle, 4 * 1024 * 1024);
            fclose($handle);
            if ($contents !== false) {
                $errors = [...$errors, ...self::inspect($contents)];
                $read++;
            }
        }
        usort($errors, static fn ($left, $right) => strcmp($left['logged_at'], $right['logged_at']));
        $sessions = array_values(array_filter($errors, static fn ($error) => $error['session_handler']));

        return ['format' => 'cofrac.session-database-log-diagnostic', 'version' => 1, 'target_date' => '2026-11-25',
            'read_only' => true, 'application_bootstrapped' => false, 'database_accessed' => false, 'http_requests' => false,
            'business_writes' => false, 'messages_sent' => false, 'raw_messages_included' => false,
            'log_files_read' => $read, 'scan_limit_bytes_per_file' => 4 * 1024 * 1024,
            'session_errors' => array_slice($sessions, -12), 'other_database_errors' => array_slice(array_values(array_filter($errors,
                static fn ($error) => ! $error['session_handler'])), -4)];
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli' || $argc !== 1 || ! function_exists('posix_geteuid') || posix_geteuid() !== 0
        || explode('.', gethostname() ?: '')[0] !== 'ns365601') {
        fwrite(STDERR, "Usage : sudo php8.4 diagnose-session-database.php sur ns365601 uniquement (lecture seule).\n");
        exit(1);
    }
    echo json_encode(SessionDatabaseLogDiagnostic::collect(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
}
