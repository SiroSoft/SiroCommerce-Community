# Coverage Report — SiroCommerce `test/coverage-100`

- **Base:** `72babb1d` ("test(checkout): assert payment_method selects provider", 02:49 ICT 3 Dec 2026)
- **Branch:** `test/coverage-100`, **HEAD:** `b2dc477c` (263 commits above base, 5 lane branches merged, **0 merge conflicts**)
- **Diff vs base:** 304 files changed, +73,701 / −18 lines — **all test files** (`backend/app/` 0 files changed; production code untouched)
- **Measured:** baseline 3 Dec 2026, final re-measurement 4 Dec 2026 on the merged branch
- **Status: NOT 100%. Do not round up.** Backend 97.36%, storefront 90.73%, admin 99.81%, packages 100%.
- **Full suite on the merged branch is NOT 0 failures** — 2 deterministic failures/errors (both pre-existing production/test mismatches, see §5). The ship-gate (0 failures before merge) is therefore **not met**; PR decision needs the user's call on §5.

## 1. Baseline → final (line coverage)

| Area | Baseline (3 Dec, base `72babb1d`) | Final (4 Dec, merged `b2dc477c`) | Tests |
|---|---|---|---|
| Backend (`backend/app/`, PCOV) | **83.14%** (35,932/43,217 stmts) | **97.36%** (42,076/43,217 stmts) | 2,474 → **4,812** (+2,338) |
| — of which core (app/ except Extensions) | — (not split at baseline) | **96.71%** (26,643/27,550 stmts) | — |
| — of which Extensions | — (not split at baseline) | **98.51%** (15,433/15,667 stmts) | — |
| Storefront (Vitest v8) | **82.66%** (7,414/8,969) | **90.73%** (8,138/8,969) | 905 → **1,098** (+193) |
| Admin (Vitest v8) | **76.90%** (6,591/8,570) | **99.81%** (8,554/8,570) | 681 → **1,385** (+704) |
| Packages (Vitest, CLI-only) | NOT_PROVEN (no coverage config) | **100%** (all 4 coverable packages) | 24 → **74** (+50) |

Total tests added: **+3,285** (2,474 + 905 + 681 + 24 = 3,984 → 4,812 + 1,098 + 1,385 + 74 = 7,369).

**Baseline caveat (honest):** the baseline chunk lists missed 80 Feature files (the `feature-d` chunk), so the baseline backend 83.14% was understated — the true baseline was higher. The final measurement includes feature-d/e/f. Backend methods: 89.07% (4,212/4,729). Branches are NOT REPORTED (PCOV driver limitation, not 0%).

**Lane-measurement caveat:** lane A round 20 reported core 95.0% (26,179/27,550); that number does not reproduce from the surviving clover (it counted method-declaration lines as remaining). The stmt-only figures in the table above (fresh full regen + final merged measurement, internally consistent: 26,643 + 15,433 = 42,076; 27,550 + 15,667 = 43,217) are authoritative.

Storefront gate: thresholds (75/66/74/80) all met — **PASS** (lines 90.73%, stmts 84.00%, funcs 82.66%, branches 74.71%).
Admin gate: thresholds (75/66/68/80) all met — **PASS** (lines 99.81%, stmts 96.16%, funcs 97.55%, branches 82.47%).
Packages: api-client 50/50, auth 55/55, config 4/4, scope 12/12 — **100% lines**; `ui` has no `src/`, nothing to cover.

## 2. Full-suite result on the merged branch — NOT green

4,812 backend tests / 32,575 assertions run (4,731 tests in the merged clover). **2 deterministic failures/errors + flakiness:**

1. **`V2SideEffectIntegrationTest::testOutboxDispatcherDryRunReleasesRowBackToPending` — FAILS** (`Failed asserting that 10 is identical to 1`, line 246; integration chunk's only failure). **Also fails on base `72babb1d`** (verified by copying the lane-A test file into a temp base worktree — the test does not exist at base; `backend/app/` is byte-identical between base and HEAD). Root cause: pre-existing production bug — dry-run `dispatch(10, false)` re-claims the same row 10× (release puts it back to pending, the loop re-claims to the limit). Fix belongs in `OutboxDispatcher::dispatch` (skip released ids in dry-run). Lanes were tests-only, so no fix was made.
2. **`AdminFinancialReconciliationServiceTest::testBalancedAndOverCredited` — ERROR** (PDOException `NOT NULL constraint failed: credit_memos.evidence_json`; the test's `memo()` helper never passes `evidence_json`, core Blueprint defaults `text()` to NOT NULL). Fails identically against base production code. Test added by lane A; never passed against this production code as far as can be verified. (Same file also has a flaky `testPaginationAndScopeFiltering` — failed standalone 2/2, passed in the chunk run.)

Flaky / not reproduced: feature-d first run showed 17 errors + 17 failures ("Payment provider has no reconciliation capability" + 1 order-state mismatch); identical re-run passed 1,069/1,070, affected files pass in isolation (92/92). Recorded as flaky/environmental (first run overlapped concurrent phpunit processes from another session); cause not proven. One feature-d re-run failure was the measurer's own relative `TMPDIR` — the test passes with absolute `TMPDIR` (verified OK 1 test, 6 assertions).

**Baseline's 1 failure is fixed:** `PaymentProviderRegistryTest` (expected 9 providers, Team 1's StripeCheckout inserted a 10th) — **PASS** on the merged branch (19 tests, 41 assertions). Verified independently by the coordinator.

**Gift-cards verdict (user-asked):** `ExtensionGiftCardsCoverageTest` (37 tests) re-run fresh by the extensions lane: **37/37 pass, 0 fail** (274 assertions). The "37 tests / 4 failures" claim never reproduced in any run (also 139/139 across all gift-cards tests).

## 3. What remains uncovered

**Backend: 1,174 uncovered executable lines, 940 files.** Top 20:

| File | Uncovered lines | Covered/total stmts |
|---|---|---|
| `Controllers/MediaLibraryController.php` | 59 | 49/108 |
| `Extensions/Siro/LicensePortal/src/LicensePortalService.php` | 51 | 514/565 |
| `Modules/Catalog/Application/CatalogCompletenessService.php` | 38 | 86/123 |
| `Extensions/Siro/GiftCards/src/GiftCardsService.php` | 32 | 1015/1047 |
| `Support/ImageDerivativeService.php` | 17 | 108/125 |
| `Controllers/EcosystemCatalogController.php` | 15 | 85/100 |
| `Controllers/ExtensionAdminController.php` | 14 | 181/195 |
| `Console/Commands/ExtensionAutoUpdateCommand.php` | 12 | 77/89 |
| `Extensions/Siro/LoyaltyPoints/src/LoyaltyPointsService.php` | 12 | 461/472 |
| `Extensions/Siro/ProductLabels/src/ProductLabelsService.php` | 12 | 369/381 |
| `Modules/Vendor/Application/VendorPayoutService.php` | 12 | 234/245 |
| `Extensions/Siro/SocialShare/src/SocialShareService.php` | 10 | 154/164 |
| `Modules/Extension/Application/ProArtifactService.php` | 10 | 294/304 |
| `Controllers/SkeletonOrderController.php` | 9 | 48/56 |
| `Modules/Ai/Application/AssistantProductFacts.php` | 9 | 100/109 |
| `Modules/B2B/Application/B2BPurchaseOrderService.php` | 9 | 53/62 |
| `Modules/Smart/Application/SmartLexiconScorer.php` | 9 | 156/165 |
| `Console/Commands/CommerceSeedDemoCommand.php` | 8 | 0/7 (zero coverage) |
| `Contracts/BankTransferGateway.php` | 8 | 1/5 |
| `Controllers/AdminCatalogController.php` | 8 | 59/67 |

5 files with zero coverage: `CommerceSeedDemoCommand.php` (7 stmts), `BiExportController.php` (6), `SearchOperationsController.php` (4), `CommerceSeedB2cCommand.php` (3), `AdminFinancialController.php` (3).

**Storefront: 831 lines remain** (outside the lane's top-10 target files). 6 lines in target files claimed unreachable/dead/v8-artifact (usePurchaseFlow 232–233, 305, 459, 472; social-share:86) — to re-check at merge.
**Admin: 16 lines remain** in 7 files, all documented-unreachable (disabled-button guards, early returns, dead code) — record as exclusions.
**Packages: 2 branch alternatives remain** (auth `index.ts:69`, api-client `index.ts:129` — same defensive `.finally()` guard, unreachable in practice) — branch-only exclusions; lines are 100%.

## 4. Exclusions (explicit, with reasons — nothing silently dropped)

- **CLI-untestable upload paths:** `MediaLibraryController::store()` [54–123] (59 lines), `CatalogCompletenessService::addUploadedMedia` (37 lines), `ExtensionAdminController` package-upload success paths (14 lines) — all gated on `is_uploaded_file()` / `UploadedFile::isValid()`, always false in CLI. No CLI test can reach them; they need a browser/real-upload harness.
- **Dead / defensive code, verified line-by-line:** PDO `prepare()`-false guards (prepare on valid SQL never returns false); `stringValue` bool arms / `intValue` string arms PDO can never feed (proven empirically: INTEGER-affinity columns convert every numeric string to int on storage); generic `\Throwable` catches on `final` services that only throw IAE/RuntimeException (`EcosystemCatalogController` 11 lines); `NativeTaxProvider` [54] (empty country throws in `RegionalRules::address` first) and [125] (`bestRule()` only called with non-empty matches); `ExtensionLifecycleService` [401] (`manifest_json` is `TEXT NOT NULL`); `ExtensionLicenseIssueCommand` [159,162,180] (`report()` receives normalized non-empty arrays); `ConfigurationController` [188] (no registered field has type `color`); `StripeCheckoutController` [25] (IAE→422 catch — `validate()` rejects every input the service would reject).
- **Race-only arms (no deterministic trigger):** `AdminProductController` [134,153] (row must vanish between `findInScope` and service call); `InventoryRepository` [195–200] (concurrent duplicate between pre-check and catch lookup, no hook point); `ExtensionAdminController` [383] describe catch (needs mid-request table drop); `ExtensionAutoUpdateCommand` [124,125] (needs mid-request state change); `CustomerController` [170,171] cancelOrder race — **closed deterministically in round 20 via HookBus mid-transition delete** (exception to the race-only verdict).
- **Environment-gated:** `ImageDerivativeService` AVIF arms (no `imageavif` in this build), GD/hash failure arms unforceable; `ProArtifactService` tokenKey write/rename failure arms unforceable; `ExtensionAutoUpdateCommand` [54–60] config-file loading (CLI-only, no DB unconfigure seam).
- **Boundary verdict:** lane B's extension tests (704 tests, 4 batches, all exit=0) cover only **4 of 1,433** core remaining lines and **2 of 411** boundary lines (`ExtensionLicenseService` [289,292]); the 411-line boundary set (lifecycle/installer/commands/admin controllers) was closed by lane-A direct tests, not by lane-B tests. Saved in `coverage/boundary-final.json`.
- **Not excluded (still real gaps, no verdict claimed):** `LicensePortalService` 51, `GiftCardsService` 32, `LoyaltyPointsService` 12, `ProductLabelsService` 12, `SocialShareService` 10, `VendorPayoutService` 12, `SkeletonOrderController` 9, `AssistantProductFacts` 9, `B2BPurchaseOrderService` 9, `SmartLexiconScorer` 9, zero-coverage seed/demo commands and controllers, plus ~190 backend files with 1–9 lines each — mostly the same dead/defensive categories above, but not individually verified this round.

## 5. Production bugs found (tests-only scope — NOT fixed)

1. **`OutboxDispatcher::dispatch` dry-run re-claims released rows** (§2.1) — deterministic, pre-existing. Needs a production fix before the suite can go green.
2. **Storefront `Header.tsx:225`** — `config?.brand.name` throws when config lacks `brand`.
3. **Storefront `usePurchaseFlow.ts:590–591`** — stale module session token after 401 on account load.
4. **Admin gift-cards silent-failure UX bug** — issue/void failures swallowed (no user feedback).
5. **`AdminFinancialReconciliationServiceTest` `memo()` helper vs `credit_memos.evidence_json` NOT NULL** (§2.2) — test helper or schema default needs alignment.

## 6. Measurement notes (for reproducibility)

- PCOV 1.0.11, php8.3.6, sqlite, `REDIS_PORT=6399`, no live redis, no `backend/.env`, real (non-symlinked) vendor.
- `/tmp` is a 512 MB tmpfs: it hit 93% full during an early full run and silently broke test file writes (looked like test failures). All coverage runs must set `TMPDIR` to a disk-backed workspace dir (absolute path — a relative `TMPDIR` breaks path-asserting tests).
- VM restarts (~hourly) repeatedly wiped PHP mid-run; reinstalled from safeguarded debs in `~/workspace/siro-commerce/coverage-baseline/php-debs/`.
- Baseline chunk lists missed 80 Feature files; final measurement uses 13 chunks (security, concurrency, contract, workflow, api, unit, integration, feature-a/b/c/d/e/f). Resume-safe runner: `coverage/remeasure-run.sh` (merge path fixed during the run); per-chunk `.cov`/`.log` under `coverage/suites/`.
- `walk_remote_tree`-style staleness warning does not apply here; all numbers above were read from the merged clover on this branch, verified by the coordinator (`42,076/43,217 = 97.36%`).

## 7. Branch

- Branch: `test/coverage-100`, HEAD `b2dc477c` (merges: core `d56bb6f0`, ext `eaf3c048`, storefront `e0b5e85b`, admin `054a54da`, packages `b2dc477c`).
- Lane branches (all merged, kept for reference): `test/coverage-100-backend-core` @ `ca4f5e8a` (149 commits), `test/coverage-100-backend-ext` @ `f19a0071` (31 commits), `test/coverage-100-storefront` @ `35571c58`, `test/coverage-100-admin` @ `d4b54223`, `test/coverage-100-packages` @ `698d07f8`.
- **Do NOT push, PR, merge to main, or deploy without the user's go-ahead.** Per the user's order (3 Dec ~19:42 ICT), the parent opens the PR for this round as soon as this report is done — but §2/§5 mean the suite is not green, so the PR decision should weigh the ship-gate (0 failures) against shipping with 2 known failures.
