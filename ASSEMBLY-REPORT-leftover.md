# Assembly Report — SiroCommerce leftover-issues round (A1–A3 + B1–B4)

- **Branch:** `assembly/leftover-fixes`
- **Base:** origin/main `efb31bf8` ("chore(release): v0.3.10.11 theme audit mediums" — PR #17 merged, release commit on top of `fc1f788e`)
- **Head:** `ceab1797` (merge laneB) — rebased onto `efb31bf8` (v0.3.10.11 release commit) by reset + re-merge (`ed5cc903` lane A, `ceab1797` lane B), both clean, ZERO conflicts. Earlier heads: `af35a784` (base `2e64c469`), `28cf5a00` (base `fc1f788e`) — superseded by the two main moves (PR #17, then the v0.3.10.11 release commit). The `efb31bf8` diff is version-only (8 files: CHANGELOGs, CommerceVersion, openapi version strings, ApiSurfaceTest version assertion, compatibility.json) with ZERO overlap with the assembly's 27 files.
- **Date:** 2 Dec 2026
- **Status:** GREEN — full gate set re-run and green on the final head `ceab1797` (see Gates). Full backend suite green via testsuite chunks after 4 whole-run attempts were killed by VM restarts #42/#43/#45.
- **No pushes, no PR** (parent handles push/PR with the user)
- **Naming note:** this file is `ASSEMBLY-REPORT-leftover.md`, not `ASSEMBLY-REPORT.md`, because the repo root already tracks the beat round's `ASSEMBLY-REPORT.md` (committed to main via PR #15) — overwriting it would destroy the beat-round record.

## Lanes

- **Lane A** — `fix/leftover-base-failures` @ `5eb115b9` (4 commits incl. docs), worktree `~/workspace/siro-commerce/worktrees/leftover-laneA-basefail`, report `LANE-REPORT-laneA.md`
- **Lane B** — `fix/leftover-order-cart` @ `243d0bb1` (1 commit incl. lane report), worktree `~/workspace/siro-commerce/worktrees/leftover-laneB-order-cart`, report `LANE-REPORT-laneB.md`
- Lane B's changes were committed by the coordinator during assembly (the lane left them uncommitted); the committed content is exactly the lane's verified diff (18 files +504/−33 plus the lane report).

## What was fixed

### A1 — `ExtensionLicenseIssuerTest::testRejectsInvalidTimestampString` (code bug)
`ExtensionLicenseIssuer::timestamp()` parsed untrusted strings with `new DateTimeImmutable()` in try/catch; under xdebug `develop` mode the thrown `DateMalformedStringException` fatals when xdebug attaches `$xdebug_message` (no catch can recover). Fix: `strtotime()` (same timelib parser, returns `false` instead of throwing). Family fix applied to the identical latent pattern in `ExtensionLicenseService::timestamp()` and `LicensePortalService::timestamp()`. New regression test `testInvalidTimestampStringIsRejectedWithoutFatal` (proven to ERROR on old code, pass on new).

### A2 — `ProductionProofStaticTest::testProductionProofStaticGatePasses` (duplicate migration timestamp `20261130000001`)
Both files found: `..._add_scope_to_customers.php` is **in prod v0.3.10.9** and must never be renamed (prod migrator records full filenames; a rename would re-run its non-idempotent `up()` on prod). `..._allow_multiple_guest_order_access_tokens.php` is **not in prod**, so it was renamed via `git mv` to `20261201000006_...` (next free timestamp) with a header comment recording the rename + remedy for non-prod DBs that recorded the old filename. No gate weakening, no deployed migration touched. Residual risk: a non-prod DB that ran main between 1 Dec and this fix under the old filename would attempt a duplicate run (documented in the migration header).

### A3 — `RemainingOperationsTest::testLocalSafetyMarkersArePresent` (`lockForUpdate` count 0)
The M1 append rework removed the file's only lock. Fix: `recoverGuestAccess()` now locks the order row on its read inside the existing transaction (`$query->lockForUpdate()->first()`). No-op on SQLite, `FOR UPDATE` on MySQL. New method-scoped regression test pins the lock inside `recoverGuestAccess()`. Honest limit: with append semantics there is no live lost-update bug — belt-and-braces serialization + restoring the required safety marker; MySQL effect by construction, not live-reproduced.

### B1 — D2 tax recompute on `PUT /api/admin/orders/{id}`
`OrderAdminService` now recomputes tax via the bound `TaxProvider` (same call shape as `PricingEngine::quote`), from destination + per-line tax classes recovered from stored `tax_evidence_json`, with `PlaceOrderService`'s tax-inclusive handling (no double-count). No-evidence orders keep stored `tax_minor` (documented fallback). Proof: `OrderEditApiTest` 8 tests / 30 assertions — exclusive edit → subtotal 30000 / tax 3000 / grand 33500; inclusive edit → tax 2727 / grand 30500.

### B2 — F3 token-level password guard
`impersonated: true` JWT claim on access + refresh tokens, propagated through `refresh()`; both auth middlewares surface it; `ProfileController::password` returns 403 + audit log. Proof: `ImpersonationApiTest` 5/5 — impersonated token → 403 (old password still works), refreshed impersonated token → still 403, normal session → 200.

### B3 — Failed add-to-cart navigation
Root cause: `cart/add/route.ts` built redirects from `publicOrigin()` → API base on localhost. Fix (non-theme files only): redirects from `request.url` origin; failures return to the same-origin Referer with `?add=failed`, else `/cart?add=failed`; loopback-equivalence (`localhost`/`127.0.0.1`/`[::1]`, same scheme+port). New `AddFailedNotice` ("Unable to add this item." + Dismiss) in `ProductDecisionPanel`. Proof on lane branch: storefront vitest 51/51 (3 files); real Chromium 1440 + 390 — BEFORE blank `chrome-error://` page with 303 to `127.0.0.1:9999/cart?add=failed`; AFTER stays on `…/product/linen-camp-shirt?add=failed` with the red inline alert. Re-verified on the merged tree — see Browser re-verification below.

### B4 — Admin totals major-vs-minor
Real backend is mixed: `/api/orders` returns MAJOR (admin correct there); the bug was the dashboard — `total_revenue`/`monthly_revenue` are MINOR, rendered with `formatCurrency` (100× too big). Fix: `formatMinor(..., scope.currency)` on the stat card + `fromMinor` on chart data. Proof on lane branch: backend proof test (local sqlite, seeded 1250000 minor) 11 tests / 60 assertions; admin vitest 4/4 (`$12,500.00` shown, `$1,250,000.00` absent); real Chromium 1440 + 390 against a stub serving the verified payload shape — BEFORE `$1,250,000.00` present; AFTER Total Revenue `$12,500.00`, absent otherwise. Re-verified on the merged tree — see Browser re-verification below.

## Gates on the merged tree (final head `ceab1797`, base `efb31bf8`)

- **extension:check:** 30/30 OK (`php8.3 siro extension:check`)
- **PHPStan level max** on the 10 changed app PHP files: **0 errors**. `scripts/generate-openapi.php`: 7 pre-existing errors, file untouched (identical at base by construction — not in the diff).
- **Targeted phpunit** (php8.3, sqlite, REDIS_PORT=6399, no backend/.env): OrderEdit + Impersonation + AdminDashboardUsers + ExtensionLicenseService + RemainingOperations + ExtensionLicenseIssuer + ProductionProofStatic → **OK (62 tests, 425 assertions)**.
- **Full backend suite:** **GREEN — 2,470 tests / 23,559 assertions / 0 failures / 1 skipped** (pre-existing skip), executed as 8 disjoint testsuite chunks — see breakdown below.
- **Admin tsc:** exit 0. **Storefront tsc:** exit 0.
- **Admin vitest (full):** **105 files / 678 tests ALL PASS** (clean re-run on the final head, 235s). The earlier contended run's 14 failures were proven to be CPU-starvation timeouts (see note below).
- **Storefront vitest (related files):** app-pages-route + product-decision + wishlist-sharing → **52/52**.
- **Admin `npm run build`:** exit 0. **Storefront `npm run build`:** exit 0.
- **OpenAPI generator re-run:** 556 paths, **byte-identical** (no diff in any of the 3 spec copies or the SDK).
- **MySQL migration gate:** **PASS** (core 153/153 OK, extensions 49 migrated / 0 skipped, 254 tables, longest index 64 chars, MySQL 8.0.46).

### Full backend suite — **GREEN via testsuite chunks (restart-resilient)**
Whole-suite runs kept getting killed by VM restarts (#42 at 93%, #43 at 49%, #44 during recovery wait, #45 at 79% — run 4). The suite was therefore executed as its 8 disjoint `phpunit.xml` testsuites, one at a time (each chunk short enough to survive a restart; a kill would only lose the current chunk). It was run this way TWICE: round 1 on head `28cf5a00` (logs `chunk-{unit,api,feature,integration,workflow,contract,security,concurrency}.log`) and round 2 on the final head `ceab1797` (logs `chunk-*-r2.log`) — both rounds produced IDENTICAL totals. Round-2 numbers (final head):

| Suite | Tests | Assertions | Time |
|---|---|---|---|
| unit | 750 | 3,374 | 2:34 |
| api | 194 | 1,286 | 2:05 |
| feature | 882 | 8,904 | 34:11 |
| integration | 358 | 2,478 | 3:11 |
| workflow | 126 | 1,287 | 1:05 |
| contract | 126 | 6,130 | 1:07 |
| security | 9 | 43 | 0:50 |
| concurrency | 25 (1 skipped) | 57 | 0:51 |
| **Total** | **2,470** | **23,559** | **~45 min** |

**Reconciliation:** the chunk sum (2,470 tests) equals the whole-run total reported by the killed runs exactly, and the unit suite explicitly excludes the 3 files owned by the concurrency/security suites (per `phpunit.xml` comment), so the partition is disjoint and complete — no test run twice, none missed. The 1 skip is pre-existing by design (`MySqlConcurrencyProofTest` — requires `TEST_DB_DRIVER=mysql`). For reference, the completed whole run on the old base (run 2) was 2,467 tests / 23,469 assertions / 0 failures / 1 skipped, exit 0; the rebased tree adds the 3 mediums preset tests (+3 tests, +90 assertions). Earlier whole-run attempts: run 1 killed at 2318/2467 (93%), 0 failures (restart #42); run 3 killed at 1220/2470 (49%), 0 failures (restart #43); run 4 killed at 1952/2470 (79%), 0 failures (restart #45). Partial logs `leftover-assembly-full-phpunit{,2,3,4}.log` (untracked).

### Admin vitest starvation note (proven, not assumed)
The first full admin run (664/678) ran while the full backend suite + tsc + `npm ci` hammered the 1.5-CPU cell; all 14 failures were 5000ms timeouts or `aria-busy=true` still-loading DOM (vendors, storefront-theme-builder, dashboard-b2b-tabs ×3, dashboard-flash-sales ×2, dashboard-fulfillment, dashboard-orders-detail, extensions-catalog-ux, write-safety-flows, dashboard-settings-profile, modules-price-rules-panel, catalog-merchandising). Re-running exactly those 11 files alone: **92/92 PASS in 65s** (vs 1210s for the contended full run). No code was changed between the two runs. The clean full re-run on the final head then passed **105 files / 678 tests, exit 0, in 235s** — confirming the starvation diagnosis.

## Browser re-verification on the merged tree
**DONE — B3 PASS, B4 PASS, three times** (verification agents, read-only; Playwright chromium-1243). Evidence: `~/workspace/siro-commerce/ui-audit-shots/leftover-assembly/` (round-1 files `assembly-b3/b4-*`, round-2 files `r2-*`, round-3 files `r3-*`).
- Round 1 (head `af35a784`, base `2e64c469`; ports 3016/3017/8090): B3 at 1440 and 390 — after clicking Add to cart the URL stays `http://127.0.0.1:3016/product/linen-camp-shirt?add=failed` with the red inline alert "Unable to add this item. ×" above QUANTITY. No blank `chrome-error://`, no redirect to the dead API base. B4 at 1440 and 390 — Total Revenue card = **$12,500.00**, `$1,250,000.00` absent; range cards Revenue/Net/AOV $12,500.00, Refunds $0.00, no overflow. Screenshots byte-size-identical to Lane B's after-shots — no behavioural deviation.
- Round 2 (head `28cf5a00`, base `fc1f788e`; ports 3026/3027/8091): B3 + B4 **PASS again, no behavioural deviation** — 3 of 4 B3 shots md5-identical to round 1 (the 390 full-page shot differs in bytes only because the sticky mobile bar is captured in the scroll — capture artifact); B4 viewport shots md5-identical, full-page shots differ ~60 bytes (timestamp text). Monthly Revenue chart also correct (Oct ~$4,000 / Nov ~$12,500).
- Round 3 (head `ceab1797`, base `efb31bf8`; ports 3036/3037/8092, dead API base 9998): B3 + B4 **PASS again, no deviation** — all four B3 after-add screenshots md5-identical to rounds 1–2; B4 values identical (viewport shots differ only by time-of-day greeting "Good evening, Admin"). Agent confirmed the `28cf5a00..ceab1797` diff is exactly the version-bump release commit (no UI code changed) and left the tree clean (reverted a `next-env.d.ts` rewrite from `next dev`).
- Not re-probed (same standing limits as Lane B): B3 success path (`?added=1`) in a browser; B4 against prod; B4 monthly-chart tooltip formatter in a browser. "Business pulse unavailable" in screenshots is the expected stub behaviour (stub BI 404s), unrelated to B4.

## Files changed vs base `efb31bf8` (assembly diff: 27 files, +997/−47)
- Lane A (8 files): license timestamp parsing ×3, `OrderRepository.php` lock, migration rename, 2 regression tests, lane report.
- Lane B (19 files incl. report): `OrderAdminService.php` (tax recompute), auth claim + middlewares + `ProfileController.php` (impersonation guard), `cart/add/route.ts` + `ProductDecisionPanel.tsx` + wishlist-sharing api doc (B3), admin dashboard page/service + order-edit-dialog copy (B4), 3 backend test files + 3 frontend test files.
- Assembly: 2 merge commits + this report. No theme-owned files touched; no overlap with the theme-fix (`b7a09e3b`), theme-mediums (`d35dd424`), or the v0.3.10.11 release commit changes.

## Honest limits / NOT_PROVEN (carried from the lanes)
- B4 vs prod: NOT_PROVEN — prod never consulted; proven on local sqlite backend + stub-shaped browser render only.
- B3 success path in a browser: NOT_PROVEN — unit tests only (rig's API base was dead by design).
- B1 no-evidence orders keep stored tax (fallback, not a recompute). B2 proven at API level only.
- A2 residual: non-prod DBs that recorded the old guest-token migration filename (see A2 above).
- A3 lock's MySQL serialization effect is by construction, not live-reproduced.
- B4 chart tooltip formatter not exercised in the browser (stub BI 404s → "Business pulse unavailable" in screenshots, expected stub behaviour).

## Environment notes
- VM restarts wiped PHP/MySQL repeatedly during the round; php8.3 (8.3.6, xdebug `develop`) + MySQL 8.0.46 were present for assembly gates. Vendor is a REAL copy (`cp -r --no-preserve=ownership`, lock md5 `f7bb608dcdb737ebdf9e0ecf022b58dc` matches main clone). The main clone's `node_modules` was stale (no `xlsx`), so assembly ran a real `npm ci` at its root — do not re-symlink it. A second phpunit process (another agent's suite) ran concurrently with the assembly suite at times, slowing it. `REDIS_PORT=6399` set with NO redis server running (a live redis fails the limiter closed).
- **Restarts during this assembly:** #42 killed whole-suite run 1 at 93% (0 failures); the boot replay restored PHP/MySQL, mysqld started daemonized, run 2 completed whole (2467/23469/0/1, exit 0) on the old base. #43 killed rebased run 3 at 49% (0 failures); replay restored the environment. #44 hit during the recovery wait (SIGTERM after ~2h) — the replay did NOT restore PHP/MySQL that time, so the coordinator recovered manually: removed the dead `mirror.cogentco.com` URI from `ubuntu.sources` (azure only), `apt-get update` OK, installed php8.3 + extensions (incl. redis, xdebug, pdo_sqlite, gd, zip, intl, bcmath) + mysql-server-8.0, `mysqld --initialize-insecure` datadir (postinst), mysqld daemonized, `SELECT VERSION()` = 8.0.46. #45 killed whole-suite run 4 at 79% (0 failures); the replay restored PHP/MySQL again. The chunked suite approach (8 short runs) was adopted because whole runs kept dying to restarts.
- **Prod at assembly time: 0.3.10.10 / core 1.3.0** (verified via `/api/version` 1 Dec ~15:53 ICT — Team 1 released v0.3.10.10, which includes PR #14 + #15 + #16; the leftover fixes in this branch are NOT live). Origin/main at final rebase `efb31bf8` (v0.3.10.11 release commit on top of PR #17). Re-check main before pushing — if Team 1 releases again, the branch needs one more version-only rebase.

## Post-PR verification (2 Dec 2026, after PR #18 opened)

- **Push verified live:** `git ls-remote` remote head = local head `3a6e92bb359c2943e6bc05a993101cd3f1f689b2`; 5/5 blob SHAs match via GitHub API (OrderAdminService, ProfileController, cart/add route, guest-token migration, dashboard.service).
- **PR:** https://github.com/SiroSoft/SiroCommerce/pull/18 — OPEN, MERGEABLE, CLEAN, +1093/−47.
- **B3 success path — code + unit verified, browser still owed.** Re-read `cart/add/route.ts` on the final head: the success redirect is built from the same `request.url` origin as the fixed failure path (`destination` = `/cart` or `/checkout` for buyNow, `added=1` set, 303) — same-origin by construction, it cannot go to the API base. Unit test "adds a valid variant and redirects with the added flag" passes inside the re-run 52/52 below. **Real Chromium success-path check: still NOT_PROVEN** — needs a browser agent (generic subagent cannot drive a browser).
- **Storefront vitest re-run on the final head (3 related files): 52/52 PASS** (`app-pages-route` + `product-decision` + `wishlist-sharing`). Note: the first parallel run showed 1 failure in `app-pages-route` ("renders the empty bag and passes no flash flag", ~3.9s) that passed on immediate re-run — a CPU-starvation flake under parallel load on the 1.5-CPU cell, same pattern as the admin vitest starvation note above. Not a code failure.
- **B2 API re-confirmed on the final head:** `ImpersonationApiTest` OK, **5 tests / 31 assertions** (php8.3, sqlite, `REDIS_PORT=6399`, no `backend/.env` in the worktree). **Browser-level check (impersonated admin session clicking change-password → 403): still NOT_PROVEN** — needs a browser agent.
- **B4 vs prod: still NOT_PROVEN** — check after deploy; prod does not have this code yet.
