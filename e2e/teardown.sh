#!/usr/bin/env bash
# Remove what setup.sh made. Installed packages (Docker, PHP, Caddy,
# PostgreSQL) stay: throwing the VM away is the clean way to be rid of them.
#
#   sudo e2e/teardown.sh          services, containers, database; keeps
#                                 /opt/serveros-e2e (sources, builds, results)
#   sudo e2e/teardown.sh --all    that folder and the panel's user too
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"
require_root
cd /

case "${1:-}" in
    ''|--all) ;;
    *) echo "usage: teardown.sh [--all]" >&2; exit 2 ;;
esac

log "services"
systemctl disable --now serveros-e2e-scheduler.timer >/dev/null 2>&1 || true
rm -f /etc/systemd/system/serveros-e2e-scheduler.timer /etc/systemd/system/serveros-e2e-scheduler.service
for unit in serveros-e2e-queue serveros-e2e-gateway serveros-e2e-baotap; do
    systemctl disable --now "$unit" >/dev/null 2>&1 || true
    rm -f "/etc/systemd/system/$unit.service"
done
systemctl daemon-reload
rm -f /etc/php/8.4/fpm/pool.d/serveros-e2e.conf
systemctl restart php8.4-fpm 2>/dev/null || true
if [ -f /etc/caddy/Caddyfile.before-e2e ]; then
    mv /etc/caddy/Caddyfile.before-e2e /etc/caddy/Caddyfile
    systemctl restart caddy || true
fi
rm -rf /etc/caddy/e2e

log "firewall rule"
if command -v ufw >/dev/null; then
    ufw delete allow in on sos-e2e0 from "$SUBNET" >/dev/null 2>&1 || true
fi

log "containers, volumes, network"
if command -v docker >/dev/null; then
    docker rm -f "$NODE" "$OLD_NODE" "$NODE2" e2e-openbao e2e-minio >/dev/null 2>&1 || true
    docker volume rm "$NODE-docker" "$OLD_NODE-docker" "$NODE2-docker" e2e-minio-data >/dev/null 2>&1 || true
    docker image rm serveros-e2e-node >/dev/null 2>&1 || true
    docker network rm "$NET" >/dev/null 2>&1 || true
fi

log "database"
if id postgres >/dev/null 2>&1; then
    runuser -u postgres -- dropdb --if-exists "$DB_NAME" || true
    runuser -u postgres -- dropuser --if-exists "$DB_NAME" || true
fi

log "hosts and the test CA"
sed -i '/# serveros-e2e$/d' /etc/hosts
rm -f /usr/local/share/ca-certificates/serveros-e2e.crt
update-ca-certificates --fresh >/dev/null

if [ "${1:-}" = --all ]; then
    # Only a folder setup.sh made: never an arbitrary E2E_ROOT.
    if [ -d "$E2E_ROOT/state" ] && [ -d "$E2E_ROOT/lib" ] && [ "$E2E_ROOT" != / ]; then
        log "removing $E2E_ROOT and the $PANEL_USER user"
        rm -rf -- "$E2E_ROOT"
        userdel "$PANEL_USER" 2>/dev/null || true
    else
        log "$E2E_ROOT doesn't look like this kit's folder, so it stays"
    fi
fi
log "done"
