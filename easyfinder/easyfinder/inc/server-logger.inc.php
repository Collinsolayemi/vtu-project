<?php

if (!function_exists('adildata_server_log')) {
    function adildata_server_log(string $level, string $message, array $context = []): void
    {
        $logFile = dirname(__DIR__) . '/server_debug.log';
        if (is_file($logFile) && filesize($logFile) > 5 * 1024 * 1024) {
            @rename($logFile, $logFile . '.old');
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'CLI';
        $uri = $_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? 'unknown');
        $ctx = !empty($context) ? ' | ' . json_encode($context, JSON_UNESCAPED_SLASHES) : '';
        $line = sprintf("[%s] [%s] [%s %s] %s%s\n", date('Y-m-d H:i:s'), strtoupper($level), $method, $uri, $message, $ctx);
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }

    set_error_handler(static function (int $severity, string $errstr, string $errfile, int $errline): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        $level = ($severity & (E_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) ? 'ERROR' : 'WARNING';
        adildata_server_log($level, "$errstr in $errfile:$errline");
        return false;
    });

    set_exception_handler(static function (\Throwable $e): void {
        adildata_server_log('EXCEPTION', $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        throw $e;
    });

    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            adildata_server_log('FATAL', $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        }
    });
}
