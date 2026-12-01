# Assembly report — beat-plus-h1-t2

**Branch:** `assembly/beat-plus-h1-t2`
**Base:** `e7e1ed4` (origin/main, PR #14 admin UI merged 1 Dec 2026 08:24 ICT; re-verified unchanged at assembly end)
**Head (code):** `40d48fc4` — all gates below were run on this head; the report commit on top is docs-only (branch head `bee483f0` at report time).
**Diff vs base (code head):** **125 files, +32,909 / −12,564**, 24 commits
**Status:** GREEN (modulo the 3 pre-existing base failures, identical at base). Polluter found and fixed; full backend suite run 4 and full storefront vitest both pass. Ready for push + PR per the user's 14:11 ICT decision ("Đợi fix xong rồi push").
**Nothing pushed, no PR opened.** The parent agent handles push/PR with the user.

## Lanes

| Lane | Branch | Head | Commits | Files | Report |
|---|---|---|---|---|---|
| 1 — Admin backend gaps ("beat Bagisto/Woo") | `fix/admin-beat-gaps` | `fc33cd23` | 13 | 108 files, +31,887 / −11,895 | `LANE-REPORT-lane1.md` |
| 2 — H1 Flat Rate into checkout quote | `fix/h1-flat-in-quote` | `ce82e54` | 2 | 7 files, +562 / −8 | `LANE-REPORT-lane2.md` |
| 3 — T2 webfonts via next/font | `fix/t2-webfonts` | `40c311b` | 1 | 7 files, +441 / −4 | `LANE-REPORT-lane3.md` |

## What each lane delivered

### Lane 1 — admin backend gaps (all of F12, C3, D2, B1, C1, F15b, P1, F1–F4)
- **F12** Tax for admin: one-word `'finance'` added to `CAPABILITIES['admin']` in `backend/app/Role.php` (+ parity test).
- **C3** bulk edit products: `POST /api/admin/products/bulk` + admin UI bulk edit dialog.
- **D2** pending-order edits: `PUT /api/admin/orders/{id}` + `ordersService.update` wired up from dead code + admin UI.
- **B1** period picker: today/week/month/year/7d/30d/90d/custom + previous-period/previous-year compare, over the existing Business Pulse ranges.
- **C1** per-list saved-filters API: `GET/POST/DELETE /api/v2/admin/saved-filters` (Quick Filters no longer reuses the Workbench saved-views endpoint).
- **Shared-layer one-liners** (family fix, one place each): F15b dead "Discard unsaved changes?" confirm trap (`confirm-dialog.tsx`), mobile checkbox pills (admin `globals.css` vs Radix Checkbox), SearchInput onChange ref footgun (`search-input.tsx`).
- **P1** channel-default: backend `is_default` flag on stores + channels.
- **F1** customers + groups, **F2** GDPR admin UI, **F3** staff impersonation (one-time 15-min SHA-256-hashed token), **F4** storefront self-service (cancel/reorder/print invoice).
- **G1** homepage builder and **G4** product compare verified already-closed, not rebuilt. **G2** one-page checkout NOT rebuilt (storefront redesign + conversion risk). **G3/G5** deferred as strategy decisions needing the user's call (see § Decisions).
- 13 new routes, 5 new migrations (`20261201000001`–`20261201000005`), OpenAPI regen (556 paths, 651 SDK ops, 3 spec copies byte-identical).
- Lane gates: backend targeted phpunit 43/43, admin vitest 98/98 (10 files), storefront purchase-api 37/37, plugin-registry+compare 20/20, tsc 0/0, PHPStan 0 new errors, `check:api-contract` PASS, admin build 48/48 pages, Playwright probe 32/32 (mocked backend).

### Lane 2 — H1 Flat Rate into checkout quote
- Corrected the brief: the live base quote priced shipping at **0** (via `DefaultRateProvider`), not DHL — proven by a stash-baseline run (new tests fail 5/7 on base).
- Fix on the shared path: new `ConfiguredRateProvider` (flat → registered `'flat'` extension provider with scope/currency passed through; anything else → `DefaultRateProvider`; flat configured but provider missing → throws, fail loudly); `CommerceServiceProvider` binds it; `CartService::quote` forwards full request scope via `shippingScope()`; `PlaceOrderService` needed no change (charges the snapshot). PR #11 PDP behavior intact (`estimated:true` + disclaimer).
- Gates: new `FlatRateQuoteIntegrationTest` 7/7, 3-file gate 26/26 (177 assertions), PHPStan level max full analyse exit 0, `generate-openapi.php` 7 errors identical at base.
- **Prod keeps `SHIPPING_PROVIDER=native` until this lands** — no prod change made.

### Lane 3 — T2 webfonts via next/font
- `next/font/google` loaders (Bodoni Moda, Source Sans 3, Nunito, Inter) + stack-rewrite mapping. Per-theme: fashion + atelier-noir display → Bodoni Moda; pharmacy + apothecary → Source Sans 3; fnb → Nunito; all bodies → Inter; latin + vietnamese subsets; no `theme.json`/backend change.
- Gates: tsc exit 0, theme/font vitest 31/31, full storefront vitest 868/868, lint exit 0, build exit 0 (23 woff2, 89 @font-face rules, zero Google Fonts references in `.next`). Live Chromium probe 10/10 (5 themes × 1440 + 390).

## Merges (in order lane1 → lane2 → lane3)

| Merge | Result |
|---|---|
| Lane 1 → `206fcdfa` | Clean, 108 files |
| Lane 2 → `4d0fd4ee` | One add/add conflict, only `LANE-REPORT.md` — resolved by keeping the three reports as `LANE-REPORT-lane1/2/3.md` (main already contained old audit-tickets `LANE-REPORT-lane1/2/3.md` files, superseded the same way) |
| Lane 3 → `a441b2d1` | Clean |
| Docs `a3d22787` | Rename lane-3 report to its own name |

## Assembly fixups (bugs the lanes left, found by assembly gates)

1. **`d5ac94a6` — `ProductTypeRuntimeTest` stubs.** Full backend suite run 1 exited 255 (fatal at 22%): lane 1 added 2 methods (`firstVariant`, `updateVariant`) to the `CatalogAdminPort` interface; 6 anonymous stub classes in `tests/Unit/ProductTypeRuntimeTest.php` missed them. Fixed at assembly: stubs added to all 6 classes; file test OK (10 tests, 18 assertions). Lane 1 never ran the full suite, so this was invisible in-lane.
2. **`98879c59` — `AuthPermissionsTest` finance expectation.** Full suite run 2 failure #3 (real lane-1 miss): the test expected the old admin capability list; lane 1 added `'finance'` (F12) without updating it. Fixed at assembly: `'finance'` added to the expected array (sorted, after `'exports'`); test OK (8 tests, 42 assertions).
3. **`0d6a4e4d` — QuickFilters fail-soft guard.** Full admin vitest run 1: 6 failed / 678, 2 files (`admin-qc.test.tsx` 3 tests, `catalog-merchandising.test.tsx` 3 tests), deterministic. Root cause: lane 1's `QuickFilters.load()` dropped the old `?? []` guard — `savedFiltersService.list()` resolving to a non-array (old test mocks return `{}`) crashed with `TypeError: views.map is not a function` at `quick-filters.tsx:97`, blanking the page. Fixed per the fail-soft contract in the component's own docblock: `.then((data) => setViews(Array.isArray(data) ? data : []))`. The 2 files then pass 34/34 with no mock changes. Full admin vitest re-run #2: **678/678 PASS, 105 files, exit 0**.

## Gates (on the merged tree)

Commands use `php8.3` explicitly (default `php` is 8.4.x); backend tests use sqlite, run without `backend/.env`, with `REDIS_PORT=6399` set. Vendor is a real copy in the assembly worktree (`composer.lock` md5 `f7bb608dcdb737ebdf9e0ecf022b58dc`, identical to the main clone; changed classes verified loading from the worktree path).

| Gate | Result |
|---|---|
| `extension:check` | OK, 30/30 |
| OpenAPI generator re-run | 556 paths / 651 SDK ops, **byte-identical** (0 git changes) |
| Targeted phpunit (lane 1's 9 files + lane 2's 3 files) | OK, **69 tests / 388 assertions** (43 + 26) |
| PHPStan level max, full analyse | **No errors, exit 0**. Scoped `scripts/generate-openapi.php`: exactly 7 errors, pre-existing and identical at base (assembly copy byte-identical to lane 1's, whose base-identity lane 1 verified via a temp base worktree) |
| MySQL migration gate | **PASS**: core 153/153, extensions 49 migrated / 0 skipped, 254 tables, longest index exactly 64 chars, MySQL 8.0.46 — re-run after VM restart #39 (see § Environment notes) with the identical result |
| Admin `tsc --noEmit` | exit 0 |
| Storefront `tsc --noEmit` | exit 0 |
| Storefront vitest, related files (theme/font + purchase + plugin-registry/compare, 7 files) | **88/88 passed** |
| Admin `npm run build` | exit 0, **48 static routes** (matches lane 1's 48/48) |
| Storefront `npm run build` | exit 0, **89 @font-face rules, 23 unique self-hosted woff2 URLs, 0 Google Fonts references in served output** (`.next/static` + `.next/server`; the 8 grep hits for `fonts.googleapis.com`/`gstatic` are only in `.next/cache/turbopack/*.sst` — build-time download records, not served output) |
| Full backend suite run 1 | exit 255, fatal at 22% — `ProductTypeRuntimeTest` stubs (fixed, `d5ac94a6`) |
| Full backend suite run 2 | exit 1, **29 failures / 2460 tests, 23,064 assertions** — triaged below |
| Full backend suite run 3 REDO (redis stopped, post-restart #39) | exit 1, **6 failures / 2460 tests, 23,246 assertions, 1 skipped** — triaged below. Log `~/workspace/siro-commerce/beat-assembly-full-phpunit3.log` |
| Full backend suite run 4 (with identity-map fix `40d48fc4`, redis stopped) | exit 1, **3 failures / 2460 tests, 23,267 assertions, 1 skipped** — exactly the 3 pre-existing base failures (xdebug, duplicate migration timestamp, lockForUpdate); **the 3 PreorderScheduledScan failures are GONE (0 mentions in the log)**. Log `~/workspace/siro-commerce/beat-assembly-full-phpunit4.log`. Backend suite is at parity with base (2418 tests / 3 failures); the 42 extra tests are the lanes' new tests, all passing |
| Full admin vitest run 1 | 6 failed / 678 (QuickFilters — fixed, `0d6a4e4d`) |
| Full admin vitest run 2 | **678/678 PASS, 105 files, exit 0** |
| Full storefront vitest at assembly | **870/870 PASS, 116 files, exit 0** (lane 3 had 868/868 on its branch; +2 are lane 1's F4 storefront tests). Log `~/workspace/siro-commerce/beat-assembly-full-storefront-vitest.log` |

### Full backend suite run 2 triage (29 failures, `/tmp/beat-assembly-full-phpunit2.log`)

- Failures #4–#22, #26: **429 "Rate limit exceeded"** — caused by a redis-server I started on 6399 during assembly (suites expect the port set but no server; the limiter then fails open in tests). #27 `RateLimitBoundaryTest` (expected 503, got 201) and #29 `SecurityResidualsTest` (throttle-not-fail-open) are the same redis artifact. #23–#25 `PreorderScheduledScan` (0 vs 1) likely throttle knock-on (setup requests 429'd). Redis was stopped (`redis-cli -p 6399 shutdown nosave`) before run 3.
- #3 `AuthPermissionsTest::testAdminGetsEveryAdminCapability`: **real lane-1 miss** — fixed at assembly (`98879c59`).
- #2 `ProductionProofStaticTest`: **PRE-EXISTING at base** — `check-production-proof.php` fails on duplicate migration timestamp `20261130000001`, present in 3 files all merged before `e7e1ed4` (FlatRateShipping ext migration from raise-8 `3b975bfa`; `add_scope_to_customers` from v0.3.10.7 `a9af6d90`; `allow_multiple_guest_order_access_tokens` from audit-tickets M1 `a9ec02fa`). Not lane-caused; renaming a deployed migration is out of scope — follow-up.
- #28 `RemainingOperationsTest::testLocalSafetyMarkersArePresent`: **PRE-EXISTING at base** — asserts `lockForUpdate` in `OrderRepository.php`; count is 0 at base AND assembly; lane 1 only ADDED methods (`updateOrderRow`, `updateLineQty`, `deleteLine`). Follow-up (the D2 edit path also does plain find+save without row locks).
- #1 `ExtensionLicenseIssuerTest`: `DateMalformedStringException::$xdebug_message` dynamic-property Error; xdebug is loaded; code untouched by lanes — almost certainly pre-existing/environmental (verify on base if the parent wants proof).

### Full backend suite run 3 REDO triage (6 failures, `~/workspace/siro-commerce/beat-assembly-full-phpunit3.log`)

Redis was confirmed down (6399 closed) before this run, so the 23 redis-artifact failures from run 2 are gone. The 6 remaining:

1. `ExtensionLicenseIssuerTest::testRejectsInvalidTimestampString` — same xdebug dynamic-property Error as run 2 #1. Almost certainly pre-existing/environmental.
2. `ProductionProofStaticTest::testProductionProofStaticGatePasses` — same duplicate migration timestamp `20261130000001` as run 2 #2. Pre-existing at base.
3.–5. `PreorderScheduledScanTest` — `testAllocationIsStrictFifoWholeLineOnly` (allocated 0 vs 1), `testHeadOfLineBlockingLogsSkipAndAllocatesNothing` (blocked 0 vs 1), `testDryRunCountsWithoutWriting` (allocated 0 vs 1). **Order-dependent, lane-introduced — POLLUTER FOUND AND FIXED (see § Polluter and fix).** The file passes **11/11 alone** on the assembly tree. Mechanism (proven by the parallel hunter, worktree `beat-bisect-hunt`, report `HUNT-REPORT.md`): `Model::find()` serves rows from a static in-process identity map (`vendor/sirosoft/core/Model.php:255`) without hitting the DB; `FlatRateQuoteIntegrationTest::enableFlatRate()` calls `ExtensionLifecycleService::discover()`, which inserts a `'discovered'` row for EVERY bundled extension — including `siro/preorder-sales` — and caches it in the map; nothing after the last discover clears the map, so the scan's `isScopeEnabled()` sees stale `'discovered'` ≠ `'enabled'` and `allocate()` skips every variant group (allocated 0 AND blocked 0, exactly the observed shape). Each test gets a fresh SQLite file, so the leak is purely the static map. **Why my pair runs missed it:** my `FlatRateQuoteIntegrationTest` + scan pair ran while `.phpunit.result.cache` listed the scan tests as defects — defects-first ordering (`executionOrder="depends,defects"` in `phpunit.xml`) ran the scan tests BEFORE the polluter file, so the pair passed (18/18 OK). The hunter's pair run (no cache) reproduced the exact 3 failures (18 tests, 3 failures), and the same pair went OK after the fix (18 tests, 118 assertions). **Decisive base check:** full suite on a clean base worktree (`beat-base-check`, `e7e1ed4`, same vendor/lock) finished **2418 tests, 3 failures** — exactly the xdebug, duplicate-timestamp, and lockForUpdate failures, **zero PreorderScheduledScan failures**. The polluter file does not exist at base.
6. `RemainingOperationsTest::testLocalSafetyMarkersArePresent` — same `lockForUpdate` count 0 as run 2 #28. Pre-existing at base.

## Polluter and fix (assembly fixup #4)

- **Polluter:** `backend/tests/Feature/FlatRateQuoteIntegrationTest.php` (lane 2's NEW H1 file). Its `enableFlatRate()` calls `ExtensionLifecycleService::discover()`, which inserts a `'discovered'` row for every bundled extension (including `siro/preorder-sales`) and caches it in the static `Model` identity map. Nothing cleared the map afterwards, so the scan's `isScopeEnabled()` saw the stale `'discovered'` row. Found by the parallel hunter (worktree `beat-bisect-hunt`, `HUNT-REPORT.md`); my bisection was stopped on the parent's order once the hunter proved it.
- **Fix (commit `40d48fc4`, `fix(tests): clear Model identity map between tests`):** 5 lines in `backend/tests/TestCase.php::setUp()` — `\Siro\Core\Model::clearIdentityMap();` next to the existing Gate/Mail/Mailer resets, with a comment. Shared-layer family fix (any test caching a Model can no longer shadow a fresh DB for later tests); no production code change (in production each request is its own process). The diff is byte-identical to the hunter's verified diff. Alternatives NOT taken (per the hunt report): per-test clear in `FlatRateQuoteIntegrationTest::tearDown()` (fixes one instance only); making `isScopeEnabled()` bypass the map (hardens one production caller against a test-only leak).
- **Verification:** hunter's pair repro red→green (before fix: 18 tests, 3 failures, exact full-suite shape; after fix: 18 tests, 118 assertions, OK). Full-suite confirmation on the assembly tree is run 4 below.

## Browser verification (real Chromium, merged tree, mocked/stub backend — SAY SO)

Rig: stub API on 3220 + storefront dev on 3103 + admin dev on 3105, all from the assembly worktree. **All browser results below are against a mocked/stub backend, never the real API — no real-backend proof is claimed.** Money totals in the mock render in major units (e.g. `$1,250,000.00` in the admin dashboard shot) — check amounts against the real API after merge.

- **Admin probe 32/32 PASS, 0 console/page errors.** Probe `~/workspace/siro-commerce/ui-audit-shots/beat-assembly/probe-admin.mjs`; report `ui-audit-shots/beat-assembly/probe-report.json`. Viewed with my own eyes: `f12-tax-desktop.png` (Tax rules page renders VAT-STD for admin, no capability block) and `b1-dashboard-desktop.png` (Business Pulse + period picker: Today / This week / This month / This year / 7d / 30d / 90d / Custom + "vs previous period" + From/To + Apply range). Minor observations: sidebar "Logout" half-clipped at the bottom edge in the fullPage shot; a "Compiling..." toast in the f12 shot (dev-only).
- **Font probe 10/10 PASS** (5 themes × 1440 + 390; display + body checks true; woff2=9; google=0; no overflow). Measurements: `ui-audit-shots/beat-assembly/font-measurements.json`. Viewed `after-theme-fashion-desktop.png`: H1 renders as a proper Didone (Bodoni Moda). Only failed request: pre-existing `apothecary-calm-2.jpg` 404 (audit H4). Privacy banner overlaps hero bottom (pre-existing, noted by lane 3). First probe run failed 10/10 through my own rig bug (wrong env var names — `configuredScope()` reads `NEXT_PUBLIC_STOREFRONT_STORE_ID` etc., see `.env.example`), not the code; re-run with correct vars passed 10/10.
- **F4 live check — partial.** Sign-in works live (`buyer@example.com` / `fixture-password` → "Nguyen Van A", 0 orders, 1 subscription). Guest order lookup works live: token `guest-order-token-fixture` → order SO-100001 renders (status placed, payment authorized · card, total $0.00) with a **REORDER button present**; Cancel and Print invoice are **correctly hidden for guest orders** — both are gated on `sessionToken` in `OrderDetailStep.tsx`, matching the backend (`cancelOrder` uses `accountCustomer()`, fixture `cancelOrder` calls `requireCustomer()`), so guest exclusion is by design, not a gap. **Signed-in Cancel/Print buttons: NOT_PROVEN** — the fixture's signed-in order history is empty and the fixture add-to-cart path needs the real backend (PDP add posts to the `/cart/add` route handler, which calls the real cart API; the stub 404s it, so the browser lands on `127.0.0.1:3220/cart?add=failed`). Adapter-level proof stands: storefront purchase-api tests 37/37. See also the observation in § Honest limits about the `?add=failed` navigation target.

## Decisions made under delegation

Lane 1 (16 decisions, full text in `LANE-REPORT-lane1.md` § Decisions): P1 backend `is_default` flag (not UI-picks-first); D2 pending-only edits, totals recomputed server-side, **tax NOT recomputed**, no Idempotency-Key; C3 first-variant pricing, per-item failures never abort the batch; B1 real ranges over Business Pulse; C1 personal presets, any reader role; F3 one-time 15-min token, UI-level password block (token-level JWT-claim guard is an open follow-up); G2 one-page checkout NOT rebuilt; G3/G5 deferred as strategy decisions needing the user's call; GDPR RV-06 stays PENDING (legal sign-off excluded).

Lane 2: **fail-loud 422** when `SHIPPING_PROVIDER=flat` but the extension is disabled (PDP falls back to native there; quote does not). Flag for the user if a soft fallback is preferred instead.

Lane 3: **Bodoni Moda** substitutes for Bodoni 72/Didot ("Bodoni 72"/Didot are NOT on Google Fonts — Bodoni Moda is the closest Google Didone).

Assembly fixups: `ProductTypeRuntimeTest` stubs (`d5ac94a6`); `AuthPermissionsTest` finance expectation (`98879c59`); QuickFilters `Array.isArray` guard (`0d6a4e4d`) — all three fixed at the shared/test layer the failure pointed at, no test weakened (the QuickFilters fix follows the component's own fail-soft docblock; no mock was changed).

## Honest limits / NOT_PROVEN / follow-ups

- **All gates done — see § Pending (none).** The assembly is green modulo the 3 pre-existing base failures listed below.
- **Pre-existing failures (not lane-caused):** duplicate migration timestamp `20261130000001` (#2 above); `lockForUpdate` marker count 0 (#28); `ExtensionLicenseIssuerTest` xdebug dynamic-property error (#1, likely environmental). All three need a base-worktree confirmation or a follow-up ticket; none blocks this merge on its own, but #2 will keep failing `ProductionProofStaticTest` until the duplicate timestamp is resolved.
- **F4 signed-in Cancel/Print buttons: NOT_PROVEN live** (see § Browser verification). Reorder proven live; Cancel/Print proven at adapter level only.
- **G4 product-compare live toggle: NOT_PROVEN** (lane 1, registry/component tests only).
- **D2 tax is not recomputed** on order edits (documented lane-1 limitation).
- **F3 token-level password guard: open follow-up** — UI-level block + audit only.
- **ja/de/zh locale strings** for the 10 new F4 keys are lane 1's own translations, not reviewed by a native speaker.
- **Observation (pre-existing, out of scope):** on add-to-cart failure the storefront navigates the shopper's browser to `<api-base>/cart?add=failed` — in this rig that was the stub host; in production it would be the API host, showing a JSON error page instead of the storefront cart. The 303 design is documented in `src/plugins/wishlist-sharing/api.ts` (29 Nov 2026). Worth a follow-up to make the failure redirect relative to the storefront origin; not changed here.
- **Mocked-backend caveat:** every browser result above is mock/stub data. Money amounts must be checked against the real API after merge (mock renders major units, e.g. `$1,250,000.00`).
- **No real staging exists** — same caveat as all previous rounds.
- **Cleanup done:** dev servers (3103, 3105) + stub (3220) stopped; 19 theme-audit scratch asset files deleted from `apps/storefront/public/media/theme-audit/`; `next-env.d.ts` build noise reverted; `git status` clean except the intended changes.

## Environment notes (VM restart #39, 1 Dec 2026 ~05:17 UTC / 12:17 ICT)

- The restart wiped PHP/MySQL entirely and cleared /tmp (run-3 log lost). The workspace survived intact (all worktrees, reports, vendor copy, node_modules).
- The boot-time os-intent replay hung for 7+ minutes on `apt-get update`: `/etc/apt/sources.list.d/ubuntu.sources` still listed the dead `mirror.cogentco.com` URI (known dead since 23 Nov). No package lists were fetched in that time. Fix applied: removed the cogentco URI (azure.archive.ubuntu.com only) and killed the hung replay + update — the replay would otherwise have failed every install for want of an index. `apt-get update` then completed in 8s. (If the replay re-adds the dead mirror on a later boot, this will recur — the sources file is rewritten by `ensure-rootfs.sh` per the replay script's own comment.)
- Recovered from the apt cache (140 debs survived): php8.3 8.3.6 + cli/common/curl/mbstring/xml/zip/sqlite3/mysql/redis/gd/intl/bcmath/xdebug/opcache; mysql-server-8.0.46 + client. `php` now resolves to 8.3.6 (previously the default `php` was 8.4.x — gates use `php8.3` explicitly, so this changes nothing for them). MySQL datadir was postinst-initialized; server daemonized (`mysqld --user=mysql --daemonize`); `SELECT VERSION()` = 8.0.46; root via socket, empty password. No `backend/.env.testing` exists in any worktree — the migration gate uses root/socket defaults and does not need the `siro` user.
- MySQL migration gate re-run on the recovered server: **PASS, identical numbers** (core 153/153, 49/0, 254 tables, longest index 64).

### VM restart #40, 1 Dec 2026 ~07:19 UTC / 14:19 ICT

- Second restart during this assembly; killed the unit+scan bisection run mid-flight. Workspace survived again.
- Same dead-mirror hang: fresh rootfs reset `ubuntu.sources` to include `mirror.cogentco.com` again; replay's `apt-get update` hung. Fix re-applied (removed cogentco, killed the hung replay+update; `apt-get update` then 12s). **Note: a sibling recovery process was concurrently installing php8.4.28 sury debs with `dpkg -i` (`~/workspace/recover40-debs/`) — I did not touch it, waited for the dpkg lock to free, then installed php8.3 set + mysql from the cache.**
- Recovered: php8.3 8.3.6 + extensions + xdebug; php8.4.28 (sibling); MySQL 8.0.46 — a server was already running when I tried to daemonize (port taken; sibling or postinst started it); migration gate re-run **PASS, identical numbers** (254 tables, 49/0).

### VM restart #41, 1 Dec 2026 ~09:19 UTC / 16:19 ICT

- Third restart during this assembly; killed the first full-storefront-vitest attempt 14s in (it had failed instantly beforehand on my own wrong invocation — `npx vitest run --workspace` is not a vitest flag; the correct invocation is `npx vitest run` from `apps/storefront/`). Workspace survived again; the run-4 backend log and the fix commit `40d48fc4` are intact.
- The storefront vitest does not need PHP/MySQL, so it was re-started immediately after the restart without waiting for PHP recovery; PHP/MySQL recovery (same procedure) follows after the vitest if still needed.

## Pending

- None. All gates done:
  - Full backend suite run 4: 3 failures / 2460 tests — exactly the 3 pre-existing base failures; PreorderScheduledScan failures gone.
  - Full storefront vitest: 870/870 PASS, 116 files.
  - Full admin vitest: 678/678 PASS, 105 files.
- Pre-existing follow-ups (not blocking, recorded in § Honest limits): duplicate migration timestamp `20261130000001` (ProductionProofStaticTest), `lockForUpdate` marker count 0 (RemainingOperationsTest), ExtensionLicenseIssuerTest xdebug dynamic-property error.
- Environment note: VM restart #41 wiped PHP/MySQL again AFTER the last backend gate ran; PHP/MySQL recovery was NOT repeated (no further backend gate needs it — the storefront vitest needs only Node). If the next round needs PHP, recover via the documented procedure in § Environment notes (remove the dead cogentco mirror first — it returns on every fresh rootfs).
