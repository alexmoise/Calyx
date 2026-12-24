<?php
// Recomputes the SHA-256 of the inline app script in index.html and writes it into the CSP meta tag.
// Usage: php tools/update-csp-hash.php
declare(strict_types=1);

$file = dirname(__DIR__) . '/index.html';
$html = file_get_contents($file);
if ($html === false) {
    fwrite(STDERR, "Cannot read index.html\n");
    exit(1);
}

// Browsers normalize CRLF to LF before hashing inline script text.
$norm = str_replace("\r\n", "\n", $html);
if (preg_match_all('#<script>(.*?)</script>#s', $norm, $m) !== 1) {
    fwrite(STDERR, "Expected exactly one attribute-less inline script, found " . count($m[1]) . "\n");
    exit(1);
}
$hash = 'sha256-' . base64_encode(hash('sha256', $m[1][0], true));

$count = 0;
$out = preg_replace("#(script-src ')sha256-[^']*(')#", '${1}' . $hash . '${2}', $html, 1, $count);
if ($count !== 1 || $out === null) {
    fwrite(STDERR, "CSP script-src hash placeholder not found\n");
    exit(1);
}
if ($out !== $html && file_put_contents($file, $out) === false) {
    fwrite(STDERR, "Cannot write index.html\n");
    exit(1);
}
echo $out === $html ? "CSP hash already current: $hash\n" : "CSP hash updated: $hash\n";
