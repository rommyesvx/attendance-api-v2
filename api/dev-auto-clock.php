<?php

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
date_default_timezone_set('Asia/Jakarta');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
    exit;
}

function loadDevEnv($path)
{
    $vars = [];
    if (!is_readable($path)) {
        return $vars;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return $vars;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || $trimmed[0] === '#' || $trimmed[0] === ';') {
            continue;
        }
        $pos = strpos($trimmed, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $pos));
        $value = trim(substr($trimmed, $pos + 1));
        if (
            strlen($value) >= 2 &&
            (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))
        ) {
            $value = substr($value, 1, -1);
        }
        $vars[$key] = $value;
    }

    return $vars;
}

function getHeaderValueCaseInsensitive($headerName)
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
    $redirectKey = 'REDIRECT_' . $serverKey;

    if (!empty($_SERVER[$serverKey])) {
        return trim((string) $_SERVER[$serverKey]);
    }
    if (!empty($_SERVER[$redirectKey])) {
        return trim((string) $_SERVER[$redirectKey]);
    }

    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            $target = strtolower($headerName);
            foreach ($headers as $key => $value) {
                if (strtolower($key) === $target) {
                    return trim((string) $value);
                }
            }
        }
    }

    return '';
}

function getRequestInput()
{
    $rawBody = file_get_contents('php://input');
    if (is_string($rawBody) && $rawBody !== '') {
        $json = json_decode($rawBody, true);
        if (is_array($json)) {
            return $json;
        }
    }

    return is_array($_POST) ? $_POST : [];
}

function extractDevSecret(array $input)
{
    $secret = getHeaderValueCaseInsensitive('X-Dev-Secret');
    if ($secret !== '') {
        return $secret;
    }

    $auth = getHeaderValueCaseInsensitive('Authorization');
    if ($auth !== '' && stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }

    if (!empty($input['secret'])) {
        return trim((string) $input['secret']);
    }

    return '';
}

$env = loadDevEnv(__DIR__ . '/../.env');
$input = getRequestInput();

// 1. Validasi Secret Key (Header X-Dev-Secret, Authorization Bearer, atau Body secret)
$expectedSecret = '9803f5f70fd164b02165e9386b1ce1ffb16b2fc7d226f46fa01b84c6ee7a48df';
$receivedSecret = extractDevSecret($input);

if ($expectedSecret === '' || !hash_equals($expectedSecret, $receivedSecret)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    exit;
}

// 2. Konfigurasi Database (otomatis membaca .env jika tersedia)
$host = $env['DB_HOST'] ?? '127.0.0.1';
$db = $env['DB_NAME'] ?? 'attendance-api-v2';
$user = $env['DB_USER'] ?? 'root';
$pass = $env['DB_PASS'] ?? '';
$charset = $env['DB_CHARSET'] ?? 'utf8mb4';

$myUserId = $env['DEV_AUTO_CLOCK_USER_ID'] ?? '3175082710030003';
$myDeviceUuid = 'IOS-DEV-SHORTCUT';
$latKantor = -6.2248120;
$lngKantor = 106.8012340;

if ($myUserId === '' || $myUserId === 'GANTI_USER_ID_ANDA') {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'User ID belum dikonfigurasi']);
    exit;
}

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=$charset", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $today = date('Y-m-d');
    $now = date('Y-m-d H:i:s');
    $weekday = (int) date('N');

    if ($weekday > 5) {
        echo json_encode(['success' => false, 'message' => 'Hari libur akhir pekan']);
        exit;
    }

    // Cek tabel hari libur
    $stmtH = $pdo->prepare("SELECT name FROM absensi_holidays WHERE `date` = :tgl LIMIT 1");
    $stmtH->execute([':tgl' => $today]);
    if ($h = $stmtH->fetch()) {
        echo json_encode(['success' => false, 'message' => 'Libur: ' . $h['name']]);
        exit;
    }

    // Jumat (weekday = 5) menggunakan KDM (Kerja Dari Manapun); Senin-Kamis menggunakan KDK
    $locationType = ($weekday === 5) ? 'KDM' : 'KDK';
    $lat = $latKantor;
    $lng = $lngKantor;

    if (
        $locationType === 'KDM' &&
        isset($input['latitude'], $input['longitude']) &&
        is_numeric($input['latitude']) &&
        is_numeric($input['longitude'])
    ) {
        $lat = (float) $input['latitude'];
        $lng = (float) $input['longitude'];
    }

    // Insert ke log (Trigger MySQL atau stored procedure sync ke absensi_attendances)
    $stmt = $pdo->prepare("
        INSERT INTO absensi_attendance_logs (
            user_id, shift_date, log_time, latitude, longitude, location_type, device_uuid
        ) VALUES (
            :uid, :shift_date, :log_time, :lat, :lng, :location_type, :device_uuid
        )
    ");
    $stmt->execute([
        ':uid' => $myUserId,
        ':shift_date' => $today,
        ':log_time' => $now,
        ':lat' => $lat,
        ':lng' => $lng,
        ':location_type' => $locationType,
        ':device_uuid' => $myDeviceUuid,
    ]);
    $logId = (int) $pdo->lastInsertId();

    $syncStatus = 'skipped';
    $proc = trim((string) ($env['ATTENDANCE_SYNC_PROCEDURE'] ?? ''));
    if ($proc !== '' && preg_match('/^[A-Za-z0-9_]+$/', $proc)) {
        try {
            $pdo->prepare("CALL {$proc}(?, ?)")->execute([$myUserId, $today]);
            $syncStatus = 'synced';
        } catch (Exception $e) {
            $syncStatus = 'failed';
            error_log('dev-auto-clock sync failed: ' . $e->getMessage());
        }
    }

    echo json_encode([
        'success' => true,
        'message' => 'Presensi tercatat (' . $locationType . ')',
        'log_id' => $logId,
        'location_type' => $locationType,
        'time' => $now,
        'sync' => $syncStatus,
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
