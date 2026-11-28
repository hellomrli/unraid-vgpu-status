<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/Inventory.php';

use function VgpuStatus\collectStatus;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET', true, 405);
    echo '{"error":"method-not-allowed"}';
    return;
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$cache = @fopen('/run/vgpu-status/snapshot.json', 'c+');
try {
    $locked = $cache && flock($cache, LOCK_EX);
    $age = $locked ? time() - fstat($cache)['mtime'] : null;
    if ($locked && $age >= 0 && $age < 5) {
        $snapshot = stream_get_contents($cache);
        if ($snapshot !== '' && is_array(json_decode($snapshot, true))) {
            echo $snapshot;
            return;
        }
    }
    $snapshot = json_encode(collectStatus(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    if ($locked) {
        rewind($cache);
        ftruncate($cache, 0);
        fwrite($cache, $snapshot);
        fflush($cache);
    }
    echo $snapshot;
} catch (Throwable $error) {
    http_response_code(503);
    echo '{"error":"collection-failed"}';
} finally {
    if ($cache) {
        fclose($cache);
    }
}
