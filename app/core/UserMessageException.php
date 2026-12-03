<?php
namespace App\Core;

// An error whose message is written for the person using the app and is safe to show them
// ("That document does not exist."). Anything else (database errors, bugs) is logged and the
// browser gets only a request id, because their messages can contain SQL or file paths.
class UserMessageException extends \RuntimeException {}
