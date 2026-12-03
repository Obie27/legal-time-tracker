<?php
// Prints what stops this server from going live. Usage: php scripts/preflight.php  (exit 1 if anything is listed)
require __DIR__ . '/../vendor/autoload.php';
App\Core\Env::load(__DIR__ . '/../.env');
$problems = App\Core\Preflight::problems();
foreach ($problems as $p) {
    echo "NOT READY: $p\n";
}
echo $problems ? '' : "Ready.\n";
exit($problems ? 1 : 0);
