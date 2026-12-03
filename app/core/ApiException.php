<?php
namespace App\Core;

// A failure the API reports with a status code and a message written for the person using the app.
// `extra` is merged into the JSON body (for example the running timer on a 409).
class ApiException extends \RuntimeException {
    public function __construct(public int $status, string $message, public array $extra = []) {
        parent::__construct($message);
    }

    public static function bad(string $message, array $extra = []): self { return new self(400, $message, $extra); }
    public static function unauthorised(string $message): self { return new self(401, $message); }
    public static function forbidden(string $message = 'Your role cannot do this'): self { return new self(403, $message); }
    public static function notFound(string $message): self { return new self(404, $message); }
    public static function conflict(string $message, array $extra = []): self { return new self(409, $message, $extra); }
}
