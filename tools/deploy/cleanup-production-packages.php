<?php

declare(strict_types=1);

use Cofrac2\Deploy\ProductionAssetUpdate;

final class OperatorPackageCleanup
{
    public function __construct(private string $root, private string $revision, private array $owners) {}

    public function inspect(string $directory): array
    {
        clearstatcache(true);
        if (! preg_match('/^cofrac2-application-update-[a-f0-9]{10}$/D', basename($directory))
            || is_link($directory) || realpath($directory) !== $directory) {
            throw new RuntimeException('invalid_package_path');
        }
        $rootStat = lstat($directory);
        if (! is_dir($directory) || ($rootStat['mode'] & 0077) !== 0 || ! in_array($rootStat['uid'], $this->owners, true)) {
            throw new RuntimeException('invalid_package_owner');
        }
        $files = $directories = [];
        $bytes = 0;
        $latest = max($rootStat['mtime'], $rootStat['ctime']);
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $entry) {
            $relative = substr($entry->getPathname(), strlen($directory) + 1);
            $stat = lstat($entry->getPathname());
            if ($entry->isLink() || $stat['dev'] !== $rootStat['dev'] || ($stat['mode'] & 0077) !== 0
                || ! in_array($stat['uid'], $this->owners, true) || count($files) + count($directories) > 5000) {
                throw new RuntimeException('unsafe_package_entry');
            }
            $latest = max($latest, $stat['mtime'], $stat['ctime']);
            if ($entry->isDir()) {
                if (! preg_match('#^from-[a-f0-9]{8,40}(?:/build(?:/assets)?)?$#D', $relative)) {
                    throw new RuntimeException('unexpected_directory');
                }
                $directories[] = $relative;
            } elseif ($entry->isFile() && $stat['nlink'] === 1 && $stat['size'] <= 10 * 1024 ** 2) {
                if (! preg_match('#^(?:SHA256SUMS|README\.txt|revision\.txt|deploy\.sh|booking-recalls\.sh|changes-from-[a-f0-9]{8,40}\.txt|from-[a-f0-9]{8,40}/(?:manifest\.json|build/(?:manifest\.json|assets/[A-Za-z0-9_-]+\.(?:js|css|woff2?|ttf|png|svg))))$#D', $relative)) {
                    throw new RuntimeException('unexpected_file');
                }
                $bytes += $stat['size'];
                if ($bytes > 512 * 1024 ** 2) {
                    throw new RuntimeException('oversized_package');
                }
                $files[$relative] = ['sha256' => hash_file('sha256', $entry->getPathname()), 'inode' => $stat['ino'],
                    'bytes' => $stat['size'], 'mtime' => $stat['mtime'], 'ctime' => $stat['ctime']];
            } else {
                throw new RuntimeException('special_or_linked_file');
            }
        }
        foreach (['SHA256SUMS', 'revision.txt', 'deploy.sh', 'README.txt'] as $required) {
            if (! isset($files[$required])) {
                throw new RuntimeException('incomplete_package');
            }
        }
        $revision = trim(file_get_contents($directory.'/revision.txt'));
        if (! preg_match('/^[a-f0-9]{40}$/D', $revision)) {
            throw new RuntimeException('invalid_revision');
        }
        $sealed = [];
        foreach (file($directory.'/SHA256SUMS', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (! preg_match('/^([a-f0-9]{64})  ([A-Za-z0-9_.\/-]+)$/D', $line, $match)
                || $match[2] === 'SHA256SUMS' || isset($sealed[$match[2]]) || ! isset($files[$match[2]])
                || ! hash_equals($match[1], $files[$match[2]]['sha256'])) {
                throw new RuntimeException('manifest_mismatch');
            }
            $sealed[$match[2]] = true;
        }
        if (count($sealed) !== count($files) - 1) {
            throw new RuntimeException('unsealed_file');
        }
        $bundles = 0;
        foreach ($directories as $relative) {
            if (! str_contains($relative, '/')) {
                $bundle = new ProductionAssetUpdate($directory.'/'.$relative, hash_file('sha256', $directory.'/'.$relative.'/manifest.json'));
                if ($bundle->manifest['revision'] !== $revision || ! str_starts_with($bundle->manifest['from_revision'], substr($relative, 5))) {
                    throw new RuntimeException('inconsistent_bundle');
                }
                $bundles++;
            }
        }
        if ($bundles === 0) {
            throw new RuntimeException('missing_asset_bundle');
        }
        ksort($files);
        sort($directories);

        return ['name' => basename($directory), 'revision' => $revision, 'bytes' => $bytes, 'latest_mtime' => $latest,
            'device' => $rootStat['dev'], 'inode' => $rootStat['ino'], 'files' => $files, 'directories' => $directories,
            'fingerprint' => hash('sha256', json_encode([$files, $directories], JSON_THROW_ON_ERROR))];
    }

    public function plan(int $now, callable $ancestor, callable $referenced): array
    {
        $valid = $skipped = $remove = [];
        foreach (new DirectoryIterator($this->root) as $entry) {
            if (! preg_match('/^cofrac2-application-update-[a-f0-9]{10}$/D', $entry->getFilename())) {
                continue;
            }
            try {
                $valid[] = $this->inspect($entry->getPathname());
            } catch (Throwable) {
                $skipped[] = ['name' => $entry->getFilename(), 'reason' => 'unrecognized_or_modified_package'];
            }
        }
        usort($valid, static fn ($a, $b) => $b['latest_mtime'] <=> $a['latest_mtime'] ?: strcmp($a['name'], $b['name']));
        foreach ($valid as $index => $package) {
            $path = $this->root.'/'.$package['name'];
            $reason = match (true) {
                $index < 3 => 'three_newest_kept', $package['latest_mtime'] >= $now - 14 * 86400 => 'younger_than_14_days',
                $package['revision'] === $this->revision => 'installed_revision', ! $ancestor($package['revision']) => 'not_an_installed_ancestor',
                $referenced($path) => 'active_reference', default => null,
            };
            if ($reason) {
                $skipped[] = ['name' => $package['name'], 'reason' => $reason];
            } else {
                $remove[] = $package;
            }
        }

        return ['remove' => $remove, 'kept' => $skipped];
    }

    public function remove(array $package, string $quarantine): void
    {
        $source = $this->root.'/'.$package['name'];
        $fresh = $this->inspect($source);
        if ($fresh['fingerprint'] !== $package['fingerprint'] || $fresh['inode'] !== $package['inode'] || $fresh['device'] !== $package['device']) {
            throw new RuntimeException('Package changed after inspection.');
        }
        $destination = $quarantine.'/'.$package['name'];
        if (file_exists($destination) || is_link($destination) || ! rename($source, $destination)) {
            throw new RuntimeException('Quarantine failed.');
        }
        // The root-only parent prevents an unprivileged path swap while deleting validated files.
        $moved = $this->inspect($destination);
        if ($moved['fingerprint'] !== $package['fingerprint'] || $moved['inode'] !== $package['inode']) {
            throw new RuntimeException('Quarantined package changed; retained for inspection.');
        }
        foreach (array_keys($moved['files']) as $file) {
            if (! unlink($destination.'/'.$file)) {
                throw new RuntimeException('Removal incomplete; inspect quarantine.');
            }
        }
        usort($moved['directories'], static fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($moved['directories'] as $directory) {
            if (! rmdir($destination.'/'.$directory)) {
                throw new RuntimeException('Directory changed; inspect quarantine.');
            }
        }
        if (! rmdir($destination)) {
            throw new RuntimeException('Quarantine not empty.');
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        umask(0077);
        if (PHP_SAPI !== 'cli' || ! function_exists('posix_geteuid') || posix_geteuid() !== 0
            || explode('.', gethostname() ?: '')[0] !== 'ns365601' || $argc !== 2 || ! in_array($argv[1], ['--audit', '--apply'], true)) {
            throw new RuntimeException('sudo php8.4 cleanup-production-packages.php --audit ou --apply sur ns365601 uniquement.');
        }
        $state = '/var/lib/cofrac2-production';
        if (is_link($state) || realpath($state) !== $state || fileowner($state) !== 0 || (fileperms($state) & 0777) !== 0700
            || ! is_file($state.'/INTERNAL-SITE-OPEN.json') || is_link('/home/ubuntu') || realpath('/home/ubuntu') !== '/home/ubuntu') {
            throw new RuntimeException('Production paths or open-state marker invalid.');
        }
        foreach (['RUNTIME-PREPARED.json', 'INTERNAL-SITE-OPEN.json'] as $marker) {
            if (is_link($state.'/'.$marker) || ! is_file($state.'/'.$marker) || fileowner($state.'/'.$marker) !== 0
                || (fileperms($state.'/'.$marker) & 0777) !== 0600) {
                throw new RuntimeException('Production marker is not private and root-owned.');
            }
        }
        $locks = [];
        foreach (['two-lots-release', 'runtime-operation', 'mymar-readonly-audit'] as $name) {
            $lock = fopen($state.'/'.$name.'.lock', 'c');
            if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('An operation is running; no cleanup.');
            }
            $locks[] = $lock;
        }
        $library = '/var/www/cofrac2/tools/deploy/lib/ProductionAssetUpdate.php';
        if (is_link($library) || ! hash_equals('b5a0237e11fc84356714061e711e0b8ffe243ac8d71716516e917b59ebca6180', hash_file('sha256', $library))) {
            throw new RuntimeException('Asset verifier differs from the approved version.');
        }
        require_once $library;
        $git = static function (array $args): array {
            $process = proc_open(['/usr/sbin/runuser', '-u', 'cofrac2-deploy', '--', 'env', 'HOME=/home/cofrac2-deploy',
                'GIT_OPTIONAL_LOCKS=0', 'git', '-C', '/var/www/cofrac2', ...$args],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (! is_resource($process)) {
                throw new RuntimeException('Git unavailable.');
            }
            $text = stream_get_contents($pipes[1]);
            fclose($pipes[1]);

            return [proc_close($process), trim($text)];
        };
        [$status, $revision] = $git(['rev-parse', 'HEAD']);
        $prepared = json_decode(file_get_contents($state.'/RUNTIME-PREPARED.json'), true, 32, JSON_THROW_ON_ERROR);
        if ($status !== 0 || ! preg_match('/^[a-f0-9]{40}$/D', $revision) || ($prepared['revision'] ?? null) !== $revision) {
            throw new RuntimeException('Installed revision not validated; no cleanup.');
        }
        $references = static function (string $path): bool {
            foreach (glob('/proc/[0-9]*/cwd') ?: [] as $cwd) {
                $target = @readlink($cwd);
                if ($target && ($target === $path || str_starts_with($target, $path.'/'))) {
                    return true;
                }
                $command = @file_get_contents(dirname($cwd).'/cmdline', false, null, 0, 65536);
                if ($command && (str_contains($command, $path) || str_contains($command, basename($path)))) {
                    return true;
                }
                foreach (glob(dirname($cwd).'/fd/[0-9]*') ?: [] as $descriptor) {
                    $opened = @readlink($descriptor);
                    if ($opened && ($opened === $path || str_starts_with($opened, $path.'/'))) {
                        return true;
                    }
                }
            }
            foreach (['/etc/crontab', '/etc/cron.d/*', '/var/spool/cron/crontabs/*', '/etc/systemd/system/*.service',
                '/etc/systemd/system/*.timer', '/etc/systemd/system/*/*.conf', '/etc/apache2/sites-enabled/*', '/etc/apache2/conf-enabled/*'] as $pattern) {
                foreach (glob($pattern) ?: [] as $file) {
                    if (! is_file($file)) {
                        continue;
                    }
                    $size = @filesize($file);
                    $contents = $size !== false && $size <= 1024 ** 2 ? @file_get_contents($file) : false;
                    if ($contents === false || str_contains($contents, $path) || str_contains($contents, basename($path))) {
                        return true;
                    }
                }
            }

            return false;
        };
        $cleanup = new OperatorPackageCleanup('/home/ubuntu', $revision, array_unique([0, posix_getpwnam('ubuntu')['uid'], posix_getpwnam('cofrac2-deploy')['uid']]));
        $plan = $cleanup->plan(time(), static fn ($rev) => $git(['merge-base', '--is-ancestor', $rev, $revision])[0] === 0, $references);
        $report = ['format' => 'cofrac.operator-package-cleanup', 'version' => 1, 'dry_run' => $argv[1] === '--audit',
            'minimum_age_days' => 14, 'newest_kept' => 3, 'installed_revision' => $revision,
            'eligible' => array_map(static fn ($p) => ['name' => $p['name'], 'bytes' => $p['bytes']], $plan['remove']),
            'kept' => $plan['kept'], 'removed' => [], 'removed_bytes' => 0,
            'business_data_changed' => false, 'services_changed' => false, 'database_accessed' => false];
        $writeReport = static function (string $path, array $contents): void {
            $json = json_encode($contents, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
            if (file_put_contents($path, $json, LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Private cleanup report could not be saved.');
            }
        };
        if ($argv[1] === '--apply' && $plan['remove']) {
            $run = $state.'/package-cleanup-'.gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(4));
            if (! mkdir($run, 0700) || ! mkdir($run.'/quarantine', 0700) || stat($run)['dev'] !== stat('/home/ubuntu')['dev']) {
                throw new RuntimeException('Private quarantine unavailable.');
            }
            $writeReport($run.'/plan.json', $plan);
            foreach ($plan['remove'] as $package) {
                if ($references('/home/ubuntu/'.$package['name']) || $git(['rev-parse', 'HEAD'])[1] !== $revision) {
                    throw new RuntimeException('Package or application now in use; cleanup stopped.');
                }
                $cleanup->remove($package, $run.'/quarantine');
                $report['removed'][] = $package['name'];
                $report['removed_bytes'] += $package['bytes'];
                $writeReport($run.'/result.json', $report);
            }
            $report['diagnostic_directory'] = $run;
        }
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $exception) {
        fwrite(STDERR, 'STOP : '.$exception->getMessage().PHP_EOL);
        exit(1);
    }
}
