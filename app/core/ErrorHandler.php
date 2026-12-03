<?php
namespace App\Core;

use Throwable;

// One central handler. The browser gets a plain message and a request id; the
// exception detail (message, trace, file paths) goes only to the server log.
class ErrorHandler {
    public static string $requestId = '';

    public static function register(string $logFile): void {
        self::$requestId = bin2hex(random_bytes(6));
        set_exception_handler(fn (Throwable $e) => self::handle($e, $logFile));
        set_error_handler(function (int $no, string $msg, string $file, int $line) {
            throw new \ErrorException($msg, 0, $no, $file, $line);
        });
    }

    public static function handle(Throwable $e, string $logFile, bool $send = true): string {
        // Log class, message and location. No request body, no cookies.
        $line = sprintf("[%s] %s %s: %s at %s:%d\n%s\n", date('c'), self::$requestId, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
        error_log($line, 3, $logFile);

        $page = "Something went wrong. Please try again, and quote reference " . self::$requestId . " if it continues.";
        if ($send) {
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
            }
            echo $page;
        }
        return $page;
    }
}
