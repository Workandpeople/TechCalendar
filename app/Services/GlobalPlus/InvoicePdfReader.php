<?php

namespace App\Services\GlobalPlus;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

class InvoicePdfReader
{
    public function firstPage(string $directory, string $path): ?string
    {
        $binary = config('services.global_plus.pdftotext');
        if (! is_string($binary) || ! str_starts_with($binary, '/') || ! is_executable($binary)
            || ! function_exists('proc_open') || $path !== $directory.'/'.basename($path)) {
            return null;
        }

        $root = realpath(Storage::disk('local')->path(''));
        if (! $root || str_contains($path, "\0")) {
            return null;
        }
        $file = $root.'/'.$path;
        if (realpath($file) !== $file || ! is_file($file) || ! is_readable($file)) {
            return null;
        }
        try {
            if (filesize($file) > 15 * 1024 * 1024 || file_get_contents($file, false, null, 0, 5) !== '%PDF-') {
                return null;
            }
        } catch (\ErrorException) {
            // The invoice may have been removed between listing the files and opening it.
            return null;
        }

        $command = [$binary, '-q', '-layout', '-enc', 'UTF-8', '-f', '1', '-l', '1', '-nopgbrk', $file, '-'];
        if (PHP_OS_FAMILY === 'Linux') {
            if (! is_executable('/usr/bin/prlimit')) {
                return null;
            }
            $command = ['/usr/bin/prlimit', '--cpu=2', '--as=268435456', '--', ...$command];
        }

        // No shell, external API or persisted copy of the invoice text.
        $process = new Process($command, timeout: 3);
        $text = '';
        try {
            $process->disableOutput();
            $process->run(function (string $type, string $data) use (&$text, $process): void {
                if ($type === Process::OUT) {
                    $text .= $data;
                    if (strlen($text) > 128 * 1024) {
                        $process->stop(0);
                    }
                }
            });
        } catch (ExceptionInterface) {
            return null;
        }

        return $process->isSuccessful() && strlen($text) <= 128 * 1024 ? $text : null;
    }
}
