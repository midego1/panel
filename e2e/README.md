# End-to-end tests: OpenBao secrets and backups

A kit that builds the panel, the gateway and the daemon from the branches
under review on one throwaway VM, then checks the OpenBao and backup work
against real OpenBao, S3 and Docker. It lives on its own branch and is not
meant for a pull request.

**It has not been run yet.** The scripts pass `bash -n` and `shellcheck`, and
the test patch applies to the merged daemon, but the first run on a VM is the
first real run. Expect to fix something in the kit.

## Code under test

| Repository | Branches merged into a local `e2e-test` branch                                                                                                     |
| ---------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| panel      | `openbao-secret-rotation-app-v4` (holds refs-v4, audit-v4 and rotation-v4) + `openbao-secret-allowlist` (#191) + `backups-retention-offsite` (#177) |
| daemon     | `openbao-secret-refs` (#51) + `midego1/backups-164-daemon-keep-v2` (#49)                                                                           |

Setup merges them fresh from `origin`. It settles only translation files
(`scripts/lang.php merge`) and Markdown under `docs/` (both sides kept); any
other conflict stops it and lists the files. When the kit was written the only
conflict was `docs/integrations.md`.

## The VM

- A fresh **Ubuntu 24.04** VM (amd64 or arm64) you can throw away, with root.
- At least **4 cores, 8 GB** of memory and **25 GB** of free disk.
- Outbound internet: Ubuntu and PHP package sources, GitHub, Docker Hub,
  Composer, npm, crates.io, nodejs.org.
- No inbound ports and no DNS. Nothing listens on the VM's public address.
- Not a machine that already runs Caddy, a panel or anything on ports
  443, 8200 or 8443: setup replaces `/etc/caddy/Caddyfile`. It also
  uses loopback ports 18090, 18200, 18201 and 19000.

## Running it

```sh
git clone -b e2e-openbao-backups https://github.com/midego1/panel.git serveros-e2e-kit
cd serveros-e2e-kit
sudo e2e/setup.sh        # long the first time: two Rust builds and the panel
sudo e2e/scenarios.sh    # all scenarios
sudo e2e/scenarios.sh backups rotation    # or some
```

Both can be run again. Setup rebuilds only what changed (a new commit on a
branch means a new merge). Each scenario run uses new app names, and first
removes the containers and volumes earlier runs left on the test machines.

## What setup builds

```
Ubuntu 24.04 VM
├── Caddy               https://panel.e2e.test        panel (PHP-FPM 8.4, PostgreSQL, queue worker)
│                       https://bao.e2e.test:8200     → relay → OpenBao (Docker, dev mode)
│                       https://s3.e2e.test           → MinIO (Docker)
├── serveros-gateway    gateway.e2e.test:8443         built from the merged daemon
├── e2e-node            systemd container + own Docker, merged daemon  (v0.1.1-pre.900)
└── e2e-old             the same, daemon without deploy_secrets        (v0.1.1-pre.899)
```

All names point at `10.231.250.1`, a private Docker network. The two machines
follow `docker/test-node` (a systemd Ubuntu container) and connect with the
panel's own join command, including its check of the panel's CA.

Dev tokens and passwords are generated on the VM and kept in
`/opt/serveros-e2e/state/secrets.env` (root only). None are in this repository.

### Where it differs from a real install

- **Test CA, and a patched daemon.** The daemon trusts only the public CA
  roots compiled into it when it calls OpenBao and S3, so it can't reach
  either on a private certificate. `patches/daemon-e2e-extra-ca.patch` makes
  it also trust `/etc/serveros-e2e/extra-ca.pem`. Nothing else in the daemon
  is changed.
- **A relay in front of OpenBao** (`lib/bao-tap.py`). It logs which requests
  were made, keeps the one-time tokens it sees (root only) so they can be
  searched for, and on request unwraps a token first or makes it expire.
- **MinIO is on port 443.** The daemon signs an S3 upload for `host:port`
  but sends `Host` without the port, so a destination on another port passes
  the panel's test upload and then fails every backup with
  `SignatureDoesNotMatch`. `E2E_S3_PORT=9443` shows it.
- **MinIO** is the community build `pgsty/minio`, since MinIO stopped
  publishing images. Override with `MINIO_IMAGE`.
- **Made-up daemon versions**, with `DAEMON_BACKUP_KEEP_SINCE=0.1.1-pre.900`,
  so the keep feature is on for one machine and off for the other.
- The panel runs without its scheduler. The scenarios run `secrets:check`
  themselves, and setup checks that it is in the schedule.

## Scenarios

Nothing needs a browser. Where a person would click, the kit uses the panel's
API (`/api/v1/tools/*`, the same tools MCP offers), the web route the button
calls (with a signed-in session), an artisan command, or `lib/panel.php`.

| Scenario             | What it checks                                                                                                                                                                                                                                                                            | Driven by                                                                    |
| -------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| `secret-deploy`      | `DB_PASSWORD=bao://secret/shop#DB_PASSWORD` deploys; the container has the value; the panel only asked wrapped; the machine unwrapped; one `secret.read`                                                                                                                                  | API                                                                          |
| `daemon-gating`      | A daemon without `deploy_secrets` is refused, nothing is asked of OpenBao; a plain app still deploys there                                                                                                                                                                                | API                                                                          |
| `token-used`         | A token unwrapped by someone else: the deploy says so, and `secret.token_used` appears once, also after a second try                                                                                                                                                                      | API, relay                                                                   |
| `token-expired`      | A token that ran out says "ran out", with no `secret.token_used`                                                                                                                                                                                                                          | API, relay                                                                   |
| `allowlist`          | Inside the list deploys; outside is refused on save and at deploy; `secret/app` doesn't cover `secret/apps`; an empty list allows all                                                                                                                                                     | API; the allowed paths dialog's route                                        |
| `preview-no-secrets` | A pull request preview has no `bao://` setting and asks OpenBao for nothing                                                                                                                                                                                                               | API; `Previews::opened()` from `lib/panel.php`                               |
| `build-only-refused` | A build-only reference is refused; for build and runtime it deploys and isn't baked into the image                                                                                                                                                                                        | API                                                                          |
| `rotation`           | A new version gives one notice; with the switch on, a deploy with the new value                                                                                                                                                                                                           | API; the switch's route; `artisan secrets:check`                             |
| `backups`            | keep=2 to MinIO; two uploads with a wrong key push nothing out; restore of the oldest kept; raising offers nothing already removed; lowering removes at the next backup; backups made without a number block lowering once. After each step: every backup offered is still on the machine | API                                                                          |
| `no-leaks`           | No one-time token and no secret value in the panel's database or logs, the gateway's log, the daemon's logs or `state.db`; the stored job holds the reference only. Runs last, over everything                                                                                             | `pg_dump`, journals, files; positive controls show the search reads them      |

### Not scripted

- **Clicking through the UI**: the allowed paths dialog, the Secrets card and
  its switch, the Backups menu. Their routes are called; their pages aren't
  looked at.
- **A real pull request and the GitHub webhook.** That needs a GitHub App and a
  public address. The kit calls what the webhook calls, with the settings the
  previews route stores, which skips that route's "Connect GitHub first" check.
- **The 15 minute schedule itself**: the command is run by hand.
- **A token that waits past its life before the deploy starts** (the daemon's
  check before it asks OpenBao). `token-expired` covers the path where OpenBao
  turns it down.
- **SFTP backup destinations** and the keep behaviour of a really older daemon
  (it is simulated by unsetting `DAEMON_BACKUP_KEEP_SINCE`).

## Expected output

Setup prints one marker per step and ends with:

```
PASS  setup: secrets:check is scheduled

SETUP COMPLETE. Run: sudo .../e2e/scenarios.sh
```

A failure prints `FAIL  setup: <step>` and the log's path.

Each scenario prints a line per check, with what it saw under it:

```
=== daemon-gating
  PASS  e2e-node said deploy_secrets in its hello
  PASS  e2e-old (v0.1.1-pre.899) did not
  PASS  control: a plain app deploys on e2e-old (job … succeeded)
        API 422: This machine’s daemon can’t fetch secrets from OpenBao yet. Update it, then deploy again.
  PASS  a reference on a daemon without deploy_secrets: refused
...
=== summary (run 1208153000)
PASS  secret-deploy
PASS  daemon-gating
...
```

Exit status is 0 only if every selected scenario passed. Logs are in
`/opt/serveros-e2e/results/<run>/`.

## When something fails

- Setup: `/opt/serveros-e2e/logs/setup-*.log`.
- Panel: `/opt/serveros-e2e/panel/storage/logs/`, `journalctl -u serveros-e2e-queue`.
- Gateway: `journalctl -u serveros-e2e-gateway`; `curl http://127.0.0.1:18090/healthz`.
- A machine: `docker exec -it e2e-node bash`, then `serverosd status`,
  `journalctl -u serverosd -n 100`.
- What reached OpenBao: `/opt/serveros-e2e/state/tap/requests.log`.
- To look at the panel from your laptop: add `127.0.0.1 panel.e2e.test` to your
  hosts file, `ssh -L 443:10.231.250.1:443 root@the-vm` (port 443 needs root on
  your side), and sign in as `owner@e2e.test` with `OWNER_PASSWORD` from
  `secrets.env`. The browser warns about the test CA.

## Tearing down

```sh
sudo e2e/teardown.sh          # services, containers, database, hosts, CA
sudo e2e/teardown.sh --all    # also /opt/serveros-e2e and the panel's user
```

Packages stay installed. Throwing the VM away is the clean way.
