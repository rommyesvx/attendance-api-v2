<?php
require_once '../config/database.php';
require_once '../utils/functions.php';

date_default_timezone_set('Asia/Jakarta');
$user = authenticate($pdo);

$month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('m');
if ($month < 1 || $month > 12) {
    $month = (int)date('m');
}
$year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
if ($year <= 0) {
    $year = (int)date('Y');
}

$jam_batas_masuk = '07:30:00'; 

try {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
    $scriptDir = isset($_SERVER['SCRIPT_NAME']) ? rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/\\') : '';
    $baseRootUrl = "{$scheme}://{$host}{$scriptDir}";

    $payload = buildAttendanceHistoryPayload($pdo, $user, $month, $year, [
        'default_clock_in_target' => $jam_batas_masuk,
        'base_root_url'           => $baseRootUrl,
    ]);

    sendResponse(200, 'Data history berhasil diambil', $payload);

} catch (Exception $e) {
    sendResponse(500, 'Terjadi kesalahan server: ' . $e->getMessage());
}
?>