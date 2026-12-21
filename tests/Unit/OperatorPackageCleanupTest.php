<?php

use Cofrac2\Deploy\ProductionAssetUpdate;

require_once dirname(__DIR__, 2).'/tools/deploy/lib/ProductionAssetUpdate.php';
require_once dirname(__DIR__, 2).'/tools/deploy/cleanup-production-packages.php';

function operatorPackageFixture(string $root, int $number, string $revision, int $timestamp): string
{
    $path = $root.'/cofrac2-application-update-'.str_pad(dechex($number), 10, '0', STR_PAD_LEFT);
    mkdir($path, 0700);
    $bundle = $path.'/from-'.str_repeat('a', 8);
    mkdir($bundle, 0700);
    mkdir($bundle.'/build', 0700);
    mkdir($bundle.'/build/assets', 0700);
    $vite = [];
    foreach (['app.css', 'app.js', 'chart.js'] as $name) {
        file_put_contents($bundle.'/build/assets/'.$name, 'synthetic asset');
        chmod($bundle.'/build/assets/'.$name, 0600);
        $src = 'resources/'.(str_ends_with($name, '.css') ? 'css/' : 'js/').$name;
        $vite[$src] = ['src' => $src, 'file' => 'assets/'.$name];
    }
    file_put_contents($bundle.'/build/manifest.json', json_encode($vite));
    chmod($bundle.'/build/manifest.json', 0600);
    ProductionAssetUpdate::seal($bundle, $revision, str_repeat('a', 40));
    foreach (['revision.txt' => $revision."\n", 'README.txt' => 'Synthetic operator package', 'deploy.sh' => '# Not executed'] as $name => $body) {
        file_put_contents($path.'/'.$name, $body);
        chmod($path.'/'.$name, 0600);
    }
    $sums = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $entry) {
        $sums[substr($entry->getPathname(), strlen($path) + 1)] = hash_file('sha256', $entry->getPathname());
    }
    ksort($sums);
    file_put_contents($path.'/SHA256SUMS', implode("\n", array_map(fn ($name, $sha) => "$sha  $name", array_keys($sums), $sums))."\n");
    chmod($path.'/SHA256SUMS', 0600);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        touch($entry->getPathname(), $timestamp);
    }
    touch($path, $timestamp);

    return $path;
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/cofrac-package-test-'.bin2hex(random_bytes(8));
    mkdir($this->root, 0700);
    $this->root = realpath($this->root);
    mkdir($this->root.'/quarantine', 0700);
    $this->now = time() + 90 * 86400;
    $this->cleanup = new OperatorPackageCleanup($this->root, str_repeat('f', 40), [posix_geteuid()]);
    for ($i = 1; $i <= 3; $i++) {
        operatorPackageFixture($this->root, $i, str_repeat('b', 40), $this->now - $i * 86400);
    }
});

afterEach(function () {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($this->root);
});

it('only removes an obsolete verified asset package and keeps sites exports backups and recent packages untouched', function () {
    operatorPackageFixture($this->root, 4, str_repeat('c', 40), $this->now - 30 * 86400);
    operatorPackageFixture($this->root, 5, str_repeat('f', 40), $this->now - 40 * 86400);
    foreach (['www', 'NOUSE', 'cofrac2-export-abcdef1234'] as $name) {
        mkdir($this->root.'/'.$name, 0700);
        file_put_contents($this->root.'/'.$name.'/important.pdf', 'UNIQUE DATA');
    }
    $plan = $this->cleanup->plan($this->now, fn () => true, fn () => false);
    expect($plan['remove'])->toHaveCount(1)->and($plan['remove'][0]['name'])->toEndWith('0000000004');
    $this->cleanup->remove($plan['remove'][0], $this->root.'/quarantine');
    expect(is_dir($this->root.'/cofrac2-application-update-0000000004'))->toBeFalse()
        ->and(is_dir($this->root.'/cofrac2-application-update-0000000005'))->toBeTrue()
        ->and(file_get_contents($this->root.'/NOUSE/important.pdf'))->toBe('UNIQUE DATA');
});

it('keeps referenced future revisions modified payloads and unsafe entries', function (string $case) {
    $path = operatorPackageFixture($this->root, 4, str_repeat('c', 40), $this->now - 30 * 86400);
    if ($case === 'symlink') {
        symlink($this->root.'/quarantine', $path.'/outside');
    } elseif ($case === 'document') {
        file_put_contents($path.'/important.pdf', 'UNIQUE DATA');
    } elseif ($case === 'hash') {
        file_put_contents($path.'/README.txt', 'changed');
    } elseif ($case === 'traversal') {
        file_put_contents($path.'/SHA256SUMS', str_repeat('0', 64).'  ../outside'."\n");
    } elseif ($case === 'hardlink') {
        link($path.'/README.txt', $this->root.'/retained-readme.txt');
    } elseif ($case === 'public') {
        chmod($path.'/README.txt', 0644);
    }
    $plan = $this->cleanup->plan($this->now, fn () => $case !== 'future', fn () => $case === 'reference');
    expect($plan['remove'])->toBeEmpty()->and(is_dir($path))->toBeTrue();
})->with(['symlink', 'document', 'hash', 'traversal', 'future', 'reference', 'hardlink', 'public']);

it('refuses a package changed after the plan without deleting it', function () {
    $path = operatorPackageFixture($this->root, 4, str_repeat('c', 40), $this->now - 30 * 86400);
    $plan = $this->cleanup->plan($this->now, fn () => true, fn () => false);
    file_put_contents($path.'/README.txt', 'modified since plan');
    expect(fn () => $this->cleanup->remove($plan['remove'][0], $this->root.'/quarantine'))->toThrow(RuntimeException::class)
        ->and(is_file($path.'/README.txt'))->toBeTrue();
});

it('protects the three newest packages even when all are old', function () {
    $plan = $this->cleanup->plan($this->now + 90 * 86400, fn () => true, fn () => false);
    expect($plan['remove'])->toBeEmpty()->and($plan['kept'])->toHaveCount(3);
});

it('protects all recent packages beyond the three newest', function () {
    operatorPackageFixture($this->root, 4, str_repeat('c', 40), $this->now - 10 * 86400);
    $plan = $this->cleanup->plan($this->now, fn () => true, fn () => false);
    expect($plan['remove'])->toBeEmpty()->and(array_column($plan['kept'], 'reason'))->toContain('younger_than_14_days');
});

it('does not follow a package-root symlink', function () {
    symlink($this->root.'/cofrac2-application-update-0000000001', $this->root.'/cofrac2-application-update-0000000004');
    $plan = $this->cleanup->plan($this->now + 90 * 86400, fn () => true, fn () => false);
    expect($plan['remove'])->toBeEmpty()->and($plan['kept'])->toHaveCount(4)
        ->and(array_column($plan['kept'], 'reason'))->toContain('unrecognized_or_modified_package');
});
