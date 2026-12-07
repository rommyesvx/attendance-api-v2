<?php
require_once '../config/database.php';
require_once '../utils/functions.php';

date_default_timezone_set('Asia/Jakarta');

$user = authenticate($pdo);
$input = json_decode(file_get_contents("php://input"), true);
validateRequestDevice($pdo, $user, $input, false);

if (!is_numeric($input['latitude']) || !is_numeric($input['longitude'])) {
    sendResponse(400, 'Koordinat wajib dikirim dalam format angka yang valid');
}

$userLat = (float)$input['latitude'];
$userLng = (float)$input['longitude'];
$today   = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$now     = date('Y-m-d H:i:s');
$nowTs   = strtotime($now);

if (!isSecurityUser($user)) {
    sendResponse(403, 'Fitur absen tiap jam (patroli) hanya berlaku untuk Petugas Keamanan');
}

// 1. Verifikasi Absensi Aktif Petugas Keamanan
$attendance = getActiveAttendance($pdo, $user['user_id'], $now, $user);

if (!$attendance) {
    sendResponse(400, 'Anda belum melakukan Clock In (Absen Masuk). Silakan Absen Masuk dulu di menu utama.');
}

if (!empty($attendance['clock_out_time'])) {
    sendResponse(400, 'Anda sudah Clock Out (Pulang). Tidak bisa mengirim laporan patroli lagi.');
}

// 2. Ambil dan Cocokkan Jadwal Shift Keamanan (master_shift + fallback berbasis waktu Clock In aktual)
$patrolWindow = resolvePatrolShiftWindow($pdo, $user['user_id'], $attendance, $nowTs);
$activeShiftDate = $patrolWindow['active_shift_date'] ?? $attendance['date'];

if (empty($patrolWindow['is_within_shift'])) {
    sendResponse(400, "Gagal Lapor! Saat ini Anda berada di luar jam shift dinas keamanan Anda.");
}

$office = getUserOffice($pdo, $user['user_id'], $user['office_id'] ?? null, $activeShiftDate);

if (!$office || !isPointWithinGeofence($userLat, $userLng, $office, 25.0)) {
    sendResponse(400, "Gagal Lapor! Posisi Anda di luar area patroli kantor.");
}


$cooldownCheck = checkPatrolCooldown($pdo, $user['user_id'], $nowTs, 45);
if (!$cooldownCheck['allowed']) {
    sendResponse(400, $cooldownCheck['message']);
}


$imagePath = null;

if (isset($input['image']) && !empty($input['image'])) {
    $base64_string = $input['image'];
    
    if (strpos($base64_string, ',') !== false) {
        $base64_string = explode(',', $base64_string)[1];
    }

    $data = base64_decode($base64_string);

    if ($data === false) {
        sendResponse(400, 'Format gambar bukti patroli tidak valid.');
    }

    $fileName = 'log_' . $user['user_id'] . '_' . time() . '.jpg';
    $directory = '../evidence/';
    $filePath = $directory . $fileName;

    try {
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        
        file_put_contents($filePath, $data);
        
        $imagePath = '/evidence/' . $fileName; 

        
    } catch (Exception $e) {
        sendResponse(500, 'Gagal menyimpan gambar bukti ke server. Pastikan folder memiliki permission yang benar.');
    }
}


try {
    $savedLog = persistPatrolLog($pdo, [
        'user_id'          => $user['user_id'],
        'attendance_id'    => $attendance['id'],
        'created_at'       => $now,
        'latitude'         => $userLat,
        'longitude'        => $userLng,
        'note'             => isset($input['note']) ? $input['note'] : 'Patroli Rutin',
        'image_path'       => $imagePath,
        'is_mock_location' => !empty($input['is_mock_location']),
        'submitted_at'     => $input['submitted_at'] ?? null,
    ]);

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'caraka-biroumumpbj.kemendikdasmen.go.id';
    $scriptDir = isset($_SERVER['SCRIPT_NAME']) ? rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/\\') : '';
    $baseRootUrl = rtrim("{$scheme}://{$host}{$scriptDir}", '/');
    $resolvedImageUrl = $imagePath ? ($baseRootUrl . '/' . ltrim($imagePath, './\\')) : null;

    sendResponse(200, 'Laporan Patroli Berhasil Disimpan', [
        'time'             => $savedLog['time'],
        'submitted_at'     => $savedLog['submitted_at'],
        'is_mock_location' => $savedLog['is_mock_location'],
        'image_url'        => $resolvedImageUrl
    ]);

} catch (Exception $e) {
    sendResponse(500, 'Error Database: Terjadi kesalahan saat menyimpan log patroli.');
}
?>