#!/bin/sh
# Browser checks against the running dev server (php -S 127.0.0.1:8097 -t public public/index.php).
# They change DEMO data (fees, an invoice), so the demo DB is reseeded first and last. Needs Google Chrome.
# Never point this at a real database. Screenshots go to $SHOT_DIR (default /tmp).
set -e
cd "$(dirname "$0")/../.."
reseed() {
  for f in database/migrations/*_rollback.sql; do SKIP_BACKUP_CHECK=1 php scripts/migrate.php down >/dev/null; done # one down per migration
  php scripts/migrate.php up >/dev/null && php scripts/seed.php >/dev/null
}
reseed
cd tests/e2e
# Stub Microsoft/Google drives on 8095 and a second app instance on 8096 pointed at them (overlay settings, real .env untouched).
TMP=$(mktemp -d)
openssl genrsa -out "$TMP/key.pem" 2048 2>/dev/null
php -r '$k=file_get_contents($argv[1]."/key.pem"); file_put_contents($argv[1]."/key.json", json_encode(["client_email"=>"stub@example.iam","private_key"=>$k]));' "$TMP"
cat > "$TMP/overlay.env" <<EOT
GRAPH_BASE_URL=http://127.0.0.1:8095/v1.0
MS_LOGIN_BASE=http://127.0.0.1:8095
GOOGLE_API_BASE=http://127.0.0.1:8095
GOOGLE_TOKEN_URL=http://127.0.0.1:8095/google-token
TOKEN_DIR=$TMP
EOT
php -S 127.0.0.1:8095 stub-drives.php >/dev/null 2>&1 &
(cd ../.. && APP_ENV_OVERLAY="$TMP/overlay.env" exec php -S 127.0.0.1:8096 -t public public/index.php >/dev/null 2>&1) &
trap 'pkill -f "php -S 127.0.0.1:8095"; pkill -f "php -S 127.0.0.1:8096"; rm -rf "$TMP"' EXIT
sleep 1
(cd ../.. && php tests/e2e/set-secrets.php "$TMP/key.json") # the demo firm's own stub drive credentials
echo "== precedents"
node precedents.mjs
(cd ../.. && reseed)
(cd ../.. && php -r 'require "vendor/autoload.php"; file_put_contents($argv[1], App\Tests\ConvertTest::docx("Engagement letter"));' "$TMP/sample.docx")
export DOCX_FILE="$TMP/sample.docx"
for t in tabs-roles timer-billing fees ux word-upload theme showpw reports multitenant; do
  echo "== $t"
  if [ "$t" = multitenant ]; then # a platform operator (the reseeds drop any earlier one)
    export OP_PASSWORD='e2e-operator-password-1'
    export OP_SECRET=$(cd ../.. && OPERATOR_PASSWORD="$OP_PASSWORD" php scripts/operator-create.php op.e2e | awk '/Authenticator key/ {print $3}')
  fi
  node $t.mjs
  case $t in fees|ux|timer-billing|word-upload|reports|multitenant) (cd ../.. && reseed) ;; esac
done
