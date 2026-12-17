<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$privateRoot = getenv('APP_PRIVATE_ROOT') ?: dirname(__DIR__, 4) . '/private-config';
$connectionFile = rtrim($privateRoot, '/') . '/connectFiles/connect_fb.php';
if (!is_readable($connectionFile)) {
    fwrite(STDERR, "Fluency Builder database configuration is unavailable.\n");
    exit(1);
}
require $connectionFile;
if (!isset($fb_db) || !$fb_db instanceof mysqli) {
    fwrite(STDERR, "Fluency Builder database connection is unavailable.\n");
    exit(1);
}
$fb_db->set_charset('utf8mb4');
$fb_db->query('CREATE TABLE IF NOT EXISTS fbv2_schema_migrations (filename VARCHAR(191) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

$files = glob(__DIR__ . '/*.sql') ?: [];
sort($files, SORT_STRING);
foreach ($files as $path) {
    $filename = basename($path);
    $stmt = $fb_db->prepare('SELECT filename FROM fbv2_schema_migrations WHERE filename = ?');
    $stmt->execute([$filename]);
    if ($stmt->get_result()->fetch_assoc()) {
        echo "Already applied: {$filename}\n";
        continue;
    }
    $sql = file_get_contents($path);
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException("Migration is empty: {$filename}");
    }
    echo "Applying: {$filename}\n";
    $fb_db->multi_query($sql);
    do {
        $result = $fb_db->store_result();
        if ($result instanceof mysqli_result) {
            $result->free();
        }
    } while ($fb_db->more_results() && $fb_db->next_result());
    if ($fb_db->errno !== 0) {
        throw new RuntimeException("Migration failed: {$filename}: {$fb_db->error}");
    }
    $stmt = $fb_db->prepare('INSERT INTO fbv2_schema_migrations (filename) VALUES (?)');
    $stmt->execute([$filename]);
    echo "Applied: {$filename}\n";
}
