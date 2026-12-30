# Look A port: status and feature checklist

Look A is the dashboard from before the redesign (`457c85f2`). This branch keeps upstream's
backend, data, routes and features, and restores Look A's pages, shell, settings frame, account
and admin frames, mobile layout, colours and copy. Upstream's redesign remains selectable; classic
stays selectable too.

## Follow-up review fixes (30 December 2026)

A second visual pass at 1083 px against `457c85f2` fixed the remaining layout and style
deltas without changing Classic or Redesign:

1. **Icons.** `FilledIcon.vue` now maps to the `457c85f2` Reicon set for Look A as well as
   Redesign; Classic keeps the panel's own filled icons. Icons with no old equivalent keep the
   current icon at the old size.
2. **Tabs.** `DashTab.vue` and `StatusTab.vue` use the soft grey pill alone for the selected
   tab in Look A; Classic keeps the bordered pill and underline.
3. **Ask AI.** The workspace header hides its duplicate Ask AI button in Look A while the side
   rail is visible, and shows it again when the rail is hidden, so the assistant stays reachable.
4. **Machines footer.** `components/machines/machineTableColumns.ts` now drives both the header
   and footer cells for every `hasTags` / `showUsage` combination, with the logic covered by
   `tests/js/machines-table.test.mjs`.
5. **Table fitting at 1083.** `DashTable.vue` and `tableFit.ts` fit Look A tables to the panel:
   columns interpolate between preferred and minimum widths, optional columns hide in collapse
   order, action columns stay compact and the remaining width is used by the content columns.
   Tables under 820 px use slightly tighter cell padding; below 40rem the existing phone card
   layout stays, so columns are not hidden on phones. A second pure module,
   `tests/js/table-fit.test.mjs`, covers hiding order, full-width distribution and wide layouts.
6. **Table cut-offs.** Deployments `By`, Backups `Last backup` and Monitors `Uptime` are fixed.
   Backups now gives `Machine` room for the IP; Monitors widens `Monitor` and keeps
   `Uptime`/`Checked`; Serverless hides `Repository` at 1083 while `Live deploy` stays collapsed
   first; settings and project-services tables drop fixed min-widths and hide optional columns
   at narrow widths. Services omits the newer `already running` subtitle suffix in Look A so the
   old short subtitle stays one line.
7. **Home Infrastructure.** `legacy/home/HomeInfra.vue` uses flexible fractions, hides `Where`
   between 1024 and 1279 px, keeps the three Load meters readable, and caps the narrow-width
   service logo stack at four icons. The `Machine`/`Load` header overlap is gone and rows keep
   their live readings at 1083.

All 45 dashboard routes plus the workspaces picker were captured as fresh old-vs-current
1083 px light side-by-sides. The remaining differences from `457c85f2` are current upstream
features and responsive hiding (for example Services `Import apps`/`Found`, the newer Deploy
state and action, the Extra setup step in the sidebar, and optional columns hidden at 1083 to
keep rows on one line). No table, header or page overflows horizontally at 1083.

## What is in this fork

- Switch points: `resources/js/app.ts` (layouts), `resources/js/lib/pages.ts` (legacy page
  resolver), `resources/js/composables/useDashboardDesign.ts` and `useMobileLayout.ts`,
  `resources/views/app.blade.php` (classes, boot screens, theme colours) and
  `resources/js/pages/workspace/settings/Appearance.vue`.
- Look A files live under `resources/js/legacy` (shell, layouts, pages, components) and
  `resources/css/legacy.css`, scoped to `html.dash-legacy`.
- Every upstream page has either a Look A page in `resources/js/legacy/pages` or is byte-for-byte
  the same page as `457c85f2` (so it already had the old look and needs no copy). The same is
  true for shared components restyled through the legacy tokens.
- The old settings frame and sidebar are restored, including the in-page settings menu on
  desktop, mobile settings nav, Support report anchor and old section/tile styling.
- The old mobile shell is restored (tab bar, More sheet, phone header, pull to refresh and
  connection bar) and reads Look A's grouped sidebar list. `SERVEROS_MOBILE=true` was exercised
  at 390 px.
- Translations: the existing upstream strings are untouched; only new keys were added (five new
  keys plus three old Look A strings restored from `457c85f2`), sorted with `composer lang:sort`.
- Sync check: `scripts/check-legacy-sync.php` lists Look A copies whose upstream file changed
  since the commit recorded in `resources/js/legacy/synced-upstream`. See `docs/fork.md`.

## Upstream feature checklist

Present means the current upstream feature/behaviour is kept in the Look A version. Tried means it
was checked in the browser with seeded made-up data; disabled locally means the control is
present and correctly disabled by local config (no daemon gateway or no online machine), while
the enabled parts were exercised.

| Page / area                                                                                                                 | Upstream feature or change since `457c85f2`                                                                                                                      | In Look A                                                                                                                                | Tried                                                                                                                                                      |
| --------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Shared shell, sidebar, top bar, search, account menu, command palette, assistant, toasts                                    | Workspace nav, setup count, fresh/New badges, search, account menu, theme/focus/rail behaviour                                                                   | Yes, legacy shell and `legacy/shell`                                                                                                     | Yes (desktop and 390 phone layout)                                                                                                                         |
| Settings frame and nav                                                                                                      | Internal settings sidebar, section groups, section anchors, Support report anchor, old 1160 px layout, mobile settings nav                                       | Yes, `legacy/layouts/workspace/WorkspaceSettingsLayout.vue`, `legacy/components/workspace/settings`                                      | Yes (all settings pages, search, navigation)                                                                                                               |
| Home                                                                                                                        | Projects tray, infra update-checked state, standing issues text, offline service counting, marketplace banner, mark read, New project/Connect machine            | Yes, `legacy/pages/workspace/Home.vue` and `legacy/home`                                                                                 | Yes (banner, Show 5 more with offline data, dialogs, mark read)                                                                                            |
| Machines                                                                                                                    | Setup findings, offline seen line, checked label, tags/usage column hiding, clear filters, selection, row options, connect dialog, environment filters, grouping | Yes, `legacy/pages/workspace/Machines.vue`                                                                                               | Yes (search, filters, tags, group, select, environment, row menu, connect dialog; Connect machine endpoint returns 503 locally because no gateway)         |
| MachineShow                                                                                                                 | Offline banner, service import URL, online prop on update dialog, tabs/actions, settings link                                                                    | Yes, `legacy/pages/workspace/MachineShow.vue`                                                                                            | Yes (tabs, updates panel, settings link, detail controls)                                                                                                  |
| MachineSettings                                                                                                             | Machine settings form and tabs; upstream unchanged from `457c85f2`                                                                                               | Yes (shared Look A CSS and shell)                                                                                                        | Yes (rendered, controls checked through MachineShow settings link)                                                                                         |
| Services                                                                                                                    | Import apps moved here, machine grouping rows, background services folding, deploy button, offline matching, clear filters, hidden services, sort/check time     | Yes, `legacy/pages/workspace/Services.vue`, `legacy/components/services/ServiceListMachineRow.vue`                                       | Yes (search, filter/groups menus, import dialog, action menu, tabs, hidden button disabled when 0; Deploy service disabled locally without daemon gateway) |
| ServiceShow                                                                                                                 | Old look and full service detail; token-only upstream changes                                                                                                    | Yes, `legacy/pages/workspace/ServiceShow.vue`                                                                                            | Yes (page render and old look)                                                                                                                             |
| Deployments                                                                                                                 | Day-grouped rows, filters, filled rows/live and failing states, detail panel and log, clear filters, Deploy service action                                       | Yes, `legacy/pages/workspace/Deployments.vue` with upstream `DeploymentPanel`                                                            | Yes (seeded row, panel, search, clear filters; Deploy service disabled locally without daemon gateway)                                                     |
| Projects                                                                                                                    | Look A table, removal of Import (now Services), node/member labels and offline state, clear filters, New project                                                 | Yes, `legacy/pages/workspace/Projects.vue`                                                                                               | Yes (search, filter/sort menus, New project dialog, row navigation to ProjectShow)                                                                         |
| ProjectShow                                                                                                                 | Old map/rail/services, labels, offline state, state badges, tags                                                                                                 | Yes, `legacy/pages/workspace/ProjectShow.vue`, `legacy/components/projects/*`                                                            | Yes (nodes, Add tag picker, zoom controls, node click)                                                                                                     |
| Marketplace                                                                                                                 | Ranked search, clear filters, Cloudflare deploy link, app descriptions/icons, blocked hint, share dialog, automations/shared tabs                                | Yes, `legacy/pages/workspace/Marketplace.vue`                                                                                            | Yes (search, category radio, automations tab, Share dialog, Redis row deploy control disabled locally with offline machines)                               |
| Integrations                                                                                                                | Search including descriptions/line, categories, connecting/about descriptions, alerts note, blocked/detail actions                                               | Yes, `legacy/pages/workspace/Integrations.vue`                                                                                           | Yes (search, category, Connect dialog)                                                                                                                     |
| IntegrationShow                                                                                                             | Old look and saved account actions                                                                                                                               | Yes, `legacy/pages/workspace/IntegrationShow.vue`                                                                                        | Yes (seeded Hetzner test account rendered)                                                                                                                 |
| Updates                                                                                                                     | Packages/Machines/Containers/Rollouts tabs, bulk security action, offline warning, held packages, search/filter pills, machine package lists                     | Yes, `legacy/pages/workspace/Updates.vue`, `legacy/components/updates/UpdatesMachineList.vue`, upstream package/card/dialog components   | Yes (tabs, pills, search; no package rows in local seed)                                                                                                   |
| Backups                                                                                                                     | Add destination, Back up now, History/destinations, filters, machine coverage                                                                                    | Yes, `legacy/pages/workspace/Backups.vue`                                                                                                | Yes (seeded destination and backup history, tabs, Add destination dialog)                                                                                  |
| Monitors                                                                                                                    | Status pills, machine filter, monitor detail, bulk actions, status page link                                                                                     | Yes, `legacy/pages/workspace/Monitors.vue`                                                                                               | Yes (search, status radio, row menu, detail navigation)                                                                                                    |
| MonitorShow                                                                                                                 | Monitor detail/history; upstream unchanged from `457c85f2`                                                                                                       | Yes (shared Look A CSS)                                                                                                                  | Yes (loaded seeded Shop monitor detail)                                                                                                                    |
| Logs                                                                                                                        | Search, levels, machine/service/time filters, wrap, live, empty art; old Look A branch                                                                           | Yes, `legacy/pages/workspace/Logs.vue`                                                                                                   | Yes (level filter, wrap, search)                                                                                                                           |
| Activity                                                                                                                    | Activity/Fixes/Evidence tabs, search/filter dropdowns, activity export link                                                                                      | Yes, `legacy/pages/workspace/Activity.vue`                                                                                               | Yes (tabs navigate, search and dropdowns)                                                                                                                  |
| Fixes                                                                                                                       | Look into something action, old look                                                                                                                             | Yes, `legacy/pages/workspace/Fixes.vue`                                                                                                  | Yes (dialog opens)                                                                                                                                         |
| Evidence                                                                                                                    | Evidence download/action state, old look                                                                                                                         | Yes, `legacy/pages/workspace/Evidence.vue`                                                                                               | Yes (page rendered)                                                                                                                                        |
| Workflows                                                                                                                   | List search, templates/preview state, workflow editor canvas and step picker                                                                                     | Yes, `legacy/pages/workspace/Workflows.vue`, `WorkflowEditor.vue`                                                                        | Yes (search, seeded workflow opens editor, step picker opens via DOM activation)                                                                           |
| Setup guide                                                                                                                 | Agent step for connecting an AI app, MCP dialog, old 7-step progress, hide/show guide, rail actions                                                              | Yes, `legacy/pages/workspace/SetupGuide.vue`                                                                                             | Yes (Hide/Show guide, Connect AI app MCP dialog, rail action)                                                                                              |
| Help                                                                                                                        | Roadmap link, Ask AI, docs, issues, feedback, status                                                                                                             | Yes, `legacy/pages/workspace/Help.vue`                                                                                                   | Yes (Ask AI assistant, Roadmap link)                                                                                                                       |
| Code pages                                                                                                                  | Workspace as code, Set up code, Review changes                                                                                                                   | Yes, `legacy/pages/workspace/code/*`                                                                                                     | Yes (expand all, setup and changes pages render)                                                                                                           |
| Serverless                                                                                                                  | New app and seeded app show page; upstream unchanged from `457c85f2`                                                                                             | Yes (shared Look A CSS and shell)                                                                                                        | Yes (seed listed and `/serverless/101` rendered)                                                                                                           |
| ImportShow                                                                                                                  | Links/redirects moved from Projects to Services; old look                                                                                                        | Yes, `legacy/pages/workspace/ImportShow.vue`                                                                                             | Yes (seeded import page renders; Services link target)                                                                                                     |
| SlackLink, SshAccessApproval                                                                                                | Token/brand and old look changes                                                                                                                                 | Yes (`legacy/pages/workspace/...`)                                                                                                       | Yes (route/page parity; no link-token flow seeded)                                                                                                         |
| Settings General                                                                                                            | Workspace icon picker (`AvatarIconPicker`), logo upload/remove, old settings sections and form save                                                              | Yes, `legacy/pages/workspace/settings/General.vue`                                                                                       | Yes (icon picker opens, Save works)                                                                                                                        |
| Settings Profile                                                                                                            | Avatar icon picker, Support report card/dialog, old profile layout                                                                                               | Yes, `legacy/pages/workspace/settings/Profile.vue`, `legacy/components/workspace/settings/SupportReport*`                                | Yes (Support report dialog, avatar picker, Save changes)                                                                                                   |
| Settings Appearance                                                                                                         | Look A / Classic / Redesign choice and light/dark/system theme                                                                                                   | Yes (switch page over Look A shell; old tile look)                                                                                       | Yes (dark/light toggle; design choices present)                                                                                                            |
| Settings Security, Domains, Status page, Theme, Machine policies, Tags, Log storage, API, MCP, GitHub App, License, Members | Ordering, section layout, token/brand copy, MCP anchor scroll, members/roles pages                                                                               | Yes (`legacy/pages/workspace/settings/*`; Members unchanged from `457c85f2` and rendered in legacy settings layout)                      | Yes (all render; MCP anchor logic present; security/forms controls checked)                                                                                |
| Workspaces picker                                                                                                           | Old workspace table, search, New workspace dialog, account frame                                                                                                 | Yes, `legacy/pages/workspaces/Index.vue`, `legacy/layouts/AccountLayout.vue`                                                             | Yes (list renders, New workspace dialog opens)                                                                                                             |
| Account and Admin frames                                                                                                    | Look A frame with pixel corner, top bar, sidebar/panel and brand mark                                                                                            | Yes, `legacy/layouts/AccountLayout.vue`, `legacy/layouts/AdminLayout.vue`; switch in `app.ts`                                            | Yes (account frame via `/workspaces`; admin frame verified with a temporary local preview route, removed before commit)                                    |
| Mobile layout (`SERVEROS_MOBILE=true` at 390)                                                                               | Tab bar, More sheet, phone header, pull to refresh, connection bar, AI row in More, tab mapping for services                                                     | Yes, legacy layout uses `legacy/components/workspace/shell/mobile/*` over `legacy/shell/groupedNav.ts`; `useMobileLayout` accepts Look A | Yes (home, machines, services, deployments, activity, settings, monitors, setup; More sheet open; no overflow)                                             |
| Marketing, sign-in, installer, welcome                                                                                      | Upstream look kept; shared brand hooks only                                                                                                                      | Upstream (out of scope)                                                                                                                  | Not part of Look A port                                                                                                                                    |

## Checks done

- Final follow-up checks (30 December 2026): PHP suite 4513 passed, 2 skipped; tests/js 242
  passed; Pint passed (2381 files); PHPStan passed (1487 files, 0 errors); `npm run check`,
  `npm run types:check` and `npm run build` passed; `scripts/check-legacy-sync.php` reported
  every Look A copy in sync with upstream `3489db4c`.
- Browser routes at 1440, 1083 and 390 px, light and dark: all accessible dashboard routes
  rendered without horizontal overflow or console/page errors (except expected 404s for the
  URL-bound project/agents guesses corrected to route keys, and the local gateway 503).
  Seeded data covered machines, services in machine inventory, projects, monitors, plus seeded
  deployment, backup destination/history, integration, workflow, import, serverless app and
  activity.
- 1083 px old-vs-current pass: all 45 dashboard routes plus the workspaces picker checked for
  table/panel overflow and visible ellipsis; no table overflows and no visible cell truncation
  remains (the only script hits are sr-only Actions column headings).
- Actions: 88 browser interaction checks across every page and shared frame. All enabled
  actions passed; the two remaining script notes were test assumptions (the online seeded home
  has no "Show 5 more" until issues exist; the workflow plus button is reached through the step
  picker), both verified separately. Deploy-service buttons are present and disabled locally
  because the local environment has no daemon gateway; marketplace deploy is disabled locally
  with no online machine.
- Layout at 1083 (unfolded Oppo Find N6 width): tables and lists remain one-row entries, no
  card-stack fallback, no horizontal document overflow, less important columns hide first, and
  the new columns/buttons from upstream (Import apps, icon picker, support report, offline
  labels) fit without truncating core names. This improves the old page where it needed it
  without adding tall stacked blocks.
- Phone layout at 390 with `SERVEROS_MOBILE=true`, plus normal responsive layout at 390 without
  it: both checked light and dark; More sheet lists Look A groups with the current AI row.
- Final per-page old-vs-current 1083 light comparisons: 45 workspace pages plus the workspaces
  picker, saved outside git under the chat scratch directory (see final report for the path).

## Unfinished / not tried

- Real deploy execution and deploy dialogs that need a live daemon gateway were not executed
  locally; the controls are present and wired to the current upstream dialogs/endpoints.
- Flows that require external OAuth providers or real daemon jobs (integration connect callbacks,
  Slack link tokens, SSH approval links, backup restore, update rollout installation) were not
  sent to external services; their pages, controls and local dialogs were checked.
- Agents route returns 404 on this install in both old and current bases because the feature is
  not enabled for the workspace; no Look A copy exists because the page is identical to
  `457c85f2`.
- Admin frame was checked with a temporary preview route because this install has no admin
  extension pages registered; the temporary route/page was removed.
