<?php

declare(strict_types=1);

/**
 * Spec V4.3.3 security gate, "secret scanning is clean": fails on
 * high-confidence credential patterns in versioned files (vendor/ excluded).
 * Same patterns as KC Console and KC CircuitBreaker.
 *
 * Usage: php tools/secret-scan.php [dir]   — exit 1 on any finding.
 *        php tools/secret-scan.php --self-test  — plants one synthetic key in a
 *        temporary directory and fails unless the scan finds exactly it.
 */

const PATTERNS = [
    'private key block' => '/-----BEGIN (?:RSA |EC |OPENSSH |DSA |PGP )?PRIVATE KEY-----/',
    'AWS access key id' => '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
    'GitHub token' => '/\bgh[pousr]_[A-Za-z0-9]{36,}\b/',
    'Slack token' => '/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/',
    'Stripe live key' => '/\b[sr]k_live_[A-Za-z0-9]{20,}\b/',
    'Google API key' => '/\bAIza[0-9A-Za-z_\-]{35}\b/',
    'Packagist token' => '/\bpkg_[A-Za-z0-9]{40,}\b/',
];

/** @return list<string> */
function scan(string $root): array
{
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file): bool => !in_array($file->getFilename(), ['vendor', '.git', '.phpunit.cache'], true),
    ));
    $findings = [];
    foreach ($files as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getSize() > 1_000_000) {
            continue;
        }
        $text = (string) file_get_contents($file->getPathname());
        foreach (PATTERNS as $label => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $findings[] = substr($file->getPathname(), strlen($root) + 1) . ": {$label}";
            }
        }
    }

    return $findings;
}

if (($argv[1] ?? null) === '--self-test') {
    $dir = sys_get_temp_dir() . '/secret-scan-' . bin2hex(random_bytes(4));
    mkdir($dir);
    // Built at run time so this file never contains a key-shaped literal.
    file_put_contents("{$dir}/planted.env", 'AWS_ACCESS_KEY_ID=' . 'AKIA' . str_repeat('Q', 16) . "\n");
    $findings = scan($dir);
    unlink("{$dir}/planted.env");
    rmdir($dir);
    $ok = $findings === ['planted.env: AWS access key id'];
    echo $ok ? "secret-scan self-test: 1 of 1 planted key found\n" : "secret-scan self-test: FAILED\n";
    exit($ok ? 0 : 1);
}

$root = realpath($argv[1] ?? dirname(__DIR__)) ?: dirname(__DIR__);
$findings = scan($root);
foreach ($findings as $finding) {
    fwrite(STDERR, "secret: {$finding}\n");
}
echo $findings === [] ? "secret-scan: clean\n" : 'secret-scan: ' . count($findings) . " finding(s)\n";
exit($findings === [] ? 0 : 1);
