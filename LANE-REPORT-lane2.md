# LANE REPORT — H1: Flat Rate into the checkout quote

Branch: `fix/h1-flat-in-quote` — base `origin/main` @ `e7e1ed4` (PR #14, verified
with `git fetch origin` + `git log origin/main -1` before starting; main had not moved).

## What changed and why

**Root-cause correction.** The task brief said the quote prices shipping from
PricingEngine (DHL). That is not what the live container path does: in
`CommerceServiceProvider::register()` the `RateProvider` binding from
`CommerceNativeProvider` (DhlCarrier) is overwritten with
`DefaultRateProvider`, which always returns shipping **0**. The base quote
therefore priced shipping at 0 (+ any ShippingFeeRules adjuster fee) no matter
what `SHIPPING_PROVIDER` said — while the PDP estimate showed the flat rate.
Displayed price ≠ charged price, exactly as reported, but the live base rate
was 0, not DHL 250000. The stash-baseline run below proves it (quote showed 0
where the flat rate should have been 30000/45000).

**Fix — shared path, not one call site.** All pricing flows through
`PricingEngine`, whose shipping comes from the container `RateProvider`
binding, so that binding is where the provider choice belongs:

- NEW `backend/app/Modules/Platform/Infrastructure/ConfiguredRateProvider.php`
  — a `RateProvider` that reads `SHIPPING_PROVIDER` at quote time (same
  `Env::get` call pattern as `ShippingEstimateService`):
  - `flat` → the registered `'flat'` extension provider from
    `ExtensionRegistry::shippings()`, subtotal computed from the pricing
    lines, scope/currency passed through so scoped admin settings resolve.
    Rows are normalized to the `RateProvider` shape (`code`/`name`/
    `amount_minor`/`currency`/`provider: flat`/`evidence.free_over_minor`).
  - anything else → delegates to `DefaultRateProvider`, preserving the
    current behaviour exactly (prod keeps `SHIPPING_PROVIDER=native`).
  - flat configured but the provider missing / no rates → throws
    `RuntimeException` (fail loudly). Silently falling back to 0 would charge
    free shipping the merchant never set.
- `backend/app/Providers/CommerceServiceProvider.php` — `RateProvider`
  binding now `ConfiguredRateProvider` (was `DefaultRateProvider`).
- `backend/app/Modules/Cart/Application/CartService.php` — the cart quote
  built its pricing context as `['scope' => ['currency' => ...]]` only, so the
  flat provider could never resolve scoped settings (it needs
  `store_id`/`channel_id`) and would have fallen back to manifest defaults
  while the PDP estimate used the scoped rate. It now forwards the request
  scope via the existing `shippingScope()` helper (same helper the fee
  adjuster already uses). Non-flat providers only read the currency, unchanged.
- `PlaceOrderService` needed **no change**: it charges the quote snapshot's
  `shipping_minor`, so fixing the quote fixes checkout.
- Comments only (behaviour unchanged):
  `ShippingEstimateService.php` and `ExtensionFlatRateShippingTest.php` —
  both claimed "checkout quotes never honor flat"; now false after H1.

**PR #11 behaviour intact.** The PDP estimate still returns
`estimated: true` + `disclaimer: 'estimated'` + `provider: 'flat'` for flat
(never `'live'` — flat has no carrier integration). Verified by the agreement
tests below, including the free-threshold and scoped-settings cases.

**No prod config change.** Nothing in `deploy/`, env, or migrations touched.
Until this lands, prod keeps `SHIPPING_PROVIDER=native` and quotes exactly
as before (base shipping 0 + fee rules).

## Tests

Environment: php8.3, sqlite, no `backend/.env`, `REDIS_PORT=6399`
(redis-server started on 6399 for the run), real vendor copy
(`cp -r --no-preserve=ownership` from the main clone; `composer.lock` md5
identical `f7bb608dcdb737ebdf9e0ecf022b58dc`; classes verified loading from the
worktree path).

New: `backend/tests/Feature/FlatRateQuoteIntegrationTest.php` (7 tests, 45
assertions) — real HTTP/container quote → place-order path, asserting the
public values the user sees (order number `SC-…`, `shipping_minor`,
`grand_total_minor`):
- (a) quote with flat enabled returns the flat rate (30000 on a 100000 subtotal);
- (b) checkout charges exactly that amount (order `SC-…`, shipping 30000,
  grand total 130000);
- (c) PDP estimate and quote agree (30000 = 30000), including the free
  threshold (600000 subtotal → both 0) and scoped admin settings
  (flat 45000 saved for default/web → estimate and quote both 45000);
- native provider keeps default shipping 0 (prod behaviour);
- flat configured but provider missing → quote fails loudly
  (`RuntimeException`, HTTP 422), never silently free.

Commands (from `backend/`):
- `REDIS_PORT=6399 php8.3 vendor/bin/phpunit --no-coverage tests/Feature/FlatRateQuoteIntegrationTest.php`
  → **OK (7 tests, 45 assertions)**
- `REDIS_PORT=6399 php8.3 vendor/bin/phpunit --no-coverage tests/Feature/FlatRateQuoteIntegrationTest.php tests/Feature/ExtensionFlatRateShippingTest.php tests/Feature/ShippingQuoteFeeIntegrationTest.php`
  → **OK (26 tests, 177 assertions)**
- Baseline proof (tracked changes stashed, new tests kept): the same new file
  on base → **5 failures / 7 tests** — quote showed 0 instead of 30000/45000
  in all five flat-path tests (the two passes are the native-fallback test
  and the free-threshold test, which is 0 either way at base). Stash popped,
  changes restored.

## PHPStan (level max)

- `php8.3 -d memory_limit=2G vendor/bin/phpstan analyse --level=max --no-progress`
  → **exit 0, no errors** on the branch.
- First branch run found 5 errors, all in the new code (Arr row types,
  `is_array` always-true, container `make()` returning `object`); all fixed,
  scoped re-run clean, then the full run above.
- `scripts/generate-openapi.php`: exactly **7 errors, identical at base and
  branch** (verified via `git stash` + `diff` — empty diff). No new errors.

## Honest limits — NOT_PROVEN / BLOCKED

- **Full backend suite NOT run** (per task: 20–50 min on 1.5 CPUs). Only the
  three targeted files above (26 tests) plus PHPStan. Other suites that touch
  `CartService::quote` / `PricingEngine` / the `RateProvider` binding were not
  executed here; the coordinator's assembly gate should run the wider suite.
- **No live-browser / real-storefront verification.** Proof is via HTTP-level
  feature tests through the real container and router, not a browser session.
- **No MySQL run.** Tests use sqlite (the backend default for these suites);
  the MySQL migration gate is unaffected (no migrations touched).
- **Free-threshold agreement at base is vacuous**: the free case passes on
  base only because base shipping is 0 anyway. The paid and scoped cases are
  the real proof.
- The fail-loud choice (quote 422 when `SHIPPING_PROVIDER=flat` but the
  extension is disabled) is a deliberate behaviour decision, not a spec
  quote: the PDP falls back to native in that situation, the quote does not.
  Flag for the user/coordinator if a soft fallback is preferred instead.
