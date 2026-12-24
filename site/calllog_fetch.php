<?php
declare(strict_types=1);

// Server-side relay for the call log scraper on md-net.
// It only fetches pages from the San Bernardino Sheriff call log origin.
// Auth: client IP allowlist + shared relay token (stored outside the web path)
// + a small per-IP request rate limit.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const CALLLOG_FETCH_RUNTIME_DIR = __DIR__ . '/runtime/calllog-fetch';
const CALLLOG_FETCH_TOKEN_PATH = CALLLOG_FETCH_RUNTIME_DIR . '/token.txt';
const CALLLOG_FETCH_ALLOWED_IPS_PATH = CALLLOG_FETCH_RUNTIME_DIR . '/allowed-ips.txt';
const CALLLOG_FETCH_ALLOWED_HOST = 'mediasummary.shr.sbcounty.gov';
const CALLLOG_FETCH_MAX_BODY_BYTES = 1048576;
const CALLLOG_FETCH_RATE_LIMIT = 240;
const CALLLOG_FETCH_RATE_WINDOW_SECONDS = 60;

function calllog_fetch_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function calllog_fetch_read_lines(string $path): array
{
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $out = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line !== '' && $line[0] !== '#') {
            $out[] = $line;
        }
    }
    return $out;
}

function calllog_fetch_check_rate_limit(string $ip, string $dir): bool
{
    $path = $dir . '/ratelimit-' . md5($ip) . '.json';
    $handle = @fopen($path, 'c+');
    if ($handle === false) {
        return true;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return true;
    }
    $raw = stream_get_contents($handle);
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        $data = [];
    }
    $now = time();
    $windowStart = (int) ($data['window_start'] ?? 0);
    $count = (int) ($data['count'] ?? 0);
    if ($windowStart <= 0 || ($now - $windowStart) >= CALLLOG_FETCH_RATE_WINDOW_SECONDS) {
        $windowStart = $now;
        $count = 0;
    }
    if ($count >= CALLLOG_FETCH_RATE_LIMIT) {
        flock($handle, LOCK_UN);
        fclose($handle);
        return false;
    }
    $count++;
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode(['window_start' => $windowStart, 'count' => $count]));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    return true;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        calllog_fetch_response(405, ['ok' => false, 'error' => 'POST required']);
    }

    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ip === '') {
        calllog_fetch_response(403, ['ok' => false, 'error' => 'Forbidden']);
    }
    $allowedIps = calllog_fetch_read_lines(CALLLOG_FETCH_ALLOWED_IPS_PATH);
    if (count($allowedIps) === 0) {
        calllog_fetch_response(500, ['ok' => false, 'error' => 'Relay allowlist is not configured']);
    }
    if (!in_array($ip, $allowedIps, true)) {
        calllog_fetch_response(403, ['ok' => false, 'error' => 'Forbidden']);
    }

    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > CALLLOG_FETCH_MAX_BODY_BYTES) {
        calllog_fetch_response(413, ['ok' => false, 'error' => 'Request body too large']);
    }

    $expected = trim((string) @file_get_contents(CALLLOG_FETCH_TOKEN_PATH));
    $provided = trim((string) ($_SERVER['HTTP_X_RELAY_TOKEN'] ?? ''));
    if ($expected === '') {
        calllog_fetch_response(500, ['ok' => false, 'error' => 'Relay token is not configured']);
    }
    if ($provided === '') {
        calllog_fetch_response(401, ['ok' => false, 'error' => 'Missing relay token']);
    }
    if (!hash_equals($expected, $provided)) {
        calllog_fetch_response(403, ['ok' => false, 'error' => 'Forbidden']);
    }

    if (!is_dir(CALLLOG_FETCH_RUNTIME_DIR)) {
        @mkdir(CALLLOG_FETCH_RUNTIME_DIR, 0775, true);
    }
    if (!calllog_fetch_check_rate_limit($ip, CALLLOG_FETCH_RUNTIME_DIR)) {
        header('Retry-After: ' . CALLLOG_FETCH_RATE_WINDOW_SECONDS);
        calllog_fetch_response(429, ['ok' => false, 'error' => 'Rate limit exceeded']);
    }

    $raw = (string) file_get_contents('php://input', false, null, 0, CALLLOG_FETCH_MAX_BODY_BYTES + 1);
    if (strlen($raw) > CALLLOG_FETCH_MAX_BODY_BYTES) {
        calllog_fetch_response(413, ['ok' => false, 'error' => 'Request body too large']);
    }
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $url = trim((string) ($input['url'] ?? ''));
    $method = strtoupper(trim((string) ($input['method'] ?? 'GET')));
    $body = (string) ($input['body'] ?? '');
    $session = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($input['session'] ?? '')));
    if ($session === '') {
        $session = 'default';
    }
    if (!in_array($method, ['GET', 'POST'], true)) {
        calllog_fetch_response(400, ['ok' => false, 'error' => 'Method not allowed']);
    }

    $parts = parse_url($url);
    if (!is_array($parts)) {
        calllog_fetch_response(400, ['ok' => false, 'error' => 'Invalid URL']);
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($scheme !== 'https' || $host !== CALLLOG_FETCH_ALLOWED_HOST || isset($parts['port'])) {
        calllog_fetch_response(400, ['ok' => false, 'error' => 'URL not allowed']);
    }

    $cookiePath = CALLLOG_FETCH_RUNTIME_DIR . '/cookies-' . $session . '.txt';

    @set_time_limit(70);
    $ch = curl_init($url);
    if ($ch === false) {
        calllog_fetch_response(500, ['ok' => false, 'error' => 'Failed to initialize cURL']);
    }
    $headers = [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.9',
    ];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 55,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEJAR => $cookiePath,
        CURLOPT_COOKIEFILE => $cookiePath,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $body;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt_array($ch, $options);

    $started = microtime(true);
    $responseBody = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($responseBody === false) {
        calllog_fetch_response(502, ['ok' => false, 'error' => 'Upstream request failed: ' . $error]);
    }

    if (mt_rand(1, 100) === 1) {
        foreach (glob(CALLLOG_FETCH_RUNTIME_DIR . '/cookies-*.txt') ?: [] as $file) {
            if (is_file($file) && (time() - (int) filemtime($file)) > 7200) {
                @unlink($file);
            }
        }
        foreach (glob(CALLLOG_FETCH_RUNTIME_DIR . '/ratelimit-*.json') ?: [] as $file) {
            if (is_file($file) && (time() - (int) filemtime($file)) > 3600) {
                @unlink($file);
            }
        }
    }

    echo json_encode([
        'ok' => true,
        'status' => $status,
        'body' => (string) $responseBody,
        'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    calllog_fetch_response(500, ['ok' => false, 'error' => $e->getMessage()]);
}
