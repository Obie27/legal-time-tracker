<?php
namespace App\Core;

// Outbound HTTP. Tests replace $handler with a fake, so no test ever reaches the internet.
// $handler(method, url, headers[], body|null): ['status' => int, 'body' => string]
class Http {
    public static ?\Closure $handler = null;

    public static function request(string $method, string $url, array $headers = [], ?string $body = null): array {
        if (self::$handler) {
            return (self::$handler)($method, $url, $headers, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 30, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            throw new \RuntimeException("HTTP request failed: $error");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'body' => $response];
    }
}
