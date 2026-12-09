# End-to-end tests: OpenBao secrets and backups

A kit that builds the panel, the gateway and the daemon from the branches
under review on one throwaway VM, then checks the OpenBao and backup work
against real OpenBao, S3 and Docker. It lives on its own branch and is not
meant for a pull request.

Run on a 4 vCPU, 8 GB Ubuntu 24.04 VM: setup takes about 10 minutes the first
time, all scenarios about 6.

## Code under test

Setup merges these, fresh, into a local `e2e-test` branch. A ref is a remote
branch (`upstream/main`, `origin/x`) or a commit, so a run is pinned; a range
`A..B` is applied as one change (what B changed since A), for a branch whose
first part was squash-merged already. Set `PANEL_REFS`, `DAEMON_REFS` to
change them.

| Repository | Merged                                                                                                                   |
| ---------- | ------------------------------------------------------------------------------------------------------------------------ |
| panel      | `upstream/main` at 40b567b (#198 and #199 merged) + `openbao-secret-rotation-app-v5` at 1f2b01c (rotation) + `openbao-wrap-path` at 166302c (sends each wrap's path to a daemon whose hello says `deploy_secrets_path`) |
| daemon     | `upstream/main` at c05fd8c: #49, #51, #54, #55 (clock messages, creation path) and #56 merged                    |
| old daemon | `5ff19b5^`: upstream just before #51, so no `deploy_secrets`                                                             |
| mid daemon | `c05fd8c^`: upstream just before #55, so `deploy_secrets` but no `deploy_secrets_path`; on `e2e-two`                      |
| gateway    | built from the merged daemon; also the one `docker/self-hosted/Dockerfile` pins (`DAEMON_REF`), for `gateway-pin`         |

Setup settles translation files (`scripts/lang.php merge`) and Markdown under
`docs/` (both sides kept). For other files it uses a resolution kept in
`merges/<repo>/<file>`, only when the two sides are exactly the ones it was
made for (`<file>.sides`), and prints `CONFLICT RESOLVED FOR THE TEST ONLY`.
Any other conflict stops it and lists the files. The two panel branches
conflict only in `tests/Feature/Integrations/OpenBaoPathsTest.php` (both
append a test; the kit keeps both). Setup checks the tree is exactly the merge.

## The VM

- A fresh **Ubuntu 24.04** VM (amd64 or arm64) you can throw away, with root.
- At least **4 cores, 8 GB** of memory and **25 GB** of free disk.
- Outbound internet: Ubuntu and PHP package sources, GitHub, Docker Hub,
  Composer, npm, crates.io, nodejs.org.
- No inbound ports and no DNS. Nothing listens on the VM's public address.
- Not a machine that already runs Caddy, a panel or anything on ports
  443, 8200, 8443 or 9443: setup replaces `/etc/caddy/Caddyfile`. It also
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
│                       https://s3.e2e.test:9443      → MinIO (Docker)
├── serveros-gateway    gateway.e2e.test:8443         built from the merged daemon (or the pinned one)
├── e2e-node            systemd container + own Docker, merged daemon  (v0.1.1-pre.900)
├── e2e-two             the same, daemon from before #55 (no path check) (v0.1.1-pre.901)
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
- **MinIO is on port 9443**, so the destination's endpoint carries a port.
  Before serveroshq/daemon#54 every backup to such an endpoint failed with
  `SignatureDoesNotMatch`. `E2E_S3_PORT=443` puts it back on 443.
- **Made-up version for e2e-two**: its daemon is older code than e2e-node's
  (`c05fd8c^`) stamped v0.1.1-pre.901, only so the panel offers its own build.
- **MinIO** is the community build `pgsty/minio`, since MinIO stopped
  publishing images. Override with `MINIO_IMAGE`.
- **Made-up daemon versions**, with `DAEMON_BACKUP_KEEP_SINCE=0.1.1-pre.900`,
  so the keep feature is on for one machine and off for the other.
- The panel's scheduler (`schedule:run` every minute, a systemd timer) is
  off, except in `rotation`, which turns it on and waits for the scheduled
  `secrets:check` (up to 15 minutes). The scenarios' other checks run it by
  hand.

## Scenarios

Nothing needs a browser. Where a person would click, the kit uses the panel's
API (`/api/v1/tools/*`, the same tools MCP offers), the web route the button
calls (with a signed-in session), an artisan command, or `lib/panel.php`.

| Scenario             | What it checks                                                                                                                                                                                                                                                                            | Driven by                                                                    |
| -------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| `secret-deploy`      | `DB_PASSWORD=bao://secret/shop#DB_PASSWORD` deploys; the container has the value; the panel only asked wrapped; the machine unwrapped; one `secret.read` naming machine, app, job and account                                                                                             | API                                                                          |
| `daemon-gating`      | A daemon without `deploy_secrets` is refused with #199's words (both sides named while `DAEMON_DEPLOY_SECRETS_SINCE` is unset, the daemon once it is set), nothing is asked of OpenBao; a plain app still deploys there                                                                   | API                                                                          |
| `gateway-pin`        | The gateway the self-hosted image pins drops `deploy_secrets`: an up-to-date daemon behind it is refused with "Update the gateway"; plain deploys still go; back on the gateway under test it deploys                                                                                     | API, the gateway binary swapped                                              |
| `token-used`         | A token unwrapped by someone else: the deploy says so, and `secret.token_used` appears once, also after a second try                                                                                                                                                                      | API, relay                                                                   |
| `token-expired`      | A token that ran out says "ran out", with no `secret.token_used`                                                                                                                                                                                                                          | API, relay                                                                   |
| `token-stale`        | A token whose `expires_at` has passed when the machine gets it: refused before OpenBao is asked, "the deploy waited too long to start, or this machine's clock is ahead", `timedatectl` in the next step; the token stays unused                                                         | API, relay                                                                   |
| `clock-skew`         | OpenBao's `Date` 400 s ahead: a turned-down token counts as ran out, the message gives the difference, no event. No readable `Date`: "or this machine's clock is behind", and the event is raised                                                                                       | API, relay                                                                   |
| `creation-path`      | e2e-node says `deploy_secrets_path`, so the panel sends each wrap's path and the machine looks the token up before unwrapping: a `sys/wrapping/wrap` token or one for another secret is refused and left unused. e2e-two (before #55) is sent no path, looks nothing up, and deploys | API, relay                                                                   |
| `allowlist`          | Inside the list deploys; outside is refused on save and at deploy; `secret/app` doesn't cover `secret/apps`; an empty list allows all                                                                                                                                                     | API; the allowed paths dialog's route                                        |
| `preview-no-secrets` | A pull request preview has no `bao://` setting and asks OpenBao for nothing                                                                                                                                                                                                               | API; `Previews::opened()` from `lib/panel.php`                               |
| `build-only-refused` | A build-only reference is refused; for build and runtime it deploys and isn't baked into the image                                                                                                                                                                                        | API                                                                          |
| `activity-causes`    | `secret.read` for a person, a deploy sent again, a push held until the deploy before it finished, and a GitHub push to the deploy hook: each names its machine, app and job, and the line says the cause                                                                               | API; `DeployOnPush::handle()`; the hook's URL                                |
| `usage-count`        | The account page's count: an app on one machine +1, the same name on a second machine +1, the same app again +0; "Last:" names app and machine                                                                                                                                         | API, `OpenBaoProvider::usage()`                                              |
| `rotation`           | A new version gives one notice, also on the account page; with the switch on, the real scheduler's `secrets:check` deploys the new value; that `secret.read` says "after a secret changed in OpenBao"                                                                                  | API; the switch's route; the scheduler                                       |
| `links`              | PostgreSQL with its password in OpenBao: a link passes `DB_PASSWORD` on as the reference, leaves `DATABASE_URL` out and removes a stale plain one, keeps an app's own `bao://` `DATABASE_URL`; `get_connection` says the same. MongoDB with its login there: the link fails with the reason, `get_connection` refuses, and it applies once the app holds `MONGODB_URI` as a reference | API (`connect_project_app`, `get_connection`)                                |
| `backups`            | keep=2 to MinIO at `s3.e2e.test:9443`; two uploads with a wrong key push nothing out; restore of the oldest kept; raising offers nothing already removed; lowering removes at the next backup; backups made without a number block lowering once. After each step: every backup offered is still on the machine | API                                                                          |
| `no-leaks`           | No one-time token and no secret value in the panel's database or logs, the gateway's log, the daemon's logs or `state.db`; the stored job holds the reference only. Runs last, over everything                                                                                             | `pg_dump`, journals, files; positive controls show the search reads them      |

### Not scripted

- **Clicking through the UI**: the allowed paths dialog, the Secrets card and
  its switch, the Backups menu. Their routes are called; their pages aren't
  looked at.
- **A real pull request and the GitHub webhook.** That needs a GitHub App and a
  public address. The kit calls what the webhook calls, with the settings the
  previews route stores, which skips that route's "Connect GitHub first" check.
- **A push from GitHub's own webhook**: `activity-causes` calls
  `DeployOnPush::handle()`, what the webhook calls. The deploy hook gets a
  real HTTP request with GitHub's headers.
- **A machine whose clock is really wrong**: the relay changes the token's
  `creation_time` or the answer's `Date` instead.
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
