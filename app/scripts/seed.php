<?php
// Demo data for the showcase: invented people, clients and generated PDFs. Dev or DEMO_INSTANCE=1 only; skips if users already exist.
// Usage: php scripts/seed.php
require __DIR__ . '/../vendor/autoload.php';

use App\Core\Clock;
use App\Core\Db;
use App\Core\Env;
use App\Core\Tenant;
use App\Core\Uuid;

Env::load(__DIR__ . '/../.env');
if (Env::get('APP_ENV') !== 'local' && Env::get('DEMO_INSTANCE') !== '1') {
    fwrite(STDERR, "Demo data is for local development only.\n");
    exit(1);
}
$pdo = Db::pdo();
// The migrations create one firm, "demo"; the demo data goes into it.
$firmId = $pdo->query("SELECT id FROM firm WHERE slug = 'demo'")->fetchColumn() ?: exit("The demo firm does not exist: run scripts/migrate.php up first.\n");
Tenant::set($firmId);
// Demo sign-ins: the password is the username + "_password" (portfolio showcase only; real login replaces these).
$demoUsers = [['Thandi Nkosi', 'fee_earner', 'demo_fee_earner'], ['Pieter van Wyk', 'billing_admin', 'demo_billing'], ['Anke Botha', 'partner', 'demo_admin']];
if ($pdo->query("SELECT COUNT(*) FROM `user` WHERE firm_id = '$firmId'")->fetchColumn() > 0) {
    // Already seeded: only give the demo people their sign-ins if they have none yet.
    foreach ($demoUsers as [$name, , $username]) {
        $pdo->prepare('UPDATE `user` SET username = ?, password_hash = ? WHERE firm_id = ? AND name = ? AND username IS NULL')
            ->execute([$username, password_hash($username . '_password', PASSWORD_DEFAULT), $firmId, $name]);
    }
    echo "Already seeded (demo sign-ins ensured).\n";
    exit(0);
}

require __DIR__ . '/pdf-lib.php';

$userIds = [];
foreach ($demoUsers as [$name, $role, $username]) {
    $id = Uuid::v4();
    $pdo->prepare('INSERT INTO `user` (firm_id, id, name, role, username, password_hash) VALUES (?,?,?,?,?,?)')
        ->execute([$firmId, $id, $name, $role, $username, password_hash($username . '_password', PASSWORD_DEFAULT)]);
    $userIds[] = $id;
}
$clientIds = [];
foreach (['Fynbos Foods (Pty) Ltd', 'Karoo Logistics (Pty) Ltd'] as $name) {
    $id = Uuid::v4();
    $pdo->prepare('INSERT INTO client (firm_id, id, name, email) VALUES (?,?,?,?)')->execute([$firmId, $id, $name, 'accounts@example.invalid']);
    $clientIds[] = $id;
}
$matterIds = [];
foreach ([['M-2026-001', 'General commercial', $clientIds[0]], ['M-2026-002', 'Supplier terms', $clientIds[1]]] as [$ref, $title, $clientId]) {
    $id = Uuid::v4();
    $pdo->prepare('INSERT INTO matter (firm_id, id, client_id, ref, title) VALUES (?,?,?,?,?)')->execute([$firmId, $id, $clientId, $ref, $title]);
    $matterIds[] = $id;
}

$dir = (Env::get('STORAGE_PATH') ?: __DIR__ . '/../storage') . "/$firmId/documents";
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}
$docs = [
    ['Mutual NDA (draft)', $matterIds[0], ['This Agreement is made between Fynbos Foods and the Counterparty.', 'Confidential Information means all non-public information.', 'The Recipient shall keep it confidential for five years.']],
    ['Supply terms and conditions', $matterIds[1], ['1. Definitions and interpretation.', '2. Orders and delivery.', '3. Price and payment: 30 days from invoice.']],
];
foreach ($docs as [$title, $matterId, $text]) {
    $id = Uuid::v4();
    $pdf = make_pdf($title, [$text, array_map(fn ($t) => "$t (continued)", $text)]);
    file_put_contents("$dir/$id.pdf", $pdf);
    $pdo->prepare('INSERT INTO document (firm_id, id, matter_id, title, stored_name, size_bytes, uploaded_by, uploaded_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$firmId, $id, $matterId, $title, "$id.pdf", strlen($pdf), $userIds[0], Clock::utcStamp()]);
}
echo "Seeded 3 users (Thandi = fee-earner, Pieter = billing admin, Anke = partner), 2 clients, 2 matters, 2 PDFs.\n";
