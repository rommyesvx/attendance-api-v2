<?php

function getEnvValue($key, $default = null)
{
    if (isset($GLOBALS['env']) && is_array($GLOBALS['env']) && array_key_exists($key, $GLOBALS['env'])) {
        return $GLOBALS['env'][$key];
    }
    $val = getenv($key);
    return $val !== false ? $val : $default;
}

function getEnvBool($key, $default = false)
{
    $val = getEnvValue($key, null);
    if ($val === null || $val === '') {
        return $default;
    }
    if (is_bool($val)) {
        return $val;
    }
    $normalized = strtolower(trim((string)$val));
    if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
        return false;
    }
    return $default;
}

function getSecurityHeadersNormalized()
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $normalized = [];
    if (is_array($headers)) {
        foreach ($headers as $key => $value) {
            $normalized[strtolower($key)] = trim((string)$value);
        }
    }

    $serverMap = [
        'x-api-key' => ['HTTP_X_API_KEY', 'REDIRECT_HTTP_X_API_KEY'],
        'x-timestamp' => ['HTTP_X_TIMESTAMP', 'REDIRECT_HTTP_X_TIMESTAMP'],
        'x-signature' => ['HTTP_X_SIGNATURE', 'REDIRECT_HTTP_X_SIGNATURE'],
        'accept' => ['HTTP_ACCEPT'],
        'sec-fetch-mode' => ['HTTP_SEC_FETCH_MODE'],
        'sec-fetch-dest' => ['HTTP_SEC_FETCH_DEST'],
        'origin' => ['HTTP_ORIGIN'],
    ];

    foreach ($serverMap as $headerName => $serverKeys) {
        if (!isset($normalized[$headerName]) || $normalized[$headerName] === '') {
            foreach ($serverKeys as $serverKey) {
                if (!empty($_SERVER[$serverKey])) {
                    $normalized[$headerName] = trim((string)$_SERVER[$serverKey]);
                    break;
                }
            }
        }
    }

    return $normalized;
}

function sendSecurityError($httpCode, $message)
{
    http_response_code($httpCode);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'status' => 'error',
        'message' => $message,
        'data' => null
    ]);
    exit();
}

function applySecurityResponseHeaders()
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

function applyCorsPolicy()
{
    $allowedRaw = trim((string)getEnvValue('ALLOWED_ORIGINS', ''));
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));

    if ($allowedRaw === '' || $allowedRaw === '*') {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, X-Device-UUID, X-App-Version, X-App-Platform, X-Api-Key, X-Timestamp, X-Signature');
    } elseif ($origin !== '') {
        $allowedList = array_filter(array_map('trim', explode(',', $allowedRaw)));
        if (in_array($origin, $allowedList, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
            header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, X-Device-UUID, X-App-Version, X-App-Platform, X-Api-Key, X-Timestamp, X-Signature');
        }
    }

    if (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'OPTIONS') {
        http_response_code(204);
        exit();
    }
}

function isBrowserNavigationRequest($headers)
{
    $secFetchMode = strtolower($headers['sec-fetch-mode'] ?? '');
    $secFetchDest = strtolower($headers['sec-fetch-dest'] ?? '');
    $accept = strtolower($headers['accept'] ?? '');

    if ($secFetchMode === 'navigate' || $secFetchDest === 'document') {
        return true;
    }

    if (strpos($accept, 'text/html') !== false && strpos($accept, 'application/json') === false) {
        return true;
    }

    return false;
}

function verifyApiKeyHeader($headers)
{
    $expectedKey = trim((string)getEnvValue('API_KEY', ''));
    if ($expectedKey === '') {
        return true;
    }

    $providedKey = $headers['x-api-key'] ?? '';
    if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        return false;
    }

    return true;
}

function verifyHmacSignature($headers, $rawBody = null)
{
    $secret = trim((string)getEnvValue('HMAC_SECRET', ''));
    if ($secret === '') {
        return true;
    }

    $timestamp = $headers['x-timestamp'] ?? '';
    $signature = strtolower($headers['x-signature'] ?? '');

    if ($timestamp === '' || !ctype_digit($timestamp) || $signature === '') {
        return false;
    }

    $maxDrift = (int)getEnvValue('HMAC_MAX_DRIFT_SECONDS', 60);
    if ($maxDrift <= 0) {
        $maxDrift = 60;
    }

    if (abs(time() - (int)$timestamp) > $maxDrift) {
        return false;
    }

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($requestUri, PHP_URL_PATH) ?: '/';
    if ($rawBody === null) {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) {
            $rawBody = '';
        }
    }

    $bodyHash = hash('sha256', $rawBody);
    $payload = $method . "\n" . $path . "\n" . $timestamp . "\n" . $bodyHash;
    $expectedSignature = hash_hmac('sha256', $payload, $secret);

    return hash_equals($expectedSignature, $signature);
}

function enforceApiSecurity()
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $scriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_FILENAME'] ?? '');
    if (strpos($scriptPath, '/api/') === false) {
        return;
    }

    $headers = getSecurityHeadersNormalized();

    if (getEnvBool('BLOCK_BROWSER_REQUESTS', true) && isBrowserNavigationRequest($headers)) {
        sendSecurityError(403, 'Akses langsung melalui browser tidak diizinkan.');
    }

    if (getEnvBool('REQUIRE_API_KEY', false) && !verifyApiKeyHeader($headers)) {
        sendSecurityError(403, 'Akses ditolak: API Key tidak valid.');
    }

    if (getEnvBool('REQUIRE_HMAC_SIGNATURE', false) && !verifyHmacSignature($headers)) {
        sendSecurityError(403, 'Akses ditolak: Signature request tidak valid atau kedaluwarsa.');
    }
}

function enforceHttpMethod($allowedMethods)
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $allowed = array_map('strtoupper', (array)$allowedMethods);
    $current = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if (!in_array($current, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendSecurityError(405, 'Method not allowed');
    }
}

function getClientIpAddress()
{
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        return trim((string)$_SERVER['HTTP_CF_CONNECTING_IP']);
    }
    return trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

function enforceRateLimit($bucket, $maxAttempts = 15, $windowSeconds = 60)
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $ip = getClientIpAddress();
    $key = hash('sha256', $bucket . '|' . $ip);
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'attendance_api_rl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    $file = $dir . DIRECTORY_SEPARATOR . $key . '.json';
    $now = time();
    $timestamps = [];

    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return;
    }

    if (flock($fp, LOCK_EX)) {
        $content = stream_get_contents($fp);
        if ($content) {
            $decoded = json_decode($content, true);
            if (is_array($decoded)) {
                $timestamps = array_values(array_filter($decoded, function ($ts) use ($now, $windowSeconds) {
                    return is_int($ts) && ($now - $ts) < $windowSeconds;
                }));
            }
        }

        if (count($timestamps) >= $maxAttempts) {
            flock($fp, LOCK_UN);
            fclose($fp);
            header('Retry-After: ' . $windowSeconds);
            sendSecurityError(429, 'Terlalu banyak percobaan. Silakan coba lagi nanti.');
        }

        $timestamps[] = $now;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($timestamps));
        fflush($fp);
        flock($fp, LOCK_UN);
    }

    fclose($fp);
}

function formatServerErrorMessage($publicMessage, $exception = null)
{
    if ($exception instanceof Throwable) {
        error_log('[API Error] ' . $publicMessage . ': ' . $exception->getMessage());
    }
    if (getEnvBool('APP_DEBUG', false) && $exception instanceof Throwable) {
        return $publicMessage . ': ' . $exception->getMessage();
    }
    return $publicMessage;
}
