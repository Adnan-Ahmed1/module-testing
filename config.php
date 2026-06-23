<?php
/**
 * config.php – Application Configuration
 * Background Remover Web Application
 */

// ─── Error Reporting ────────────────────────────────────
error_reporting(E_ALL);
ini_set('display_errors', '0');        // hide errors from client
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/logs/error.log');

// ─── Paths ──────────────────────────────────────────────
define('ROOT_DIR',   __DIR__);
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('OUTPUT_DIR', __DIR__ . '/output/');
define('LOG_DIR',    __DIR__ . '/logs/');

// ─── Upload Limits ──────────────────────────────────────
define('MAX_FILE_SIZE',   20 * 1024 * 1024);   // 20 MB
define('MAX_BATCH_FILES', 10);

// ─── Allowed MIME Types ─────────────────────────────────
define('ALLOWED_TYPES', [
    'image/jpeg',
    'image/png',
    'image/webp',
]);

// ─── Allowed Extensions ────────────────────────────────
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'webp']);

// ─── Python Executable ─────────────────────────────────
// Adjust to the path of your Python 3.12+ binary
define('PYTHON_BIN', 'C:\\Users\\Admin\\AppData\\Local\\Programs\\Python\\Python312\\python.exe');

// ─── Create Required Directories ───────────────────────
foreach ([UPLOAD_DIR, OUTPUT_DIR, LOG_DIR] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

// ─── Helper: JSON Response ─────────────────────────────
function jsonResponse(int $code, array $data): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ─── Helper: Log Message ───────────────────────────────
function logMessage(string $level, string $msg): void {
    $timestamp = date('Y-m-d H:i:s');
    $line = "[{$timestamp}] [{$level}] {$msg}" . PHP_EOL;
    file_put_contents(LOG_DIR . 'app.log', $line, FILE_APPEND | LOCK_EX);
}
