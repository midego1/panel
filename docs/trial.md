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

4. Pin the new image in `.env` and recreate the services. Migrations run as the web container
   starts; the volumes stay in place.

    ```sh
    sed -i 's|^SERVEROS_IMAGE=.*|SERVEROS_IMAGE=old-interface-trial/panel:<new-commit>|' .env
    docker compose up -d --remove-orphans
    docker compose exec -T web curl -fsS http://127.0.0.1:8081/up
    docker compose ps
    ```

5. Check the panel, workspace and a deploy/backup operation again. To roll back, set
   `SERVEROS_IMAGE` back to the previous local tag and run `docker compose up -d`; this does not
   undo database migrations, so restore the backup from step 2 if a migration is incompatible.

## Switching an existing ServerOS install to this fork and back

Make a backup before changing images, and keep the previous image tag/version written down.
The fork's self-hosted image is the community edition (AGPL-3.0): paid features from
`panel-ee` are off until an official image is restored. It is built from this fork's source;
build it on the target host or transfer the built image with `docker save` / `docker load`.

### Onto the fork

1. Confirm the existing install is not behind a newer upstream schema than the fork commit
   contains (the fork is based on upstream `3489db4c`; merge newer upstream and rebuild first if
   needed). Run `serveros-panel upgrade latest` only if you intend to move upstream first.
2. Back up: `sudo serveros-panel backup` (or run the install script's backup command for the
   install's data folder).
3. Build or load the fork image under a tag, e.g. `old-interface-trial/panel:<commit>`.
4. Edit `/opt/serveros/.env` (or the install's own `.env`) and set
   `SERVEROS_IMAGE=old-interface-trial/panel:<commit>`. If the install is current, keep all other
   settings such as `SERVEROS_BIND`, port mappings and tunnel settings.
5. In the install directory run `docker compose up -d --remove-orphans`. The web entrypoint runs
   `php artisan migrate --force` and clears/rebuilds config cache automatically. Check
   `docker compose ps`, `docker compose logs web`, and that workspaces open. Run
   `docker compose exec web php artisan workspaces:reserved-slugs` before/after upgrading to
   catch workspace names that became reserved.
6. The fork's extra migration `2027_01_20_000000_default_accounts_to_look_a` changes every user
   with `dashboard_design = null` to `'new'`, which in this fork means Look A. Users already on
   the old redesign (`'new'`) also see Look A in the fork.

### Back to upstream ServerOS

1. Leave the fork migration row in the `migrations` table; do not run
   `php artisan migrate:rollback` on the production database just to switch images. The fork
   added no schema columns, only a data backfill.
2. Set `SERVEROS_IMAGE=ghcr.io/serveroshq/panel:<previous-tag>` in `.env` (or run
   `serveros-panel upgrade <version>` with the existing official install tooling) and run
   `docker compose up -d --remove-orphans`.
3. Upstream treats `dashboard_design = 'new'` as its redesign and `'redesign'` as unknown
   (falling back to classic). Users who were switched to Look A by the backfill will therefore
   land in the upstream redesign after switching back; users who chose Classic in the fork are
   stored as `null` and stay classic; users who chose Redesign in the fork (`'redesign'`) show
   classic upstream. Everyone can repick in **Settings › Appearance** after switching back.
   The data is still valid; no schema rollback is required.

### Migrations that are one-way or lossy

- `2027_01_02_000000_add_dashboard_design_to_users_table` (upstream, already in both): its
  `down()` drops the column, losing every account's dashboard choice. Avoid rolling it back.
- `2027_01_20_000000_default_accounts_to_look_a` (this fork, data only): `up()` sets all `null`
  designs to `'new'`; `down()` sets every `'new'` to `null`, merging Look A and any stored
  Redesign choices into classic. Treat it as one-way; restoring the pre-switch backup is the
  only lossless reversal of preferences.
- Migrations added by an upstream release newer than the fork commit cannot be undone by
  running an older fork image. If you switch an install that has run newer upstream migrations
  back to an older fork image, restore the pre-upgrade backup instead of expecting the older
  code to understand the newer schema.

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
