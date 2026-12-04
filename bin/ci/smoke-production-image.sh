#!/usr/bin/env bash
# No deployment credentials: this boots the real prod image against a fresh database.
set -euo pipefail
image="${1:?Usage: smoke-production-image.sh IMAGE_ID}"
suffix="${GITHUB_RUN_ID:-local}-${GITHUB_RUN_ATTEMPT:-1}-$$"
network="ct-smoke-$suffix"
database="ct-db-$suffix"
application="ct-app-$suffix"
scratch="$(mktemp -d)"
cleanup() {
  result=$?
  if [ "$result" -ne 0 ]; then
    docker logs "$application" 2>&1 || true
    docker logs "$database" 2>&1 || true
  fi
  docker rm -fv "$application" "$database" >/dev/null 2>&1 || true
  docker network rm "$network" >/dev/null 2>&1 || true
  rm -rf "$scratch"
  exit "$result"
}
trap cleanup EXIT

# Ephemeral JWT material is injected at runtime, never baked into the image/artifact.
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -aes-256-cbc \
  -pass pass:ci-only-passphrase -out "$scratch/private.pem" 2>/dev/null
openssl pkey -in "$scratch/private.pem" -passin pass:ci-only-passphrase \
  -pubout -out "$scratch/public.pem"
cat > "$scratch/runtime.env" <<EOF
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=ci-only-application-secret-not-for-production
DATABASE_URL=postgresql://cultiva:ci-only-password@database:5432/cultivatrace?serverVersion=16&charset=utf8
JWT_PASSPHRASE=ci-only-passphrase
JWT_SECRET_KEY_BASE64=$(base64 -w0 "$scratch/private.pem")
JWT_PUBLIC_KEY_BASE64=$(base64 -w0 "$scratch/public.pem")
MERCURE_JWT_SECRET=ci-only-mercure-secret-not-for-production
STRIPE_SECRET_KEY=sk_test_ci_only
STRIPE_WEBHOOK_SECRET=whsec_ci_only
STRIPE_PRICE_GROWTH=price_ci_growth
STRIPE_PRICE_PRO=price_ci_pro
STRIPE_PRICE_SCALE=price_ci_scale
STRIPE_PRICE_ENTERPRISE=price_ci_enterprise
MAILER_DSN=null://null
FRONTEND_URL=http://localhost
GOTENBERG_URL=http://127.0.0.1:3000
AUDIT_CHAIN_SECRET=ci-only-audit-secret-not-for-production
LICENSE_ALERT_FROM_EMAIL=licenses@example.invalid
KYB_METRC_API_KEY=ci-only
KYB_ALERT_FROM_EMAIL=kyb@example.invalid
KYB_ADMIN_REVIEW_EMAIL=review@example.invalid
KYB_ADMIN_REVIEW_URL=http://localhost/admin/kyb
KYB_SUPPORT_EMAIL=support@example.invalid
KYB_ENABLE_DEV_SIMULATION=0
SENTRY_DSN=
PORT=80
EOF

docker network create "$network" >/dev/null
docker run -d --name "$database" --network "$network" --network-alias database \
  -e POSTGRES_DB=cultivatrace -e POSTGRES_USER=cultiva \
  -e POSTGRES_PASSWORD=ci-only-password postgres:16@sha256:ce81150802644ddfac1db4da9e63be6f2a3818aa6ee98a7a28838aeea65dc37a >/dev/null
docker run -d --name "$application" --network "$network" \
  --env-file "$scratch/runtime.env" -p 127.0.0.1::80 "$image" >/dev/null
port="$(docker port "$application" 80/tcp | cut -d: -f2)"
url="http://127.0.0.1:$port"
ready=0
for attempt in $(seq 1 90); do
  if [ "$(docker inspect --format '{{.State.Running}}' "$application")" != true ]; then
    echo 'Production entrypoint exited before becoming ready.' >&2
    exit 1
  fi
  if curl --fail --silent --max-time 3 "$url/api/health" > "$scratch/health.json" && \
    jq -e '.ready == true and .status == "ok"' "$scratch/health.json" >/dev/null; then
    ready=1
    break
  fi
  sleep 2
done
[ "$ready" -eq 1 ] || { echo 'API did not become ready.' >&2; exit 1; }
curl --fail --silent --show-error --max-time 10 "$url/index.html" > "$scratch/index.html"
grep -q 'id="app"' "$scratch/index.html"
# Check actual built JS and CSS references, not just the SPA fallback HTML.
python3 - "$scratch/index.html" > "$scratch/assets.txt" <<'PY'
import sys
from html.parser import HTMLParser
class Assets(HTMLParser):
    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        path = attrs.get('src') if tag == 'script' else attrs.get('href') if tag == 'link' else None
        if path and path.startswith('/assets/') and path.endswith(('.js', '.css')):
            print(path)
Assets().feed(open(sys.argv[1]).read())
PY
grep -q '\.js$' "$scratch/assets.txt"
grep -q '\.css$' "$scratch/assets.txt"
while IFS= read -r asset; do
  curl --fail --silent --show-error --max-time 10 "$url$asset" > "$scratch/asset"
  test -s "$scratch/asset"
  if grep -qi '<!doctype html' "$scratch/asset"; then
    echo "Asset returned HTML: $asset" >&2
    exit 1
  fi
done < "$scratch/assets.txt"
echo "Production image $image passed entrypoint, database readiness and frontend smoke checks."
