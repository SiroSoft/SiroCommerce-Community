# Lane A — Leftover base failures (LANE-REPORT-laneA.md)

Branch: `fix/leftover-base-failures`, worktree
`~/workspace/siro-commerce/worktrees/leftover-laneA-basefail`
Base: origin/main `12886242` (PR #15 merged 1 Dec ~19:36 ICT) — verified
`git rev-parse origin/main` = `1288624287e543931448008fd3d1a078cefe6392` before
creating the worktree. No pushes, no PR (coordinator handles assembly).

Head: `f5cf3498` for the code (3 commits below); the report itself is a
4th docs commit on top. Working tree clean.

Environment: php8.3 (8.3.6), xdebug loaded in `develop` mode, sqlite backend
tests, `REDIS_PORT=6399`, no `backend/.env` in the worktree, no redis on 6399.
Vendor is a real copy (`cp -r --no-preserve=ownership` from the main clone);
`composer.lock` md5 matches the main clone (`f7bb608dcdb737ebdf9e0ecf022b58dc`).
All 3 failures reproduced on clean base before any edit (3 tests, 3 failures).

## A1 — ExtensionLicenseIssuerTest::testRejectsInvalidTimestampString

**Root cause (code bug, not test bug).** `ExtensionLicenseIssuer::timestamp()`
parsed untrusted strings with `new \DateTimeImmutable($value)` inside
`try/catch (\Exception)`. Under xdebug `develop` mode, the thrown
`DateMalformedStringException` — an internal class that cannot take dynamic
properties — fatals when xdebug attaches `$xdebug_message` to it, and no
catch can recover because the `Error` is raised at throw time. Reproduced
standalone:

```
php8.3 /tmp/a1repro2.php  →  Fatal: Cannot create dynamic property
DateMalformedStringException::$xdebug_message
```

**Fix (right layer: never let a date parser throw on untrusted input).**
Replaced the try/catch parse with `strtotime()`, which uses the same timelib
parser but returns `false` instead of throwing. Verified `strtotime()` agrees
with `DateTimeImmutable` on valid inputs (ISO8601, rollover `2026-02-30`,
relative strings) and returns `false` on garbage.

**Family fix (same latent fatal, same one-line change):**
- `app/Modules/Extension/Application/ExtensionLicenseService.php::timestamp()`
  — a tampered license with an invalid timestamp string fataled `load()`
  instead of reporting `malformed_license`. Proven: the new regression test
  below ERRORED on old code (`DateMalformedStringException` at
  `ExtensionLicenseService.php:295`) and passes on new code.
- `app/Extensions/Siro/LicensePortal/src/LicensePortalService.php::timestamp()`
  — identical pattern (DB-driven values, same latent fatal).
- Checked and deliberately left: `DashboardBiRepository` uses
  `new \DateTimeImmutable(substr($from, 0, 10))` on validated date-range
  params, not untrusted free text — different shape, out of scope.

**Regression tests:**
- Existing `testRejectsInvalidTimestampString` (was failing, now green).
- NEW `ExtensionLicenseServiceTest::testInvalidTimestampStringIsRejectedWithoutFatal`
  — signed payload with `not_before => 'not-a-timestamp'` → `ok=false`,
  `reason='malformed_license'`.

**Proof:** targeted run of the 5 license/gate tests: `OK (5 tests, 19 assertions)`;
affected files full run: `OK (54 tests, 462 assertions)` (Issuer + Service +
ProductionProofStatic + Workflow/Integration RemainingOperations + LicensePortal
feature tests). PHPStan level max on all 4 changed source files: no errors.

## A2 — ProductionProofStaticTest::testProductionProofStaticGatePasses

**The two files sharing timestamp `20261130000001`:**
1. `backend/database/migrations/20261130000001_add_scope_to_customers.php`
   (commit `a9af6d90`, 30 Nov 14:49 +07) — **SHIPPED in prod v0.3.10.9**
   (verified: ancestor of tag `v0.3.10.9`).
2. `backend/database/migrations/20261130000001_allow_multiple_guest_order_access_tokens.php`
   (commit `a9ec02fa`, 30 Nov 09:48 UTC) — merged to main 1 Dec (PR #14
   track), **NOT in prod v0.3.10.9** (verified: not an ancestor of the tag).
   Prod is still 0.3.10.9; no release since.
   (A third file carries the same timestamp string,
   `app/Extensions/Siro/FlatRateShipping/migrations/20261130000001_create_ext_flat_rate_settings.php`,
   but it is an extension migration outside `database/migrations/` — the gate
   only scans the core directory, so it does not collide there. Left alone.)

**Why renaming is safe for exactly one of them.** The prod migrator is
`php siro migrate` (Siro core `MigrateCommand`): it records the FULL FILENAME
in the `migrations` table (`migration VARCHAR(255) UNIQUE`) and skips by
filename — never by timestamp. So both files run fine in prod today; the
duplicate is a gate/uniqueness violation, not a skipped migration. But
renaming the DEPLOYED scope migration would make prod re-run its
non-idempotent `up()` (adds existing columns) on the next deploy → hard fail
in `release.sh` + rollback. Renaming the NOT-YET-DEPLOYED guest-token
migration is the standard, safe fix.

**Fix:** `git mv` → `backend/database/migrations/20261201000006_allow_multiple_guest_order_access_tokens.php`
(next free timestamp after `20261201000005`), plus a header comment in the
file recording the rename, why the scope migration must never be renamed, and
the remedy for any non-prod DB that already recorded the old filename
(delete that `migrations` row or `migrate:fresh`). No code inside `up()`/`down()`
changed; no reference to the old filename exists anywhere in code/docs
(grep-verified; only the beat-round assembly report mentions it).

**Residual risk (NOT_PROVEN for non-prod DBs):** any dev/demo database that
ran `php siro migrate` against main between 1 Dec and this fix recorded the
old filename and would attempt a duplicate run of the renamed file
(`dropUnique` on an already-dropped unique fails). Prod is unaffected.
Demo seed (`seed-demo.php`) runs migrations best-effort with catch+continue,
so it tolerates this. No Team-1/product decision needed — this is the safe
route, not a gate weakening; the gate itself is untouched.

**Proof:** `php8.3 scripts/check-production-proof.php` → `production proof static
checks passed`; full `ProductionProofStaticTest` green; MySQL migration gate
`composer check:mysql-migrations` → `PASS (core 153/153 OK, extensions 49
migrated, 254 tables, MySQL 8.0.46)`.

## A3 — RemainingOperationsTest::testLocalSafetyMarkersArePresent

**Root cause.** The test asserts the string `lockForUpdate` occurs in
`app/Repositories/OrderRepository.php`; the count was 0. Git history
(`git log -S lockForUpdate`): the file HAD a lock — `recoverGuestAccess()`
locked the `GuestOrderAccess` row before rotating it. The a9ec02fa M1 rework
(replace single-row rotate with append + prune) removed that locked read and
nothing replaced it.

**Fix (right layer: restore the lock where the race lives).**
`recoverGuestAccess()` now locks the order row on its read inside the
existing `Database::transaction()`:
`$order = $query->lockForUpdate()->first();` — this serializes concurrent
recoveries for the same order so their prune-and-mint sequences cannot
interleave. Locking the aggregate-root order row (rather than the access rows,
whose set is now append-only) is the correct granularity. No-op on SQLite
(`QueryBuilder::resolveLockMode` returns `''` for sqlite), `FOR UPDATE` on
MySQL. Honest limit: with append semantics there is no live lost-update bug
being fixed — this is belt-and-braces serialization plus restoring the safety
marker the suite requires; the behavioral mint semantics are covered by the
existing integration test.

**Regression tests:**
- Existing `testLocalSafetyMarkersArePresent` (was failing, now green).
- NEW `testGuestRecoveryLocksTheOrderRow` in the same Workflow file — pins
  `lockForUpdate` inside `recoverGuestAccess()` specifically (method-scoped
  source check), so a future rework cannot silently drop the lock while the
  string survives elsewhere in the file.
- Existing behavioral coverage (unchanged):
  `Integration/RemainingOperationsTest::testGuestRecoveryMintsWithoutRotatingTheExistingToken`
  — double recovery, both tokens valid, 7-day expiry — passes.

**Proof:** targeted run green (see A1 proof block); `Order::query()` returns
`ModelQueryBuilder extends QueryBuilder`, which defines `lockForUpdate()`.

## Commits

- `5a7bf461` fix(migrations): give guest-token migration a unique timestamp (A2)
- `19368b4b` fix(extension-license): parse timestamps without throwing under xdebug (A1)
- `f5cf3498` fix(orders): lock order row during guest-access recovery (A3, + this report)

## Files changed

- `backend/app/Modules/Extension/Application/ExtensionLicenseIssuer.php` (A1)
- `backend/app/Modules/Extension/Application/ExtensionLicenseService.php` (A1 family)
- `backend/app/Extensions/Siro/LicensePortal/src/LicensePortalService.php` (A1 family)
- `backend/app/Repositories/OrderRepository.php` (A3)
- `backend/database/migrations/20261130000001_allow_multiple_guest_order_access_tokens.php`
  → `backend/database/migrations/20261201000006_allow_multiple_guest_order_access_tokens.php` (A2, rename + comment)
- `backend/tests/Unit/ExtensionLicenseServiceTest.php` (A1 regression test)
- `backend/tests/Workflow/RemainingOperationsTest.php` (A3 regression test)

No files in the theme-fix worker's scope were touched. No `deploy/**`, no
`.env`, no other migrations edited.

## Gates

- 3 named tests: GREEN (plus 2 new regression tests green).
- Affected files (6 test files): `OK (54 tests, 462 assertions)`.
- PHPStan level max on the 4 changed source files: no errors.
  `scripts/generate-openapi.php`: 7 pre-existing errors, file untouched by
  this lane (identical at base by construction — no diff).
- MySQL migration gate: `PASS (core 153/153 OK, extensions 49 migrated,
  254 tables, MySQL 8.0.46)`.
- Full backend suite: _pending — run once at the end; totals filled below_.

## Full-suite result

`REDIS_PORT=6399 php8.3 vendor/bin/phpunit --no-coverage` (backend/, no
`backend/.env`, sqlite), run once to completion in 01:00:16:

**Tests: 2462, Assertions: 23278, Failures: 0, Skipped: 1. Exit 0 —
`OK, but some tests were skipped!`**

Base was 2460 tests / 23,267 assertions / 3 failures; this lane adds the 2
new regression tests (+2 tests, +11 assertions) and fixes all 3 failures.
The 1 skip is pre-existing and by design:
`MySqlConcurrencyProofTest::testSeparateConnectionV7ProofRunner` —
"MySQL 8 proof requires TEST_DB_DRIVER=mysql; SQLite is not evidence."
Full log: `full-suite.log` in this worktree root.

Note: a VM restart mid-lane wiped PHP/MySQL and killed the first full-suite
run at ~32% (its /tmp log was lost with it). PHP 8.3.6 + MySQL 8.0.46 were
recovered from the apt cache (dpkg, incl. php-common 2:93, igbinary, xdebug
`develop`, redis; the boot replay's `apt-get update` held the apt lock for
~8 min, so cache debs were used instead of waiting on it), the datadir and
`siro` user were already re-created by the replay, and the suite was then
re-run once to completion — the totals above are from that completed run.
Targeted tests + MySQL gate were also re-verified post-restart (5/5 targeted,
gate PASS).

## NOT_PROVEN / limits

- A2 residual: non-prod DBs that recorded the old guest-token migration
  filename (see A2 above) would fail on a duplicate run; remedy documented
  in the migration header comment. Not verified against any live dev/demo DB
  (none accessible from this lane).
- A3: the lock's serialization effect on MySQL is by construction
  (`FOR UPDATE` inside a transaction); no concurrent-recovery race was
  reproduced live — SQLite (test driver) treats the lock as a no-op.
- Full-suite totals: see section above once run.
