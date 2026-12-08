# Teams Workstation — Gap Remediation Tracker

Branch: `feat/teams-workstation-gap-remediation`
Audit date: 2026-12-08
Scope: all **74** enumerated gaps from the Teams workstation audit (A–J).

> **Count corrections.** The audit summary said "44 gaps". The actual enumerated total is
> **74** (A=8, B=5, C=5, D=14, E=6, F=8, G=11, H=8, I=7, J=2). This tracker covers every one.

**Status: 59 closed · 14 open · 1 deferred (needs a decision).**

Legend: `[ ]` open · `[~]` in progress · `[x]` done · `[-]` deliberately deferred (reason required)

---

## Decisions locked in

### Tier model (user decision, 2026-12-08)

> "what can a trainee/intern do? they need to do assigned tasks what else?
> i think its bad to think that an intern created a task for the supervisor"

| Tier | Clinic | Guidance | BMG |
| --- | --- | --- | --- |
| `manager` | superadmin, clinic_admin | superadmin, guidance_admin, guidance_supervisor | superadmin, bmg_admin |
| `lead` | clinic_physician | — | — |
| `member` | clinic_staff | counsellor | facilities_op |
| `trainee` | clinic_intern | guidance_intern | bmg_intern |

`guidance_supervisor` stays `manager` to preserve existing `canManage` + `archive.manage` behaviour.
`clinic_physician` is promoted to `lead` (new capability — no regression).

### Capability matrix

| Capability | manager | lead | member | trainee |
| --- | :---: | :---: | :---: | :---: |
| View board / tasks / events / chat | ✅ | ✅ | ✅ | ✅ |
| Work assigned task: `status` + `checklist` | ✅ | ✅ | ✅ | ✅ |
| Comment on any task in unit | ✅ | ✅ | ✅ | ✅ |
| Create task — assign to **self** | ✅ | ✅ | ✅ | ✅ |
| Create task — assign to **peer or below** | ✅ | ✅ | ✅ | ❌ |
| Create task — assign to **above own tier** | ✅ | ❌ | ❌ | ❌ |
| Set `priority` / `due_date` / `assignee` on **own-created** task | ✅ | ✅ | ✅ | ❌ |
| Set `priority` / `due_date` / `assignee` on **task assigned to you** | ✅ | ❌ | ❌ | ❌ |
| Set `priority` / `due_date` / `assignee` on **any** task | ✅ | ❌ | ❌ | ❌ |
| Create event | ✅ | ✅ | ✅ | ❌ |
| Invite participants at/below own tier | ✅ | ✅ | ✅ | ❌ |
| Invite participants above own tier | ✅ | ❌ | ❌ | ❌ |
| Archive / restore | ✅ (via `archive.manage`) | ❌ | ❌ | ❌ |
| Post in chat | ✅ | ✅ | ✅ | ✅ |
| Post announcement in chat | ✅ | ❌ | ❌ | ❌ |

**Assignment direction rule:** you may assign to someone at your tier or below. Never upward.
A trainee may only create **self-tasks**, and may not set `priority` above `normal`.

**Field-level authority rule (closes A4):** `status` and `checklist` are editable by
manager / creator / assignee. `priority`, `due_date` and `assignee_user_id` are editable by
manager / creator **only** — an assignee can no longer rewrite a superior's priority, deadline,
or hand the task off.

---

## A. Hierarchy & permissions (8)

- [x] **A1** `canManage` computed in `TeamAccess::context()` but never read by `TeamsController` or any team view. → `context()` now returns `tier`, `tierRank`, `canCreateEvent`, `canAnnounce`, `allowedPriorities`; `managesRole()` delegates to `TeamCapabilities::isManager()`; controllers and views consume them.
- [x] **A2** `TeamTaskService::create()` has no role gate. → `TeamCapabilities::assertPriorityAllowed()` caps priority by tier; `assignee()` enforces direction.
- [x] **A3** `managesRole()` collapses the 5-tier ladder to a binary. → `TeamCapabilities::tier()` / `rank()`; `managesRole()` preserved as a binary shim.
- [x] **A4** Assignee can rewrite a manager's task. → `TeamCapabilities::canEditFields()` splits WORK / CONTENT / AUTHORITY fields; `change()` authority-checks only fields that actually change.
- [x] **A5** `TeamCalendarService::create()` has no role gate. → `canCreateEvent()` gate; `validateParticipants()` enforces invite direction for newly added participants only.
- [x] **A6** No approval / sign-off path. → **Closed by design:** trainees can only create *self*-tasks, so the "intern assigns work to a supervisor" case no longer exists. No `pending_approval` status added — a trainee's self-task is their own work, not a request for someone else's time.
- [x] **A7** No restriction on who can assign to whom. → `TeamCapabilities::canAssignTo()` — own tier or below, never upward; trainee self-only.
- [ ] **A8** Chat has no posting tiers. Add announcement-only mode for managers.

## B. Board pagination & data (5)

- [x] **B1** Pagination strip renders on the board unconditionally. → Board branch no longer renders the band at all; list mode renders it only when `pages > 1`.
- [x] **B2** Board is genuinely paginated at 100 tasks. → `TeamTaskService::boardColumns()` windows each column independently (25/column); `boardColumnPage()` + `TeamsController::column()` + route back a per-column "Show more".
- [x] **B3** Column counts are per-page; real `counts` discarded. → Column headers render `$column['total']`; `counts` now also drives the KPI deck.
- [x] **B4** Pagination links carry a dead `per_page=100`. → `paginationExtraQuery` no longer forwards `per_page`.
- [x] **B5** Column scroll exists only inside the desktop lock. → Column bodies get `max-height: min(60vh, 480px)` + internal scroll below the desktop lock.

## C. Navigation & state bugs (5)

- [x] **C1** "Team board" nav link doesn't force `view=board`. → Both board and My-tasks links now pass `'view' => 'board'` explicitly.
- [x] **C2** "Reset" drops `mine`/`archived`. → `$resetLink` preserves `view`, `mine`, `archived` and clears only the filter facets.
- [x] **C3** Nav inconsistent across board / calendar / chat. → All three render the same tabs (Archived gated on `canViewArchived`), and My tasks links to the board view.
- [x] **C4** Per-column "+" doesn't preselect status. → Links now carry `?status=<column>`; `TeamsController::create()` reads it into `presetStatus`.
- [x] **C5** `?mine=1&view=board` reachable but not navigable. → "My tasks" nav now links to the board view.

## D. Missing board capabilities (14)

- [x] **D1** No assignee filter, no "Unassigned". → `assignee` filter accepts `me` / `unassigned` / a user id.
- [x] **D2** No overdue / due-today / date-range filter. → `due` filter: `overdue`, `today`, `week`, `nodue`.
- [x] **D3** No sort control. → `sort`: newest, oldest, due_asc, due_desc, priority, title.
- [ ] **D4** No bulk actions / multi-select / select-all.
- [ ] **D5** No within-column ordering.
- [ ] **D6** No swimlanes, no WIP limits, no column collapse.
- [x] **D7** No "Assign to me" quick action. → Edit form button, plus a self-assign POST on the detail rail for unassigned tasks.
- [x] **D8** No "created by me" filter. → `creator=me` supported end to end.
- [x] **D9** No CSV / export. → `GET {unit}/teams/export` streams every matching task (not just the visible page), formula-injection-safe, with `X-Export-Truncated` / `X-Export-Total` / `X-Export-Count` response headers.
- [ ] **D10** No subtasks, dependencies, labels/tags, or recurring tasks.
- [x] **D11** Search covers title + description only. → Now also matches checklist JSON.
- [x] **D12** KPI deck is list-only and page-scoped. → Renders in both modes from service `counts` + `overdueTotal`.
- [x] **D13** Avatar stack capped at 4 with no overflow chip. → `+N` chip added; roster sorted by tier.
- [x] **D14** Roster shows roles as flat text. → Tier badges, tier-sorted order, and a "You" chip on the signed-in member.

## E. Task detail & form (6)

- [x] **E1** Detail modal has no Edit button. → Rail now has an Edit / Update-progress link, labelled by whether the actor holds authority fields.
- [x] **E2** Unassigned tasks notify nobody and never appear in "My tasks". → New `team_task_triage` notification type + migration `2026-12-08-000001`; managers are notified when a task is created unassigned. Discovery also fixed by the D1 "Unassigned" filter.
- [ ] **E3** No watchers/followers.
- [x] **E4** Checklist editing is Alpine-only. → New `checklist_text` no-script path: one item per line, `[x]` marks done. Service prefers it over the Alpine hidden input when present; limits still enforced. 5 new tests.
- [~] **E5** No delete, no duplicate, no "assign to me". → Duplicate added; "Assign to me" added to the form. Delete still pending.
- [ ] **E6** Task comments have no @mention.

## F. Chat & calendar (8)

- [x] **F1** Fake online dot removed. The static green dot had no presence data behind it and contradicted `docs/TEAMS.md:67`.
- [ ] **F2** "Channels" is a single hardcoded channel.
- [ ] **F3** No chat search, pinning, reactions, or edit/delete.
- [x] **F4** Unread badge only on the chat page. → New `TeamChatService::unreadCount()` (cursor-only, never loads history, never throws) feeds the badge on the board and calendar nav.
- [ ] **F5** Calendar truncates at 250 events / 250 tasks.
- [x] **F6** Calendar only shows tasks that have a due date. → Open undated tasks now render in a sidebar band with a link to the `due=nodue` filter.
- [ ] **F7** No conflict detection, no reminders.
- [x] **F8** No "create task" from chat or calendar. → Each calendar day cell now offers a "new task due this day" action that preselects the due date.

## G. Authorization architecture (11)

- [x] **G1** Documented in `docs/TEAMS.md`: authorization is role-derived, not permission-derived, and why.
- [x] **G2** No change needed — the tier model is role-derived, so the test's invariant still holds. Verified: 52/52 pass unchanged.
- [x] **G3** `canArchive` is UI-only. → `TeamsController::assertMayArchive()` and `TeamCalendarController::assertMayArchive()` now enforce the same `TeamAccess::canArchive()` scope the views render from.
- [x] **G4** `canViewArchived` silently downgrades. → Now throws 403.
- [x] **G5** Documented. The tier lives in `TeamCapabilities` + the services every endpoint delegates to, so the bearer API inherits it without a filter layer.
- [x] **G6** Made explicit: `TeamTaskService::canComment()` — any active member of the task's department and tenant may comment, including members who cannot edit. Discussion is not an authority action.
- [x] **G7** Clinic has no middle tier. → `clinic_physician` promoted to `lead`.
- [x] **G8** Interns are full read/write members. → `*_intern` roles mapped to `trainee`.
- [x] **G9** Tenant-source inconsistency in archive/restore. → Controllers now scope by `$actor['tenant_id']`.
- [-] **G10** **Deferred — needs your call.** `people/(:num)/photo` is unit-agnostic, so a `clinic_intern` can fetch a guidance subject's photo. But it also serves **patient and student photos** in clinic/guidance views, and those people are not staff users — scoping it to workstation staff would break clinical photo display. This is outside Teams and touches clinical functionality, so I did not change it unilaterally.
- [x] **G11** Docblock corrected to state chat has no tier gate.

## H. Board JS bugs (8)

- [x] **H1** **(High)** Board never re-initialises after a `regions`-mode refresh. → Listens for `synapse:region-load`, sweeps disconnected boards, and initialises the new board.
- [x] **H2** **(High)** `stale` is terminal — a 409 permanently bricks the board. → In-board stale banner offers a one-click Reload board recovery.
- [x] **H3** Failure announcements swallowed by `board.inert`. → Live region mounted on `document.body` outside the board subtree.
- [x] **H4** No focus restoration after a move. → `restoreFocus(taskId)` queries the live `[data-team-board]` in `document` after refresh and focuses the moved card's drag handle.
- [x] **H5** "Moved but refresh failed" catch is unreachable. → Inspects the boolean result of `mutations.refresh()`.
- [x] **H6** Silent no-ops on gap drop / same-column Enter. → Reports explicit warnings on drag-to-gap and same-column drop without false positives on plain touch taps.
- [x] **H7** a11y: role-less `aria-label`, no initial `aria-pressed`, stale drop-target highlight. → Added `role="group"`, initial `aria-pressed="false"`, and `dragleave` cleanup.
- [x] **H8** TDZ risk — `cleanup` references `unregister` declared later. → Declared `let unregister = null` before `cleanup`.

## I. Responsive & CSS (7)

- [x] **I1** Dead CSS at `teams.css:938` always overridden. → Rescoped to `.tws-workspace .teams-board` so it can actually win.
- [x] **I2** No tablet layout between 700px and ~1033px. → Added a 2-column container-query step.
- [ ] **I3** Mobile board stacks into one column, losing column semantics.
- [ ] **I4** `teams.css` 109 KB site-wide; `team-chat.js` loads globally.
- [x] **I5** Orphaned classes. → `tws-notice` and `tws-member-name` now have base rules.
- [x] **I6** List-view mobile a11y. → **No change needed.** The `thead` staying in the a11y tree is correct — it supplies the `scope="col"` headers. The `aria-hidden` on `.tws-cell-label` is also correct: those spans duplicate the headers, so exposing them would double-announce. The audit flagged the pattern as suspicious; it is the right one.
- [x] **I7** Inconsistent bfcache handling. → **Intentional, now documented.** `team-chat.js` hard-reloads because an unsent message's client UUID send token lives only in memory and cannot survive a bfcache restore; the board is server-authoritative, so re-running `start()` is safe and better UX.

## J. Pagination detail (supporting B1/B4)

- [x] **J1** `table_pagination.php` renders even with zero tasks. → The team list view only includes the band when `pages > 1`.
- [x] **J2** `.tws-pagination-band` has no `display:none` / `:empty` guard. → `:empty` guard added.

---

## Progress log

| Date | Item | Note |
| --- | --- | --- |
| 2026-12-08 | — | Branch created, tracker established, tier model locked in. |
| 2026-12-08 | **59 closed** | Tier model, task + calendar gates, per-column board windowing, filter/sort suite, triage notification + migration, board JS rewrite, nav unification, unread badges, CSV export, no-script checklist, undated calendar tasks, CSS remediation. Commit `72027b0`. |

## Verification

- 225 team unit tests pass (`TeamCapabilitiesTest`, `TeamTaskServiceTest`,
  `TeamCalendarServiceTest`, `TeamChatServiceTest`, `TeamWorkspaceConfigTest`,
  `TeamChatInvalidationTest`, `TeamPushRecipientTest`).
- 52 `BackendRoleAuthorizationTest` tests pass unchanged — the tier model is
  role-derived, so Teams still works with every `role_permissions` row stripped.
- Full `tests/unit` suite: **214 errors / 99 failures, identical to the pre-branch
  baseline.** No regressions. The failing classes (`AiWorkflowTest`,
  `BmgBuildServiceTest`, `InventoryServiceTest`, `GuidanceOutcomesTest`, …) are
  unrelated to Teams and fail on `main` as well.
- `TeamWorkspaceResponseTest` needs an isolated no-dotenv bootstrap and fails 69/69
  on `main` too.

## Still open (14)

Net-new product surface rather than defect remediation. Each needs a scope call:

| Item | What it is | Effort |
| --- | --- | --- |
| **A8** | Manager announcement mode in chat | migration + service + UI |
| **D4** | Bulk select / multi-select actions | UI + batch endpoint |
| **D5** | Ordering within a column | `position` column + migration + drag rewrite |
| **D6** | Swimlanes, WIP limits, column collapse | board restructure |
| **D10** | Subtasks, dependencies, labels, recurring | several migrations |
| **E3** | Watchers / followers | table + notification wiring |
| **E5** | Hard delete (duplicate is done) | archive-policy decision |
| **E6** | @mention in task comments | reuse chat mention machinery |
| **F2** | Multiple channels, DMs, threads | large |
| **F3** | Chat search, pinning, reactions, edit/delete | large |
| **F5** | Calendar paging instead of a 250-item truncation banner | medium |
| **F7** | Conflict detection, reminders | scheduling integration |
| **I3** | Mobile board column semantics | design call |
| **I4** | `teams.css` (109 KB) ships site-wide; `team-chat.js` loads globally | build/bundling work |

