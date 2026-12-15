#!/usr/bin/env bash
# Review infrastructure: Traefik + dashboard (+ optional GitLab OIDC)
#
#   ./install.sh                 install or update (idempotent)
#   ./install.sh add-user NAME   add/update a basic-auth user (password prompt; with AUTH_MODE=oidc
#                                accepted in addition to GitLab login, e.g. for automated tests)
#   ./install.sh remove-user NAME
#   ./install.sh users           list basic-auth users
#   ./install.sh status          show infra containers and deployed MR / branch environments
#   ./install.sh env list                        list environments (one line per card)
#   ./install.sh env stop|start PROJECT REF      stop / start all containers of an environment
#   ./install.sh env remove PROJECT REF [-y] [--keep-volumes]
#                                                remove containers, networks and volumes (docker compose down)
#                                REF is mr:<iid> or branch:<name>, e.g. ./install.sh env stop group/app mr:42
set -euo pipefail

cd "$(dirname "$(readlink -f "$0")")"

USERS_FILE=auth/users.htpasswd
AUTH_FILE=dynamic/review-auth.yml

info() { printf '\033[36m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[33mWARN: %s\033[0m\n' "$*" >&2; }
die()  { printf '\033[31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

require_docker() {
  command -v docker >/dev/null 2>&1 || die "docker is not installed."
  docker compose version >/dev/null 2>&1 || die "docker compose (v2 plugin) is not installed."
  docker info >/dev/null 2>&1 || die "Cannot talk to the Docker daemon (run as root or as a member of the docker group)."
}

load_env() {
  [[ -f .env ]] || die ".env is missing – run ./install.sh first."
  set -a; . ./.env; set +a
}

set_env_value() {   # set_env_value KEY VALUE – replace or append in .env, keeping the inode
  local key=$1 value=$2 tmp
  tmp=$(mktemp)
  if grep -q "^${key}=" .env; then
    awk -v k="$key" -v v="$value" 'BEGIN{FS=OFS="="} $1==k {print k "=" v; next} {print}' .env > "$tmp"
  else
    cat .env > "$tmp"; printf '%s=%s\n' "$key" "$value" >> "$tmp"
  fi
  cat "$tmp" > .env; rm -f "$tmp"
}

reload_auth() {
  # basic: Traefik only watches dynamic/, so touch it to re-read the users file
  [[ -f "$AUTH_FILE" ]] && touch "$AUTH_FILE" || true
  # oidc: oauth2-proxy reads the users file only at startup (and needs at least one user)
  [[ -f .env ]] && load_env
  if [[ "${AUTH_MODE:-}" == "oidc" && -n "$(docker compose --profile oidc ps -q oauth2-proxy 2>/dev/null)" ]]; then
    compose up -d --force-recreate oauth2-proxy >/dev/null 2>&1 || warn "Could not restart oauth2-proxy."
  fi
}

compose() {
  local profiles=()
  # The Docker gateway joins the group owning the socket (the GID differs per host)
  export DOCKER_GID=${DOCKER_GID:-$(stat -c %g /var/run/docker.sock 2>/dev/null || echo 0)}
  [[ "${AUTH_MODE:-}" == "oidc" ]] && profiles=(--profile oidc)
  # oidc: users from the users file may log in with basic auth in addition to GitLab (automation).
  # oauth2-proxy refuses to start with an empty users file, so only pass it if it has entries.
  if [[ "${AUTH_MODE:-}" == "oidc" && -s "$USERS_FILE" ]]; then
    export OAUTH2_HTPASSWD_FILE=/etc/oauth2-proxy/auth/users.htpasswd
  else
    export OAUTH2_HTPASSWD_FILE=
  fi
  docker compose "${profiles[@]}" "$@"
}

cmd_install() {
  require_docker

  if [[ ! -f .env ]]; then
    cp .env.example .env
    chmod 600 .env
    info "Created .env from .env.example."
    echo "    Edit .env (domains, e-mail, AUTH_MODE) and run ./install.sh again."
    exit 0
  fi
  load_env

  [[ -n "${BASE_DOMAIN:-}" && "$BASE_DOMAIN" != "tests.example.org" ]] || die "Set BASE_DOMAIN in .env."
  [[ -n "${DASHBOARD_HOST:-}" ]] || die "Set DASHBOARD_HOST in .env."
  [[ -n "${ACME_EMAIL:-}" && "$ACME_EMAIL" != "ops@example.org" ]] || die "Set ACME_EMAIL in .env."
  case "${AUTH_MODE:-}" in none|basic|oidc) ;; *) die "AUTH_MODE must be none, basic or oidc." ;; esac

  info "Preparing directories"
  mkdir -p acme auth dynamic
  [[ -f acme/acme.json ]] || : > acme/acme.json
  chmod 600 acme/acme.json
  [[ -f "$USERS_FILE" ]] || : > "$USERS_FILE"
  chmod 644 "$USERS_FILE"

  if [[ "$AUTH_MODE" == "oidc" ]]; then
    for v in AUTH_HOST GITLAB_URL GITLAB_CLIENT_ID GITLAB_CLIENT_SECRET; do
      [[ -n "${!v:-}" ]] || die "AUTH_MODE=oidc requires $v in .env."
    done
    [[ -n "${GITLAB_GROUPS:-}" ]] || warn "GITLAB_GROUPS is empty – every user of ${GITLAB_URL} can log in."
    if [[ -z "${OAUTH2_COOKIE_SECRET:-}" ]]; then
      OAUTH2_COOKIE_SECRET=$(head -c 32 /dev/urandom | base64 | tr -- '+/' '-_' | tr -d '\n')
      set_env_value OAUTH2_COOKIE_SECRET "$OAUTH2_COOKIE_SECRET"
      info "Generated OAUTH2_COOKIE_SECRET and stored it in .env"
    fi
  fi

  if [[ -z "${GATEWAY_SECRET:-}" ]]; then
    GATEWAY_SECRET=$(head -c 48 /dev/urandom | base64 | tr -- '+/' '-_' | tr -d '\n=')
    set_env_value GATEWAY_SECRET "$GATEWAY_SECRET"
    export GATEWAY_SECRET
    info "Generated GATEWAY_SECRET and stored it in .env"
  fi
  if [[ -z "${MERCURE_PUBLISHER_JWT_KEY:-}" ]]; then
    MERCURE_PUBLISHER_JWT_KEY=$(head -c 48 /dev/urandom | base64 | tr -- '+/' '-_' | tr -d '\n=')
    set_env_value MERCURE_PUBLISHER_JWT_KEY "$MERCURE_PUBLISHER_JWT_KEY"
    export MERCURE_PUBLISHER_JWT_KEY
    info "Generated MERCURE_PUBLISHER_JWT_KEY and stored it in .env"
  fi
  if [[ -n "${DASHBOARD_ADMINS:-}" ]]; then
    if [[ "$AUTH_MODE" == "none" ]]; then
      warn "DASHBOARD_ADMINS is set, but AUTH_MODE=none has no logged-in users – nobody can stop/start environments."
    else
      info "Stop/start in the dashboard is limited to: $DASHBOARD_ADMINS"
    fi
  fi

  if [[ "$AUTH_MODE" == "basic" && ! -s "$USERS_FILE" ]]; then
    warn "No basic-auth users yet – add one with: ./install.sh add-user <name>"
  fi
  if [[ "$AUTH_MODE" == "oidc" && -s "$USERS_FILE" ]]; then
    warn "Basic auth is accepted in addition to GitLab login for: $(cut -d: -f1 "$USERS_FILE" | paste -sd, -) (remove with ./install.sh remove-user <name>)"
  fi

  info "Activating auth mode: $AUTH_MODE"
  cp "templates/review-auth.${AUTH_MODE}.yml" "$AUTH_FILE"

  info "Pulling images"
  compose pull --quiet --ignore-buildable

  info "Building dashboard, events service and Docker gateway"
  compose build --pull dashboard events gateway

  info "Starting services"
  compose up -d --remove-orphans
  if [[ "$AUTH_MODE" != "oidc" ]]; then
    docker compose --profile oidc rm -sf oauth2-proxy >/dev/null 2>&1 || true
  fi

  if [[ $EUID -eq 0 ]]; then
    info "Installing image cleanup cron (/etc/cron.d/review-infra)"
    cat > /etc/cron.d/review-infra <<'EOF'
# Remove images no longer used by any container (old MR builds)
17 3 * * * root docker image prune -af --filter "until=72h" >/dev/null 2>&1
EOF
    chmod 644 /etc/cron.d/review-infra
  else
    warn "Not running as root – skipped installing the image cleanup cron."
  fi

  cat <<EOF

Done.
  Dashboard:        https://${DASHBOARD_HOST}/
  MR environments:  https://mr-<iid>.${BASE_DOMAIN}/
EOF
  [[ "$AUTH_MODE" == "oidc" ]] && echo "  OIDC callback:    https://${AUTH_HOST}/oauth2/callback  (register in GitLab)"
  echo
  echo "Make sure DNS points *.${BASE_DOMAIN} to this host and ports 80/443 are reachable."
}

cmd_add_user() {
  local user=${1:-} pw pw2 line tmp
  [[ -n "$user" ]] || die "Usage: ./install.sh add-user <name>"
  [[ "$user" =~ ^[A-Za-z0-9._-]+$ ]] || die "Invalid user name."
  require_docker
  mkdir -p auth; [[ -f "$USERS_FILE" ]] || : > "$USERS_FILE"

  read -rsp "Password for $user: " pw; echo
  read -rsp "Repeat password: " pw2; echo
  [[ -n "$pw" ]] || die "Empty password."
  [[ "$pw" == "$pw2" ]] || die "Passwords do not match."

  line=$(printf '%s' "$pw" | docker run --rm -i httpd:2.4-alpine htpasswd -niB "$user") \
    || die "Could not generate the password hash."

  tmp=$(mktemp)
  awk -F: -v u="$user" '$1 != u' "$USERS_FILE" > "$tmp"
  printf '%s\n' "$line" >> "$tmp"
  cat "$tmp" > "$USERS_FILE"; rm -f "$tmp"
  reload_auth
  info "User '$user' saved."
}

cmd_remove_user() {
  local user=${1:-} tmp
  [[ -n "$user" ]] || die "Usage: ./install.sh remove-user <name>"
  [[ -f "$USERS_FILE" ]] || die "No users file."
  grep -q "^${user}:" "$USERS_FILE" || die "User '$user' not found."
  tmp=$(mktemp)
  awk -F: -v u="$user" '$1 != u' "$USERS_FILE" > "$tmp"
  cat "$tmp" > "$USERS_FILE"; rm -f "$tmp"
  reload_auth
  info "User '$user' removed."
}

cmd_users() {
  [[ -s "$USERS_FILE" ]] || { echo "(no users)"; return; }
  cut -d: -f1 "$USERS_FILE"
}

cmd_status() {
  require_docker
  load_env
  info "Infrastructure"
  compose ps
  echo
  info "Deployed environments (app containers)"
  docker ps -a --filter label=review.title \
    --format 'table {{.Label "review.type"}}\t{{.Label "review.project"}}\t{{.Label "review.mr"}}\t{{.Label "review.branch"}}\t{{.Label "review.variant"}}\t{{.Status}}\t{{.Label "review.url"}}'
}

# --- Environments (cards) ------------------------------------------------------------------
# A card is all containers of one MR (review.mr) or protected branch (review.type=branch +
# review.branch) of one project, across all variants – the same grouping as the dashboard.

parse_ref() {   # parse_ref REF – sets REF_TYPE and REF_VALUE
  case "${1:-}" in
    mr:[1-9]*)  REF_TYPE=mr;     REF_VALUE=${1#mr:}; [[ "$REF_VALUE" =~ ^[0-9]+$ ]] || die "Invalid MR IID in '$1'." ;;
    branch:?*)  REF_TYPE=branch; REF_VALUE=${1#branch:} ;;
    *) die "REF must be mr:<iid> or branch:<name>, got '${1:-}'." ;;
  esac
}

card_containers() {   # card_containers PROJECT – prints "id<TAB>role<TAB>compose project<TAB>name" per container
  local project=$1 filter
  if [[ "$REF_TYPE" == mr ]]; then filter=(--filter "label=review.mr=$REF_VALUE"); else filter=(--filter "label=review.type=branch" --filter "label=review.branch=$REF_VALUE"); fi
  docker ps -a "${filter[@]}" \
    --format '{{.ID}}\t{{.Label "review.type"}}\t{{.Label "review.project"}}\t{{.Label "review.role"}}\t{{.Label "com.docker.compose.project"}}\t{{.Names}}' |
    awk -F'\t' -v type="$REF_TYPE" -v project="$project" '
      { t = ($2 == "branch") ? "branch" : "mr" }
      t == type && $3 == project { print $1 "\t" ($4 == "" ? "app" : $4) "\t" $5 "\t" $6 }'
}

cmd_env() {
  local action=${1:-list}; shift || true
  require_docker

  if [[ "$action" == list ]]; then
    # Docker ANDs label filters: one query for MR containers, one for branch containers (deduplicated by ID)
    local fmt='{{.ID}}\t{{.Label "review.type"}}\t{{.Label "review.project"}}\t{{.Label "review.mr"}}\t{{.Label "review.branch"}}\t{{.State}}'
    { docker ps -a --filter label=review.mr --format "$fmt"
      docker ps -a --filter label=review.type=branch --format "$fmt"
    } | awk -F'\t' '
      seen[$1]++ { next }
      { if ($2 == "branch") ref = "branch:" $5; else if ($4 + 0 > 0) ref = "mr:" $4; else next
        key = ($3 == "" ? "-" : $3) "\t" ref; total[key]++; if ($6 == "running") running[key]++ }
      END { for (k in total) printf "%s\t%d/%d running\n", k, running[k] + 0, total[k] }' |
      sort | { printf 'PROJECT\tREF\tCONTAINERS\n'; cat; } | column -t -s $'\t'
    return
  fi

  local project=${1:-} ref=${2:-}; shift 2 || die "Usage: ./install.sh env $action PROJECT mr:<iid>|branch:<name>"
  parse_ref "$ref"
  local rows; rows=$(card_containers "$project")
  [[ -n "$rows" ]] || die "No containers found for $project $ref."

  case "$action" in
    stop)
      info "Stopping $project $ref"
      cut -f1 <<<"$rows" | xargs docker stop >/dev/null
      cut -f4 <<<"$rows" | sed 's/^/    stopped /'
      ;;
    start)
      info "Starting $project $ref"
      # Sub-services (database, …) before the apps that depend on them
      local services apps
      services=$(awk -F'\t' '$2 != "app" {print $1}' <<<"$rows")
      apps=$(awk -F'\t' '$2 == "app" {print $1}' <<<"$rows")
      [[ -z "$services" ]] || xargs docker start <<<"$services" >/dev/null
      [[ -z "$apps" ]] || xargs docker start <<<"$apps" >/dev/null
      cut -f4 <<<"$rows" | sed 's/^/    started /'
      ;;
    remove)
      local yes=false volumes=(--volumes) opt
      for opt in "$@"; do
        case "$opt" in
          -y|--yes) yes=true ;;
          --keep-volumes) volumes=() ;;
          *) die "Unknown option '$opt'." ;;
        esac
      done
      local stacks loose
      stacks=$(awk -F'\t' '$3 != "" {print $3}' <<<"$rows" | sort -u)
      loose=$(awk -F'\t' '$3 == "" {print $1}' <<<"$rows")
      echo "Removing $project $ref:"
      cut -f4 <<<"$rows" | sed 's/^/    /'
      [[ ${#volumes[@]} -gt 0 ]] && echo "  including the volumes of the compose projects: $(tr '\n' ' ' <<<"$stacks")"
      if [[ "$yes" != true ]]; then
        read -rp "Continue? [y/N] " answer
        [[ "$answer" =~ ^[yYjJ] ]] || die "Aborted."
      fi
      local stack
      for stack in $stacks; do
        info "docker compose -p $stack down"
        docker compose -p "$stack" down --remove-orphans "${volumes[@]}"
      done
      [[ -z "$loose" ]] || xargs docker rm -f <<<"$loose" >/dev/null
      info "Removed $project $ref."
      ;;
    *) die "Unknown env command '$action' – see ./install.sh help" ;;
  esac
}

case "${1:-install}" in
  install)      cmd_install ;;
  add-user)     shift; cmd_add_user "${1:-}" ;;
  remove-user)  shift; cmd_remove_user "${1:-}" ;;
  users)        cmd_users ;;
  status)       cmd_status ;;
  env)          shift; cmd_env "$@" ;;
  -h|--help|help) sed -n '2,14p' "$0" | sed 's/^# \{0,1\}//' ;;
  *) die "Unknown command '$1' – see ./install.sh help" ;;
esac
