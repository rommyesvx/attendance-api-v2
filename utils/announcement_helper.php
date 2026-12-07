<?php

/**
 * Helper Pengumuman & Mode Maintenance Server-Driven untuk Aplikasi Nawakala.
 * Mengatur sanitasi input versi/platform, validasi URL aman, pengambilan pengumuman aktif,
 * serta guard HTTP 503 untuk mode maintenance darurat/terjadwal.
 */

function sanitizeAnnouncementVersion($version)
{
    $raw = trim((string)$version);
    if ($raw === '') {
        return '';
    }

    $cleaned = preg_replace('/[^0-9.]/', '', $raw);
    if ($cleaned === null) {
        return '';
    }

    $cleaned = preg_replace('/\.{2,}/', '.', $cleaned);
    $cleaned = trim((string)$cleaned, '.');
    if ($cleaned === '') {
        return '';
    }

    if (strlen($cleaned) > 20) {
        $cleaned = substr($cleaned, 0, 20);
        $cleaned = trim($cleaned, '.');
    }

    return $cleaned;
}

function sanitizeAnnouncementPlatform($platform)
{
    $raw = strtolower(trim((string)$platform));
    if ($raw === '' || $raw === 'all') {
        return 'all';
    }

    if (strpos($raw, 'android') === 0) {
        return 'android';
    }
    if (strpos($raw, 'ios') === 0 || strpos($raw, 'iphone') === 0 || strpos($raw, 'ipad') === 0) {
        return 'ios';
    }
    if ($raw === 'web' || strpos($raw, 'browser') !== false) {
        return 'web';
    }

    return 'all';
}

function isSafeAnnouncementUrl($url, $allowMarketScheme = false)
{
    $raw = trim((string)$url);
    if ($raw === '') {
        return false;
    }

    // Tolak karakter kontrol atau spasi mentah yang berisiko header/URL injection
    if (preg_match('/[\x00-\x1F\x7F\s]/', $raw)) {
        return false;
    }

    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['scheme'])) {
        return false;
    }

    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme === 'https') {
        return !empty($parts['host']);
    }

    if ($allowMarketScheme && $scheme === 'market') {
        return !empty($parts['host']) || !empty($parts['path']) || !empty($parts['query']);
    }

    return false;
}

function isVersionInRange($appVersion, $minVersion, $maxVersion)
{
    $app = sanitizeAnnouncementVersion($appVersion);
    $min = sanitizeAnnouncementVersion($minVersion);
    $max = sanitizeAnnouncementVersion($maxVersion);

    if ($min === '' && $max === '') {
        return true;
    }

    if ($app === '') {
        return false;
    }

    if ($min !== '' && version_compare($app, $min, '<')) {
        return false;
    }

    if ($max !== '' && version_compare($app, $max, '>')) {
        return false;
    }

    return true;
}

function formatAnnouncementPayload(array $row)
{
    $allowedTypes = ['info', 'new_feature', 'maintenance', 'update', 'warning'];
    $type = strtolower(trim((string)($row['type'] ?? 'info')));
    if (!in_array($type, $allowedTypes, true)) {
        $type = 'info';
    }

    $blocking = !empty($row['is_blocking']);
    // Pengumuman blocking (mis. maintenance aktif) tidak boleh pernah disembunyikan permanen
    $showOnce = $blocking ? false : !empty($row['show_once']);

    $rawImage = trim((string)($row['image_url'] ?? ''));
    $imageUrl = isSafeAnnouncementUrl($rawImage, false) ? $rawImage : null;

    $rawCtaUrl = trim((string)($row['cta_url'] ?? ''));
    $ctaUrl = isSafeAnnouncementUrl($rawCtaUrl, true) ? $rawCtaUrl : null;

    $allowedActions = ['none', 'retry', 'open_url'];
    $ctaAction = strtolower(trim((string)($row['cta_action'] ?? 'none')));
    if (!in_array($ctaAction, $allowedActions, true)) {
        $ctaAction = 'none';
    }
    if ($ctaAction === 'open_url' && $ctaUrl === null) {
        $ctaAction = 'none';
    }

    $ctaText = trim((string)($row['cta_text'] ?? ''));
    if ($blocking && $ctaAction === 'none') {
        $ctaAction = 'retry';
        if ($ctaText === '') {
            $ctaText = 'Coba Lagi';
        }
    }

    $announcementKey = trim((string)($row['announcement_key'] ?? ''));
    if ($announcementKey === '' && isset($row['id'])) {
        $announcementKey = 'ann-' . (int)$row['id'];
    }

    return [
        'id' => $announcementKey,
        'type' => $type,
        'title' => trim((string)($row['title'] ?? '')),
        'message' => trim((string)($row['message'] ?? '')),
        'image_url' => $imageUrl,
        'blocking' => $blocking,
        'show_once' => $showOnce,
        'cta_text' => $ctaText !== '' ? $ctaText : null,
        'cta_action' => $ctaAction,
        'cta_url' => $ctaUrl,
        'starts_at' => !empty($row['start_at']) ? (string)$row['start_at'] : null,
        'ends_at' => !empty($row['end_at']) ? (string)$row['end_at'] : null,
        'updated_at' => !empty($row['updated_at']) ? (string)$row['updated_at'] : null,
    ];
}

function getActiveAnnouncement($pdo, $appVersion = '', $platform = 'all', $onlyBlockingMaintenance = false)
{
    if (!$pdo instanceof PDO) {
        return null;
    }

    $normalizedPlatform = sanitizeAnnouncementPlatform($platform);
    $normalizedVersion = sanitizeAnnouncementVersion($appVersion);
    $now = date('Y-m-d H:i:s');

    $sql = "
        SELECT *
        FROM absensi_announcements
        WHERE is_active = 1
          AND (start_at IS NULL OR start_at <= ?)
          AND (end_at IS NULL OR end_at >= ?)
    ";
    if ($onlyBlockingMaintenance) {
        $sql .= " AND type = 'maintenance' AND is_blocking = 1 ";
    }
    $sql .= "
        ORDER BY is_blocking DESC,
                 CASE WHEN type = 'maintenance' THEN 1 ELSE 0 END DESC,
                 priority DESC,
                 updated_at DESC,
                 id DESC
    ";

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$now, $now]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Fail-safe: jika tabel belum dimigrasi, jangan ganggu endpoint API yang sudah berjalan
        return null;
    }

    if (!is_array($rows) || empty($rows)) {
        return null;
    }

    foreach ($rows as $row) {
        $rowPlatform = sanitizeAnnouncementPlatform($row['target_platform'] ?? 'all');
        if ($rowPlatform !== 'all' && $rowPlatform !== $normalizedPlatform) {
            continue;
        }

        if (!isVersionInRange($normalizedVersion, $row['min_version'] ?? '', $row['max_version'] ?? '')) {
            continue;
        }

        $payload = formatAnnouncementPayload($row);
        if ($payload['id'] === '' || $payload['title'] === '' || $payload['message'] === '') {
            continue;
        }

        return $payload;
    }

    return null;
}

function sendAnnouncementNoCacheHeaders()
{
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');
}

function resolveClientAnnouncementContext()
{
    $headers = function_exists('getRequestHeadersNormalized') ? getRequestHeadersNormalized() : [];
    $rawVersion = $_GET['version'] ?? ($headers['x-app-version'] ?? ($_SERVER['HTTP_X_APP_VERSION'] ?? ''));
    $rawPlatform = $_GET['platform'] ?? ($headers['x-app-platform'] ?? ($_SERVER['HTTP_X_APP_PLATFORM'] ?? 'all'));

    return [
        'version' => sanitizeAnnouncementVersion($rawVersion),
        'platform' => sanitizeAnnouncementPlatform($rawPlatform),
    ];
}

function enforceMaintenanceModeIfActive($pdo)
{
    $ctx = resolveClientAnnouncementContext();
    $announcement = getActiveAnnouncement($pdo, $ctx['version'], $ctx['platform'], true);
    if (!$announcement) {
        return;
    }

    sendAnnouncementNoCacheHeaders();
    if (!headers_sent()) {
        header('Retry-After: 300');
    }
    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'code' => 'MAINTENANCE_MODE',
        'maintenance' => true,
        'message' => $announcement['message'],
        'data' => [
            'announcement' => $announcement,
        ],
    ]);
    exit();
}

