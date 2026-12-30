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
  `legacy/pages`, it is used for Look A; every other upstream page (and every new upstream
  page or menu entry, such as Roadmap in the account menu, command palette and Help) loads
  normally inside the Look A shell and uses upstream's classic page branch until it is
  ported. Look A's Home also shows today's newest-projects tray and update-checked state.

## Upstream files changed

35 upstream files are modified (17 new files are added, all Look A, tests or the migration).
The full list is below; everything else in upstream is untouched.

**Design switch and backend (12; HandleInertiaRequests is also listed under brand):**
`app/Http/Controllers/Settings/DashboardDesignController.php`,
`app/Http/Controllers/WorkspaceHomeController.php`,
`app/Http/Middleware/HandleInertiaRequests.php` (brand name),
`app/Support/Mobile/MobileLayout.php`,
`app/Support/Workspaces/DashboardRail.php`,
`resources/js/app.ts`,
`resources/js/composables/useDashboardDesign.ts`,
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

**Translations (5):** `lang/{de,es,hi,ko,zh-CN}.json` (new strings sorted with
`composer lang:sort`).

## Merging upstream

```sh
git fetch upstream
git switch midego1/old-interface
git merge upstream/main        # or git rebase upstream/main
```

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
  `PanelReleases::REPO` still names the upstream GitHub repository for release links and
  MCP install docs.
- **Shared links:** account menu, What's new, command palette and Help read `brand.discord`,
  `brand.roadmap`, `brand.source`, `brand.terms`, `brand.privacy`; `config/serveros.php`
  still has the `donate_url`, `license.url`, `telemetry.url` and `feed_url` defaults.

## Checks

- `php artisan test --compact --parallel --processes=2` (with OpenSSH client available, as
  CI has): 4510 passed, 2 skipped, 3 failed. All 3 failures are upstream tests that assert
  the redesign is what stored `new` means: `DashboardDesignTest` (expects `dash-new` for
  stored `new`) and two `MobileLayoutTest` theme-color assertions (`#0b0b18`). They are
  left in place; Look A now returns `dash-legacy` and its old theme colours for those
  accounts.
- Also passing: Pint (`composer lint:check`), PHPStan (`composer types:check`),
  `npm run check`, `npm run types:check`, `npm run build`.
- The new `tests/Feature/LegacyDashboardDesignTest.php` covers the default Look A,
  switching to classic/redesign and back, today's Home data for both Look A and Redesign,
  and the migration of accounts with no design.
