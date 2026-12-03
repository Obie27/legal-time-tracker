<?php
namespace App\Core;

class ForbiddenException extends \RuntimeException {
    public function __construct() {
        parent::__construct('Forbidden');
    }
}
