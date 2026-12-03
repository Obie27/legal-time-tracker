<?php
// Creates the platform operator (there is no web page for this). Usage: OPERATOR_PASSWORD='...' php scripts/operator-create.php <username>
// Prints the one-time-code secret: add it to an authenticator app (type the key in, or scan the otpauth link as a QR code).
require __DIR__ . '/../vendor/autoload.php';

use App\Core\Env;
use App\Modules\Platform\Platform;

Env::load(__DIR__ . '/../.env');
$username = $argv[1] ?? '';
$password = getenv('OPERATOR_PASSWORD') ?: '';
try {
    $secret = Platform::createOperator($username, $password);
} catch (Throwable $e) {
    fwrite(STDERR, 'Not created: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Operator '$username' created.\nAuthenticator key: $secret\notpauth://totp/LegalTimeTracker:$username?secret=$secret&issuer=LegalTimeTracker\n";
