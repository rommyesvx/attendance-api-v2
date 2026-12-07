<?php
define('SKIP_MAINTENANCE_GUARD', true);

require_once '../config/database.php';
require_once '../utils/functions.php';

sendAnnouncementNoCacheHeaders();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET') {
    sendResponse(405, 'Method not allowed');
}

$ctx = resolveClientAnnouncementContext();
$announcement = getActiveAnnouncement($pdo, $ctx['version'], $ctx['platform'], false);

sendResponse(200, 'OK', [
    'has_announcement' => $announcement !== null,
    'server_time' => date('Y-m-d H:i:s'),
    'announcement' => $announcement,
]);

