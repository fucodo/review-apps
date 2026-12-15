#!/usr/bin/env bash
#
# End-to-end test of the whole stack: Traefik with basic auth → dashboard → Docker gateway → Docker,
# plus the events service and the Mercure hub. Runs on any Docker host, also next to a real
# installation: everything runs in a copy of the repository under its own compose project and
# network names, Traefik listens on 127.0.0.1:${E2E_PORT:-18443} only.
#
#   scripts/e2e.sh            build, test, tear down
#   E2E_KEEP=1 scripts/e2e.sh keep the stack running afterwards (prints how to remove it)
#
# Needs: docker (compose v2), git, curl, openssl.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
PORT=${E2E_PORT:-18443}
HOST=reviews.localtest.me            # *.localtest.me resolves to 127.0.0.1
URL="https://$HOST:$PORT"
INFRA=review-e2e-infra
STACK=review-e2e-mr-42
WORK=$(mktemp -d "${TMPDIR:-/tmp}/review-e2e.XXXXXX")

failures=0
pass() { printf '\033[32m  ok\033[0m   %s\n' "$*"; }
fail() { printf '\033[31m  FAIL\033[0m %s\n' "$*"; failures=$((failures + 1)); }
info() { printf '\033[36m==> %s\033[0m\n' "$*"; }
check() {   # check DESCRIPTION EXPECTED ACTUAL
  if [[ "$3" == "$2" ]]; then pass "$1"; else fail "$1 (expected '$2', got '$3')"; fi
}
contains() {   # contains DESCRIPTION NEEDLE HAYSTACK
  if [[ "$3" == *"$2"* ]]; then pass "$1"; else fail "$1 (no '$2' in: ${3:0:300})"; fi
}

infra() { docker compose -p "$INFRA" --project-directory "$WORK" -f "$WORK/docker-compose.yml" -f "$WORK/e2e.yml" "$@"; }
stack() { docker compose -p "$STACK" -f "$WORK/stack.yml" "$@"; }

cleanup() {
  if [[ -n "${E2E_KEEP:-}" ]]; then
    info "Kept the stack running in $WORK; remove it with:"
    echo "    docker compose -p $STACK down -v; docker compose -p $INFRA down -v; rm -rf $WORK"
    return
  fi
  info "Tearing down"
  stack down -v --timeout 1 >/dev/null 2>&1 || true
  infra down -v --timeout 1 >/dev/null 2>&1 || true
  rm -rf "$WORK"
}
trap cleanup EXIT

# --- Setup -----------------------------------------------------------------------------------

info "Copying the repository to $WORK"
# Files in Git plus new ones, without ignored ones (.env, acme/, auth/, vendor/, …)
(cd "$ROOT" && git ls-files -co --exclude-standard | while IFS= read -r f; do [[ -e "$f" ]] && echo "$f"; done) \
  | tar -C "$ROOT" -cf - -T - | tar -C "$WORK" -xf -

mkdir -p "$WORK/acme" "$WORK/auth" "$WORK/dynamic"
: > "$WORK/acme/acme.json"
chmod 600 "$WORK/acme/acme.json"
cp "$WORK/templates/review-auth.basic.yml" "$WORK/dynamic/review-auth.yml"
{
  echo "kay:$(openssl passwd -apr1 pw-kay)"
  echo "bob:$(openssl passwd -apr1 pw-bob)"
} > "$WORK/auth/users.htpasswd"
chmod 644 "$WORK/auth/users.htpasswd"

cat > "$WORK/.env" <<EOF
BASE_DOMAIN=localtest.me
DASHBOARD_HOST=$HOST
ACME_EMAIL=e2e@example.org
# Unreachable on purpose: Traefik serves its default certificate
ACME_CA_SERVER=https://127.0.0.1:1/directory
AUTH_MODE=basic
# Only used with oidc, set to keep compose quiet
AUTH_HOST=
GITLAB_URL=
GITLAB_CLIENT_ID=
GITLAB_CLIENT_SECRET=
GITLAB_GROUPS=
OAUTH2_COOKIE_SECRET=
DASHBOARD_ADMINS=kay
DOCKER_GID=$(docker run --rm -v /var/run/docker.sock:/var/run/docker.sock alpine:3 stat -c %g /var/run/docker.sock)
GATEWAY_SECRET=$(openssl rand -hex 32)
MERCURE_PUBLISHER_JWT_KEY=$(openssl rand -hex 32)
EOF

# Own port and network names, so a real installation on this host is not touched
cat > "$WORK/e2e.yml" <<EOF
services:
  traefik:
    ports: !override ["127.0.0.1:$PORT:443"]
    command: !override
$(sed -n '/^  traefik:/,/^    ports:/p' "$WORK/docker-compose.yml" | sed -n 's/^      - \(--.*\)$/      - "\1"/p' | sed 's/--providers.docker.network=traefik/--providers.docker.network=review-e2e-traefik/')
networks:
  traefik:
    name: review-e2e-traefik
  dashboard-web:
    name: review-e2e-dashboard-web
EOF
sed -i.bak 's/traefik.docker.network: review-dashboard-web/traefik.docker.network: review-e2e-dashboard-web/' "$WORK/docker-compose.yml"

cat > "$WORK/stack.yml" <<'EOF'
services:
  app:
    image: alpine:3
    command: ["sh", "-c", "i=0; while true; do i=$$((i+1)); echo \"app line $$i\"; sleep 1; done"]
    labels: { review.type: mr, review.project: e2e-test, review.mr: "42", review.branch: feature/e2e, review.role: app, review.title: "E2E MR", review.url: "https://mr-42.localtest.me/" }
  db:
    image: alpine:3
    command: ["sh", "-c", "while true; do echo 'db error' >&2; sleep 2; done"]
    labels: { review.type: mr, review.project: e2e-test, review.mr: "42", review.role: service, review.service.name: DB }
EOF

info "Building and starting the infrastructure"
infra build --quiet gateway dashboard events
infra up -d --wait --quiet-pull traefik gateway dashboard events
stack up -d --wait --quiet-pull

# Traefik needs a moment to pick up the dashboard router
for _ in $(seq 1 30); do
  [[ $(curl -sk -o /dev/null -w '%{http_code}' -u kay:pw-kay "$URL/api/environments") == 200 ]] && break
  sleep 1
done

# --- Tests -----------------------------------------------------------------------------------

get()  { curl -sk -u "$1" "${@:3}" "$URL$2"; }
code() { curl -sk -o /dev/null -w '%{http_code}' -u "$1" "${@:3}" "$URL$2"; }
post() {   # post USER ACTION – stop/start the test card as the dashboard page does
  curl -sk -o /dev/null -w '%{http_code}' -u "$1" -X POST -H "Origin: $URL" -H 'Content-Type: application/json' \
    --data '{"project":"e2e-test","mr":42}' "$URL/api/environments/$2"
}
states() { docker ps -a --filter "label=com.docker.compose.project=$STACK" --format '{{.State}}' | sort -u | tr '\n' ' ' | sed 's/ $//'; }

info "Authentication"
check "no login → 401" 401 "$(curl -sk -o /dev/null -w '%{http_code}' "$URL/")"
check "wrong password → 401" 401 "$(code kay:wrong /)"
check "dashboard page" 200 "$(code bob:pw-bob /)"

info "Environments API"
json=$(get bob:pw-bob /api/environments | tr -d ' \n')   # pretty-printed
contains "lists the test MR" '"project":"e2e-test"' "$json"
contains "lists its DB service" '"DB"' "$json"
contains "card is running" '"state":"running"' "$json"

info "Stop / start (DASHBOARD_ADMINS=kay)"
check "bob may not stop" 403 "$(post bob:pw-bob stop)"
check "bob can't pose as kay" 403 "$(curl -sk -o /dev/null -w '%{http_code}' -u bob:pw-bob -X POST -H "Origin: $URL" \
  -H 'Content-Type: application/json' -H 'X-Auth-Request-User: kay' -H 'X_Auth_Request_User: kay' \
  --data '{"project":"e2e-test","mr":42}' "$URL/api/environments/stop")"
check "cross-site request rejected" 403 "$(curl -sk -o /dev/null -w '%{http_code}' -u kay:pw-kay -X POST \
  -H 'Origin: https://mr-1.localtest.me' -H 'Content-Type: application/json' --data '{"project":"e2e-test","mr":42}' \
  "$URL/api/environments/stop")"
check "form post rejected" 403 "$(curl -sk -o /dev/null -w '%{http_code}' -u kay:pw-kay -X POST -H "Origin: $URL" \
  --data 'project=e2e-test&mr=42' "$URL/api/environments/stop")"
check "containers still running" running "$(states)"

# Live update: subscribe before stopping
events="$WORK/mercure.out"
curl -skN -u bob:pw-bob --max-time 20 "$URL/.well-known/mercure?match=environments" > "$events" 2>/dev/null &
subscriber=$!
sleep 2

check "kay stops the card" 200 "$(post kay:pw-kay stop)"
check "all containers stopped" exited "$(states)"
check "kay starts the card" 200 "$(post kay:pw-kay start)"
check "all containers running again" running "$(states)"

for _ in $(seq 1 10); do grep -q '^data:' "$events" && break; sleep 1; done
kill "$subscriber" 2>/dev/null || true
contains "Mercure pushed the change to subscribers" 'data:' "$(cat "$events")"

info "Logs"
page=$(get bob:pw-bob '/logs?project=e2e-test&mr=42')
token=$(sed -n 's/.*token="\([^"]*\)".*/\1/p' <<< "$page" | head -1)
[[ -n "$token" ]] && pass "logs page carries a token" || fail "logs page carries a token"
for asset in review-logs.js log-buffer.js; do
  check "serves $asset" 200 "$(code bob:pw-bob "/$asset")"
done
check "logs API without token → 401" 401 "$(code bob:pw-bob /api/logs/containers)"
containers=$(get bob:pw-bob /api/logs/containers -H "X-Review-Token: $token")
contains "lists the containers of the card" "$STACK-app-1" "$containers"
check "no foreign containers (Traefik)" "" "$(grep -o "$INFRA-traefik" <<< "$containers" || true)"
logs=$(get bob:pw-bob "/api/logs?container=$STACK-app-1&tail=20" -H "X-Review-Token: $token")
contains "reads stdout" 'app line' "$logs"
logs=$(get bob:pw-bob "/api/logs?container=$STACK-db-1&tail=20" -H "X-Review-Token: $token")
contains "reads stderr" '"stream":"stderr"' "$logs"
check "no logs of other containers" 404 "$(code bob:pw-bob "/api/logs?container=$INFRA-traefik-1" -H "X-Review-Token: $token")"
stream=$(curl -skN -u bob:pw-bob --max-time 4 -H "X-Review-Token: $token" "$URL/api/logs/stream?container=$STACK-app-1&tail=1" || true)
contains "live stream delivers new lines" 'app line' "$stream"
[[ $(grep -c '"lines"' <<< "$stream") -ge 2 ]] && pass "live stream keeps delivering" || fail "live stream keeps delivering: $stream"
renewed=$(curl -sk -u bob:pw-bob -X POST -H "Origin: $URL" -H 'Content-Type: application/json' -H "X-Review-Token: $token" "$URL/api/logs/token")
contains "token can be renewed" '"token"' "$renewed"

info "Services"
for service in traefik gateway dashboard events; do
  check "$service running" running "$(infra ps --format '{{.State}}' "$service")"
done

echo
if (( failures )); then
  printf '\033[31m%d check(s) failed.\033[0m\n' "$failures"
  info "Logs of the infrastructure"
  infra logs --tail 30 gateway dashboard events
  exit 1
fi
printf '\033[32mAll checks passed.\033[0m\n'
