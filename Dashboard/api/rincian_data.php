<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
if (function_exists('set_time_limit') && !set_time_limit(55)) {
    error_log('api/rincian_data.php: unable to set PHP execution limit to 55 seconds');
}

$rincianOutputBufferLevel = ob_get_level();
ob_start();
$rincianResponseSent = false;
$rincianMemoryReserve = str_repeat(' ', 2 * 1024 * 1024);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('Surrogate-Control: no-store');

register_shutdown_function(static function (): void {
    global $rincianResponseSent;
    global $rincianOutputBufferLevel;
    global $rincianMemoryReserve;

    if ($rincianResponseSent) {
        return;
    }

    $error = error_get_last();
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
    if ($error === null || !in_array($error['type'], $fatalTypes, true)) {
        return;
    }

    $rincianMemoryReserve = null;
    error_log(
        'api/rincian_data.php fatal: ' . $error['message']
        . ' (' . basename($error['file']) . ':' . $error['line'] . ')'
    );
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Surrogate-Control: no-store');
    while (ob_get_level() > $rincianOutputBufferLevel) {
        ob_end_clean();
    }

    $body = json_encode([
        'ok' => false,
        'status' => 'error',
        'error' => $error['message'],
        'err' => $error['message'],
        'message' => $error['message'],
        'file' => basename($error['file']),
        'line' => $error['line'],
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    echo $body === false
        ? '{"ok":false,"status":"error","error":"Fatal PHP error","err":"Fatal PHP error","message":"Fatal PHP error"}'
        : $body;
    $rincianResponseSent = true;
});

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

try {
    require_once __DIR__ . '/rincian_data_logic.php';
} catch (Throwable $error) {
    $rincianMemoryReserve = null;
    error_log(
        'api/rincian_data.php: ' . $error->getMessage()
        . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')'
    );
    http_response_code(500);
    while (ob_get_level() > $rincianOutputBufferLevel) {
        ob_end_clean();
    }

    $body = json_encode([
        'ok' => false,
        'status' => 'error',
        'error' => $error->getMessage(),
        'err' => $error->getMessage(),
        'message' => $error->getMessage(),
        'file' => basename($error->getFile()),
        'line' => $error->getLine(),
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    if ($body === false) {
        $body = '{"ok":false,"status":"error","error":"Gagal memuat data rincian","err":"Gagal memuat data rincian","message":"Gagal memuat data rincian"}';
    }
    $rincianResponseSent = true;
    echo $body;
}
