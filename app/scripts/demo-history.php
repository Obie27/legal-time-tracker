<?php
// Gives the demo firm three months of invented work: two months billed (one paid, two overdue) and the current month open.
// Dates are relative to today so the reports and ageing stay lively. Run after seed.php. Dev or DEMO_INSTANCE=1 only.
require __DIR__ . '/../vendor/autoload.php';

use App\Core\Db;
use App\Core\Env;
use App\Core\Tenant;
use App\Modules\Billing\Billing;
use App\Modules\Tracker\Logs;

Env::load(__DIR__ . '/../.env');
if (Env::get('APP_ENV') !== 'local' && Env::get('DEMO_INSTANCE') !== '1') exit("Demo data only.\n");
date_default_timezone_set('Africa/Johannesburg');
$pdo = Db::pdo();
Tenant::set($pdo->query("SELECT id FROM firm ORDER BY created_at LIMIT 1")->fetchColumn());

$users = [];
foreach ($pdo->query("SELECT id, name, role, username FROM `user` WHERE username LIKE 'demo\\_%'")->fetchAll(PDO::FETCH_ASSOC) as $u) $users[$u['role']] = $u; // firm-scope-ok: single-firm demo
$matters = $pdo->query('SELECT id FROM matter ORDER BY ref')->fetchAll(PDO::FETCH_COLUMN); // firm-scope-ok: single-firm demo
$activity = ['partner' => 'complex_drafting', 'billing_admin' => 'consultation', 'fee_earner' => 'research'];
$roles = array_keys($activity);

$month = fn (int $ago) => new DateTimeImmutable("first day of -$ago month");
$plan = [ // [months ago, day, minutes, matter]
    [2, 6, 90, 0], [2, 13, 45, 1], [2, 21, 120, 0], [1, 4, 60, 1], [1, 11, 150, 0], [1, 18, 30, 1], [1, 25, 75, 0], [0, 1, 105, 0], [0, 2, 40, 1],
];
$today = (int) date('j');
foreach ($plan as $i => [$ago, $day, $minutes, $m]) {
    if ($ago === 0 && $day >= $today) continue; // never in the future
    $role = $roles[$i % 3];
    $when = $month($ago)->modify('+' . ($day - 1) . ' days')->format('Y-m-d') . 'T09:00:00+02:00';
    Logs::addManual($users[$role], ['matter_id' => $matters[$m], 'activity' => $activity[$role], 'started_at' => $when, 'minutes' => $minutes, 'reason' => 'Sample data']);
}
$partner = $users['partner'];
foreach ([2, 1] as $ago) {
    $ym = $month($ago)->format('Y-m');
    foreach (Billing::preview($ym) as $draft) {
        $inv = Billing::approve($partner, ['month' => $ym, 'client_id' => $draft['client_id']]);
        if ($ago === 2 && $inv['number'] === 'INV-00001') Billing::markPaid($partner, $inv['id'], true);
    }
}
// Invoices are dated when approved (today): backdate two so the ageing report has something to age.
$backdate = ['INV-00002' => '-106 days', 'INV-00003' => '-60 days'];
foreach ($backdate as $number => $ago) {
    $pdo->prepare('UPDATE invoice SET created_at = ? WHERE firm_id = ? AND number = ?')->execute([date('Y-m-d H:i:s', strtotime($ago)), Tenant::id(), $number]);
}
echo "Demo history added.\n";
