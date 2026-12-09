#!/usr/bin/env bash
# Set up the whole ServerOS stack under test on one throwaway Ubuntu 24.04 VM:
# the panel and gateway on the VM, OpenBao and MinIO in Docker, and two
# "machines" (systemd containers) running the daemon. Safe to run again.
#
#   sudo e2e/setup.sh
#
# Then: sudo e2e/scenarios.sh
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

require_root
export DEBIAN_FRONTEND=noninteractive
# The Composer installer runs as root; the panel's own installs don't.
export COMPOSER_ALLOW_SUPERUSER=1
umask 022

install -d -m 0755 "$E2E_ROOT" "$LOGS" "$LIB" "$CERTS" "$E2E_ROOT/bin"
install -d -m 0711 "$STATE"
# Commands run as other users start here: they can't read root's own folders.
cd "$E2E_ROOT"
LOG=$LOGS/setup-$(date -u +%Y%m%d-%H%M%S).log
exec > >(tee -a "$LOG") 2>&1

STEP=start
finish() {
    local rc=$?
    [ "$rc" -eq 0 ] || echo "FAIL  setup: $STEP (exit $rc). Log: $LOG"
}
trap finish EXIT
step() { STEP=$1; printf '\n==== %s\n' "$1"; }
ok() { echo "PASS  setup: $STEP${1:+ ($1)}"; }

(umask 077 && touch "$SECRETS")
install -m 0644 "$HERE/lib/panel.php" "$HERE/lib/bao-tap.py" "$LIB/"

# ---------------------------------------------------------------- preflight
step "preflight"
# shellcheck source=/dev/null
. /etc/os-release
[ "$ID $VERSION_ID" = "ubuntu 24.04" ] || die_setup "this kit is written for Ubuntu 24.04, this is $PRETTY_NAME"
cores=$(nproc)
mem_mb=$(awk '/MemTotal/ { print int($2 / 1024) }' /proc/meminfo)
disk_gb=$(df -BG --output=avail "$E2E_ROOT" | tail -n1 | tr -dc '0-9')
[ "$cores" -ge 4 ] || die_setup "needs 4 cores, this has $cores"
[ "$mem_mb" -ge 7400 ] || die_setup "needs 8 GB of memory, this has ${mem_mb} MB"
[ "$disk_gb" -ge 25 ] || die_setup "needs 25 GB of free disk, this has ${disk_gb} GB"
[ -d /run/systemd/system ] || die_setup "needs systemd on the VM"
# Something else on a port the kit needs shows up here, not as a puzzle later.
for port in 443 8200 8443 "$S3_PORT" "$GATEWAY_INTERNAL_PORT" 18200 18201 19000; do
    holder=$(ss -ltnpH "sport = :$port")
    case $holder in
        ''|*'"caddy"'*|*'"serveros-gatewa'*|*'"docker-proxy"'*|*'"python3"'*) ;;
        *) die_setup "port $port is taken: $holder" ;;
    esac
done
ok "$cores cores, ${mem_mb} MB, ${disk_gb} GB free"

# ---------------------------------------------------------------- packages
step "packages"
apt-get update -q
apt-get install -y -q ca-certificates curl git jq openssl python3 sqlite3 unzip xz-utils \
    build-essential pkg-config software-properties-common caddy postgresql
command -v docker >/dev/null || apt-get install -y -q docker.io docker-buildx
systemctl enable --now docker postgresql
docker info >/dev/null
if ! command -v php8.4 >/dev/null; then
    add-apt-repository -y ppa:ondrej/php
    apt-get update -q
fi
apt-get install -y -q php8.4-cli php8.4-fpm php8.4-bcmath php8.4-curl php8.4-gd php8.4-intl \
    php8.4-mbstring php8.4-pgsql php8.4-sqlite3 php8.4-xml php8.4-zip
update-alternatives --set php /usr/bin/php8.4
ok

step "composer, node, rust"
if ! command -v composer >/dev/null; then
    tmp=$(mktemp -d)
    curl -fsSL https://getcomposer.org/installer -o "$tmp/composer-setup.php"
    expected=$(curl -fsSL https://composer.github.io/installer.sig)
    actual=$(sha384sum "$tmp/composer-setup.php" | awk '{ print $1 }')
    [ "$expected" = "$actual" ] || die_setup "the Composer installer's checksum doesn't match"
    php "$tmp/composer-setup.php" --quiet --install-dir=/usr/local/bin --filename=composer
    rm -rf "$tmp"
fi
case "$(uname -m)" in
    x86_64) NODE_ARCH=x64 ARCH=amd64 ;;
    aarch64) NODE_ARCH=arm64 ARCH=arm64 ;;
    *) die_setup "unsupported CPU $(uname -m)" ;;
esac
if ! "$E2E_ROOT/node/bin/node" -v 2>/dev/null | grep -q '^v22\.'; then
    tmp=$(mktemp -d)
    base=https://nodejs.org/dist/latest-v22.x
    curl -fsSL "$base/SHASUMS256.txt" -o "$tmp/SHASUMS256.txt"
    file=$(awk -v suffix="linux-$NODE_ARCH.tar.xz" 'index($2, suffix) { print $2; exit }' "$tmp/SHASUMS256.txt")
    [ -n "$file" ] || die_setup "no Node 22 build listed for $NODE_ARCH"
    curl -fsSL "$base/$file" -o "$tmp/$file"
    (cd "$tmp" && grep " $file\$" SHASUMS256.txt | sha256sum -c -)
    rm -rf "$E2E_ROOT/node" && mkdir -p "$E2E_ROOT/node"
    tar -xJf "$tmp/$file" -C "$E2E_ROOT/node" --strip-components=1
    rm -rf "$tmp"
fi
if [ ! -x "$CARGO_HOME/bin/cargo" ]; then
    tmp=$(mktemp -d)
    curl -fsSL https://sh.rustup.rs -o "$tmp/rustup-init.sh"
    # Some images ship their own Rust; this one lives beside it, in $E2E_ROOT.
    RUSTUP_INIT_SKIP_PATH_CHECK=yes sh "$tmp/rustup-init.sh" -y --profile minimal --default-toolchain stable --no-modify-path
    rm -rf "$tmp"
fi
chmod -R a+rX "$E2E_ROOT/node"
ok "node $(node -v), $(cargo --version), $(COMPOSER_ALLOW_SUPERUSER=1 composer --version --no-interaction 2>/dev/null | head -n1)"

# ---------------------------------------------------------------- sources
id "$PANEL_USER" >/dev/null 2>&1 || useradd --system --home-dir "$E2E_ROOT/home" --shell /bin/bash "$PANEL_USER"
install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$E2E_ROOT/home"
install -d -m 0755 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR" "$LOGS/panel"
install -d -m 0700 -o "$PANEL_USER" -g "$PANEL_USER" "$TAP"

RUNNER=()
DIR=
gitc() { "${RUNNER[@]}" git -C "$DIR" -c user.name=e2e -c user.email=e2e@e2e.test "$@"; }

# Both sides of a conflict in a Markdown file, one after the other.
union_merge() {
    local file=$1 tmp
    tmp=$(mktemp -d)
    gitc show ":1:$file" >"$tmp/base" 2>/dev/null || : >"$tmp/base"
    gitc show ":2:$file" >"$tmp/ours"
    gitc show ":3:$file" >"$tmp/theirs"
    git merge-file --union -p "$tmp/ours" "$tmp/base" "$tmp/theirs" | "${RUNNER[@]}" tee "$DIR/$file" >/dev/null
    rm -rf "$tmp"
    gitc add "$file"
}

# Only what's trivial is settled: translation files (their own script), docs,
# and files the kit has a resolution for (merges/NAME/FILE), made for exactly
# these two sides (FILE.sides holds their blob ids). Each is said in the log.
settle_conflicts() {
    local name=$1 file kept sides
    if gitc diff --name-only --diff-filter=U | grep -q '^lang/.*\.json$'; then
        (cd "$DIR" && "${RUNNER[@]}" php scripts/lang.php merge)
    fi
    for file in $(gitc diff --name-only --diff-filter=U); do
        kept=$HERE/merges/$name/$file
        case $file in
            docs/*.md) union_merge "$file"; log "kept both sides of $file (docs only)" ;;
            *)
                [ -f "$kept" ] || continue
                sides="$(gitc rev-parse ":2:$file") $(gitc rev-parse ":3:$file")"
                if [ "$sides" != "$(cat "$kept.sides")" ]; then
                    log "the kit's resolution of $file was made for other versions of it; not used"
                    continue
                fi
                # Read as root: the panel's user may not see the kit's folder.
                "${RUNNER[@]}" tee "$DIR/$file" <"$kept" >/dev/null || return 1
                cmp -s "$kept" "$DIR/$file" || return 1
                gitc add "$file" || return 1
                echo "CONFLICT RESOLVED FOR THE TEST ONLY: $file (both sides kept, from e2e/merges/$name)" | tee -a "$STATE/$name.conflicts"
                ;;
        esac
    done
    [ -z "$(gitc diff --name-only --diff-filter=U)" ] || return 1
    # Nothing settled may keep a conflict marker (this runs where set -e is off).
    ! gitc diff --cached --name-only -z | (cd "$DIR" && xargs -0r grep -lE '^(<<<<<<<|>>>>>>>) ')
}

# merge_branches NAME REF...  (in $DIR; makes $TEST_BRANCH unless it's current)
merge_branches() {
    local name=$1 inputs branch
    shift
    inputs=$(for branch in "$@"; do
        if [[ $branch == *..* ]]; then
            echo "$(gitc rev-parse "${branch%%..*}^{commit}")..$(gitc rev-parse "${branch##*..}^{commit}")"
        else
            gitc rev-parse "$branch^{commit}"
        fi
    done)
    if [ -f "$STATE/$name.inputs" ] && [ "$(cat "$STATE/$name.inputs")" = "$inputs" ] \
        && [ "$(gitc rev-parse --abbrev-ref HEAD)" = "$TEST_BRANCH" ]; then
        log "$name: $TEST_BRANCH already merged from these commits"
        return 0
    fi
    rm -f "$STATE/$name.inputs" "$STATE/$name.conflicts"
    gitc merge --abort 2>/dev/null || true
    gitc reset -q --hard
    gitc checkout -q -B "$TEST_BRANCH" "$1"
    shift
    for branch in "$@"; do
        if [[ $branch == *..* ]]; then
            # What the range changed, as one commit, picked onto what is merged so far.
            local squashed
            squashed=$(gitc commit-tree "${branch##*..}^{tree}" -p "${branch%%..*}" -m "e2e: $branch as one change")
            if gitc cherry-pick "$squashed"; then
                continue
            elif settle_conflicts "$name"; then
                gitc -c core.editor=true cherry-pick --continue
                continue
            else
                echo "Conflicts picking $branch into $name that need a person:"
                gitc diff --name-only --diff-filter=U | sed 's/^/    /'
                gitc cherry-pick --abort
                die_setup "$name: resolve the conflict between the branches, push the fix, and run setup again"
            fi
        fi
        if ! gitc merge --no-ff --no-edit "$branch"; then
            if settle_conflicts "$name"; then
                gitc commit --no-edit -q
            else
                echo "Conflicts merging $branch into $name that need a person:"
                gitc diff --name-only --diff-filter=U | sed 's/^/    /'
                gitc merge --abort
                die_setup "$name: resolve the conflict between the branches, push the fix, and run setup again"
            fi
        fi
    done
    printf '%s' "$inputs" >"$STATE/$name.inputs"
}

step "panel sources: $PANEL_REFS"
RUNNER=(runuser -u "$PANEL_USER" -- env HOME="$E2E_ROOT/home")
DIR=$PANEL_DIR
[ -d "$PANEL_DIR/.git" ] || "${RUNNER[@]}" git clone -q "$PANEL_REPO" "$PANEL_DIR"
gitc remote get-url upstream >/dev/null 2>&1 || gitc remote add upstream "$PANEL_UPSTREAM"
gitc fetch -q origin
gitc fetch -q upstream
# A new merge resets the tree, test patch and all; it is applied again below.
# shellcheck disable=SC2086  # a list of refs
merge_branches panel $PANEL_REFS
for branch in $PANEL_STACK; do
    gitc merge-base --is-ancestor "$branch" HEAD || die_setup "$branch is not inside the merged panel"
done
for branch in $PANEL_REFS; do
    [[ $branch == *..* ]] && { echo "    $branch (as one change)"; continue; }
    echo "    $branch $(gitc rev-parse --short "$branch^{commit}")"
done
[ ! -f "$STATE/panel.conflicts" ] || sed 's/^/    /' "$STATE/panel.conflicts"
! grep -rlE '^(<<<<<<<|>>>>>>>) ' "$PANEL_DIR/app" "$PANEL_DIR/tests" || die_setup "the merged panel has conflict markers"
# Nothing the kit changes: the tree is exactly the merge.
[ -z "$(gitc status --porcelain --untracked-files=no)" ] || die_setup "the merged panel has changes of its own"
ok "$TEST_BRANCH is $(gitc rev-parse --short HEAD)"

step "daemon sources: $DAEMON_REFS"
RUNNER=()
DIR=$DAEMON_DIR
[ -d "$DAEMON_DIR/.git" ] || git clone -q "$DAEMON_REPO" "$DAEMON_DIR"
gitc remote get-url upstream >/dev/null 2>&1 || gitc remote add upstream "$DAEMON_UPSTREAM"
gitc fetch -q origin
gitc fetch -q --tags upstream
# A new merge resets the tree, test patch and all; it is applied again below.
# shellcheck disable=SC2086  # a list of refs
merge_branches daemon $DAEMON_REFS
for branch in $DAEMON_REFS; do
    echo "    $branch $(gitc rev-parse --short "$branch^{commit}")"
done
# The "old" daemon: upstream just before deploy_secrets.
old_base=$(gitc rev-parse "$OLD_DAEMON_REF^{commit}")
if [ -e "$OLD_DAEMON_DIR/.git" ]; then
    git -C "$OLD_DAEMON_DIR" checkout -q --detach "$old_base"
else
    gitc worktree add -q --detach "$OLD_DAEMON_DIR" "$old_base"
fi
grep -q deploy_secrets "$DAEMON_DIR/crates/daemon-protocol/src/messages.rs" || die_setup "the test daemon has no deploy_secrets"
if grep -q deploy_secrets "$OLD_DAEMON_DIR/crates/daemon-protocol/src/messages.rs"; then
    die_setup "the old daemon ($old_base) already has deploy_secrets, so the gating scenario would prove nothing"
fi
mid_base=$(gitc rev-parse "$MID_DAEMON_REF^{commit}")
if [ -e "$MID_DAEMON_DIR/.git" ]; then
    git -C "$MID_DAEMON_DIR" reset -q --hard
    git -C "$MID_DAEMON_DIR" checkout -q --detach "$mid_base"
else
    gitc worktree add -q --detach "$MID_DAEMON_DIR" "$mid_base"
fi
grep -q deploy_secrets "$MID_DAEMON_DIR/crates/daemon-protocol/src/messages.rs" || die_setup "the daemon from before #55 ($mid_base) has no deploy_secrets"
grep -q deploy_secrets_path "$DAEMON_DIR/crates/daemon-protocol/src/messages.rs" || die_setup "the test daemon has no deploy_secrets_path"
if grep -q deploy_secrets_path "$MID_DAEMON_DIR/crates/daemon-protocol/src/messages.rs"; then
    die_setup "the daemon from before #55 ($mid_base) already has deploy_secrets_path"
fi
git -C "$MID_DAEMON_DIR" apply "$HERE/patches/daemon-e2e-extra-ca.patch"
git -C "$DAEMON_DIR" apply --reverse --check "$HERE/patches/daemon-e2e-extra-ca.patch" 2>/dev/null \
    || git -C "$DAEMON_DIR" apply "$HERE/patches/daemon-e2e-extra-ca.patch"
# The gateway docker/self-hosted/Dockerfile builds, at the tag and commit it pins.
dockerfile=$PANEL_DIR/docker/self-hosted/Dockerfile
pinned_ref=$(sed -n 's/^ARG DAEMON_REF=//p' "$dockerfile")
pinned_commit=$(sed -n 's/^ARG DAEMON_COMMIT=//p' "$dockerfile")
[ -n "$pinned_ref" ] || die_setup "no ARG DAEMON_REF in $dockerfile"
[ "$(gitc rev-parse "$pinned_ref^{commit}")" = "$pinned_commit" ] || die_setup "the tag $pinned_ref is not $pinned_commit, as the Dockerfile says"
if [ -e "$PINNED_GATEWAY_DIR/.git" ]; then
    git -C "$PINNED_GATEWAY_DIR" checkout -q --detach "$pinned_commit"
else
    gitc worktree add -q --detach "$PINNED_GATEWAY_DIR" "$pinned_commit"
fi
printf '%s %s\n' "$pinned_ref" "$pinned_commit" >"$STATE/gateway-pinned.ref"
ok "$TEST_BRANCH is $(gitc rev-parse --short HEAD), old daemon is ${old_base:0:7}, before #55 is ${mid_base:0:7}, pinned gateway is $pinned_ref (${pinned_commit:0:7}), test CA patch applied"

# ---------------------------------------------------------------- build daemons
step "build daemons and gateway (the first run takes a while)"
build_daemon() {
    local dir=$1 version=$2 target=$3
    shift 3
    (cd "$dir" && SERVEROS_VERSION=$version SERVEROS_CHANNEL=dev SERVEROS_PANEL_URL=$PANEL_URL \
        SERVEROS_COMMIT=$(git rev-parse --short HEAD) CARGO_TARGET_DIR=$target cargo build --release "$@")
}
build_daemon "$DAEMON_DIR" "$DAEMON_VERSION" "$E2E_ROOT/target" -p serverosd -p serveros-gateway
build_daemon "$OLD_DAEMON_DIR" "$OLD_DAEMON_VERSION" "$E2E_ROOT/target-old" -p serverosd
build_daemon "$MID_DAEMON_DIR" "$MID_DAEMON_VERSION" "$E2E_ROOT/target-mid" -p serverosd
install -m 0755 "$E2E_ROOT/target-mid/release/serverosd" "$E2E_ROOT/bin/serverosd-mid"
(cd "$PINNED_GATEWAY_DIR" && CARGO_TARGET_DIR=$E2E_ROOT/target-pinned cargo build --release --locked -p serveros-gateway)
install -m 0755 "$E2E_ROOT/target-pinned/release/serveros-gateway" "$E2E_ROOT/bin/serveros-gateway-pinned"
install -m 0755 "$E2E_ROOT/target/release/serverosd" "$E2E_ROOT/bin/serverosd"
install -m 0755 "$E2E_ROOT/target-old/release/serverosd" "$E2E_ROOT/bin/serverosd-old"
# Moved into place, so a running gateway doesn't make the copy fail.
install -m 0755 "$E2E_ROOT/target/release/serveros-gateway" "$E2E_ROOT/bin/serveros-gateway-test"
# The gateway the service runs; the gateway-pin scenario swaps it for the pinned one and back.
install -m 0755 "$E2E_ROOT/bin/serveros-gateway-test" "$E2E_ROOT/bin/serveros-gateway.new"
mv "$E2E_ROOT/bin/serveros-gateway.new" "$E2E_ROOT/bin/serveros-gateway"
new_banner=$("$E2E_ROOT/bin/serverosd" version)
old_banner=$("$E2E_ROOT/bin/serverosd-old" version)
[[ $new_banner == *"${DAEMON_VERSION#v}"* ]] || die_setup "the daemon doesn't report $DAEMON_VERSION: $new_banner"
[[ $old_banner == *"${OLD_DAEMON_VERSION#v}"* ]] || die_setup "the old daemon doesn't report $OLD_DAEMON_VERSION: $old_banner"
ok "${new_banner%%$'\n'*}"

# ---------------------------------------------------------------- certificates, names, network
step "test CA, certificate, hosts, network"
if [ ! -f "$CA" ]; then
    cat >"$CERTS/ca.cnf" <<'CNF'
[req]
distinguished_name = dn
prompt = no
x509_extensions = v3_ca
[dn]
CN = serveros-e2e test CA
[v3_ca]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
CNF
    (umask 077 && openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 825 \
        -config "$CERTS/ca.cnf" -keyout "$CERTS/ca.key" -out "$CA")
    rm -f "$CERTS/server.crt"
fi
if [ ! -f "$CERTS/server.crt" ]; then
    cat >"$CERTS/server.ext" <<EXT
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature
extendedKeyUsage = serverAuth
authorityKeyIdentifier = keyid
subjectAltName = DNS:$PANEL_HOST,DNS:$BAO_HOST,DNS:$S3_HOST
EXT
    (umask 077 && openssl req -new -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes \
        -subj "/CN=$PANEL_HOST" -keyout "$CERTS/server.key" -out "$CERTS/server.csr")
    openssl x509 -req -in "$CERTS/server.csr" -CA "$CA" -CAkey "$CERTS/ca.key" -CAcreateserial \
        -days 825 -extfile "$CERTS/server.ext" -out "$CERTS/server.crt"
fi
chmod 0644 "$CA" "$CERTS/server.crt"
install -m 0644 "$CA" /usr/local/share/ca-certificates/serveros-e2e.crt
update-ca-certificates >/dev/null
install -d -m 0750 -o root -g caddy /etc/caddy/e2e
install -m 0640 -o root -g caddy "$CERTS/server.crt" "$CERTS/server.key" /etc/caddy/e2e/
sed -i '/# serveros-e2e$/d' /etc/hosts
printf '%s %s # serveros-e2e\n' "$HOST_IP" "$ALL_HOSTS" >>/etc/hosts
docker network inspect "$NET" >/dev/null 2>&1 \
    || docker network create --subnet "$SUBNET" --gateway "$HOST_IP" --opt com.docker.network.bridge.name=sos-e2e0 "$NET" >/dev/null
# With ufw on (some cloud images), the machines couldn't reach the panel.
if command -v ufw >/dev/null && [[ $(ufw status) == "Status: active"* ]]; then
    ufw allow in on sos-e2e0 from "$SUBNET" comment serveros-e2e >/dev/null
    ok "ufw lets the test network in"
else
    ok
fi

# ---------------------------------------------------------------- OpenBao
step "OpenBao (dev mode, kv v2 at secret/, AppRole)"
secret_ensure BAO_ROOT_TOKEN 24
if [ "$(docker inspect -f '{{.State.Running}}' e2e-openbao 2>/dev/null)" != true ] || ! bao token lookup >/dev/null 2>&1; then
    docker rm -f e2e-openbao >/dev/null 2>&1 || true
    docker run -d --name e2e-openbao --restart unless-stopped -p 127.0.0.1:18200:8200 \
        -e BAO_DEV_ROOT_TOKEN_ID="$(secret_get BAO_ROOT_TOKEN)" -e BAO_DEV_LISTEN_ADDRESS=0.0.0.0:8200 \
        "$OPENBAO_IMAGE" server -dev -dev-no-store-token >/dev/null
fi
wait_until 60 "OpenBao" bao status
[ "$(bao secrets list -format=json | jq -r '."secret/".options.version')" = 2 ] || die_setup "secret/ is not a kv v2 mount"
bao auth list -format=json | jq -e '."approle/"' >/dev/null || bao auth enable approle >/dev/null
bao policy write serveros-read - >/dev/null <<'POLICY'
path "secret/data/*" { capabilities = ["read"] }
path "secret/metadata/*" { capabilities = ["read"] }
POLICY
bao write auth/approle/role/serveros token_policies=default,serveros-read \
    token_ttl=5m token_max_ttl=15m secret_id_ttl=0 secret_id_num_uses=0 >/dev/null
role_id=$(secret_get APPROLE_ROLE_ID || true)
secret_id=$(secret_get APPROLE_SECRET_ID || true)
if [ -z "$role_id" ] || [ -z "$secret_id" ] \
    || ! bao write auth/approle/login role_id="$role_id" secret_id="$secret_id" >/dev/null 2>&1; then
    secret_set APPROLE_ROLE_ID "$(bao read -field=role_id auth/approle/role/serveros/role-id)"
    secret_set APPROLE_SECRET_ID "$(bao write -f -field=secret_id auth/approle/role/serveros/secret-id)"
fi
bao_put secret/shop DB_PASSWORD "e2eval-$(openssl rand -hex 20)"
# A secret the relay can wrap instead of the one asked for (creation-path).
bao_put secret/e2e-decoy DB_PASSWORD "e2eval-$(openssl rand -hex 20)"
ok "$(bao version | head -n1)"

# ---------------------------------------------------------------- MinIO
step "MinIO (S3)"
secret_ensure MINIO_ROOT_PASSWORD 24
secret_ensure S3_SECRET_KEY 20
if [ "$(docker inspect -f '{{.State.Running}}' e2e-minio 2>/dev/null)" != true ]; then
    docker rm -f e2e-minio >/dev/null 2>&1 || true
    docker run -d --name e2e-minio --restart unless-stopped -p 127.0.0.1:19000:9000 \
        -e MINIO_ROOT_USER=e2eroot -e MINIO_ROOT_PASSWORD="$(secret_get MINIO_ROOT_PASSWORD)" \
        -v e2e-minio-data:/data "$MINIO_IMAGE" server /data >/dev/null
fi
wait_until 60 "MinIO" curl -fsS http://127.0.0.1:19000/minio/health/live
mc mb --ignore-existing "local/$S3_BUCKET"
mc admin user add local "$S3_USER" "$(secret_get S3_SECRET_KEY)"
mc admin policy attach local readwrite --user "$S3_USER" 2>/dev/null || true
ok

# ---------------------------------------------------------------- OpenBao relay, Caddy
step "OpenBao relay and HTTPS (Caddy)"
cat >/etc/systemd/system/serveros-e2e-baotap.service <<UNIT
[Unit]
Description=ServerOS e2e: relay in front of the dev OpenBao

[Service]
User=$PANEL_USER
ExecStart=/usr/bin/python3 -I $LIB/bao-tap.py --listen 127.0.0.1:18201 --upstream 127.0.0.1:18200 --state $TAP
Restart=always

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable serveros-e2e-baotap >/dev/null 2>&1
systemctl restart serveros-e2e-baotap
[ -f /etc/caddy/Caddyfile.before-e2e ] || cp /etc/caddy/Caddyfile /etc/caddy/Caddyfile.before-e2e
cat >/etc/caddy/Caddyfile <<CADDY
{
	auto_https off
	admin off
}

https://$PANEL_HOST:443 {
	bind $HOST_IP
	tls /etc/caddy/e2e/server.crt /etc/caddy/e2e/server.key
	root * $PANEL_DIR/public
	php_fastcgi unix//run/php/serveros-e2e.sock
	file_server
}

https://$BAO_HOST:8200 {
	bind $HOST_IP
	tls /etc/caddy/e2e/server.crt /etc/caddy/e2e/server.key
	reverse_proxy 127.0.0.1:18201
}

https://$S3_HOST:$S3_PORT {
	bind $HOST_IP
	tls /etc/caddy/e2e/server.crt /etc/caddy/e2e/server.key
	reverse_proxy 127.0.0.1:19000
}
CADDY
caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null
systemctl enable caddy >/dev/null 2>&1
systemctl restart caddy
wait_until 30 "OpenBao over https" curl -fsS --cacert "$CA" "$BAO_URL/v1/sys/health"
ok

# ---------------------------------------------------------------- panel
step "panel: database, settings, dependencies, build"
secret_ensure DB_PASSWORD 24
secret_ensure GATEWAY_SECRET 32
secret_ensure OWNER_PASSWORD 18
db_password=$(secret_get DB_PASSWORD)
runuser -u postgres -- psql -tAc "select 1 from pg_roles where rolname='$DB_NAME'" | grep -q 1 \
    || runuser -u postgres -- psql -qc "create role $DB_NAME login"
printf "alter role %s password '%s';\n" "$DB_NAME" "$db_password" | runuser -u postgres -- psql -q
runuser -u postgres -- psql -tAc "select 1 from pg_database where datname='$DB_NAME'" | grep -q 1 \
    || runuser -u postgres -- createdb --owner="$DB_NAME" "$DB_NAME"

if [ ! -f "$PANEL_DIR/.env" ]; then
    install -m 0600 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/.env.example" "$PANEL_DIR/.env"
fi
while IFS='=' read -r key value; do
    panel_env "$key" "$value"
done <<ENV
APP_ENV=production
APP_DEBUG=false
APP_URL=$PANEL_URL
APP_DOMAIN=$PANEL_HOST
SESSION_DOMAIN=null
LOG_LEVEL=debug
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=$DB_NAME
DB_USERNAME=$DB_NAME
DB_PASSWORD=$db_password
CACHE_STORE=database
SESSION_DRIVER=database
QUEUE_CONNECTION=database
MAIL_MAILER=log
SERVEROS_EDITION=self-hosted
SERVEROS_TELEMETRY=false
SERVEROS_UPDATE_FEED_URL=
DAEMON_RELEASE_FEED_URL=
MONITORS_ALLOW_PRIVATE=true
DAEMON_INSTALL_READY=true
DAEMON_COMMANDS_ENABLED=true
DAEMON_GATEWAY_HOST=$GATEWAY_HOST:8443
DAEMON_GATEWAY_SECRET=$(secret_get GATEWAY_SECRET)
DAEMON_GATEWAY_INTERNAL_URL=http://127.0.0.1:$GATEWAY_INTERNAL_PORT
DAEMON_PANEL_URL=$PANEL_URL
DAEMON_INSTALL_URL=$PANEL_URL/install.sh
DAEMON_RELEASES_URL=$PANEL_URL/releases/daemon
DAEMON_PANEL_CA=$CA
DAEMON_BACKUP_KEEP_SINCE=$BACKUP_KEEP_SINCE
ENV

panel_run composer install --no-dev --no-interaction --no-progress --optimize-autoloader
grep -qE '^APP_KEY=.+' "$PANEL_DIR/.env" || artisan key:generate --force
panel_run npm ci --no-audit --no-fund
panel_run npm run build
artisan config:clear
artisan migrate --force
artisan storage:link --force
ok

step "panel: daemon CA, gateway certificate, daemon releases"
[ -f "$PANEL_DIR/storage/app/private/daemon-ca.crt" ] || artisan daemon:ca init
GW_CERTS=$PANEL_DIR/storage/app/private/gateway
[ -f "$GW_CERTS/gateway.crt" ] || artisan daemon:ca issue-server --host="$GATEWAY_HOST" --out="$GW_CERTS"

publish_release() {
    local version=$1 binary=$2 dir asset
    dir=$PANEL_DIR/public/releases/daemon/$version
    asset=serverosd-$version-linux-$ARCH
    install -d -m 0755 "$dir"
    install -m 0755 "$binary" "$dir/$asset"
    (cd "$dir" && sha256sum "$asset" >SHA256SUMS)
}
publish_release "$DAEMON_VERSION" "$E2E_ROOT/bin/serverosd"
publish_release "$OLD_DAEMON_VERSION" "$E2E_ROOT/bin/serverosd-old"
publish_release "$MID_DAEMON_VERSION" "$E2E_ROOT/bin/serverosd-mid"
install -d -m 0755 "$PANEL_DIR/public/releases/daemon/stable"
echo "$DAEMON_VERSION" >"$PANEL_DIR/public/releases/daemon/stable/VERSION"
ok

step "panel services: PHP-FPM, queue worker, gateway"
cat >/etc/php/8.4/fpm/pool.d/serveros-e2e.conf <<POOL
[serveros-e2e]
user = $PANEL_USER
group = $PANEL_USER
listen = /run/php/serveros-e2e.sock
listen.owner = caddy
listen.group = caddy
pm = dynamic
pm.max_children = 24
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 8
catch_workers_output = yes
php_admin_value[error_log] = $LOGS/panel/php.log
php_admin_flag[log_errors] = on
POOL
cat >/etc/systemd/system/serveros-e2e-queue.service <<UNIT
[Unit]
Description=ServerOS e2e: panel queue worker
After=postgresql.service

[Service]
User=$PANEL_USER
WorkingDirectory=$PANEL_DIR
ExecStart=/usr/bin/php8.4 artisan queue:work --sleep=1 --tries=3
Restart=always

[Install]
WantedBy=multi-user.target
UNIT
(umask 077 && cat >"$STATE/gateway.env") <<GATEWAY
GATEWAY_LISTEN=$HOST_IP:8443
GATEWAY_INTERNAL=127.0.0.1:$GATEWAY_INTERNAL_PORT
GATEWAY_CA=$GW_CERTS/ca.crt
GATEWAY_CERT=$GW_CERTS/gateway.crt
GATEWAY_KEY=$GW_CERTS/gateway.key
GATEWAY_PANEL_URL=$PANEL_URL
GATEWAY_PANEL_CA=$CA
GATEWAY_SECRET=$(secret_get GATEWAY_SECRET)
RUST_LOG=info
SERVEROS_ERROR_REPORTS=0
GATEWAY
cat >/etc/systemd/system/serveros-e2e-gateway.service <<UNIT
[Unit]
Description=ServerOS e2e: gateway
After=docker.service caddy.service
Wants=docker.service

[Service]
User=$PANEL_USER
EnvironmentFile=$STATE/gateway.env
ExecStart=$E2E_ROOT/bin/serveros-gateway
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
UNIT
# The panel's scheduler, as a real install runs it every minute. Not started:
# the rotation scenario runs it for as long as it needs it.
cat >/etc/systemd/system/serveros-e2e-scheduler.service <<UNIT
[Unit]
Description=ServerOS e2e: panel scheduler (schedule:run)

[Service]
Type=oneshot
# schedule:run starts some commands in the background (secrets:check among
# them) and exits; as under cron, they keep running.
KillMode=process
User=$PANEL_USER
WorkingDirectory=$PANEL_DIR
ExecStart=/usr/bin/php8.4 artisan schedule:run
UNIT
cat >/etc/systemd/system/serveros-e2e-scheduler.timer <<UNIT
[Unit]
Description=ServerOS e2e: panel scheduler every minute

[Timer]
OnCalendar=*-*-* *:*:00
AccuracySec=1s
UNIT
systemctl daemon-reload
systemctl stop serveros-e2e-scheduler.timer 2>/dev/null || true
systemctl enable php8.4-fpm serveros-e2e-queue serveros-e2e-gateway >/dev/null 2>&1
systemctl restart php8.4-fpm serveros-e2e-queue serveros-e2e-gateway
wait_until 60 "the panel" curl -fsS --cacert "$CA" "$PANEL_URL/up"
wait_until 60 "the gateway" curl -fsS "http://127.0.0.1:$GATEWAY_INTERNAL_PORT/healthz"
ok "$PANEL_URL"

step "owner account and API key"
secret_get OWNER_PASSWORD | helper owner "$OWNER_EMAIL" "$WORKSPACE"
if [ -f "$STATE/api.headers" ]; then
    api list_machines '{}'
else
    API_STATUS=none
fi
if [ "$API_STATUS" != 200 ]; then
    (umask 077 && printf 'Authorization: Bearer %s\n' "$(helper api-key "$OWNER_EMAIL" "$WORKSPACE")" >"$STATE/api.headers")
    api_ok list_machines '{}'
fi
web_login
ok "$OWNER_EMAIL (password in $SECRETS)"

step "connect OpenBao (the Integrations page's Connect)"
connected=$(helper openbao "$WORKSPACE" | jq -r '.id // empty')
fingerprint=$(printf '%s %s' "$(secret_get APPROLE_ROLE_ID)" "$(secret_get APPROLE_SECRET_ID)" | sha256sum | awk '{ print $1 }')
if [ -z "$connected" ] || [ "$(cat "$STATE/openbao.fingerprint" 2>/dev/null)" != "$fingerprint" ]; then
    helper forget-openbao "$WORKSPACE" >/dev/null
    body=$(ROLE_ID=$(secret_get APPROLE_ROLE_ID) SECRET_ID=$(secret_get APPROLE_SECRET_ID) jq -n --arg url "$BAO_URL" \
        '{label: "e2e-openbao", credentials: {url: $url, role_id: env.ROLE_ID, secret: env.SECRET_ID, auth_mount: "approle", mount: "secret"}}')
    web POST "/$WORKSPACE/integrations/connect/openbao" "$body"
    echo "$fingerprint" >"$STATE/openbao.fingerprint"
fi
[ "$(helper openbao "$WORKSPACE" | jq -r '.status')" = connected ] || die_setup "OpenBao is not connected"
ok

step "add the MinIO backup destination (the Backups page's Add destination)"
destination_id=$(helper destination "$WORKSPACE" "$DESTINATION" | jq -r '.id // empty')
if [ -n "$destination_id" ] && [ "$(cat "$STATE/destination.endpoint" 2>/dev/null)" != "$S3_ENDPOINT" ]; then
    web DELETE "/$WORKSPACE/backup-destinations/$destination_id"
    destination_id=
fi
if [ -z "$destination_id" ]; then
    body=$(S3_KEY=$(secret_get S3_SECRET_KEY) jq -n --arg name "$DESTINATION" --arg endpoint "$S3_ENDPOINT" \
        --arg bucket "$S3_BUCKET" --arg user "$S3_USER" \
        '{type: "s3", name: $name, endpoint: $endpoint, region: "us-east-1", bucket: $bucket, access_key: $user, secret_key: env.S3_KEY, path_style: true, prefix: "e2e"}')
    web POST "/$WORKSPACE/backup-destinations" "$body"
    echo "$S3_ENDPOINT" >"$STATE/destination.endpoint"
fi
[ "$(helper destination "$WORKSPACE" "$DESTINATION" | jq -r '.status')" = ready ] || die_setup "the destination is not ready"
ok "$(helper destination "$WORKSPACE" "$DESTINATION" | jq -r '.where') (the panel's test upload went through)"

# ---------------------------------------------------------------- machines
step "build the machine image"
ctx=$STATE/node-ctx
install -d "$ctx"
install -m 0644 "$HERE/node/Dockerfile" "$HERE/node/daemon.json" "$CA" "$ctx/"
docker build -q -t serveros-e2e-node "$ctx" >/dev/null
ok

# ensure_machine NAME VERSION: a running container, enrolled with the panel's own install command.
ensure_machine() {
    local name=$1 version=$2 command hosts=() host json
    json=$(machine_json "$name")
    if [ "$(docker inspect -f '{{.State.Running}}' "$name" 2>/dev/null)" = true ] \
        && [ "$(jq -r '.status // empty' <<<"$json")" = online ] \
        && [ "$(jq -r '.daemonVersion // empty' <<<"$json" | sed 's/^v//')" = "${version#v}" ]; then
        # The binary may have been rebuilt since it was installed.
        local want=$E2E_ROOT/bin/serverosd
        [ "$version" != "$OLD_DAEMON_VERSION" ] || want=$E2E_ROOT/bin/serverosd-old
        [ "$version" != "$MID_DAEMON_VERSION" ] || want=$E2E_ROOT/bin/serverosd-mid
        if [ "$(sha256sum <"$want")" != "$(on_node "$name" sha256sum /usr/local/bin/serverosd | sed 's| .*|  -|')" ]; then
            docker cp "$want" "$name:/usr/local/bin/serverosd.new"
            on_node "$name" mv /usr/local/bin/serverosd.new /usr/local/bin/serverosd
            on_node "$name" systemctl restart serverosd
            sleep 5
            wait_until 90 "$name to reconnect" machine_online "$name"
            log "$name: updated to the daemon just built"
        fi
        return 0
    fi
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker volume rm "$name-docker" >/dev/null 2>&1 || true
    helper forget-machine "$WORKSPACE" "$name" >/dev/null
    for host in $ALL_HOSTS; do hosts+=(--add-host "$host:$HOST_IP"); done
    docker run -d --name "$name" --hostname "$name" --restart unless-stopped \
        --privileged --cgroupns=private --tmpfs /run --tmpfs /run/lock \
        --network "$NET" "${hosts[@]}" -v "$name-docker:/var/lib/docker" serveros-e2e-node >/dev/null
    wait_until 120 "Docker inside $name" on_node "$name" docker info
    api_ok add_machine '{"expiresInMinutes": 30}'
    command=$(jq -r '.data.command' <<<"$API_BODY")
    # The same command a person pastes; only the version is pinned.
    command=${command/ --panel-ca-sha256=/ --version=$version --panel-ca-sha256=}
    printf 'cd /root && %s\n' "$command" | docker exec -i "$name" bash -euo pipefail -s
    wait_until 120 "$name to come online" machine_online "$name"
}

step "machine $NODE (test daemon $DAEMON_VERSION)"
ensure_machine "$NODE" "$DAEMON_VERSION"
ok
step "machine $OLD_NODE (daemon without deploy_secrets, $OLD_DAEMON_VERSION)"
ensure_machine "$OLD_NODE" "$OLD_DAEMON_VERSION"
ok
step "machine $NODE2 (daemon from before #55, $MID_DAEMON_VERSION)"
ensure_machine "$NODE2" "$MID_DAEMON_VERSION"
ok

# ---------------------------------------------------------------- final checks
step "the test daemon says it takes deploy secrets, the old one doesn't"
# The hello that carries it arrives just after the machine shows online.
new_takes_secrets() { [ "$(machine_json "$NODE" | jq -r .deploySecrets)" = true ] && [ "$(machine_json "$NODE2" | jq -r .deploySecrets)" = true ]; }
wait_until 60 "$NODE's and $NODE2's hello" new_takes_secrets
[ "$(machine_json "$OLD_NODE" | jq -r .deploySecrets)" = false ] || die_setup "$OLD_NODE says deploy_secrets"
[ "$(machine_json "$NODE" | jq -r .deploySecretsPath)" = true ] || die_setup "$NODE doesn't say deploy_secrets_path"
[ "$(machine_json "$NODE2" | jq -r .deploySecretsPath)" = false ] || die_setup "$NODE2 says deploy_secrets_path"
ok "$NODE: deploy_secrets and deploy_secrets_path; $NODE2: deploy_secrets only; $OLD_NODE: neither"

step "backup keep is on (DAEMON_BACKUP_KEEP_SINCE=$BACKUP_KEEP_SINCE)"
api_ok list_backups '{}'
[ "$(jq -r --arg n "$NODE" '.data.machines[] | select(.name == $n) | .canChooseKeep' <<<"$API_BODY")" = true ] \
    || die_setup "$NODE can't choose how many backups to keep"
[ "$(jq -r --arg n "$OLD_NODE" '.data.machines[] | select(.name == $n) | .canChooseKeep' <<<"$API_BODY")" = false ] \
    || die_setup "$OLD_NODE should not be able to choose how many backups to keep"
ok

step "secrets:check is scheduled"
schedule=$(artisan schedule:list)
[[ $schedule == *secrets:check* ]] || die_setup "secrets:check is not in the schedule"
ok

printf '\nSETUP COMPLETE. Run: sudo %s/scenarios.sh\nLog: %s\n' "$HERE" "$LOG"
