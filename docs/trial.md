# Running this fork as a self-hosted trial

This is the runbook for the Look A trial panel and for moving an existing ServerOS install onto
this fork and back. It describes the fork's self-hosted image, not a developer checkout.

## How the trial panel is put together

- Image: built from this repository with `docker/self-hosted/Dockerfile`, the same production
  image the self-hosted install uses, tagged `old-interface-trial/panel:<commit>`.
- Install directory: outside the repository, e.g. `~/projects/old-interface-trial`. It holds the
  compose file copied from the image, `.env`, `haproxy.cfg`, `serveros-panel`, backups, the
  private Caddy CA (`panel-ca.crt`), `LOGIN.txt` and these notes.
- Compose project: `old-interface-trial`, with its own named volumes
  (`old-interface-trial_storage`, `_database`, `_redis`, `_caddy-data`, `_caddy-config`,
  `_gateway`). The data lives outside the repository and survives recreating or upgrading the
  containers.
- Network exposure: `HTTP_PORT`, `HTTPS_PORT` and `GATEWAY_PUBLISH` bind only to the server's
  Tailscale address (set in `.env`). Nothing is published on `0.0.0.0` or `[::]`.
- The self-hosted install listens with Caddy's local CA (`CADDY_GLOBAL_OPTIONS=local_certs`,
  `GATEWAY_PANEL_CA` and `DAEMON_PANEL_CA`). The panel certificate is downloaded to
  `panel-ca.crt`; trust that CA or accept the browser warning. The container network has an
  `edge` HAProxy service under the panel name so test machines on the same private Docker
  network can reach the panel on 443 and the gateway on 8443 without host networking.
- The trial compose copy adds memory limits, gives `db` and `redis` `restart: unless-stopped`
  (they are left without a restart policy in the image's compose file), sets the project name
  and moves the panel-name network alias from `web` to `edge`. Keep those edits when applying a
  newer image's compose file.
- Public sign-up is closed with `SERVEROS_SIGN_UPS=closed`; the owner is created with
  `php artisan install:owner`. Trial data includes a demo workspace, a throwaway daemon node and
  a second throwaway node used only as the local SFTP backup destination.

## Updating the trial panel to a newer commit

The trial runs a locally built image. Nothing is pulled from a registry.

1. On the server, update the checkout of this fork and build a new image tagged with the new
   commit:

    ```sh
    cd /path/to/old-interface
    git fetch upstream && git merge upstream/main
    php scripts/check-legacy-sync.php
    docker build -f docker/self-hosted/Dockerfile \
      --build-arg SERVEROS_VERSION="$(git rev-parse --short HEAD)" \
      -t "old-interface-trial/panel:$(git rev-parse --short HEAD)" .
    ```

2. Back up the trial's database and storage first:

    ```sh
    cd ~/projects/old-interface-trial
    SERVEROS_DIR="$PWD" ./serveros-panel backup
    ```

3. Refresh the compose file from the new image and reapply the trial changes if the image's
   file changed: project `name: old-interface-trial`, per-service `mem_limit`, `restart:
   unless-stopped` on `db` and `redis`, the `edge` HAProxy service and `haproxy.cfg`, and the
   network alias on `edge` instead of `web`.

    ```sh
    docker run --rm --entrypoint cat "old-interface-trial/panel:<new-commit>" \
      /app/docker/self-hosted/compose.yaml > compose.yaml.new
    # Compare with compose.yaml and carry over the trial edits above, then:
    mv compose.yaml.new compose.yaml
    ```

4. Refresh the host command from the new image too, so it has the current update guard:

    ```sh
    docker run --rm --entrypoint cat "old-interface-trial/panel:<new-commit>" \
      /app/docker/self-hosted/serveros-panel > serveros-panel.new
    chmod 755 serveros-panel.new && mv serveros-panel.new serveros-panel
    ```

5. Pin the new image in `.env` and recreate the services. Migrations run as the web container
   starts; the volumes stay in place.

    ```sh
    sed -i 's|^SERVEROS_IMAGE=.*|SERVEROS_IMAGE=old-interface-trial/panel:<new-commit>|' .env
    docker compose up -d --remove-orphans
    docker compose exec -T web curl -fsS http://127.0.0.1:8081/up
    docker compose ps
    ```

6. Check the panel, workspace and a deploy/backup operation again. To roll back, set
   `SERVEROS_IMAGE` back to the previous local tag and run `docker compose up -d`; this does not
   undo database migrations, so restore the backup from step 2 if a migration is incompatible.

## Update source and one-click updates

The source of panel versions and update images is one setting tree, `updates` in
`config/serveros.php`. The official image and the cloud edition use the `official` source
(`SERVEROS_UPDATE_SOURCE=official`). A fork image built from this repository leaves
`SERVEROS_UPDATE_SOURCE` empty by default: it shows the version written to `/app/VERSION`, says
"This build isn't updated from here." in Settings > General, hides the Update and Check buttons,
and the home page has no update notice. `panel:check-updates` and the hourly check do not call a
feed. `serveros-panel upgrade` and the updater read `panel:update-source` from the running panel
and refuse to change an install with no source, so an old official tag cannot replace the fork by
accident.

A fork that publishes its own releases sets a source name and the matching image, feed, repo and
install script in that same `updates` tree (through the `SERVEROS_UPDATE_*` variables or
`config/serveros.php`). Only then does it get update checks and one-click updates, and
`serveros-panel upgrade` only accepts an image from the configured source's repository. The
install MCP reads the same source for its release, image and script. The machine MCP update tools
(`check_updates`, `install_updates`, `get_updates_result`, `list_package_updates`) only queue
package jobs on machines; they never change the panel image or create a panel update.

## Switching an existing ServerOS install to a fork image and back

Make a backup before changing images and write down the previous image tag and digest. The fork
image is the community build (AGPL-3.0 only): paid features are off while it runs. The general
steps below use placeholders: `<install-dir>`, `<project>`, `<fork-image>` and `<commit>`.

### Before you start and stop/go-back point

1. Check the running version (`docker compose exec -T web cat /app/VERSION`) and that the fork
   commit contains every database migration the install has already run. If the official release
   is newer than the fork commit, stop and merge upstream first. Never point an older fork at a
   newer schema.
2. Record the Compose files the running project uses, including any override with memory limits
   or ports:
   `docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' <project>-web-1`.
   Also list `compose*.y*ml` and keep the existing override untouched.
3. In Settings > General check there is no waiting or running panel update (or query
   `select id, version, status, run_at from panel_updates where status in ('requested','running');`
   read-only). If one is waiting, cancel it and confirm the query is empty.
4. Make the backup below and copy it off the server. Stop here and do not switch if the backup is
   missing any of its three files, the fork image is not present locally, its checksum does not
   match, or disk space is low.
5. Define the stop/go-back point after the fork checks below, before anyone uses the fork for new
   work. If any check fails, or you are unsure, go back first and investigate on a copy. Do not
   try to repair the production database in place.

### Backup

```sh
cd <install-dir>
sudo serveros-panel backup
BACKUP="$(ls -1dt backups/*/ | head -1)"
sudo sha256sum "$BACKUP"/* | sudo tee "$BACKUP/SHA256SUMS"
# Copy "$BACKUP" (database.dump, storage.tar.gz, env) somewhere else too.
```

Each backup directory holds `database.dump` (whole database), `storage.tar.gz` (uploads,
settings and the daemon CA private key) and `env` (including `APP_KEY`). Keep its permissions
private. The backup does not contain the `caddy-data` or `gateway` volumes, Docker volumes for
machines, or the host's `serveros-panel` script; save the script separately before replacing it.

### Build, transfer and verify the image

Build on a checkout of this fork (the version string is what Settings and the account menu show):

```sh
git rev-parse --short HEAD
docker build -f docker/self-hosted/Dockerfile \
  --build-arg SERVEROS_VERSION="<commit>" \
  -t "<fork-image>:<commit>" .
docker save "<fork-image>:<commit>" | gzip > "fork-panel-<commit>.tar.gz"
sha256sum "fork-panel-<commit>.tar.gz" | tee "fork-panel-<commit>.tar.gz.sha256"
```

Transfer the `.tar.gz` and `.sha256` to the panel host (for example with `scp`; never push to a
registry for this operation), then on the host:

```sh
cd <transfer-dir>
sha256sum -c "fork-panel-<commit>.tar.gz.sha256"
gunzip -c "fork-panel-<commit>.tar.gz" | docker load
docker image inspect "<fork-image>:<commit>" --format '{{.Id}}'
```

The build leaves `SERVEROS_UPDATE_SOURCE` empty. The image's `/app/VERSION` is `<commit>` and
`docker image inspect <fork-image>:<commit> --format '{{json .Config.Env}}'` shows the empty
source.

### Override file and switch

Keep the install's Compose file and existing override. Save a copy of `.env`, then set the fork
image and the empty update source there too; this keeps an older host script from ever deriving
an official image name from `.env`. All other `.env` settings stay as they are.

```sh
cd <install-dir>
sudo cp -p .env .env.before-fork
sudo sed -i 's|^SERVEROS_IMAGE=.*|SERVEROS_IMAGE=<fork-image>:<commit>|' .env
if sudo grep -q '^SERVEROS_UPDATE_SOURCE=' .env; then
    sudo sed -i 's|^SERVEROS_UPDATE_SOURCE=.*|SERVEROS_UPDATE_SOURCE=|' .env
else
    echo 'SERVEROS_UPDATE_SOURCE=' | sudo tee -a .env >/dev/null
fi
```

Create `<install-dir>/compose.fork.yaml` next to `.env`; it pins only the panel services to the
fork image and pins the empty update source for the PHP services. Existing service memory limits,
ports, network aliases and tunnel settings in `compose.yaml` and the existing override remain in
effect below it.

```yaml
services:
    web:
        image: <fork-image>:<commit>
        environment:
            SERVEROS_UPDATE_SOURCE: ''
    queue:
        image: <fork-image>:<commit>
        environment:
            SERVEROS_UPDATE_SOURCE: ''
    scheduler:
        image: <fork-image>:<commit>
        environment:
            SERVEROS_UPDATE_SOURCE: ''
    gateway:
        image: <fork-image>:<commit>
```

Keep the host command in step with the image being switched to, as the installer does. Save the
old one first, then extract the fork's copy:

```sh
cd <install-dir>
sudo cp -p /usr/local/bin/serveros-panel /root/serveros-panel.before-fork
docker run --rm --entrypoint cat "<fork-image>:<commit>" /app/docker/self-hosted/serveros-panel \
  | sudo tee /usr/local/bin/serveros-panel.new >/dev/null
sudo chmod 755 /usr/local/bin/serveros-panel.new
sudo mv /usr/local/bin/serveros-panel.new /usr/local/bin/serveros-panel
```

List the existing Compose files from the label recorded above (usually `compose.yaml` and an
override, for example `compose.override.yaml`). Pass all of them explicitly, then the fork
override, so automatic override discovery cannot be skipped:

```sh
cd <install-dir>
COMPOSE=(docker compose -p <project> -f compose.yaml)
# Add each existing override: COMPOSE+=(-f compose.override.yaml)
COMPOSE+=(-f compose.fork.yaml)
sudo "${COMPOSE[@]}" up -d --remove-orphans
sudo "${COMPOSE[@]}" ps
sudo "${COMPOSE[@]}" exec -T web curl -fsS http://127.0.0.1:8081/up
```

The web container runs pending migrations during startup. In this fork the only new migration
compared with 2026.12.29.2 is the data backfill `2027_01_20_000000_default_accounts_to_look_a`
(`users.dashboard_design`: `null` becomes `new`). The panel is briefly unavailable while web,
queue, scheduler and gateway are recreated; databases and volumes stay up.

### Checks after the switch

```sh
sudo "${COMPOSE[@]}" exec -T web cat /app/VERSION                 # <commit>
sudo "${COMPOSE[@]}" exec -T web php artisan panel:update-source # source=, feed=, image=, repo=
sudo "${COMPOSE[@]}" exec -T web php artisan panel:check-updates  # no update source of its own
```

In the browser, Settings > General shows `ServerOS <commit>` and "This build isn't updated from
here.", with no Update or Check button; the home page has no update notice. Check the data still
matches expectations: users/workspaces, machines, services, monitors, backups, activity; accounts
with `dashboard_design` `null` now have `new` (Look A in this fork), `new` stays Look A and
`redesign` stays Redesign. Check a connected machine shows online again (its daemon reconnects),
an app container on it is still running, a monitor checks on schedule, and an existing signed-in
browser session still works. Check `docker compose logs web` for fatal errors and confirm no
panel update row was created or claimed. If any of these fail, or paid features or a critical
workflow is needed, use the stop/go-back point and go back now.

### Going back to the official image

To return to the official image without restoring data, run without the fork override and put the
saved host script back. Leave the fork's migration row in `migrations`; do not run
`migrate:rollback` on production. The fork added no schema columns, only the backfill.

```sh
cd <install-dir>
sudo cp -p /root/serveros-panel.before-fork /usr/local/bin/serveros-panel
sudo cp -p .env.before-fork .env
COMPOSE=(docker compose -p <project> -f compose.yaml)
# Add the same existing override(s) as before, but NOT compose.fork.yaml.
sudo "${COMPOSE[@]}" up -d --remove-orphans
```

`compose.fork.yaml` can stay on disk unused, or be removed after going back.

An older official image does not know the fork migration row but ignores it. `dashboard_design`
values are now reinterpreted by the official image: `new` (including every user moved from `null`
by the fork backfill) is its redesign, `redesign` falls back to classic, and `null` stays classic.
Everyone can pick again in Settings > Appearance. Apps, monitors, machine connections and
sessions stayed intact across this direction in the rehearsal because only panel containers were
recreated and databases/volumes remained.

If a check fails or exact pre-switch state is wanted, restore the backup with the official image
instead. `serveros-panel restore` replaces the database and `storage` with the backup, so the fork
migration row and its preference changes are gone; data written after the backup is lost.

### Restoring the backup into a clean install

A clean install uses empty database, storage, caddy and gateway volumes on the official image,
then restores the backup:

```sh
# same official image and .env secrets (APP_KEY must match the backup)
sudo serveros-panel restore <backup-dir>
```

After restore, the database and storage are as of the backup, so pre-backup sessions remain
usable with cookies, sessions created after the backup are gone, apps keep running on machines,
and monitor history is restored. Verify users/workspaces, machines, services, monitors, backups
and `dashboard_design` values against the backup.

A clean install creates a new daemon CA and a gateway certificate in its fresh `gateway` volume
before the restore replaces `storage` with the backup's old daemon CA. The old certificate and
new CA then do not match, and enrolled machines report TLS handshake errors and stay reconnecting
even though their certificates and the restored CA match. Fix it by making the panel issue a new
gateway certificate from the restored daemon CA:

```sh
sudo "${COMPOSE[@]}" exec -T web sh -c \
  'rm -f /gateway/gateway.crt /gateway/gateway.key /gateway/ca.crt /gateway/panel-ca.crt'
sudo "${COMPOSE[@]}" restart web gateway
# wait for web healthy; restart edge/any internal proxy if one is used
```

Machines reconnect on their next retry after the gateway is back; restart `serverosd` on a
machine only if the retry wait is too long. An in-place restore on an existing install keeps its
`gateway` and `caddy-data` volumes and does not hit this mismatch. With Caddy `local_certs`, a
clean install also creates a new Caddy CA for the panel's own HTTPS certificate; browsers and
tools using the old `panel-ca.crt` need the new one, while the gateway uses the restored daemon
CA. Restoring `env` from the backup is not automatic: the install's current `.env` must have the
same `APP_KEY`.

### Paid features on the community build

From the open code only, without a license key or panel-ee code:

- Settings > License is the community License page; it lists your own domains, your own log
  storage, the all-machines status page and evidence packs as paid features of the official image.
- `SelfHostedEntitlements::FREE_FEATURES` excludes `custom_domains`, `own_log_storage`,
  `fleet_status_page` and `evidence_packs`. The community build never reads the old
  `workspace_licenses` rows and does not call a license server.
- Your own domains: the Domains settings page shows "Your own domains need a ServerOS license."
  and disables adding, checking and removing domains; attempts return that error. Existing
  `workspace_domains` rows are not deleted and existing active domain routing and TLS checks in
  open code do not consult the feature flag, so a previously connected domain can keep resolving.
- Your own log storage: Log storage shows the no-license banner (or the paused banner if it was
  enabled) and refuses changes and enabling with "Logs in your own database need a ServerOS
  license." New log lines go to the panel's own database; the `workspace_log_stores` row and all
  lines already in the external database remain untouched. After switching back to an official
  image with a valid license, the stored store can be used again.
- All-machines status page: its settings page shows the license banner; saving `enabled = true`
  is rejected with "One status page for every machine needs a ServerOS license." The
  `workspace_status_pages` row is kept, but `live()` requires the feature, so an existing fleet
  page stops being served publicly (returns not found) while desired settings remain; per-machine
  status pages are free and keep working.
- No data or database rows are deleted by the community build. The license rows and all feature
  data stay in the backup/database; whether features come back after switching back to the
  official image depends on that official image's license validation, not on the community build.

### Large databases and start-up

Compared with official `2026.12.29.2`, this fork's image contains exactly one extra migration:
`2027_01_20_000000_default_accounts_to_look_a`, a single `UPDATE users SET dashboard_design =
'new' WHERE dashboard_design IS NULL`. The `users` table is tiny, so a 19 GB database does not
make that migration or startup slow. Every other migration in the fork is byte-for-byte the same
set already run by `2026.12.29.2`; `migrate --force` only checks already-recorded migrations, and
the entrypoint's other start steps (`optimize`, storage link, CA/gateway certificate check) do not
read large tables. Pull/import of the new image and recreating four containers dominates the
short outage, not the database size.

For reference, if an older install still has pending upstream migrations (not the case for
`2026.12.29.2`), the large-table migrations in this codebase are: `activities` gets its
`machine_name` column backfilled with an `UPDATE`; `daemon_jobs` and `machines`/`service_samples`
get indexes; `machine_samples` gets a concurrent covering index plus autovacuum settings;
`log_counts` gets a concurrent minute index and `log_count_hours` table; `projects` gets a small
`UPDATE`. The concurrent indexes on PostgreSQL avoid blocking writes but can take a long time on
large tables, so allow for that when upgrading from a release older than 2026.12.29.2.

## Stopping the trial panel

```sh
cd ~/projects/old-interface-trial
docker compose down
```

This stops the panel containers but keeps the volumes and data. Add `-v` to remove the trial
volumes (destroys the database, storage and certificates), and remove the two throwaway test
node containers and their Docker volumes if they are no longer wanted:

```sh
docker rm -f old-interface-trial-node-a old-interface-trial-node-b
docker volume rm old-interface-trial-node-a-docker old-interface-trial-node-b-docker
```

The real host's `serverosd` service and `/etc/serveros` are never touched by the trial; its
throwaway nodes run systemd and their own Docker inside containers on the trial network.
