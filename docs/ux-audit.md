# UX audit

Reference points: Statuspage and Instatus (status page: one overall banner, per-component bars, subscribe, incident history), Better Stack and incident.io (overview that answers "is anything broken?", incident-first navigation, onboarding checklist, alert setup reachable from the incident). Audit date: 2026-12-03. Web only (`apps/web/src`).

## Findings

### Navigation and hierarchy
1. **Alert channels are buried on the Team page.** Alerting is what makes a monitor useful, yet it sits under "Team", only for owners/admins, with no link from a monitor or an incident. Fixed: own "Alert channels" nav item and page.
2. **No signal in the nav.** Incidents link shows nothing when something is open. Fixed: open-incident count badge.
3. **Status page link looks like an in-app page.** It navigates away from the shell and loses context. Fixed: opens in a new tab, with an external-link icon.
4. **Monitor detail breadcrumb says "Monitors" but goes to "Overview".** Fixed: label matches the destination.
5. **Mobile header shows only the logo.** The current page is unnamed. Fixed: header shows the section title.

### Overview
6. **No at-a-glance verdict.** Four stat tiles must be read and combined. Fixed: a summary banner ("All monitors up" / "2 monitors down") above the tiles.
7. **Down monitors do not lead to their incident.** The row links only to the monitor. Fixed: down rows show an "Incident" link and the incident list shows the monitor's state.
8. **Empty state is a dead end.** A new workspace gets one button. Fixed: setup checklist (add monitor, add alert channel, publish to status page) with done states.
9. **Loading looks like emptiness.** Before the first response the page is blank. Fixed: loading placeholder.

### Monitor detail
10. **Maintenance form dominates the page** (uptime numbers, then a long form, then the chart). Fixed: maintenance collapsed into a section below the chart and incidents; the key information comes first.
11. **A down monitor gives no next step.** Fixed: red banner with link to the open incident and, when no channel exists, a prompt to set up alerts.
12. **Status page visibility not shown.** Fixed: "Published" / "Not published" tag next to the state.

### Incidents
13. **Incident list rows are monitor-name only**; no way to tell which is still down. Fixed: shows duration/age and keeps the status dot; filter buttons share the common style.
14. **Incident detail has no context.** The monitor URL, last check result and alert setup are one click away. Fixed: context card with URL, last result and a link to alert channels.

### Forms and buttons
15. **Three input styles**: underlined (auth, team, alert channels), bordered (monitor form, maintenance). Fixed: one bordered style from `ui.tsx` everywhere; auth fields get visible labels.
16. **Button classes copy-pasted** in every file with small differences. Fixed: `btn`, `btnPrimary` in `ui.tsx`.
17. **Native `confirm()` for deletes** stays (works everywhere and is accessible); not changed.

### Public status page
18. **168 bars on a 320 px screen are ~1 px wide** and cannot be touched. Fixed: on narrow screens the 7d strip merges neighbouring buckets to at most ~45 bars (worst status wins, downtime summed).
19. **Error state is a headline with no retry.** Fixed: Retry button.
20. **Loading is a bare line of text.** Fixed: skeleton rows.
21. **Header buttons wrap awkwardly on mobile** (range selector). Fixed: range control scrolls and fits.

### Not done (follow-ups)
- Multiple workspaces: the app always uses the first workspace; no switcher.
- Command palette / search over monitors.
- Per-incident public updates (Statuspage-style posts) need API work.
- Bulk pause, tags and groups of monitors.
