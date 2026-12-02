<?php
// CLI only. Avoid passing shell glob patterns through Windows PowerShell.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root=dirname(__DIR__);
$files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$failed=0;
$count=0;
foreach ($files as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') continue;
    $count++;
    passthru(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file->getPathname()), $code);
    if ($code !== 0) $failed++;
}
echo "PHP lint: $count files, $failed failures".PHP_EOL;
exit($count > 0 && $failed === 0 ? 0 : 1);
