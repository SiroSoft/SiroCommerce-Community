# Plugin QA Gate — Independent Audit, Dogfood, and Ship-Gate

Status: **CURRENT**. This is the standing quality standard for every
SiroCommerce plugin (extension). It complements
[`EXTENSION_BUILD_GUIDE.md`](EXTENSION_BUILD_GUIDE.md) (how to build one) and
[`CI_QUALITY.md`](CI_QUALITY.md) (CI jobs); where this document sets a merge
bar, this document wins.

## 1. When this gate applies

The full gate is **mandatory before merge** for:

- every **new plugin**, and
- every **major change** to an existing plugin: new/changed routes, tables or
  migrations, money or stock effects, a new external provider/transport, a new
  admin or storefront surface, changed permissions, or a behaviour change a
  merchant or customer can observe.

Docs-only changes and small, contained bug fixes still run the ship-gate
commands in §5 that touch their surface, but the coordinator may waive the
scored audit. The waiver and its reason are recorded in the PR. **The builder
never waives their own work**, and a waiver never waives an open P0/P1.

## 2. Roles

| Role | Responsibility |
|---|---|
| **Builder** | Implements the plugin, writes its tests and README, self-checks, freezes a commit SHA for audit, fixes findings. |
| **Auditor** | Independent of the builder — did not write or co-author the code under review. Runs the checks, dogfoods the plugin, scores every criterion in §4, files findings with severities. |
| **Coordinator** | Merges only when the verdict in §3 is PASS. Owns waivers and any dispute about a score or severity. |
| **Team 1** | Deploys production. A merge is not a deploy; §5.4 closes the loop after Team 1 ships. |

The auditor audits a **named commit SHA**. If the builder pushes new commits
after the audit, the changed criteria are re-audited (plus regression checks
on anything the fix touched) before the verdict stands.

## 3. Pass rule

- The auditor scores each criterion in §4 from 0–10. The score is the
  **unweighted average** of the scored criteria.
- **Average > 9.0/10 → PASS**, eligible to merge. An average of exactly 9.0
  does not pass.
- **Average ≤ 9.0 → FAIL.** The builder fixes the findings and the plugin
  goes through another audit round. The bar is never lowered to fit the work,
  and scores are never rounded up to cross it.
- **Any open P0 or P1 finding → FAIL, regardless of the average.** A high
  average cannot average away a blocking defect.
- A criterion may be marked `N/A` only when it genuinely does not exist for
  the plugin (for example, a backend-only plugin with no storefront surface).
  The auditor — not the builder — decides `N/A`, records the reason, and the
  criterion leaves the denominator. Money/idempotency/edge cases, security,
  README, and dogfood are never `N/A`: every plugin has state, an authz
  surface, docs, and a user.

### Severity

| Severity | Meaning | Examples |
|---|---|---|
| **P0** | Data loss, money loss, security breach, or core breakage. | Double charge/credit on replay; authz bypass; enabling the plugin breaks checkout; migration destroys data. |
| **P1** | A primary flow is broken or a claim is false. | Merchant cannot complete the main task; migration fails on real MySQL; README claims live-verified when transport is fake; untranslated/broken UI in a shipped locale. |
| **P2** | A secondary flow or polish defect with a workaround. | Empty state missing; minor mobile overflow; slow list page. |
| **P3** | Cosmetic or documentation nit. | Spacing, wording, stale screenshot. |

P2/P3 findings may remain open at merge only when listed in the PR with an
owner or a follow-up issue. They still lower the relevant criterion score.

### Scoring anchors

| Score | Meaning |
|---|---|
| 10 | Nothing to fix; evidence is complete and independently reproduced. |
| 9 | Ship-quality; only P3-level nits. |
| 7–8 | Works, but P2 defects or thin evidence a merchant would notice. |
| 5–6 | A primary flow is shaky, untested, or only builder-claimed. |
| < 5 | Broken, unsafe, or unverifiable. Expect a P0/P1 alongside it. |

Every score below 10 cites at least one concrete finding or evidence gap.
A score with no cited evidence is not a score — it is an opinion, and the
coordinator sends it back.

## 4. Audit criteria

The auditor checks each criterion against the frozen SHA and records evidence
(§6) for every claim.

### 4.1 Function / logic

- The plugin does what its README and PR say, end to end, on the real
  backend — not only in unit tests with mocked collaborators.
- State machines are complete: every state is reachable, terminal states are
  terminal, invalid transitions are rejected, disable/uninstall behaviour
  matches the README (data kept vs dropped).
- Scope is respected: store/channel/locale/currency isolation holds; one
  scope cannot read or mutate another scope's plugin data (see
  [`EXTENSION_SCOPING.md`](EXTENSION_SCOPING.md)).
- Failure paths behave: provider errors, timeouts, partial writes, and
  retries leave consistent state and a merchant-visible error, not a silent
  half-write.

### 4.2 Admin UI

- One nav entry under **Extensions** (RULE-E8), standard
  `PageHeader`/`ApiState`/capability-gate primitives, no top-level menu.
- The merchant's primary task completes in the UI without touching the API
  directly; loading, empty, error, and success states all render.
- Forms validate like core (server errors surface on the field, not as a raw
  500 toast); destructive actions confirm; the UI never re-computes money —
  it renders server decisions.
- Desktop 1440px and mobile 390px screenshots (§7) show no overflow, clipped
  actions, or unreadable tables.

### 4.3 Storefront UI

- The customer-facing surface (slot, page, checkout step, banner) renders
  only when the plugin is enabled and configured, and disappears cleanly when
  disabled — no broken slot, layout shift, or console error.
- Guest and signed-in behaviour both work; prices/totals shown match the
  backend's numbers exactly.
- Desktop 1440px and mobile 390px screenshots (§7) show no overflow or
  overlap with core checkout/cart elements.

### 4.4 i18n — 5 locales

- Every user-facing string (admin + storefront) exists in all five locales:
  **en, vi, de, ja, zh**. No hardcoded English in components, no raw i18n
  keys rendered, no missing-key fallback in a shipped locale.
- The auditor switches the UI through the locales and spot-checks the main
  screens; long translations (de) do not break the layout at 390px.
- Numbers, dates, and currency follow the locale/scope formatting rules, not
  string concatenation.

### 4.5 Security / authz

- Every route carries the right marker: `auth` + `cap:<permission>` for
  merchant routes, explicit `public` only for genuinely guest-capable routes,
  `optional-auth` only with ownership/guest-token verification in the handler
  (see [`EXTENSION_BUILD_GUIDE.md`](EXTENSION_BUILD_GUIDE.md) §3).
- The auditor probes, not just reads: unauthenticated request, wrong-role
  request, and cross-scope/cross-customer ID access are all rejected without
  leaking whether the record exists.
- Inputs are validated like core; uploads, webhooks, and callbacks verify
  signatures/tokens; secrets live in encrypted config, never in the manifest,
  logs, fixtures, or README examples.
- QIT (`php siro extension:qit`) passes, including `route-auth`.

### 4.6 Money / idempotency / edge cases

Applies in full to any plugin that moves money, stock, points, credits, or
quantities; for other plugins the idempotency and edge-case parts still apply
to its state changes.

- Amounts are integer minor units end to end; rounding rules are explicit and
  tested; the backend is the only place totals are computed.
- Replays are safe: double-submit, retried webhook/callback, re-run job, and
  duplicate event delivery produce exactly one effect (unique keys /
  idempotency keys, proven by a test or a dogfood replay — §7).
- Edge cases are exercised: zero/negative amounts, currency mismatch,
  refund/void after capture, expired/cancelled entities, concurrent
  processors, and boundary quantities.
- Ledger/audit rows exist for every money movement, so a merchant can
  reconcile what happened.

### 4.7 MySQL migration (real)

- Migrations run against a **real MySQL 8.0** database, not only SQLite:
  `composer check:mysql-migrations` (from `backend/`) exits 0. Exit 1 is a
  FAIL; exit 2 (no MySQL reachable) is `BLOCKED`, never a pass.
- Index/unique names fit MySQL's 64-character identifier limit, column types
  and defaults are valid on MySQL (SQLite accepts both classes of bug — this
  gate exists because production enable hit them).
- Enable → migrate → disable → uninstall (keep data and remove data) leaves
  core untouched and, for remove-data, zero `ext_*` tables behind.

### 4.8 Performance

- No N+1 queries on list/detail paths; list endpoints paginate; jobs batch
  and are resumable instead of holding a request open.
- The plugin adds no meaningful latency to core paths it hooks (checkout,
  product page, admin lists) — the auditor states what was measured or marks
  it `NOT_PROVEN`; budgets live in
  [`09_PERFORMANCE_BUDGETS.md`](09_PERFORMANCE_BUDGETS.md).
- Caches, if any, invalidate on the writes that change the underlying data
  and are scope-keyed.

### 4.9 README honest limits

- The plugin README documents: what it does, config keys, permissions,
  routes, enable/disable/uninstall behaviour, and its limits.
- **Fake, sandbox, or stub transport is stated plainly** in the README and in
  the audit report: which provider calls are not real, and that the
  integration is **not live-verified** until real merchant credentials have
  exercised it. A README that implies live behaviour for a fake transport is
  a P1.
- No claim in the README exceeds the evidence: unbuilt features are labelled
  planned, numbers come from real runs, screenshots match the shipped UI.

### 4.10 Dogfood (real merchant + customer)

- The auditor personally runs the checklist in §7 against a real backend +
  admin + storefront with the plugin enabled — merchant flow and customer
  flow, not API calls alone and not the builder's screenshots.
- Screenshots: desktop **1440px** and mobile **390px** for every new/changed
  admin and storefront surface, saved with paths cited in the report (§6).
- Anything the auditor could not run is `NOT_PROVEN` or `BLOCKED` with the
  reason — never silently skipped.

## 5. Ship-gate

Independent of the score, all of the following must hold. GitHub Actions is
currently disabled (see [`AGENTS.md`](../../AGENTS.md)); until it returns,
these commands run locally and their output is recorded — do not claim
CI-gated results.

### 5.1 Backend suite — 0 failures

```bash
cd backend
composer test            # full PHPUnit suite
composer analyse         # PHPStan level max
```

Record the real test count and failure count from the run. "Suite green"
without numbers is not evidence.

### 5.2 MySQL migration gate — green

```bash
cd backend
composer check:mysql-migrations   # exit 0 PASS / 1 FAIL / 2 BLOCKED
```

### 5.3 Smoke on the real backend

- `php siro extension:check` clean; QIT passes for the packaged plugin.
- Enable the plugin on a real backend, exercise its routes through the admin
  and storefront, then disable it: plugin routes 404, core flows stay green.
- Admin/storefront checks for touched surfaces: typecheck, unit tests, and
  build (`npx tsc --noEmit`, `npx vitest run`, `npm run build` in
  `apps/admin/`; the storefront equivalents from `AGENTS.md`).

### 5.4 Production version check — after deploy

Team 1 deploys production; merging does not. After Team 1 confirms a deploy,
verify against production and record it in the PR/issue: `/api/version`
reports the expected version, health endpoints are green, and the plugin is
present/enabled as intended. Until that check is recorded, the plugin is
**merged, not live** — reports must say so.

## 6. Evidence rules

- Every claim in an audit report cites evidence: the **log file** or command
  output, the **real test numbers** (count + failures), the **screenshot
  paths**, the audited **commit SHA**, and the date of the run.
- Nothing is fabricated: no invented test counts, coverage, timings, or
  screenshots. What was not run is written as `NOT_PROVEN`; what could not
  run is `BLOCKED` with the blocker named.
- **Fake/sandbox transport** is disclosed in the plugin README (§4.9) and in
  the audit report, in those words: not live-verified, and what is needed
  (real merchant credentials) to verify it.
- Evidence with private data (real customer records, secrets, tokens) is
  redacted or kept out of the repo; cite the path where the coordinator can
  inspect it instead of committing it.

## 7. Dogfood checklist

Copy into the audit report and tick with evidence links. Mark items that
genuinely do not apply `N/A` with a reason; never delete them silently.

```markdown
### Setup
- [ ] Real backend + admin + storefront running; plugin installed and enabled
      from the audited SHA (record SHA + enable screenshot)
- [ ] Plugin settings/config saved from the admin UI and take effect

### Merchant flow (admin)
- [ ] Primary task completed end to end in the UI
- [ ] Loading / empty / error / success states seen
- [ ] Wrong-role user cannot see or call the plugin's admin surface
- [ ] Disable → surface gone, core admin unaffected; re-enable → data intact

### Customer flow (storefront)
- [ ] Customer surface renders when enabled, absent when disabled
- [ ] Guest and signed-in paths both work
- [ ] Prices/totals shown match backend values

### Money / idempotency (if the plugin moves money, stock, or state)
- [ ] Double-submit / replayed webhook / re-run job → exactly one effect
- [ ] Refund/void/cancel path reconciles (ledger rows checked)
- [ ] Zero/negative/boundary amounts rejected or handled as documented

### i18n
- [ ] Main screens checked in en, vi, de, ja, zh — no raw keys, no hardcoded
      English, no layout breakage from long translations

### Responsive
- [ ] Desktop 1440px screenshots: <paths>
- [ ] Mobile 390px screenshots: <paths>
- [ ] No horizontal overflow, clipped actions, or overlapping elements at 390px
```

## 8. Audit report template

Paste into the PR. One report per audit round; keep earlier rounds visible so
the fix history is auditable.

```markdown
## Plugin QA audit — <plugin id> — round <n>
Auditor: <name> (independent of builder) · Audited SHA: <sha> · Date: <date>

| # | Criterion | Score /10 | Evidence / findings |
|---|---|---|---|
| 1 | Function / logic | | |
| 2 | Admin UI | | |
| 3 | Storefront UI | | |
| 4 | i18n (en/vi/de/ja/zh) | | |
| 5 | Security / authz | | |
| 6 | Money / idempotency / edge cases | | |
| 7 | MySQL migration (real) | | |
| 8 | Performance | | |
| 9 | README honest limits | | |
| 10 | Dogfood (merchant + customer) | | |
| | **Average** | **x.xx** | |

### Findings
| ID | Severity | Criterion | Finding | Status |
|---|---|---|---|---|
| F1 | P1 | | | open / fixed in <sha> |

### Ship-gate
| Check | Result | Evidence |
|---|---|---|
| Backend suite (`composer test`) | <n> tests, 0 failures | <log path> |
| PHPStan max (`composer analyse`) | | <log path> |
| MySQL migration gate | exit 0 | <log/evidence path> |
| Real-backend smoke (enable → use → disable) | | |
| Admin/storefront typecheck + tests + build | | |
| Dogfood screenshots 1440 / 390 | | <paths> |
| Transport: live / fake / sandbox | not live-verified if fake | README §<…> |
| Prod version check (after Team 1 deploy) | pending deploy / verified <version> | |

### Verdict
PASS (average > 9.0, no open P0/P1) / FAIL (reason) — next round after fixes.
```

## 9. Retrospective — faults become checks

After each audit round, builder and auditor list the faults the round caught
(or that escaped to production) and ask one question: **could code have
caught this?** If yes, it becomes an automated check — a test, a QIT rule, a
lint rule, or a gate script — added in the same PR when feasible, or tracked
as an issue with an owner when it is not. The MySQL migration gate (§4.7) is
the model: a production escape became `composer check:mysql-migrations`, so
that class of bug cannot ship twice.

If the fault was a process miss (skipped dogfood step, undisclosed fake
transport, builder self-scored), the fix is a line in this document or in the
§7 checklist — update it in the same PR so the next auditor inherits the
lesson.

## 10. Anti-patterns

- Builder scores their own plugin, or the auditor only re-reads the builder's
  report instead of running the plugin.
- Lowering the bar, rounding 8.96 up to "≈9", or re-weighting criteria after
  seeing the scores.
- Averaging away an open P0/P1, or downgrading a severity to make the
  verdict pass.
- Claiming migration safety from a SQLite run, or performance from no
  measurement.
- Calling a fake/sandbox transport "integrated" or "live" in the README, PR,
  or marketing copy.
- Screenshots of mocks, Storybook, or a different build than the audited SHA.
- Reporting "merged" as "live" before the §5.4 production check.
