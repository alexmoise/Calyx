<?php
/**
 * Calyx Sync Mailbox — single-file front controller.
 *
 * A zero-knowledge store-and-forward relay for Calyx shared profiles.
 * It never sees plaintext content: batches and snapshots are opaque,
 * client-encrypted blobs; the manifest carries only public keys, role
 * and routing data needed for authorization, plus an optional opaque
 * `encryptedMeta` blob for anything else (e.g. display names) that the
 * server stores and relays but never reads.
 *
 * See README.md for installation, wire-format and the full security
 * model. See ../docs/sharing.md for the product-level design.
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// ---------------------------------------------------------------------
// 0. Bootstrap & config
// ---------------------------------------------------------------------

const APP_VERSION = 1;

/** @return never */
function fatalBoot(string $message): void
{
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'server_misconfigured', 'message' => $message]);
    exit;
}

if (!extension_loaded('sodium')) {
    fatalBoot('The sodium extension is required.');
}

// config.php lives one level ABOVE the web root (DOCUMENT_ROOT/../config.php), never inside it.
$docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
$configPath = $docRoot !== false ? dirname($docRoot) . DIRECTORY_SEPARATOR . 'config.php' : '';
if ($configPath === '' || !is_file($configPath)) {
    fatalBoot('config.php not found. Copy config.example.php to config.php one level above the web root.');
}
/** @var array<string,mixed> $cfg */
$cfg = require $configPath;

foreach (['data_dir', 'create_secret_hash', 'limits', 'retention_days', 'rate_limits'] as $key) {
    if (!array_key_exists($key, $cfg)) {
        fatalBoot("config.php is missing required key: {$key}");
    }
}

$DATA_DIR = rtrim((string)$cfg['data_dir'], '/\\');
if ($DATA_DIR === '' || !is_dir($DATA_DIR)) {
    if (!@mkdir($DATA_DIR, 0700, true) && !is_dir($DATA_DIR)) {
        fatalBoot('data_dir does not exist and could not be created: ' . $DATA_DIR);
    }
}
$DATA_DIR_REAL = realpath($DATA_DIR);
if ($DATA_DIR_REAL === false) {
    fatalBoot('data_dir could not be resolved: ' . $DATA_DIR);
}

$ALLOW_HTTP_LOCALHOST = (bool)($cfg['allow_http_localhost'] ?? false);
$LIMITS = $cfg['limits'];
$RETENTION_DAYS = max(1, (int)$cfg['retention_days']);
$RATE_LIMITS = $cfg['rate_limits'];

// ---------------------------------------------------------------------
// 1. Errors, headers, transport checks
// ---------------------------------------------------------------------

final class ApiError extends \RuntimeException
{
    public readonly int $status;
    public readonly string $errorCode;

    public function __construct(int $status, string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->status = $status;
        $this->errorCode = $errorCode;
    }
}

/** @return never */
function fail(int $status, string $code, string $message = ''): void
{
    throw new ApiError($status, $code, $message);
}

function respondJson(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
}

function respondBinary(int $status, string $bytes, array $extraHeaders = []): void
{
    http_response_code($status);
    header('Content-Type: application/octet-stream');
    header('Cache-Control: no-store');
    header('Content-Length: ' . strlen($bytes));
    foreach ($extraHeaders as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $bytes;
}

function respondError(int $status, string $code): void
{
    respondJson($status, ['error' => $code]);
}

function securityHeaders(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'");
    header('X-Frame-Options: DENY');
}

function corsHeaders(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Calyx-Key, X-Calyx-Ts, X-Calyx-Nonce, X-Calyx-Sig, X-Calyx-Device-Seq, X-Calyx-Snapshot-Seq');
    header('Access-Control-Expose-Headers: X-Calyx-Seq, X-Calyx-Snapshot-Seq, X-Calyx-Uploaded-At');
    header('Access-Control-Max-Age: 86400');
}

securityHeaders();
corsHeaders();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$isHttps = (
    (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
);
if (!$isHttps) {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $isLocalhost = (bool)preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/i', $host);
    if (!($ALLOW_HTTP_LOCALHOST && $isLocalhost)) {
        respondError(426, 'https_required');
        exit;
    }
} else {
    header('Strict-Transport-Security: max-age=15552000; includeSubDomains');
}

// ---------------------------------------------------------------------
// 2. Validation primitives
// ---------------------------------------------------------------------

const UUID_RE = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
const HEX64_RE = '/^[0-9a-f]{64}$/';
const PUBKEY_RE = '/^[A-Za-z0-9_-]{43}$/'; // unpadded base64url of 32 raw bytes

function isUuid(mixed $v): bool
{
    return is_string($v) && preg_match(UUID_RE, $v) === 1;
}

function normUuid(string $v): string
{
    return strtolower($v);
}

/** Decodes a base64url (no padding) public key, returns raw 32 bytes or null. */
function decodePubkey(mixed $v): ?string
{
    if (!is_string($v) || preg_match(PUBKEY_RE, $v) !== 1) {
        return null;
    }
    try {
        $bin = sodium_base642bin($v, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    } catch (\SodiumException) {
        return null;
    }
    return strlen($bin) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $bin : null;
}

function b64url(string $raw): string
{
    return sodium_bin2base64($raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
}

function readJsonBody(string $raw, int $maxDepth = 16): array
{
    if ($raw === '') {
        return [];
    }
    try {
        $data = json_decode($raw, true, $maxDepth, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        fail(400, 'invalid_json');
    }
    if (!is_array($data)) {
        fail(400, 'invalid_json');
    }
    return $data;
}

function readBodyCapped(int $maxBytes): string
{
    $declared = $_SERVER['CONTENT_LENGTH'] ?? null;
    if ($declared !== null && ctype_digit((string)$declared) && (int)$declared > $maxBytes) {
        fail(413, 'payload_too_large');
    }
    $stream = fopen('php://input', 'rb');
    if ($stream === false) {
        fail(400, 'invalid_body');
    }
    $data = '';
    $total = 0;
    while (!feof($stream)) {
        $chunk = fread($stream, 65536);
        if ($chunk === false) {
            break;
        }
        $total += strlen($chunk);
        if ($total > $maxBytes) {
            fclose($stream);
            fail(413, 'payload_too_large');
        }
        $data .= $chunk;
    }
    fclose($stream);
    return $data;
}

// ---------------------------------------------------------------------
// 3. Filesystem helpers (path safety, atomic writes, locking)
// ---------------------------------------------------------------------

function dataDir(): string
{
    global $DATA_DIR_REAL;
    return $DATA_DIR_REAL;
}

/**
 * Builds a path under the data dir from pre-validated path segments and
 * verifies the result cannot escape the data dir. Segments must already
 * be validated (UUID / hex / int) by the caller — this is defense in
 * depth, not the primary control.
 */
function safeJoin(string ...$segments): string
{
    $base = dataDir();
    $path = $base;
    foreach ($segments as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, '/') || str_contains($seg, '\\')) {
            fail(400, 'invalid_path_segment');
        }
        $path .= DIRECTORY_SEPARATOR . $seg;
    }
    return $path;
}

function ensureDir(string $dir): void
{
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        fail(500, 'storage_error');
    }
    $real = realpath($dir);
    if ($real === false || !str_starts_with($real, dataDir())) {
        fail(500, 'storage_error');
    }
}

function atomicWrite(string $path, string $contents): void
{
    ensureDir(dirname($path));
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(8));
    $fh = fopen($tmp, 'xb');
    if ($fh === false) {
        fail(500, 'storage_error');
    }
    fwrite($fh, $contents);
    fflush($fh);
    fclose($fh);
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        fail(500, 'storage_error');
    }
    @chmod($path, 0600);
}

function readFileOrNull(string $path): ?string
{
    if (!is_file($path)) {
        return null;
    }
    $data = @file_get_contents($path);
    return $data === false ? null : $data;
}

/**
 * Runs $fn while holding an exclusive lock scoped to one share. Unknown
 * shares are rejected (404) before touching the disk, unless $create is set.
 */
function withShareLock(string $shareId, callable $fn, bool $create = false): mixed
{
    if (!$create && !shareExists($shareId)) {
        fail(404, 'share_not_found');
    }
    $dir = safeJoin('shares', $shareId);
    ensureDir($dir);
    $lockPath = $dir . DIRECTORY_SEPARATOR . 'lock';
    $fh = fopen($lockPath, 'c');
    if ($fh === false) {
        fail(500, 'storage_error');
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        fail(503, 'locked');
    }
    try {
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function shareExists(string $shareId): bool
{
    return is_file(safeJoin('shares', $shareId, 'manifest.json'));
}

// ---------------------------------------------------------------------
// 4. Rate limiting & nonce replay protection
// ---------------------------------------------------------------------

function rateLimitBucketPath(string $bucket, string $key): string
{
    $hash = hash('sha256', $key);
    $dir = safeJoin('ratelimits', $bucket);
    ensureDir($dir);
    return $dir . DIRECTORY_SEPARATOR . $hash . '.json';
}

/** Fixed-window rate limiter. Throws 429 if the limit is exceeded. */
function enforceRateLimit(string $bucket, string $key, int $limit, int $windowSeconds): void
{
    $path = rateLimitBucketPath($bucket, $key);
    $fh = fopen($path, 'c+');
    if ($fh === false) {
        return; // fail open on filesystem issues rather than blocking all traffic
    }
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $now = time();
    $state = ['count' => 0, 'windowStart' => $now];
    if ($raw !== false && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['count'], $decoded['windowStart'])) {
            $state = $decoded;
        }
    }
    if ($now - (int)$state['windowStart'] >= $windowSeconds) {
        $state = ['count' => 0, 'windowStart' => $now];
    }
    $state['count'] = (int)$state['count'] + 1;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($state));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($state['count'] > $limit) {
        fail(429, 'rate_limited');
    }
}

/** Opportunistically (1 in 100 requests) deletes rate-limit buckets older than two of the longest windows. */
function pruneRateLimits(): void
{
    global $RATE_LIMITS;
    if (mt_rand(1, 100) !== 1) {
        return;
    }
    $cutoff = time() - 2 * (int)max(array_column($RATE_LIMITS, 1));
    foreach (glob(safeJoin('ratelimits') . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
        if (($mtime = @filemtime($f)) !== false && $mtime < $cutoff) {
            @unlink($f);
        }
    }
}

function clientIp(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

/** Rejects replayed (method,key,nonce) tuples within the freshness window. */
function enforceNonce(string $authKey, string $nonce, int $windowSeconds = 300): void
{
    if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce)) {
        fail(400, 'invalid_nonce');
    }
    $dir = safeJoin('nonces', hash('sha256', $authKey));
    ensureDir($dir);
    $path = $dir . DIRECTORY_SEPARATOR . hash('sha256', $nonce) . '.touch';
    $fh = @fopen($path, 'xb');
    if ($fh === false) {
        fail(401, 'replayed_request');
    }
    fclose($fh);

    // Bounded opportunistic prune of this device's own nonce directory.
    static $pruned = [];
    $dirHash = hash('sha256', $authKey);
    if (!isset($pruned[$dirHash]) && mt_rand(1, 20) === 1) {
        $pruned[$dirHash] = true;
        $cutoff = time() - ($windowSeconds * 2);
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.touch') ?: [] as $f) {
            if (($mtime = @filemtime($f)) !== false && $mtime < $cutoff) {
                @unlink($f);
            }
        }
    }
}

// ---------------------------------------------------------------------
// 5. Request signature verification
// ---------------------------------------------------------------------

/**
 * Canonical string signed by the client:
 *   METHOD \n PATH \n QUERY \n TS \n NONCE \n SHA256(BODY)-hex
 * PATH excludes query string; QUERY is the raw query string ('' if none).
 */
function canonicalSignedString(string $method, string $path, string $query, string $ts, string $nonce, string $body): string
{
    return implode("\n", [$method, $path, $query, $ts, $nonce, hash('sha256', $body)]);
}

function requireFreshTimestamp(string $tsHeader): int
{
    if (!preg_match('/^\d{1,14}$/', $tsHeader)) {
        fail(400, 'invalid_timestamp');
    }
    $ts = (int)$tsHeader;
    $nowMs = (int)round(microtime(true) * 1000);
    if (abs($nowMs - $ts) > 300000) {
        fail(401, 'stale_request');
    }
    return $ts;
}

/**
 * Verifies an Ed25519-signed request against $manifest and returns the raw
 * 32-byte pubkey. The key from the X-Calyx-Key header must verify the
 * signature and be the owner or a device in $manifest before any nonce or
 * rate-limit state is written, so unauthenticated requests leave no files.
 */
function verifyEd25519Request(string $method, string $path, string $query, string $body, array $manifest): string
{
    $pubkeyB64 = $_SERVER['HTTP_X_CALYX_KEY'] ?? '';
    $ts = $_SERVER['HTTP_X_CALYX_TS'] ?? '';
    $nonce = $_SERVER['HTTP_X_CALYX_NONCE'] ?? '';
    $sigB64 = $_SERVER['HTTP_X_CALYX_SIG'] ?? '';

    $pubkey = decodePubkey($pubkeyB64);
    if ($pubkey === null) {
        fail(401, 'invalid_key');
    }
    requireFreshTimestamp($ts);
    if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/', $sigB64)) {
        fail(401, 'invalid_signature');
    }
    try {
        $sig = sodium_base642bin($sigB64, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    } catch (\SodiumException) {
        fail(401, 'invalid_signature');
    }
    if (strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
        fail(401, 'invalid_signature');
    }
    $message = canonicalSignedString($method, $path, $query, $ts, $nonce, $body);
    if (!sodium_crypto_sign_verify_detached($sig, $message, $pubkey)) {
        fail(401, 'bad_signature');
    }
    resolveSigner($manifest, $pubkey);
    enforceNonce($pubkeyB64, $nonce);
    enforceRateLimit('general', $pubkeyB64, $GLOBALS['RATE_LIMITS']['general'][0], $GLOBALS['RATE_LIMITS']['general'][1]);
    return $pubkey;
}

// ---------------------------------------------------------------------
// 6. Manifest helpers
// ---------------------------------------------------------------------

function manifestPath(string $shareId): string
{
    return safeJoin('shares', $shareId, 'manifest.json');
}

function loadManifest(string $shareId): array
{
    $raw = readFileOrNull(manifestPath($shareId));
    if ($raw === null) {
        fail(404, 'share_not_found');
    }
    $m = json_decode($raw, true);
    if (!is_array($m)) {
        fail(500, 'storage_error');
    }
    return $m;
}

/** Validates the structural shape of a manifest. Returns normalized array. */
function validateManifestShape(array $m, string $expectedShareId): array
{
    if (!isUuid($m['shareId'] ?? null) || normUuid((string)$m['shareId']) !== $expectedShareId) {
        fail(400, 'invalid_manifest');
    }
    if (!isset($m['epoch']) || !is_int($m['epoch']) || $m['epoch'] < 1) {
        fail(400, 'invalid_manifest');
    }
    if (!isset($m['version']) || !is_int($m['version']) || $m['version'] < 1) {
        fail(400, 'invalid_manifest');
    }
    $ownerPub = decodePubkey($m['ownerPub'] ?? null);
    if ($ownerPub === null) {
        fail(400, 'invalid_manifest');
    }
    if (!isset($m['members']) || !is_array($m['members']) || count($m['members']) < 1 || count($m['members']) > 50) {
        fail(400, 'invalid_manifest');
    }
    $deviceIds = [];
    $ownerCount = 0;
    foreach ($m['members'] as $member) {
        if (!is_array($member) || !isUuid($member['memberId'] ?? null)) {
            fail(400, 'invalid_manifest');
        }
        $role = $member['role'] ?? null;
        if ($role !== 'owner' && $role !== 'member') {
            fail(400, 'invalid_manifest');
        }
        if ($role === 'owner') {
            $ownerCount++;
        }
        if (!isset($member['devices']) || !is_array($member['devices']) || count($member['devices']) < 1 || count($member['devices']) > 20) {
            fail(400, 'invalid_manifest');
        }
        foreach ($member['devices'] as $device) {
            if (!is_array($device) || !isUuid($device['deviceId'] ?? null)) {
                fail(400, 'invalid_manifest');
            }
            if (decodePubkey($device['signPub'] ?? null) === null || decodePubkey($device['kexPub'] ?? null) === null) {
                fail(400, 'invalid_manifest');
            }
            $deviceIds[] = normUuid((string)$device['deviceId']);
        }
    }
    if ($ownerCount !== 1) {
        fail(400, 'invalid_manifest');
    }
    if (count($deviceIds) !== count(array_unique($deviceIds))) {
        fail(400, 'invalid_manifest');
    }
    if (!isset($m['wraps']) || !is_array($m['wraps'])) {
        fail(400, 'invalid_manifest');
    }
    foreach ($m['wraps'] as $deviceId => $wrap) {
        if (!in_array(normUuid((string)$deviceId), $deviceIds, true) || !is_string($wrap) || strlen($wrap) > 4096) {
            fail(400, 'invalid_manifest');
        }
    }
    if (isset($m['encryptedMeta']) && (!is_string($m['encryptedMeta']) || strlen($m['encryptedMeta']) > 65536)) {
        fail(400, 'invalid_manifest');
    }
    return $m;
}

/** @return array{0:string,1:?string,2:?string} [role, memberId, deviceId] or fails. */
function resolveSigner(array $manifest, string $pubkeyRaw): array
{
    $pubkeyB64Raw = b64url($pubkeyRaw);
    $ownerPub = decodePubkey($manifest['ownerPub']);
    if ($ownerPub !== null && hash_equals($ownerPub, $pubkeyRaw)) {
        return ['owner', null, null];
    }
    foreach ($manifest['members'] as $member) {
        foreach ($member['devices'] as $device) {
            $signPub = decodePubkey($device['signPub']);
            if ($signPub !== null && hash_equals($signPub, $pubkeyRaw)) {
                return ['device', normUuid((string)$member['memberId']), normUuid((string)$device['deviceId'])];
            }
        }
    }
    fail(403, 'unknown_signer');
}

function requireOwnerSigner(array $manifest, string $pubkeyRaw): void
{
    [$role] = resolveSigner($manifest, $pubkeyRaw);
    if ($role !== 'owner') {
        fail(403, 'owner_required');
    }
}

// ---------------------------------------------------------------------
// 7. Route handlers
// ---------------------------------------------------------------------

/** POST /shares: gated by the create secret, then self-signed by the manifest's owner key. */
function handleCreateShare(string $method, string $path, string $query, string $rawBody): void
{
    global $cfg, $RATE_LIMITS;
    enforceRateLimit('create', clientIp(), $RATE_LIMITS['create'][0], $RATE_LIMITS['create'][1]);

    $body = readJsonBody($rawBody);
    $secret = $body['createSecret'] ?? '';
    if (!is_string($secret) || $secret === '' || !password_verify($secret, (string)$cfg['create_secret_hash'])) {
        fail(403, 'create_secret_invalid');
    }
    $m = $body['manifest'] ?? null;
    if (!is_array($m) || !isUuid($m['shareId'] ?? null)) {
        fail(400, 'invalid_manifest');
    }
    $shareId = normUuid((string)$m['shareId']);
    $manifest = validateManifestShape($m, $shareId);
    if ((int)$manifest['version'] !== 1 || (int)$manifest['epoch'] !== 1) {
        fail(400, 'invalid_manifest');
    }
    // The signing key must be the owner key itself (checked before any nonce is written).
    if (!hash_equals((string)$manifest['ownerPub'], (string)($_SERVER['HTTP_X_CALYX_KEY'] ?? ''))) {
        fail(403, 'owner_required');
    }
    verifyEd25519Request($method, $path, $query, $rawBody, $manifest);

    try {
        withShareLock($shareId, function () use ($shareId, $manifest, $cfg) {
            if (shareExists($shareId)) {
                fail(409, 'share_exists');
            }
            // Only shares with a manifest count; empty directories never use up capacity.
            $existing = glob(safeJoin('shares') . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'manifest.json') ?: [];
            if (count($existing) >= (int)$cfg['limits']['max_shares']) {
                fail(507, 'capacity_exceeded');
            }
            atomicWrite(manifestPath($shareId), json_encode($manifest, JSON_UNESCAPED_SLASHES));
        }, true);
    } catch (ApiError $e) {
        // The lock is released by now; drop the directory it created if no share came of it.
        if (!shareExists($shareId)) {
            rrmdir(safeJoin('shares', $shareId));
        }
        throw $e;
    }

    respondJson(201, ['shareId' => $shareId, 'version' => 1, 'epoch' => 1]);
}

function handleGetManifest(string $shareId, string $pubkeyRaw): void
{
    $manifest = loadManifest($shareId);
    resolveSigner($manifest, $pubkeyRaw); // must be a known device or owner
    respondJson(200, $manifest);
}

function handlePutManifest(string $shareId, string $pubkeyRaw, string $rawBody): void
{
    $body = readJsonBody($rawBody);
    if (!isset($body['manifest']) || !is_array($body['manifest'])) {
        fail(400, 'invalid_manifest');
    }
    $newManifest = validateManifestShape($body['manifest'], $shareId);

    withShareLock($shareId, function () use ($shareId, $pubkeyRaw, $newManifest) {
        $current = loadManifest($shareId);
        requireOwnerSigner($current, $pubkeyRaw);
        $newOwnerPub = decodePubkey($newManifest['ownerPub']);
        $curOwnerPub = decodePubkey($current['ownerPub']);
        if ($newOwnerPub === null || $curOwnerPub === null || !hash_equals($curOwnerPub, $newOwnerPub)) {
            fail(403, 'owner_key_immutable');
        }
        if ((int)$newManifest['version'] <= (int)$current['version']) {
            fail(409, 'version_conflict');
        }
        if ((int)$newManifest['epoch'] < (int)$current['epoch']) {
            fail(400, 'epoch_regression');
        }
        atomicWrite(manifestPath($shareId), json_encode($newManifest, JSON_UNESCAPED_SLASHES));
    });

    respondJson(200, ['version' => $newManifest['version'], 'epoch' => $newManifest['epoch']]);
}

function nextGlobalSeq(string $shareId): int
{
    $path = safeJoin('shares', $shareId, 'seq.counter');
    $current = (int)(readFileOrNull($path) ?? '0');
    $next = $current + 1;
    atomicWrite($path, (string)$next);
    return $next;
}

function handlePostBatch(string $shareId, string $pubkeyRaw, string $rawBody): void
{
    global $LIMITS;
    if (strlen($rawBody) > $LIMITS['max_batch_bytes'] || $rawBody === '') {
        fail(413, 'payload_too_large');
    }
    $deviceSeqHeader = $_SERVER['HTTP_X_CALYX_DEVICE_SEQ'] ?? '';
    if (!preg_match('/^\d{1,19}$/', $deviceSeqHeader)) {
        fail(400, 'invalid_device_seq');
    }
    $deviceSeq = (int)$deviceSeqHeader;

    $result = withShareLock($shareId, function () use ($shareId, $pubkeyRaw, $rawBody, $deviceSeq, $LIMITS) {
        $manifest = loadManifest($shareId);
        [, , $deviceId] = resolveSigner($manifest, $pubkeyRaw);
        if ($deviceId === null) {
            fail(403, 'owner_key_cannot_post_batches');
        }

        $quota = (int)$LIMITS['share_quota_bytes'];
        $used = shareStorageBytes($shareId);
        if ($used + strlen($rawBody) > $quota) {
            fail(507, 'quota_exceeded');
        }

        $indexPath = safeJoin('shares', $shareId, 'devindex', $deviceId . '.json');
        $index = [];
        if (($raw = readFileOrNull($indexPath)) !== null) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $index = $decoded;
            }
        }
        $key = (string)$deviceSeq;
        if (isset($index[$key])) {
            return ['seq' => (int)$index[$key], 'duplicate' => true];
        }

        $globalSeq = nextGlobalSeq($shareId);
        $batchDir = safeJoin('shares', $shareId, 'batches');
        ensureDir($batchDir);
        $base = $batchDir . DIRECTORY_SEPARATOR . str_pad((string)$globalSeq, 12, '0', STR_PAD_LEFT);
        atomicWrite($base . '.bin', $rawBody);
        atomicWrite($base . '.json', json_encode([
            'seq' => $globalSeq,
            'deviceId' => $deviceId,
            'deviceSeq' => $deviceSeq,
            'bytes' => strlen($rawBody),
            'receivedAt' => (int)round(microtime(true) * 1000),
        ], JSON_UNESCAPED_SLASHES));

        $index[$key] = $globalSeq;
        if (count($index) > 200000) {
            // Bound index growth for extremely long-lived devices; oldest
            // entries are safe to drop once GC has already reclaimed them.
            $index = array_slice($index, -100000, null, true);
        }
        atomicWrite($indexPath, json_encode($index));

        return ['seq' => $globalSeq, 'duplicate' => false];
    });

    header('X-Calyx-Seq: ' . $result['seq']);
    respondJson($result['duplicate'] ? 200 : 201, ['seq' => $result['seq']]);
}

function shareStorageBytes(string $shareId): int
{
    $dir = safeJoin('shares', $shareId);
    $total = 0;
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        /** @var \SplFileInfo $file */
        if ($file->isFile()) {
            $total += $file->getSize();
        }
    }
    return $total;
}

function handleGetBatches(string $shareId, string $pubkeyRaw): void
{
    $manifest = loadManifest($shareId);
    resolveSigner($manifest, $pubkeyRaw);

    $since = (int)($_GET['since'] ?? 0);
    if ($since < 0) {
        $since = 0;
    }
    $limit = (int)($_GET['limit'] ?? 100);
    $limit = max(1, min(500, $limit));

    $batchDir = safeJoin('shares', $shareId, 'batches');
    $files = is_dir($batchDir) ? (glob($batchDir . DIRECTORY_SEPARATOR . '*.json') ?: []) : [];
    sort($files, SORT_STRING);

    $out = [];
    $lastSeq = $since;
    foreach ($files as $metaPath) {
        $meta = json_decode((string)readFileOrNull($metaPath), true);
        if (!is_array($meta) || (int)$meta['seq'] <= $since) {
            continue;
        }
        $binPath = substr($metaPath, 0, -5) . '.bin';
        $data = readFileOrNull($binPath);
        if ($data === null) {
            continue;
        }
        $out[] = [
            'seq' => (int)$meta['seq'],
            'deviceId' => $meta['deviceId'],
            'deviceSeq' => (int)$meta['deviceSeq'],
            'bytes' => (int)$meta['bytes'],
            'receivedAt' => (int)$meta['receivedAt'],
            'data' => base64_encode($data),
        ];
        $lastSeq = (int)$meta['seq'];
        if (count($out) >= $limit) {
            break;
        }
    }

    respondJson(200, ['batches' => $out, 'cursor' => $lastSeq]);
}

function handlePostAck(string $shareId, string $pubkeyRaw, string $rawBody): void
{
    $manifest = loadManifest($shareId);
    [, , $deviceId] = resolveSigner($manifest, $pubkeyRaw);
    if ($deviceId === null) {
        fail(403, 'owner_key_cannot_ack');
    }
    $body = readJsonBody($rawBody);
    $cursor = $body['cursor'] ?? null;
    if (!is_int($cursor) || $cursor < 0) {
        fail(400, 'invalid_cursor');
    }
    $path = safeJoin('shares', $shareId, 'acks', $deviceId . '.json');
    atomicWrite($path, json_encode(['cursor' => $cursor, 'updatedAt' => time()]));
    respondJson(200, ['ok' => true]);
}

function handlePutSnapshot(string $shareId, string $pubkeyRaw, string $rawBody): void
{
    global $LIMITS;
    if (strlen($rawBody) > $LIMITS['max_snapshot_bytes'] || $rawBody === '') {
        fail(413, 'payload_too_large');
    }
    $coversUpToHeader = $_SERVER['HTTP_X_CALYX_SNAPSHOT_SEQ'] ?? '';
    if (!preg_match('/^\d{1,19}$/', $coversUpToHeader)) {
        fail(400, 'invalid_snapshot_seq');
    }

    withShareLock($shareId, function () use ($shareId, $pubkeyRaw, $rawBody, $coversUpToHeader, $LIMITS) {
        $manifest = loadManifest($shareId);
        [, , $deviceId] = resolveSigner($manifest, $pubkeyRaw);
        if ($deviceId === null) {
            fail(403, 'owner_key_cannot_snapshot');
        }
        $quota = (int)$LIMITS['share_quota_bytes'];
        $used = shareStorageBytes($shareId) - (int)(readFileOrNull(safeJoin('shares', $shareId, 'snapshot.meta.json')) !== null
            ? (json_decode((string)readFileOrNull(safeJoin('shares', $shareId, 'snapshot.meta.json')), true)['bytes'] ?? 0)
            : 0);
        if ($used + strlen($rawBody) > $quota) {
            fail(507, 'quota_exceeded');
        }
        atomicWrite(safeJoin('shares', $shareId, 'snapshot.bin'), $rawBody);
        atomicWrite(safeJoin('shares', $shareId, 'snapshot.meta.json'), json_encode([
            'coversUpToSeq' => (int)$coversUpToHeader,
            'uploadedBy' => $deviceId,
            'uploadedAt' => time(),
            'bytes' => strlen($rawBody),
        ]));
    });

    respondJson(200, ['ok' => true]);
}

function handleGetSnapshot(string $shareId, string $pubkeyRaw): void
{
    $manifest = loadManifest($shareId);
    resolveSigner($manifest, $pubkeyRaw);

    $data = readFileOrNull(safeJoin('shares', $shareId, 'snapshot.bin'));
    $metaRaw = readFileOrNull(safeJoin('shares', $shareId, 'snapshot.meta.json'));
    if ($data === null || $metaRaw === null) {
        fail(404, 'no_snapshot');
    }
    $meta = json_decode($metaRaw, true);
    respondBinary(200, $data, [
        'X-Calyx-Snapshot-Seq' => (string)($meta['coversUpToSeq'] ?? 0),
        'X-Calyx-Uploaded-At' => (string)($meta['uploadedAt'] ?? 0),
    ]);
}

function handlePostInvite(string $shareId, string $pubkeyRaw, string $rawBody): void
{
    withShareLock($shareId, function () use ($shareId, $pubkeyRaw, $rawBody) {
        $manifest = loadManifest($shareId);
        requireOwnerSigner($manifest, $pubkeyRaw);

        $body = readJsonBody($rawBody);
        $hash = $body['secretHash'] ?? '';
        if (!is_string($hash) || preg_match(HEX64_RE, $hash) !== 1) {
            fail(400, 'invalid_invite');
        }
        $expiresIn = (int)($body['expiresInSeconds'] ?? 86400);
        $expiresIn = max(60, min(7 * 86400, $expiresIn));

        $invitesDir = safeJoin('shares', $shareId, 'invites');
        $existing = is_dir($invitesDir) ? (glob($invitesDir . DIRECTORY_SEPARATOR . '*.json') ?: []) : [];
        if (count($existing) >= 50) {
            fail(507, 'too_many_invites');
        }

        atomicWrite(
            $invitesDir . DIRECTORY_SEPARATOR . $hash . '.json',
            json_encode(['expiresAt' => time() + $expiresIn, 'used' => false])
        );
    });

    respondJson(201, ['ok' => true]);
}

function handlePostJoin(string $shareId, string $rawBody): void
{
    global $RATE_LIMITS, $LIMITS;
    enforceRateLimit('join', clientIp(), $RATE_LIMITS['join'][0], $RATE_LIMITS['join'][1]);

    if (strlen($rawBody) > $LIMITS['max_join_bytes']) {
        fail(413, 'payload_too_large');
    }
    $body = readJsonBody($rawBody);
    $secret = $body['secret'] ?? '';
    $deviceId = $body['deviceId'] ?? '';
    $signPub = $body['signPub'] ?? '';
    $kexPub = $body['kexPub'] ?? '';
    $requestedMemberId = $body['requestedMemberId'] ?? null;
    $hint = $body['encryptedHint'] ?? null;

    if (!is_string($secret) || strlen($secret) < 16 || strlen($secret) > 256) {
        fail(400, 'invalid_join');
    }
    if (!isUuid($deviceId) || decodePubkey($signPub) === null || decodePubkey($kexPub) === null) {
        fail(400, 'invalid_join');
    }
    if ($requestedMemberId !== null && !isUuid($requestedMemberId)) {
        fail(400, 'invalid_join');
    }
    if ($hint !== null && (!is_string($hint) || strlen($hint) > 8192)) {
        fail(400, 'invalid_join');
    }

    $hash = hash('sha256', $secret);

    withShareLock($shareId, function () use ($shareId, $hash, $deviceId, $signPub, $kexPub, $requestedMemberId, $hint) {
        $invitePath = safeJoin('shares', $shareId, 'invites', $hash . '.json');
        $invite = json_decode((string)readFileOrNull($invitePath), true);
        if (!is_array($invite) || $invite['used'] || (int)$invite['expiresAt'] < time()) {
            fail(403, 'invite_invalid_or_expired');
        }
        $invite['used'] = true;
        atomicWrite($invitePath, json_encode($invite));

        $joinsDir = safeJoin('shares', $shareId, 'joins');
        $existing = is_dir($joinsDir) ? (glob($joinsDir . DIRECTORY_SEPARATOR . '*.json') ?: []) : [];
        if (count($existing) >= 20) {
            fail(507, 'too_many_pending_joins');
        }

        $joinId = bin2hex(random_bytes(16));
        atomicWrite($joinsDir . DIRECTORY_SEPARATOR . $joinId . '.json', json_encode([
            'joinId' => $joinId,
            'deviceId' => normUuid((string)$deviceId),
            'signPub' => $signPub,
            'kexPub' => $kexPub,
            'requestedMemberId' => $requestedMemberId !== null ? normUuid((string)$requestedMemberId) : null,
            'encryptedHint' => $hint,
            'createdAt' => time(),
        ]));
    });

    respondJson(201, ['ok' => true]);
}

function handleGetJoins(string $shareId, string $pubkeyRaw): void
{
    $manifest = loadManifest($shareId);
    requireOwnerSigner($manifest, $pubkeyRaw);

    $knownDeviceIds = [];
    foreach ($manifest['members'] as $member) {
        foreach ($member['devices'] as $device) {
            $knownDeviceIds[] = normUuid((string)$device['deviceId']);
        }
    }

    $joinsDir = safeJoin('shares', $shareId, 'joins');
    $files = is_dir($joinsDir) ? (glob($joinsDir . DIRECTORY_SEPARATOR . '*.json') ?: []) : [];
    $out = [];
    foreach ($files as $f) {
        $join = json_decode((string)readFileOrNull($f), true);
        if (!is_array($join)) {
            continue;
        }
        if (in_array($join['deviceId'], $knownDeviceIds, true)) {
            @unlink($f); // already approved and present in the manifest
            continue;
        }
        $out[] = $join;
    }
    respondJson(200, ['joins' => $out]);
}

function handleDeleteJoins(string $shareId, string $pubkeyRaw): void
{
    $manifest = loadManifest($shareId);
    requireOwnerSigner($manifest, $pubkeyRaw);

    $joinId = $_GET['id'] ?? null;
    $joinsDir = safeJoin('shares', $shareId, 'joins');
    if ($joinId !== null) {
        if (!preg_match('/^[a-f0-9]{32}$/', (string)$joinId)) {
            fail(400, 'invalid_join_id');
        }
        @unlink($joinsDir . DIRECTORY_SEPARATOR . $joinId . '.json');
    } else {
        foreach (glob($joinsDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
            @unlink($f);
        }
    }
    respondJson(200, ['ok' => true]);
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        is_dir($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function handleDeleteShare(string $shareId, string $pubkeyRaw): void
{
    withShareLock($shareId, function () use ($shareId, $pubkeyRaw) {
        $manifest = loadManifest($shareId);
        requireOwnerSigner($manifest, $pubkeyRaw);
    });
    rrmdir(safeJoin('shares', $shareId));
    respondJson(200, ['ok' => true]);
}

// ---------------------------------------------------------------------
// 8. Garbage collection (bounded, opportunistic)
// ---------------------------------------------------------------------

function maybeGarbageCollect(string $shareId, int $retentionDays): void
{
    $gcPath = safeJoin('shares', $shareId, 'gc.json');
    $state = json_decode((string)readFileOrNull($gcPath), true);
    $lastRun = is_array($state) ? (int)($state['lastRunAt'] ?? 0) : 0;
    if (time() - $lastRun < 3600) {
        return;
    }
    atomicWrite($gcPath, json_encode(['lastRunAt' => time()]));

    $snapMeta = json_decode((string)readFileOrNull(safeJoin('shares', $shareId, 'snapshot.meta.json')), true);
    $snapshotCovers = is_array($snapMeta) ? (int)($snapMeta['coversUpToSeq'] ?? 0) : 0;

    $acksDir = safeJoin('shares', $shareId, 'acks');
    $minActiveAck = PHP_INT_MAX;
    $activeCutoff = time() - (30 * 86400);
    $anyActive = false;
    foreach (is_dir($acksDir) ? (glob($acksDir . DIRECTORY_SEPARATOR . '*.json') ?: []) : [] as $f) {
        $ack = json_decode((string)readFileOrNull($f), true);
        if (!is_array($ack) || (int)($ack['updatedAt'] ?? 0) < $activeCutoff) {
            continue;
        }
        $anyActive = true;
        $minActiveAck = min($minActiveAck, (int)($ack['cursor'] ?? 0));
    }
    $ackCutoff = $anyActive ? $minActiveAck : $snapshotCovers;
    $safeCutoff = min($snapshotCovers, $ackCutoff);

    $retentionCutoffMs = (time() - $retentionDays * 86400) * 1000;

    $batchDir = safeJoin('shares', $shareId, 'batches');
    foreach (is_dir($batchDir) ? (glob($batchDir . DIRECTORY_SEPARATOR . '*.json') ?: []) : [] as $metaPath) {
        $meta = json_decode((string)readFileOrNull($metaPath), true);
        if (!is_array($meta)) {
            continue;
        }
        $seq = (int)($meta['seq'] ?? 0);
        $receivedAt = (int)($meta['receivedAt'] ?? 0);
        if ($seq <= $safeCutoff || $receivedAt < $retentionCutoffMs) {
            @unlink($metaPath);
            @unlink(substr($metaPath, 0, -5) . '.bin');
        }
    }

    // Prune expired invites and stale join requests.
    foreach (glob(safeJoin('shares', $shareId, 'invites') . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
        $inv = json_decode((string)readFileOrNull($f), true);
        if (!is_array($inv) || (int)($inv['expiresAt'] ?? 0) < time()) {
            @unlink($f);
        }
    }
    foreach (glob(safeJoin('shares', $shareId, 'joins') . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
        $join = json_decode((string)readFileOrNull($f), true);
        if (!is_array($join) || (time() - (int)($join['createdAt'] ?? 0)) > 7 * 86400) {
            @unlink($f);
        }
    }
}

// ---------------------------------------------------------------------
// 9. Router
// ---------------------------------------------------------------------

/** Loads the share's manifest (404 if unknown) and verifies the signed request against it. */
function authenticate(string $shareId, string $method, string $path, string $query, string $body): string
{
    return verifyEd25519Request($method, $path, $query, $body, loadManifest($shareId));
}

function currentPath(): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';
    // Normalize relative to the script: supports an explicit script URL
    // (https://host/index.php/shares/...) and a script living in a
    // sub-directory (https://host/calyx-sync/shares/...).
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/index.php');
    $scriptDir = dirname($scriptName);
    if (str_starts_with($path, $scriptName)) {
        $path = substr($path, strlen($scriptName));
    } elseif ($scriptDir !== '/' && str_starts_with($path, $scriptDir)) {
        $path = substr($path, strlen($scriptDir));
    }
    return '/' . ltrim($path, '/');
}

function dispatch(): void
{
    global $LIMITS, $RETENTION_DAYS;

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = currentPath();
    $query = (string)($_SERVER['QUERY_STRING'] ?? '');

    if ($method === 'POST' && $path === '/shares') {
        handleCreateShare($method, $path, $query, readBodyCapped((int)$LIMITS['max_manifest_bytes'] + 4096));
        return;
    }

    if (preg_match('#^/shares/([0-9a-fA-F-]{36})/manifest$#', $path, $mm)) {
        $shareId = normUuid($mm[1]);
        $body = $method === 'PUT' ? readBodyCapped((int)$LIMITS['max_manifest_bytes'] + 4096) : '';
        $pubkey = authenticate($shareId, $method, $path, $query, $body);
        if ($method === 'GET') {
            handleGetManifest($shareId, $pubkey);
            return;
        }
        if ($method === 'PUT') {
            handlePutManifest($shareId, $pubkey, $body);
            maybeGarbageCollect($shareId, $RETENTION_DAYS);
            return;
        }
        fail(405, 'method_not_allowed');
    }

    if (preg_match('#^/shares/([0-9a-fA-F-]{36})/batches$#', $path, $mm)) {
        $shareId = normUuid($mm[1]);
        if ($method === 'POST') {
            $body = readBodyCapped((int)$LIMITS['max_batch_bytes'] + 4096);
            $pubkey = authenticate($shareId, $method, $path, $query, $body);
            handlePostBatch($shareId, $pubkey, $body);
            maybeGarbageCollect($shareId, $RETENTION_DAYS);
            return;
        }
        if ($method === 'GET') {
            $pubkey = authenticate($shareId, $method, $path, $query, '');
            handleGetBatches($shareId, $pubkey);
            return;
        }
        fail(405, 'method_not_allowed');
    }

    if (preg_match('#^/shares/([0-9a-fA-F-]{36})/ack$#', $path, $mm) && $method === 'POST') {
        $shareId = normUuid($mm[1]);
        $body = readBodyCapped(4096);
        $pubkey = authenticate($shareId, $method, $path, $query, $body);
        handlePostAck($shareId, $pubkey, $body);
        return;
    }

    if (preg_match('#^/shares/([0-9a-fA-F-]{36})/snapshot$#', $path, $mm)) {
        $shareId = normUuid($mm[1]);
        if ($method === 'PUT') {
            $body = readBodyCapped((int)$LIMITS['max_snapshot_bytes'] + 4096);
            $pubkey = authenticate($shareId, $method, $path, $query, $body);
            handlePutSnapshot($shareId, $pubkey, $body);
            return;
        }
        if ($method === 'GET') {
            $pubkey = authenticate($shareId, $method, $path, $query, '');
            handleGetSnapshot($shareId, $pubkey);
            return;
        }
        fail(405, 'method_not_allowed');
    }

    if (preg_match('#^/shares/([0-9a-fA-F-]{36})/invites$#', $path, $mm) && $method === 'POST') {
        $shareId = normUuid($mm[1]);
        $body = readBodyCapped(4096);
        $pubkey = authenticate($shareId, $method, $path, $query, $body);
        handlePostInvite($shareId, $pubkey, $body);
        return;
    }

    if (preg_match('#^/shares/([0-9a-fA-F-]{36})/joins$#', $path, $mm)) {
        $shareId = normUuid($mm[1]);
        if ($method === 'POST') {
            $body = readBodyCapped((int)$LIMITS['max_join_bytes'] + 1024);
            handlePostJoin($shareId, $body);
            return;
        }
        if ($method === 'GET') {
            $pubkey = authenticate($shareId, $method, $path, $query, '');
            handleGetJoins($shareId, $pubkey);
            return;
        }
        if ($method === 'DELETE') {
            $pubkey = authenticate($shareId, $method, $path, $query, '');
            handleDeleteJoins($shareId, $pubkey);
            return;
        }
        fail(405, 'method_not_allowed');
    }

    if (preg_match('#^/shares/([0-9a-fA-F-]{36})$#', $path, $mm) && $method === 'DELETE') {
        $shareId = normUuid($mm[1]);
        $pubkey = authenticate($shareId, $method, $path, $query, '');
        handleDeleteShare($shareId, $pubkey);
        return;
    }

    fail(404, 'not_found');
}

// ---------------------------------------------------------------------
// 10. Entry point
// ---------------------------------------------------------------------

try {
    enforceRateLimit('ip', clientIp(), $RATE_LIMITS['ip'][0], $RATE_LIMITS['ip'][1]);
    pruneRateLimits();
    dispatch();
} catch (ApiError $e) {
    respondError($e->status, $e->errorCode);
} catch (\Throwable $e) {
    error_log('[calyx-sync] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    respondError(500, 'internal_error');
}
