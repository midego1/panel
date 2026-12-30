# This fork: the old interface

This branch is [serveroshq/panel](https://github.com/serveroshq/panel) (AGPL-3.0) with the
dashboard interface from before the redesign of 29 December (`457c85f2`) kept as a third
design, **Look A**. All backend code, data, pages and features come from upstream; only the
interface differs. Marketing, sign-in, installer look and website pages are upstream's,
except for the shared brand hooks below.

## Designs and the switch

| Stored `users.dashboard_design` | Design                                      | Where it comes from                                                         |
| ------------------------------- | ------------------------------------------- | --------------------------------------------------------------------------- |
| `new`                           | **Look A**, "Before the redesign" (default) | Snapshot of `457c85f2` in `resources/js/legacy`, `resources/css/legacy.css` |
| `null`                          | Classic, "Classic, as it is today"          | Upstream's classic dashboard                                                |
| `redesign`                      | Redesign                                    | Upstream's new dashboard from `8fe754f4`                                    |

`new` is kept as the stored value for Look A because upstream used it for the pre-redesign
dashboard; accounts that already had `new` keep the look they had. A new migration
(`2027_01_20_000000_default_accounts_to_look_a.php`) moves accounts that never chose a
design (`null`) to Look A too, so every existing account gets Look A by default. Classic and
Redesign stay selectable in **Settings › Appearance** and through the existing design
endpoint (`legacy` and `new` both store `new`; `redesign` stores `redesign`).

## How Look A is kept beside upstream

- `resources/js/legacy/layouts/WorkspaceLayout.vue`, `resources/js/legacy/shell/*` and
  `resources/js/legacy/pages/workspace/Home.vue` are the Look A shell, sidebar, top bar,
  pixel corner, side rail and Home, taken from `457c85f2`.
- `resources/css/legacy.css` holds the old `.dash-new` colours, fonts, table rules and
  controls, scoped under `html.dash-legacy`. Upstream's `app.css` only imports it.
- `resources/js/components/brand/BrandMark.vue` is the one place the product mark SVG is
  read; `ServerosLogo.vue` is the one place the wordmark SVG is drawn.
- Shared backend stays upstream. Only the design checks in `WorkspaceHomeController`,
  `DashboardRail` and `MobileLayout` accept both `new` and `redesign`; the design controller
  accepts `legacy`/`redesign`.
- Look A has its own page resolver in `resources/js/lib/pages.ts`: when a page exists in
  `legacy/pages`, it is used for Look A. Every dashboard page either has a Look A copy under
  `legacy/pages` (with the current upstream features carried over) or is unchanged from
  `457c85f2`, so it already renders the old look inside the Look A shell. Look A also keeps
  today's newest-projects tray, update-checked state, agent setup step, roadmap link,
  workspace picker, account/admin frames and phone layout.
- The phone layout now checks Look A too (`useMobileLayout` accepts both `new` and
  `redesign`), and Look A's mobile tab bar and More sheet read Look A's grouped sidebar list
  in `legacy/components/workspace/shell/mobile` over `legacy/shell/groupedNav.ts`.

## Upstream files changed

Look A's pages, layouts, shell, components and sync metadata are new files under
`resources/js/legacy` (plus `resources/css/legacy.css` and
`scripts/check-legacy-sync.php`). The upstream files modified are the switch points, brand
centralisation and the fork's test expectations; everything else in upstream is untouched.

**Design switch and backend (13; HandleInertiaRequests is also listed under brand):**
`app/Http/Controllers/Settings/DashboardDesignController.php`,
`app/Http/Controllers/WorkspaceHomeController.php`,
`app/Http/Middleware/HandleInertiaRequests.php` (brand name),
`app/Support/Mobile/MobileLayout.php`,
`app/Support/Workspaces/DashboardRail.php`,
`resources/js/app.ts`,
`resources/js/composables/useDashboardDesign.ts`,
`resources/js/composables/useMobileLayout.ts`,
`resources/js/lib/pages.ts`,
`resources/js/pages/workspace/settings/Appearance.vue`,
`resources/js/types/auth.ts`,
`resources/views/app.blade.php`,
`resources/css/app.css`.

**Brand centralisation (19):**
`app/Http/Middleware/HandleInertiaRequests.php`,
`app/Notifications/VulnerabilityMail.php`,
`app/Support/Brand.php`,
`app/Support/Docs/DocsUrl.php`,
`app/Support/Mail/BrandMail.php`,
`app/Support/StatusPages/StatusOgImage.php`,
`config/mail.php`, `config/serveros.php`,
`resources/js/components/workspace/AccountMenu.vue`,
`resources/js/components/workspace/shell/AppSidebar.vue`,
`resources/js/pages/install/Install.vue`,
`resources/js/pages/workspace/Activity.vue`,
`resources/js/pages/workspace/SlackLink.vue`,
`resources/js/pages/workspace/SshAccessApproval.vue`,
`resources/views/components/mail/frame.blade.php`,
`resources/views/components/pulse-layout.blade.php`,
`resources/views/evidence/summary.blade.php`,
`resources/views/status-private.blade.php`,
`resources/views/unsubscribe.blade.php`.

**Translations (5):** `lang/{de,es,hi,ko,zh-CN}.json` (8 new keys: the design choice strings
and three old Look A strings restored; existing upstream values untouched, sorted with
`composer lang:sort`).

**Tests (3):** `tests/Feature/LegacyDashboardDesignTest.php` (new Look A coverage) and the
fork-adapted expectations in `tests/Feature/MobileLayoutTest.php` and
`tests/Feature/Settings/DashboardDesignTest.php`.

### Look A visual follow-up (30 December 2026)

The second 1083 px visual pass touched shared upstream components only behind Look A checks or
with old sizes/props restored for other designs:

- `resources/js/components/icons/FilledIcon.vue` (Reicon set for Look A, Classic unchanged)
- `resources/js/components/dash/DashTab.vue` and `resources/js/components/services/StatusTab.vue`
  (soft selected pill for Look A and Redesign)
- `resources/js/components/workspace/shell/AppHeader.vue` (Ask AI hidden while the Look A rail is
  visible, shown when the rail is hidden)
- `resources/js/components/dash/DashTable.vue`, `DashTh.vue` and new `tableFit.ts` (Look A table
  fitting, optional column hiding and compact action columns)
- `resources/js/components/machines/machineTableColumns.ts` and `tests/js/machines-table.test.mjs`
- `resources/js/components/backups/{BackupMachinesTable,DestinationsTable,HistoryTable}.vue`
- `resources/js/components/services/{ServiceListRow.vue,serviceList.ts}`
- `resources/js/legacy/...` pages/components and `resources/css/legacy.css` for per-page fit
  metadata, responsive settings tables, the Home Infrastructure grid, and the restored
  `legacy/pages/workspace/Serverless.vue` copy.

Look A-only table fitting hides optional columns in collapse order, keeps rows one line and
removes horizontal overflow at 1083 px; Classic and Redesign keep their original tables.

## Upstream intake checklist

Repeat this for every upstream commit that lands on `upstream/main`:

1. **Fetch and see what changed:** `git fetch upstream && git log --oneline HEAD..upstream/main`.
2. **Merge into the fork branch:** `git switch midego1/old-interface && git merge upstream/main`.
   Keep both sides where the fork and upstream touched the same file (for example the fork's
   brand hooks, update source and dashboard design checks beside upstream's changes). Run
   `php scripts/check-legacy-sync.php` and read the changed paths before resolving anything.
3. **Port to Look A copies:** if upstream changed a page, layout or component that has a Look A
   copy under `resources/js/legacy`, copy the upstream behaviour into the Look A copy under
   `resources/js/legacy` (or add the missing copy there); never overwrite upstream's own page.
   If upstream changed shared props or a shared component, update every Look A layout/page that
   reads the old props. Shared components without a legacy copy (such as `AccountMenu.vue`) are
   automatically used by both designs.
4. **Sync and checks:** run `php scripts/check-legacy-sync.php` until it passes, then store the
   merged upstream commit in `resources/js/legacy/synced-upstream`
   (`git rev-parse upstream/main`). Run the full checks, split into parallel jobs where they do
   not depend on each other: `composer lint:check`, `composer types:check`,
   `php artisan test --compact --parallel --processes=2`, `node --test tests/js/*.test.mjs`,
   `npm run check`, `npm run types:check` and `npm run build`.
5. **Build and update the trial panel:** build the image with
   `docker build -f docker/self-hosted/Dockerfile --build-arg SERVEROS_VERSION="$(git rev-parse --short HEAD)" -t "<fork-image>:<commit>" .`,
   back up the trial data, refresh the host `serveros-panel` script from the new image, pin
   `SERVEROS_IMAGE` to the new tag, `docker compose up -d --remove-orphans` (restart the trial's
   internal `edge` proxy if it has one) and check the version, update source, data, connected
   machines and the account menu at 1083 and 390 px on a normal page and an admin page.
6. **Commit locally:** do not push from the worker, open a pull request or comment; keep
   screenshots, logins and addresses out of git.

**Latest merge (30 December 2026):** `upstream/main` reached
`a2bfe09cea57213bdff46e1f4355c465ce1a4b13` (`Admin pages open again: the account menu asks
the panel for its settings link`). It merged cleanly with no manual conflict resolution: both
sides of `HandleInertiaRequests.php` (upstream's `accountSettingsUrl` and the fork's
`UpdateSource`/`changelogLinks`) and `AccountMenu.vue` were kept by git's merge. The new shared
prop and menu logic are in the shared `AccountMenu.vue`, which every Look A layout uses; there
was no separate Look A copy of that menu to port. `resources/js/legacy/synced-upstream` is
updated to `a2bfe09c`.

### Checking Look A copies after an upstream merge

`scripts/check-legacy-sync.php` compares the upstream files under `resources/js/` that
have a Look A copy under `resources/js/legacy/` with the upstream commit in
`resources/js/legacy/synced-upstream` (one file, one commit). It lists every legacy page,
layout or component whose upstream counterpart changed since that commit, with the matching
upstream commits, and exits non-zero when there is something to port. Run it after merging
upstream (by default it compares with `upstream/main`; pass another ref as the first
argument).

```sh
php scripts/check-legacy-sync.php             # lists legacy copies whose upstream file changed
php scripts/check-legacy-sync.php origin/main
```

After porting the changes into `resources/js/legacy`, store the upstream commit you
synchronised with in `resources/js/legacy/synced-upstream`.

- Conflicts should normally be limited to the switch-point files above. Resolve them by
  keeping upstream's page/data changes and re-applying the design check
  (`in_array($design, ['new', 'redesign'], true')`, `dashboardDesignFromProps`, the
  `dash-legacy`/`dash-new` classes and the boot block).
- New upstream pages need no shell work: add them to `workspaceNav.ts` as usual; Look A's
  `legacy/shell/groupedNav.ts` reads `useWorkspaceNav()` and shows them. They render in
  Look A's shell with old colours/fonts. Port a page to Look A later only under
  `resources/js/legacy/pages`; never overwrite upstream's page.
- If upstream changes a page's backend props, update the matching legacy page in
  `legacy/pages` (or add it) so `resources/js/legacy` stays the only place old markup lives.
- Do not copy generated `resources/js/{actions,routes,wayfinder}` or `public/build` into a
  commit.

**Replay check:** applying the Look A commit on `457c85f2` and replaying the 11 upstream
commits `8fe754f4..3489db4c` hit conflicts in only 2 commits and 3 files:
`8fe754f4` (`WorkspaceHomeController.php`, `app.blade.php`) and `a7c503e9`
(`Install.vue`). The other 9 commits replayed cleanly. That is the cost of the switch
points; all other Look A work sits in new files.

## Branding (name, logo, links)

The name, logo files and product links live in `config/serveros.php` under `brand`:
`name` (`SERVEROS_BRAND_NAME`, falling back to `APP_NAME`, currently ServerOS),
`docs_url`, `email_logo`, `email_logo_ink`, `company`, `terms_url`, `privacy_url`,
`source_url`, `discord_url`, `roadmap_url`. `App\Support\Brand` exposes them; Inertia shares
the name as `page.props.name` and the links in `brand`. Keep `LICENSE` and the source link
(`source_url`) intact: this is an AGPL-3.0 fork and the trademark notice is in
`.github/TRADEMARKS.md`.

Where the ServerOS name, logo or product links still appear, and should be checked for a
rebrand (none were renamed now):

- **Dashboard:** `resources/js/components/brand/BrandMark.vue` and
  `resources/js/components/dash/ServerosLogo.vue` draw the logos;
  `resources/js/components/dash/assets/serveros-mark.svg` is the mark;
  `resources/views/partials/favicons.blade.php` and `public/favicon*`,
  `public/apple-touch-icon*`, `public/images/email/logo*.png`,
  `public/images/landing/serveros-logo.svg` are the bitmap/favicon files.
  `page.props.name` is used in the sidebars, top bars and account menu; literal "ServerOS"
  copy remains in the translation keys used by dashboard pages and components
  (`resources/js/pages/workspace/*`, `resources/js/components/*`, `resources/js/lib/*`,
  `resources/js/layouts/*`, and `lang/*.json`), including the Help/Support/Community License
  pages, marketplace, setup guide, MCP/AI copy and `resources/js/lib/mcpClients.ts`.
  `resources/js/components/workspace/CommunityLicense.vue` names ServerOS and AGPL-3.0;
  keep the licence and source link.
- **Emails:** `resources/views/components/mail/frame.blade.php` uses `Brand::name()`,
  `Brand::signOff()`, `Brand::emailLogoInk()` and `Brand::website()`;
  `app/Support/Mail/BrandMail.php` and `app/Notifications/VulnerabilityMail.php` use
  `Brand::emailLogo()`; `app/Support/Mail/MarketingEmails.php` and
  `app/Notifications/{AccountCreatedForYou,EmailChanged,SshAccessNotice,VulnerabilityMail,WorkflowMessage,WorkspaceInvitationSent}.php`
  contain literal ServerOS copy; `config/mail.php` has the support name; the
  evidence/status/unsubscribe/pulse templates now use `Brand::name()` except the
  Pulse admin logo path and `StatusOgImage.php`'s mark file
  (`app/Support/StatusPages/StatusOgImage.php` uses `images/serveros-mark-ink.png`).
  `config/serveros.php` also has `support_ask`, `license`, `telemetry` and `updates`
  links; `config/daemon.php` has the daemon release URLs.
- **Installer:** `resources/js/pages/install/Install.vue` takes its title and aria label from
  `page.props.name` and draws `ServerosLogo`; the install step copy in
  `resources/js/components/install/{CheckStep,DatabaseStep,AddressStep,CodeStep}.vue`
  still says ServerOS; `resources/js/pages/welcome/Welcome.vue` uses `ServerosLogo` and
  ServerOS copy; `app/Support/Install/MailSetup.php` and `app/Http/Controllers/PanelInstallScriptController.php`
  carry installer links/copy. `app/Support/Docs/DocsUrl.php` now reads `brand.docs_url`;
  `PanelReleases::REPO` and `config/serveros.php` `updates.official` still name the upstream GitHub repository for release links and
  MCP install docs. The fork image leaves `SERVEROS_UPDATE_SOURCE` empty (see `config/serveros.php` `updates`), so the panel shows its own `VERSION`, offers no one-click update, and `serveros-panel upgrade` refuses to change its image unless a source of its own is configured.
- **Shared links:** account menu, What's new, command palette and Help read `brand.discord`,
  `brand.roadmap`, `brand.source`, `brand.terms`, `brand.privacy`; `config/serveros.php`
  still has the `donate_url`, `license.url`, `telemetry.url` and `updates.official.feed_url` defaults.

## Checks

- `php artisan test --compact --parallel --processes=2` (with OpenSSH client available, as
  CI has): 4525 passed, 2 skipped, 0 failed.
- `node --test tests/js/*.test.mjs`: 242 passed, 0 failed, including the Machines footer
  alignment test and the table-fit hide-order test.
- Pint (`composer lint:check`): passed, 2384 files.
- PHPStan (`composer types:check`): passed, 1489 files, 0 errors.
- `npm run check`, `npm run types:check`, `npm run build`: passed.
- `php scripts/check-legacy-sync.php`: all Look A copies in sync with upstream `a2bfe09c`.
- `tests/Feature/LegacyDashboardDesignTest.php` covers the default Look A, switching to
  classic/redesign and back, today's Home data for both Look A and Redesign, and the
  migration of accounts with no design.
