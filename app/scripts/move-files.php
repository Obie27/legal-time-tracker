<?php
// One-off after the multi-tenant migration: moves uploaded documents from storage/documents/ into storage/<firm_id>/documents/.
// Safe to run twice (files already moved are skipped). Prints what it did. Usage: php scripts/move-files.php
require __DIR__ . '/../vendor/autoload.php';

use App\Core\Db;
use App\Core\Env;

Env::load(__DIR__ . '/../.env');
$root = Env::get('STORAGE_PATH') ?: __DIR__ . '/../storage';
$moved = $skipped = $missing = 0;
foreach (Db::pdo()->query('SELECT firm_id, stored_name FROM document')->fetchAll() as $d) {
    $from = "$root/documents/{$d['stored_name']}";
    $dir = "$root/{$d['firm_id']}/documents";
    $to = "$dir/{$d['stored_name']}";
    if (is_file($to)) { $skipped++; continue; }
    if (!is_file($from)) { $missing++; echo "MISSING: {$d['stored_name']}\n"; continue; }
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    rename($from, $to);
    $moved++;
}
echo "moved=$moved already_in_place=$skipped missing=$missing\n";
