# shellcheck shell=bash
# Settings and helpers shared by setup.sh, scenarios.sh and teardown.sh.
# Every default can be overridden from the environment.
# shellcheck disable=SC2034  # the variables are used by the scripts that source this

E2E_ROOT=${E2E_ROOT:-/opt/serveros-e2e}

# Where the code under test comes from: the midego1 forks as origin, serveroshq as upstream.
PANEL_REPO=${PANEL_REPO:-https://github.com/midego1/panel.git}
PANEL_UPSTREAM=${PANEL_UPSTREAM:-https://github.com/serveroshq/panel.git}
DAEMON_REPO=${DAEMON_REPO:-https://github.com/midego1/daemon.git}
DAEMON_UPSTREAM=${DAEMON_UPSTREAM:-https://github.com/serveroshq/daemon.git}
# The first ref is checked out, the others are merged into it. A ref is a
# remote branch (origin/x, upstream/main) or a commit, so a run is pinned. A
# range A..B is applied instead as one change (what B changed since A), for a
# branch whose first part was squash-merged into main already.
# Panel: main at 40b567b, which has #198 (audit) and #199 squash-merged,
# + openbao-secret-rotation-app-v5 (rotation, rebuilt on that main)
# + openbao-wrap-path (sends each wrap's path to a daemon whose hello says deploy_secrets_path).
PANEL_REFS=${PANEL_REFS:-"40b567bb70effb80e4b3f0954415274488b8be44 5aebe740c6638e3f3aa720d00f438ae0b6522756 e16af5afa133317f9a0cd18f0192066f4c2eca35"}
# Already inside those; setup checks that they are (#198 and #199 as merged into main).
PANEL_STACK=${PANEL_STACK:-"cca0289 40b567b"}
# Daemon: main at c05fd8c, with #49, #51, #54, #55 and #56 merged (#55 squashed from 3ddbf61).
DAEMON_REFS=${DAEMON_REFS:-"c05fd8c6b3a6bd5542a31d00bf6183b067ec8d7d"}
# The daemon without deploy_secrets: main just before #51 was merged.
OLD_DAEMON_REF=${OLD_DAEMON_REF:-5ff19b5^}
# A daemon with deploy_secrets but from before #55, so no deploy_secrets_path:
# main just before #55 was merged. It runs on the second machine.
MID_DAEMON_REF=${MID_DAEMON_REF:-c05fd8c6b3a6bd5542a31d00bf6183b067ec8d7d^}
TEST_BRANCH=e2e-test

# Versions stamped on the two daemons built here. The panel turns the keep
# feature on from DAEMON_VERSION, so the old one is below it.
DAEMON_VERSION=v0.1.1-pre.900
OLD_DAEMON_VERSION=v0.1.1-pre.899
# Only a different stamp, so the panel offers its own build; its code is older (MID_DAEMON_REF).
MID_DAEMON_VERSION=v0.1.1-pre.901
BACKUP_KEEP_SINCE=0.1.1-pre.900

# A private network for the machines. The panel, gateway, OpenBao and MinIO
# listen only on its host address, never on the VM's public one.
NET=serveros-e2e
SUBNET=${E2E_SUBNET:-10.231.250.0/24}
HOST_IP=${E2E_HOST_IP:-10.231.250.1}
PANEL_HOST=panel.e2e.test
GATEWAY_HOST=gateway.e2e.test
BAO_HOST=bao.e2e.test
S3_HOST=s3.e2e.test
ALL_HOSTS="$PANEL_HOST $GATEWAY_HOST $BAO_HOST $S3_HOST"
PANEL_URL=https://$PANEL_HOST
# The gateway's own API, on loopback. Not 8090: cloud VMs often have something there.
GATEWAY_INTERNAL_PORT=${E2E_GATEWAY_INTERNAL_PORT:-18090}
BAO_URL=https://$BAO_HOST:8200
# Not 443, so the endpoint carries a port (s3.e2e.test:9443). Daemons before
# serveroshq/daemon#54 signed an upload for host:port but sent "Host: host",
# and every backup failed with SignatureDoesNotMatch. E2E_S3_PORT=443 drops it.
S3_PORT=${E2E_S3_PORT:-9443}
S3_ENDPOINT=$S3_HOST
[ "$S3_PORT" = 443 ] || S3_ENDPOINT=$S3_HOST:$S3_PORT

OPENBAO_IMAGE=${OPENBAO_IMAGE:-openbao/openbao:2.6.6}
# MinIO no longer publishes images; this is the community build.
MINIO_IMAGE=${MINIO_IMAGE:-pgsty/minio:RELEASE.2026-08-04T00-00-00Z}
S3_BUCKET=serveros-e2e
S3_USER=e2ebackup

# A small public repository with a Dockerfile (port 8000), for builds and previews.
TEST_REPO=${TEST_REPO:-https://github.com/crccheck/docker-hello-world.git}
TEST_REPO_NAME=${TEST_REPO_NAME:-crccheck/docker-hello-world}
TEST_REPO_PORT=${TEST_REPO_PORT:-8000}
TEST_REPO_COMMIT=${TEST_REPO_COMMIT:-bbed28cb775515c10d98d8e807aae4ac06e0fa8c}

NODE=e2e-node
OLD_NODE=e2e-old
# A second machine, with the daemon from before #55: same-named apps on two
# machines, and a daemon that is sent no wrap path.
NODE2=e2e-two
PANEL_USER=serveros-e2e
OWNER_EMAIL=owner@e2e.test
WORKSPACE=e2ekit
DB_NAME=serveros_e2e
DESTINATION=e2e-minio

PANEL_DIR=$E2E_ROOT/panel
DAEMON_DIR=$E2E_ROOT/daemon
OLD_DAEMON_DIR=$E2E_ROOT/daemon-old
MID_DAEMON_DIR=$E2E_ROOT/daemon-mid
# The gateway the self-hosted image pins (docker/self-hosted/Dockerfile), built beside ours.
PINNED_GATEWAY_DIR=$E2E_ROOT/gateway-pinned
STATE=$E2E_ROOT/state
LOGS=$E2E_ROOT/logs
LIB=$E2E_ROOT/lib
CERTS=$E2E_ROOT/certs
CA=$CERTS/ca.crt
SECRETS=$STATE/secrets.env
TAP=$STATE/tap
export CARGO_HOME=$E2E_ROOT/cargo
export RUSTUP_HOME=$E2E_ROOT/rustup
export PATH=$E2E_ROOT/node/bin:$CARGO_HOME/bin:$PATH

log() { printf '%s [e2e] %s\n' "$(date -u +%H:%M:%S)" "$*" >&2; }
die_setup() { log "ERROR: $*"; exit 1; }

require_root() { [ "$(id -u)" -eq 0 ] || die_setup "run this as root (sudo)"; }

# --- generated secrets, kept root-only outside the repository ---

secret_get() { [ -f "$SECRETS" ] && sed -n "s/^$1=//p" "$SECRETS" | tail -n1; }

secret_set() {
    local tmp
    tmp=$(mktemp "$STATE/.secrets.XXXXXX")
    grep -v "^$1=" "$SECRETS" >"$tmp" 2>/dev/null || true
    printf '%s=%s\n' "$1" "$2" >>"$tmp"
    mv "$tmp" "$SECRETS"
}

secret_ensure() { [ -n "$(secret_get "$1")" ] || secret_set "$1" "$(openssl rand -hex "${2:-24}")"; }

# --- the panel ---

# A command as the panel's user, in the panel's folder.
panel_run() {
    (cd "$PANEL_DIR" && runuser -u "$PANEL_USER" -- env HOME="$E2E_ROOT/home" PATH="$PATH" "$@")
}

artisan() { panel_run php artisan "$@"; }

# Reads (and the few writes with no API) through lib/panel.php.
helper() { panel_run env E2E_PANEL="$PANEL_DIR" php "$LIB/panel.php" "$@"; }

# KEY=value in the panel's .env, replacing the line if there is one.
panel_env() {
    local key=$1 value=$2 file=$PANEL_DIR/.env
    if grep -qE "^#? ?${key}=" "$file"; then
        sed -i -E "s|^#? ?${key}=.*|${key}=${value}|" "$file"
    else
        printf '%s=%s\n' "$key" "$value" >>"$file"
    fi
    chown "$PANEL_USER:$PANEL_USER" "$file"
}

restart_panel() {
    artisan config:clear >/dev/null
    systemctl restart php8.4-fpm serveros-e2e-queue
}

# --- the panel's HTTP API (bearer key) ---

# api TOOL JSON: sets API_STATUS and API_BODY. Never call it in $( ).
api() {
    local out
    out=$(printf '%s' "$2" | curl -sS --max-time 90 --cacert "$CA" -H @"$STATE/api.headers" \
        -H 'Content-Type: application/json' -H 'Accept: application/json' \
        --data-binary @- -w '\n%{http_code}' "$PANEL_URL/api/v1/tools/$1")
    API_STATUS=${out##*$'\n'}
    API_BODY=${out%$'\n'*}
}

api_ok() {
    api "$@"
    [ "$API_STATUS" = 200 ] && return 0
    log "API $1 answered $API_STATUS: $API_BODY"
    return 1
}

api_error() { jq -r '.error.message // empty' <<<"$API_BODY"; }

# --- the panel's web routes, for what has no API tool (what a click would do) ---

xsrf() {
    awk '$6 == "XSRF-TOKEN" { print $7 }' "$STATE/web.cookies" | tail -n1 \
        | python3 -I -c 'import sys, urllib.parse; print(urllib.parse.unquote(sys.stdin.read().strip()))'
}

web_raw() {
    local method=$1 path=$2 body=${3:-} out
    out=$(printf '%s' "$body" | curl -sS --max-time 90 --cacert "$CA" -c "$STATE/web.cookies" -b "$STATE/web.cookies" \
        -X "$method" -H "X-XSRF-TOKEN: $(xsrf)" -H 'Accept: application/json' -H 'Content-Type: application/json' \
        --data-binary @- -w '\n%{http_code}' "$PANEL_URL$path")
    WEB_STATUS=${out##*$'\n'}
    WEB_BODY=${out%$'\n'*}
}

web_login() {
    local body
    rm -f "$STATE/web.cookies"
    (umask 077 && : >"$STATE/web.cookies")
    curl -sS --max-time 60 --cacert "$CA" -c "$STATE/web.cookies" -b "$STATE/web.cookies" -o /dev/null "$PANEL_URL/login"
    body=$(OWNER_PASSWORD=$(secret_get OWNER_PASSWORD) jq -n --arg email "$OWNER_EMAIL" '{email: $email, password: env.OWNER_PASSWORD}')
    web_raw POST /login "$body"
    [ "$WEB_STATUS" = 200 ] || { log "sign-in answered $WEB_STATUS: ${WEB_BODY:0:300}"; return 1; }
}

# web METHOD PATH [JSON]: succeeds on 2xx or a redirect. Sets WEB_STATUS, WEB_BODY.
web() {
    web_raw "$@"
    case $WEB_STATUS in
        2??|30?) return 0 ;;
        *) log "$1 $2 answered $WEB_STATUS: ${WEB_BODY:0:500}"; return 1 ;;
    esac
}

# --- OpenBao, MinIO, machines ---

bao() {
    docker exec -i -e BAO_ADDR=http://127.0.0.1:8200 -e BAO_TOKEN="$(secret_get BAO_ROOT_TOKEN)" e2e-openbao bao "$@"
}

# bao_put PATH KEY VALUE (the value goes over stdin, not the command line)
bao_put() { E2E_VALUE=$3 jq -n --arg key "$2" '{($key): env.E2E_VALUE}' | bao kv put "$1" - >/dev/null; }

mc() {
    docker exec -e MC_HOST_local="http://e2eroot:$(secret_get MINIO_ROOT_PASSWORD)@127.0.0.1:9000" e2e-minio mc "$@"
}

on_node() { local node=$1; shift; docker exec "$node" "$@"; }

# wait_until SECONDS DESCRIPTION COMMAND...
wait_until() {
    local deadline=$((SECONDS + $1)) what=$2
    shift 2
    until "$@" >/dev/null 2>&1; do
        [ "$SECONDS" -lt "$deadline" ] || { log "timed out waiting for $what"; return 1; }
        sleep 2
    done
}

machine_json() { helper machine "$WORKSPACE" "$1"; }

machine_online() { [ "$(machine_json "$1" | jq -r '.status // empty')" = online ]; }
