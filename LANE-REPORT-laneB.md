# Lane B Report — SiroCommerce Leftover Order/Cart Issues (B1–B4)

- **Branch:** `fix/leftover-order-cart`
- **Base / HEAD:** `12886242` (origin/main, PR #15 merged 1 Dec 2026 ~19:36 ICT)
- **Worktree:** `~/workspace/siro-commerce/worktrees/leftover-laneB-order-cart`
- **Date:** 1 Dec 2026
- **Status:** All four items fixed and gated. No pushes, no PR (assembly owns that).

## Files changed (18)

| Area | Files |
|---|---|
| Backend app (6) | `backend/app/Modules/Order/Application/OrderAdminService.php`, `backend/app/Modules/Auth/Application/AuthService.php`, `backend/app/Modules/Auth/Application/ImpersonationService.php`, `backend/app/Controllers/ProfileController.php`, `backend/app/Middleware/AuthMiddleware.php`, `backend/app/Middleware/OptionalAuthMiddleware.php` |
| Backend tests (3) | `backend/tests/Api/OrderEditApiTest.php`, `backend/tests/Api/ImpersonationApiTest.php`, `backend/tests/Feature/AdminDashboardUsersTest.php` |
| Admin (4) | `apps/admin/src/app/(dashboard)/page.tsx`, `apps/admin/src/services/dashboard.service.ts`, `apps/admin/src/modules/merchant/order-edit-dialog.tsx`, `apps/admin/src/__tests__/dashboard-home.test.tsx` |
| Storefront (5) | `apps/storefront/src/app/cart/add/route.ts`, `apps/storefront/src/components/ProductDecisionPanel.tsx`, `apps/storefront/src/plugins/wishlist-sharing/api.ts`, `apps/storefront/src/__tests__/app-pages-route.test.tsx`, `apps/storefront/src/__tests__/product-decision.test.tsx` |

No theme-owned file touched. `OrderRepository.php` untouched. `git diff --stat`: 18 files, +504/−33.

## B1 — D2 tax recompute on `PUT /api/admin/orders/{id}`

**Fix** (`OrderAdminService.php`): the order-edit path now recomputes tax via the
bound `TaxProvider` (same provider + call shape as `PricingEngine::quote`),
using the destination and per-line tax classes recovered from the order's
stored `tax_evidence_json`. Same tax-inclusive handling as `PlaceOrderService`
(grand = subtotal − discount + shipping, + tax only when NOT tax-inclusive —
the old D2 code always added tax, double-counting inclusive orders). Orders
with no tax evidence (legacy/seeded rows) keep the stored `tax_minor`
(documented fallback). Recompute failure throws before any DB write (422).
`updateOrderRow` persists `tax_minor` + refreshed `tax_evidence_json`; the
audit `changes` gain `tax_minor` + `tax_recomputed`.

**Proof:** `OrderEditApiTest` — 8 tests / 30 assertions OK. New seeded cases
(TaxRule `rule-vn-10`, VN 10% standard): exclusive edit (3×10000, line2
removed, shipping 500) → subtotal 30000, tax 3000, grand 33500, evidence
refreshed; tax-inclusive edit → tax 2727, grand 30500 (no double-count).
Admin copy in `order-edit-dialog.tsx` updated ("tax … is recomputed
server-side from the order's tax evidence").

## B2 — F3 token-level password guard for impersonation

**Fix:** signed JWT claim. `AuthService::issueForUser(id, impersonated=false)`
adds `impersonated: true` to BOTH access and refresh payloads; `refresh()`
propagates the claim so refresh cannot launder the session.
`AuthMiddleware` + `OptionalAuthMiddleware` surface
`$principal['impersonated']`. `ProfileController::password` returns 403 +
audit `auth.password_change_blocked_impersonated` when the flag is set.
`ImpersonationService::exchange` calls `issueForUser(id, true)`.

**Proof:** `ImpersonationApiTest` — 5 tests / 31 assertions OK: impersonated
access token → `PUT /api/profile/password` → 403, old password still logs in;
refreshed impersonated token → still 403; control: normal session password
change → 200 and the new password works. Regression:
`AdminConsoleTest` + `AuthRecoveryTest` + `AuthScopeClaimsTest` — 7 tests /
44 assertions OK.

## B3 — Failed add-to-cart navigates to `<api-base>/cart?add=failed`

**Root cause:** `apps/storefront/src/app/cart/add/route.ts` built redirects
from `publicOrigin()`, which falls back to `STOREFRONT_API_BASE_URL` on
localhost/127.0.0.1.

**Fix** (non-theme files only):
- `route.ts`: redirects built from `new URL(request.url).origin` (never the
  API base). On mutation failure, `returnToOnFailure()` redirects to the
  same-origin Referer with stale success flags stripped and `add=failed` set,
  falling back to `/cart?add=failed` when the referer is missing, cross-origin,
  unparsable, or the cart itself. Loopback-equivalence: `localhost` /
  `127.0.0.1` / `[::1]` (same scheme + port) count as the same origin —
  required because Next dev reports `request.url` as `localhost` even when
  the browser reached it at `127.0.0.1` (proven by curl: 127.0.0.1 referer
  first fell back to `/cart`, now returns to the PDP).
- `ProductDecisionPanel.tsx`: new `AddFailedNotice` rendering
  `copy.purchase.addFailed` ("Unable to add this item.") with a Dismiss
  button, shown when `?add=failed` (reads `window.location.search` on mount
  — deliberately not `useSearchParams`, which would break panel unit tests).
- `plugins/wishlist-sharing/api.ts`: doc comment updated; fetch contract
  preserved (`addAllToCart` classifies by final URL containing `added=1`;
  failure URLs never contain it).

**Proof:**
- Storefront vitest: `app-pages-route` + `product-decision` + `wishlist-sharing`
  — 3 files, 51 tests passed (incl. 4 new route tests: referer return,
  cross-origin fallback, localhost-never-API-base, 127.0.0.1↔localhost
  loopback; 2 new panel tests: alert shows/dismisses, absent without the
  flag). Re-run after the loopback fix: 33/33 in the two touched files.
- Storefront `tsc --noEmit` exit 0; `npm run build` exit 0.
- Real Chromium (Playwright-bundled chromium-1243; `/opt/meta-chromium/chrome`
  cannot launch in this VM — "Hatch WebGL domain policy is required", exit 13),
  fixture catalog, dead API base (`http://127.0.0.1:9999`), dev server
  `next dev --hostname 127.0.0.1 --port 3006`:
  - **BEFORE** (base code): click Add to cart → browser lands on blank
    `chrome-error://chromewebdata/`; curl confirms `POST /cart/add` → 303
    `location: http://127.0.0.1:9999/cart?add=failed`.
  - **AFTER**: at 1440 and 390 the URL stays
    `http://127.0.0.1:3006/product/linen-camp-shirt?add=failed` and the page
    shows a red inline alert "Unable to add this item. ×" above QUANTITY /
    ADD TO CART (verified in DOM + full-page screenshot; the notice sits
    below the fold on desktop, y≈1660).
- Evidence: `~/workspace/siro-commerce/ui-audit-shots/leftover-laneB/`
  (`rig-b3.cjs`, `before-*.png`, `before-result.json`, `after-*.png`,
  `after-after-add-full-*.png`, `after-result.json`).

## B4 — Admin totals major-vs-minor

**Finding:** the real backend is MIXED per surface. `/api/orders` (skeleton)
returns `total` in MAJOR units — admin's `formatCurrency(order.total)` is
correct there, as are `order-table`, `order-quick-view`, `orders/print` and
`finance/page.tsx`. **The bug was the dashboard:** `GET /api/dashboard/stats`
returns `total_revenue` = `SUM(grand_total_minor)` (MINOR units) and
`monthly_revenue[].revenue` = minor sums, but the admin rendered
`formatCurrency(data?.total_revenue ?? 0)` — 100× too big.

**Fix** (`apps/admin/src/app/(dashboard)/page.tsx`): revenue stat card →
`formatMinor(data?.total_revenue ?? 0, currency)` with
`currency = data?.scope?.currency ?? "VND"`; monthly chart data mapped through
`fromMinor(row.revenue, currency)` with a Tooltip formatter
`formatCurrency(Number(value), currency)`. `DashboardData.scope` extended with
`currency?: string` (`dashboard.service.ts`).

**Proof:**
- Backend proof test (`AdminDashboardUsersTest::testDashboardTotalRevenueIsMinorUnits`,
  local sqlite backend, seeded completed order grand 1250000 + pending 999999):
  API returns `total_revenue === 1250000`, `monthly_revenue[0].revenue === 1250000`,
  `ranges.today.revenue_minor === 1250000`. Run with `OrderEditApiTest`:
  11 tests / 60 assertions OK.
- Admin vitest `dashboard-home.test.tsx` — 4/4 passed (mock scope
  `currency: "USD"`; asserts `$12,500.00` visible and `$1,250,000.00` absent).
  Admin `tsc --noEmit` exit 0.
- Real Chromium, admin dev server (`next dev --hostname 127.0.0.1 --port 3007`,
  `NEXT_PUBLIC_API_URL=http://127.0.0.1:8090`) against a stub API
  (`stub-b4.cjs`) serving the verified real-backend payload shape
  (`total_revenue: 1250000` minor, scope currency USD; stub also answers
  `/api/auth/refresh` + `/api/auth/me` for the session, with CORS preflight):
  - **BEFORE** (base code): `$1,250,000.00` present (bug), range cards already
    correct at `$12,500.00`.
  - **AFTER**: at 1440 and 390, Total Revenue card = **$12,500.00**,
    `$1,250,000.00` absent; Today / Last-7-days: Revenue $12,500.00,
    Refunds $0.00, Net $12,500.00, AOV $12,500.00; no overflow.
- Evidence: `~/workspace/siro-commerce/ui-audit-shots/leftover-laneB/`
  (`rig-b4.cjs`, `stub-b4.cjs`, `before-b4-*.png/json`, `after-b4-*.png/json`).

## Gates summary

- PHPStan level max on the 6 changed PHP files: **0 errors** (11 initial
  errors in new `OrderAdminService` code fixed; `scripts/generate-openapi.php`
  untouched, its 7 pre-existing errors not re-verified).
- phpunit (sqlite, no `backend/.env`, `REDIS_PORT=6399`, no live redis):
  OrderEdit 8/8, Impersonation 5/5, OrderEdit+DashboardUsers 11/11,
  AdminConsole+AuthRecovery+AuthScopeClaims 7/7.
- Admin `tsc --noEmit` exit 0; dashboard-home vitest 4/4; admin `npm run build`
  exit 0 (extra repo-gate check).
- Storefront `tsc --noEmit` exit 0; storefront vitest 51/51 (3 files);
  `npm run build` exit 0 (re-run after the loopback fix); storefront lint
  (`npm run lint`, source-boundary check, 391 files) exit 0.
- Full backend suite NOT run (Lane A owns it; cell is 1.5 CPU).

## Honest limits / NOT_PROVEN

- **B4 vs prod: NOT_PROVEN.** Prod is 0.3.10.9 and was never consulted.
  Proven: local sqlite backend returns minor units (API test) + admin render
  against a stub serving that exact payload shape (browser). If prod's
  `/api/dashboard/stats` differs from local, the fix's premise needs
  re-checking after deploy.
- **B3 success path in a browser: NOT_PROVEN.** The rig's API base was dead
  on purpose, so only the failure path was browser-verified. The success path
  (`?added=1`) is covered by unit tests only.
- **B1:** orders with no stored tax evidence keep the old `tax_minor`
  (documented fallback, not a recompute). Tax recompute was proven on the
  local sqlite backend only.
- **B2:** proven at the API level (token → 403). The storefront UI already
  hid the form; no browser check was run for the UI path.
- **B4 monthly chart:** the chart data conversion is proven by unit test +
  the stat card in the browser; the chart tooltip formatter was not
  exercised in the browser (the stub's BI endpoint 404s, so "Business pulse"
  shows its unavailable state in the screenshots — expected stub behaviour,
  unrelated to B4).
- **B3 rig quirk:** the rig's `getByRole("alert")` list contains a second,
  empty alert string besides the notice; a direct DOM probe shows exactly one
  `[role="alert"]` ("Unable to add this item. ×") — the empty entry is a
  transient live region, not a second notice.

## Assembly notes

- **OrderRepository lock:** Lane A's territory — I did NOT touch
  `OrderRepository.php` and did NOT need a new lock: B1 reuses the existing
  `Database::transaction` in `OrderAdminService::update` and the existing
  port methods; no new locking dependency was introduced. If Lane A adds
  locking to the edit path, B1's recompute runs inside the same transaction
  and is unaffected.
- **B1 fallback:** no-evidence orders keep stored tax — assembly should keep
  this behaviour (do not "fix" it into a zero-tax recompute).
- **B2 claim:** `impersonated` survives refresh by design; do not strip
  unknown JWT claims in any future auth refactor.
- **B3 loopback-equivalence** is intentional and scoped: only `localhost` /
  `127.0.0.1` / `[::1]` with identical scheme + port are treated as one
  origin; non-loopback hosts still require an exact origin match.
- **B4 scope currency:** the fix reads `data.scope.currency` from the real
  `CommerceScope::metadata()`; if a deployment has no scope currency, it
  falls back to `"VND"`.
- **Rigs are NOT repo files:** `rig-b3.cjs`, `rig-b4.cjs`, `stub-b4.cjs` live
  under `~/workspace/siro-commerce/ui-audit-shots/leftover-laneB/` only.
- **VM restarts during the round:** one restart killed the storefront dev
  server mid-rig (recovered: restarted, re-ran). `pkill -f` with a pattern
  matching the calling shell kills the shell itself — use `process.kill`
  with the session id instead.
