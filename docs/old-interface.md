# Look A port: what is left

Look A is the dashboard from `457c85f2`. The foundation in this branch keeps upstream's
backend and data and gives Look A its own shell, colours, fonts, sidebar, top bar and Home.
Everything below is still using upstream's page under Look A's shell (with Look A's legacy
CSS tokens), or still needs its old look restored. Upstream's redesigned interface is only
a presentation layer; no backend feature needs the redesign, but features added by the
redesign must be kept when an old page is brought back.

## Rules for porting

- Copy the `457c85f2` page/component into `resources/js/legacy/...`, not over upstream's
  `resources/js/pages` or `components`.
- Then add the changed backend data/features below; do not drop them just because the old
  page did not have them.
- `resources/js/lib/pages.ts` already resolves `legacy/pages/<name>.vue` for Look A when it
  exists. Components in `components/` can be copied into `legacy/` and imported from there.
- The redesign's token-only colour changes (fixed hex to `--light-*`/`--dark-*` or
  `fg-*`/`surface-*` variables) already pick up Look A's old palette under
  `html.dash-legacy` and need no port unless the file also changed structure or features.

## Pages still to do (31 upstream page files changed; Home and Appearance foundation done)

| Page                                                                                                                    | What the redesign changed (features vs looks)                                                                                                                                                                                                                   | Backend/data changes an old page would miss                                                                                                                                                                                              |
| ----------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `workspace/Machines`                                                                                                    | Looks: new table (name + provider/icon, environment beside address, usage meters, new widths), fewer empty environment tabs, offline "seen" line, setup-findings column, EmptyNote. Features: setup findings and offline-last-seen display; row actions/labels. | Props unchanged from `457c85f2`; old page still receives data, but would not show the new labels/setup findings/offline line.                                                                                                            |
| `workspace/Services`                                                                                                    | Big redesign: lists services under the machine, `ServiceListMachineRow`/`GroupRow`/`Row`/`BuildingRow`, new deploy button, grouping by stack/machine/status, hidden/background service rules, EmptyNote. **Imports moved here from Projects.**                  | `ServiceController` now adds machine `provider`, `iconUrl`, `lastSeen`, and sends `importSetup` (moved from `ProjectController`). Old page lacks the import dialog/deploy button and would not show the new machine metadata.            |
| `workspace/Marketplace`                                                                                                 | Looks/flow: full-window `MarketFrame`, `AppGrid`, `AppTile`, category rail, app detail sheet with deploy machine picker, Cloudflare deploy link; old tab layout replaced. Features: app-first detail/deploy flow, Cloudflare link preserved.                    | Backend unchanged (`MarketplaceController` props same as `457c85f2`), except catalogue entries gained `fromRepo`/`cloudflareUrl` fields; old page can read them but has no UI for them.                                                  |
| `workspace/Updates`                                                                                                     | Features/flow: defaults to Machines tab, separate package/machine lists, bulk **Install security updates**, offline warning, held packages, new rollout dialog/table/machine list. Looks: cards and tables redesigned.                                          | `UpdatesController`: machine rows add `iconUrl`; `security` count takes the larger of the stored count and security rows. Old page still works but loses the new bulk/offline/rollout UI.                                                |
| `workspace/Deployments`                                                                                                 | Features/flow: day-grouped deployment list, detail panel and live log (`DeploymentList`/`Panel`/`Row`/`DeployLog`), filters, keyboard handling; old table replaced.                                                                                             | `DeploymentController`: deploy rows add `icon`, `logo`, `serviceKey`, `fromGit`, `live`, `removed`, `keyLine`; page adds `machines`, `templates`, `deployEnabled`. Old `457c85f2` page would miss these fields/actions.                  |
| `workspace/Integrations`                                                                                                | Looks: new `IntegrationList`/`Item`/`ItemBody` grid, connector descriptions/notes. Features: connecting/about descriptions and integration note.                                                                                                                | Controller unchanged; catalogue gained `note`/description copy used only by new UI. Old list still works but loses new cards/notes.                                                                                                      |
| `workspace/Activity`                                                                                                    | Features/looks: adds `ActivityTabs` (Activity, Fixes, Evidence) navigation; empty state `EmptyArt`. Old page lacks tabs.                                                                                                                                        | Controller unchanged.                                                                                                                                                                                                                    |
| `workspace/Projects`                                                                                                    | Looks: simplified project list/cards, `EmptyNote`, `NewProjectDialog`; removed old import dialog and project map/rail details. **Import removed here (now Services).**                                                                                          | `ProjectController`: removed `importSetup` (old page importing it would get null/broken import), adds node `label`, `machine.offline`, member state `offline`. Must port old look with the new fields and remove the import entry point. |
| `workspace/ProjectShow`                                                                                                 | Looks: `DashTray`/cards and token updates.                                                                                                                                                                                                                      | `ProjectController` adds node `label`, machine `offline`, member `offline`; old view misses new offline/label.                                                                                                                           |
| `workspace/settings/General`                                                                                            | Features: workspace icon picker (`AvatarIconPicker`, `WorkspaceIcon`), new Settings layout. Looks: settings sections/fields.                                                                                                                                    | `WorkspaceSettingsController`: adds `logoIcons`, `logoIcon`; `updateLogo` accepts `icon` as well as file upload. Old page cannot set/display the new icon.                                                                               |
| `workspace/settings/Profile`                                                                                            | Features: avatar icon picker, **Support report** card/dialog. Looks: profile layout.                                                                                                                                                                            | `WorkspaceSettingsController`: adds `avatarIcons`, `avatarIcon`, `pagePropsFor`; new route `workspace.support-report` (`SupportReportController`, `WorkspaceReport`). Old page loses both features.                                      |
| `workspace/settings/Mcp`                                                                                                | Looks/small: model list anchor fix and layout tweaks.                                                                                                                                                                                                           | Controller unchanged; only look.                                                                                                                                                                                                         |
| `workspace/settings/{Security,Domains,StatusPage,Theme,MachinePolicies,Tags,LogStorage,Api,GitHubApp,CommunityLicense}` | Token/colour and shared Settings layout/sidebar changes only (Community License/Support keep ServerOS name/licence copy).                                                                                                                                       | No controller data changes found from `457c85f2`; port only if old settings layout/nav is restored.                                                                                                                                      |
| `workspace/SetupGuide`                                                                                                  | Looks: token/layout updates.                                                                                                                                                                                                                                    | `SetupGuideController` adds the `agent` step (MCP/AI app connected). Old page would omit that step unless updated.                                                                                                                       |
| `workspace/Help`                                                                                                        | Feature: Roadmap link added. Looks: token tweaks.                                                                                                                                                                                                               | No backend change; old page would lose the Roadmap link (also reachable in account menu/palette).                                                                                                                                        |
| `workspace/Backups`                                                                                                     | Looks: EmptyNote, token colour changes.                                                                                                                                                                                                                         | Controller unchanged.                                                                                                                                                                                                                    |
| `workspace/Monitors`                                                                                                    | Looks: EmptyNote/EmptyArt, token changes.                                                                                                                                                                                                                       | Controller unchanged.                                                                                                                                                                                                                    |
| `workspace/Logs`                                                                                                        | Looks: EmptyArt and token changes; Logs is under Monitors in the redesign nav.                                                                                                                                                                                  | Controller unchanged; Look A sidebar includes Logs row directly.                                                                                                                                                                         |
| `workspace/MachineShow`                                                                                                 | Mostly token colour changes; `EmptyArt`/`EmptyNote` adoption.                                                                                                                                                                                                   | Controller unchanged from `457c85f2`.                                                                                                                                                                                                    |
| `workspace/ServiceShow`                                                                                                 | Two-line token change.                                                                                                                                                                                                                                          | Controller unchanged.                                                                                                                                                                                                                    |
| `workspace/IntegrationShow`                                                                                             | Two-line token change; connector copy updates.                                                                                                                                                                                                                  | Controller unchanged.                                                                                                                                                                                                                    |
| `workspace/{Workflows,WorkflowEditor}`                                                                                  | Token colour changes.                                                                                                                                                                                                                                           | Controller unchanged.                                                                                                                                                                                                                    |
| `workspace/ImportShow`                                                                                                  | Links/redirects moved from Projects to Services.                                                                                                                                                                                                                | `ImportController::destroy` redirects to `workspace.services.index`; old page would return to Projects and show old navigation. Update links to Services.                                                                                |
| `workspace/{Evidence,Fixes,SlackLink,SshAccessApproval}`                                                                | Token/colour, brand mark centralisation, small layout.                                                                                                                                                                                                          | No backend changes relevant.                                                                                                                                                                                                             |
| `workspace/code/{ReviewChanges,SetUpCode}`                                                                              | Token colour changes.                                                                                                                                                                                                                                           | Controller unchanged.                                                                                                                                                                                                                    |
| `workspaces/Index`                                                                                                      | Look: workspace picker matches redesign.                                                                                                                                                                                                                        | No backend change; port old account/workspace frame if Look A should cover the picker.                                                                                                                                                   |
| `install/Install`, `welcome/Welcome`, auth pages/layouts                                                                | Redesign brand look (`a7c503e9`); not dashboard pages, and the owner said leave marketing/website pages alone.                                                                                                                                                  | Brand hooks for installer done (`Install.vue` uses `page.props.name` + `ServerosLogo`). No Look A port planned.                                                                                                                          |

## Components and layouts still to do

Structural/changed components (names from `457c85f2..HEAD`; token-only files need no
copy because `legacy.css` keys off the same `--dash-*`/`--ds-*` variables):

- **Settings layout/nav:** `layouts/workspace/WorkspaceSettingsLayout.vue` (old A's
  1160px/two-column inline settings sidebar vs current classic 980px/custom sidebar),
  `components/workspace/settingsNav.ts` (redesign order, "Connections", "Config as code",
  extension pages, support-report anchor), `SettingsSidebar`, `SettingsMobileNav`,
  `SettingsSection`, `SettingsScope`, `sections.ts`, plus support-report components
  (`SupportReportCard`, `SupportReportDialog`) styled in old A.
- **Shell leftovers:** `AppHeader`/`AppSidebar` classic bits used inside old pages,
  `WorkspaceMenu`/`WorkspaceList` (new workspace picker look), `SubscriptionBanner`,
  `IconTip`, `AccountMenu` implementation is old-style for Look A via `isNew=false`, but
  `AccountMenuPanel` is redesign-only. Mobile shell `MobileMoreSheet`/`mobileTabs/` changes
  remain (Look A uses the old mobile layout from `457c85f2`).
- **Dash shared:** `DashTh` (old icons vs redesign words), `DashTab`, `StatusBadge`,
  `EmptyArt` (old art vs redesign robots/chips), `EmptyNote`, `DashTray`; current
  `isNew=false` branches already mostly select classic behaviour, which is close to Look A
  but must be checked per page. Old Look A `EmptyArt` art is used by Home now.
- **Machines:** `MachineLabel`, `MachineRobot`, `OfflineBanner`, `LongNames`, `UsageMeter`,
  `UpdatesDialog`, `StaleServicesNote`, `UpdateRestartsNote`, `MachineRow`,
  `MachineServicesTab`, `MachineOverview`, `ServiceRow`, `ServicesTable`, `serviceFilters`
  (some only used by redesign/classic branches).
- **Services:** `ServiceListMachineRow`, `ServiceListGroupRow`, `ServiceListRow`,
  `ServiceListBuildingRow`, `DeployServiceButton`, `backgroundServices.ts`,
  `serviceList.ts`, `TreeGuide` (old A used `ServicesTable`/rows; keep new import, deploy,
  background/hidden rules and labels).
- **Marketplace:** `MarketFrame`, `AppGrid`, `AppTile` (old A page used tab list; keep
  Cloudflare link, fromRepo/deploy machine picker).
- **Integrations:** `IntegrationList`, `IntegrationItem`, `IntegrationItemBody`,
  `ConnectDialog` changes (keep connector notes/descriptions).
- **Deployments:** `DeploymentList`, `DeploymentPanel`, `DeploymentRow`, `DeployLog`,
  `deployLog.ts`, `deployments.ts` (all new; restyle to old A table/panel look while
  keeping the new data/actions).
- **Updates:** `UpdatesPackageList`, `UpdatesMachineList`, `UpdatesCards`, `RolloutDialog`,
  `RolloutDetailDialog`, `RolloutsTable`, `ContainerUpdates`, `updates.ts` (keep bulk
  security install, holds, offline warning, rollouts in old A look).
- **Projects:** `ProjectServices`, `ProjectMap`, `ProjectRail`, `ResourceApps`,
  `NodeMenuItems`, `projects/format.ts`, `projects/types.ts` (keep labels/offline state).
- **Home leftovers:** new `HomeFigures`, `DashRobot` are redesign-only presentation;
  `HomeProjects` and old `HomeInfra`/`HomeOverview` are ported. Other home files are token
  updates already covered by `legacy.css`.
- **Other workspace components:** `WhenPicker` (new date/time picker in redesign dialogs),
  `WorkspaceIcon`, `ActivityTabs`, `SubscriptionBanner`, `WorkspaceList`, `CommandPalette`
  icon/style changes, `PanelRestartScreen`, `deploy/*` token changes, `workflows/*` token
  changes, `monitors/*` tokens, `machines/readme/*` tokens, `services/TreeGuide` tokens.
- **Account/admin frames:** `layouts/AccountLayout.vue`, `layouts/AdminLayout.vue` and
  `components/admin/*` (redesign always applies `dash-new` to admin); decide whether Look A
  should cover the admin and account frames too. Auth/install/welcome frames are left as
  upstream per the owner's scope.

## Backend data changes (the checklist for old pages)

- `WorkspaceHomeController`: `projects` and `infra.updatesChecked`, plus standing text and
  offline service counting. Ported into Look A Home.
- `ServiceController`: machine `provider`, `iconUrl`, `lastSeen`; `importSetup` moved here.
- `ProjectController`: removed `importSetup`; node `label`; node/member machine `offline`;
  member state may be `offline`.
- `MachineServiceController`: `Placement::label()` names for linked project services.
- `UpdatesController`: machine `iconUrl`; security count from both stored count and rows.
- `DeploymentController`: new deploy row fields and `machines`/`templates`/`deployEnabled`.
- `WorkspaceSettingsController`: `logoIcons`/`logoIcon`, `avatarIcons`/`avatarIcon`,
  `Profile` pagePropsFor; `SupportReportController` route.
- `SetupGuideController`: `agent` step data.
- `ImportController`: delete returns to Services.
- `Integrations/IntegrationCatalogue` and project facts/placement helpers: extra fields used
  by the redesigned views; old views ignore them safely.
- `HandleInertiaRequests`: `navInUse.agents`, brand name; design checks in `WorkspaceHomeController`,
  `DashboardRail`, `MobileLayout` now accept `new` (Look A) and `redesign`.

## Honest size estimate for what remains

- **Pages:** about 30 page files need a Look A version or adaptation (roughly 1,300-1,900
  lines of Vue). The heaviest are Machines, Services, Marketplace, Updates and Deployments;
  most others are small layout/token ports plus one new feature (icon picker, support
  report, agent step, Roadmap link, labels/offline).
- **Components/layouts:** about 45-60 structural component files, roughly 3,500-5,000
  lines of Vue/TS (including new/old look wrappers for updates, deployments, services,
  marketplace, integrations, projects and the settings frame). Token-only files (~80-120
  files) need no port.
- **Total:** roughly **75-100 files and 5,000-7,000 lines** of frontend work, plus a
  handful of test switches/additions. Backend work should be near zero because upstream's
  data and features are already wired; any extra is small prop plumbing.

## Features that cannot work in the old look

None of the backend features are blocked by Look A. The redesign-only affordances that
have no exact old equivalent are visual treatments that need a Look A translation:
the single-surface `AccountMenuPanel` (Look A keeps the old dropdown), the full-window
`MarketFrame` marketplace (Look A can use a normal framed list with the same detail/deploy
sheet), redesign robots/figures/empty-note art (Look A uses its old art/trays), the
single-card plain Settings layout (Look A uses its tray sections), and deploy/profile
slide-over panels (old A used dialogs/sections). All data, permissions, routes and actions
behind them exist in upstream's backend and can be reached in Look A once their pages are
ported. If a specific new upstream widget is considered inseparable from the redesign,
the only fallback is to let that one page open in the redesign design; the switch point
already permits that per page if ever needed.
