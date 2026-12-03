<?php
// e2e only: gives the demo firm the stub Microsoft and Google credentials (firms enter these in Settings > Precedents on a real system).
// Usage: php tests/e2e/set-secrets.php <google-key.json>
chdir(__DIR__ . '/../..');
require 'vendor/autoload.php';

use App\Core\{Db, Env, Secrets, Tenant};

Env::load('.env');
Tenant::set(Db::pdo()->query("SELECT id FROM firm WHERE slug = 'demo'")->fetchColumn());
foreach (['ms_tenant_id' => 'stub', 'ms_client_id' => 'stub-client', 'ms_client_secret' => 'stub-secret'] as $k => $v) {
    Secrets::put($k, $v);
}
Secrets::put('google_sa_key', file_get_contents($argv[1]));
