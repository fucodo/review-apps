#!/usr/bin/env bash
#
# Runs all tests:
#   PHPUnit (dashboard + gateway functions) and node --test (log view of the dashboard),
#   with --e2e also scripts/e2e.sh (whole stack in Docker).
#
# PHP ≥ 8.4 with Composer and Node ≥ 20 are used from the host if available, otherwise in Docker.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT/dashboard"

info() { printf '\033[36m==> %s\033[0m\n' "$*"; }

if command -v php >/dev/null && php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' && command -v composer >/dev/null; then
  info "PHPUnit"
  [[ -d vendor ]] || composer install --no-interaction --no-progress
  vendor/bin/phpunit
else
  info "PHPUnit (in Docker)"
  docker run --rm -v "$ROOT:/app" -w /app/dashboard composer:2 \
    sh -c 'composer install --no-interaction --no-progress --ignore-platform-req=ext-* -q && vendor/bin/phpunit'
fi

if command -v node >/dev/null; then
  info "JavaScript"
  node --test tests/js/
else
  info "JavaScript (in Docker)"
  docker run --rm -v "$ROOT/dashboard:/app:ro" -w /app node:22-alpine node --test tests/js/
fi

if [[ "${1:-}" == "--e2e" ]]; then
  "$ROOT/scripts/e2e.sh"
fi
