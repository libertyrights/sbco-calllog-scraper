<?php
declare(strict_types=1);

// Server-side relay for the call log scraper on md-net.
// It only fetches pages from the San Bernardino Sheriff call log origin.
// Requests must carry the shared relay token (stored outside the web path).

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const CALLLOG_FETCH_RUNTIME_DIR = __DIR__ . '/runtime/calllog-fetch';
const CALLLOG_FETCH_TOKEN_PATH = CALLLOG_FETCH_RUNTIME_DIR . '/token.txt';
const CALLLOG_FETCH_ALLOWED_HOST = 'mediasummary.shr.sbcounty.gov';

function calllog_fetch_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        calllog_fetch_response(405, ['ok' => false, 'error' => 'POST required']);
    }

    $expected = trim((string) @file_get_contents(CALLLOG_FETCH_TOKEN_PATH));
    $provided = trim((string) ($_SERVER['HTTP_X_RELAY_TOKEN'] ?? ''));
    if ($expected === '') {
        calllog_fetch_response(500, ['ok' => false, 'error' => 'Relay token is not configured']);
    }
    if ($provided === '' || !hash_equals($expected, $provided)) {
        calllog_fetch_response(403, ['ok' => false, 'error' => 'Forbidden']);
    }

    $raw = (string) file_get_contents('php://input');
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

    if (!is_dir(CALLLOG_FETCH_RUNTIME_DIR)) {
        @mkdir(CALLLOG_FETCH_RUNTIME_DIR, 0775, true);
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
