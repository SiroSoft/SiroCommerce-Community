# LANE REPORT — SiroCommerce "beat Bagisto/Woo" round, LANE 1 (admin backend gaps)

- **Branch:** `fix/admin-beat-gaps` in `~/workspace/siro-commerce/worktrees/beat-lane1-admin`
- **Base:** origin/main `e7e1ed4` (PR #14 admin UI merged 1 Dec 2026 08:24 ICT; verified via `git fetch origin` + `git log origin/main -1` at start — main had not moved)
- **Head:** `9f588ff9` (12 commits, see § Commits)
- **Diff vs base:** 107 files, +31,619 / −11,895 (dominated by the regenerated OpenAPI spec + admin types; see § OpenAPI)
- **Date:** 1 Dec 2026. **NOT pushed, NO PR, NOT merged** (coordinator assembles later).
- **Delegation:** every product call below was decided under the user's "tự quyết định, cách tốt nhất" delegation and is documented in § Decisions.

## Verdict

All 8 assigned gap families are closed (built + tested + browser-verified) except the
items explicitly marked as documented decisions / deferred strategy in § Decisions
(G2, G3, G5, F3-token-guard follow-up). Gates: PHPUnit 43/43, admin vitest 98/98,
storefront purchase-api 37/37, plugin-registry + compare 20/20, admin tsc 0 errors,
storefront tsc 0 errors, PHPStan level max **0 new errors** (7 pre-existing in
`scripts/generate-openapi.php`, verified identical at base), `check:api-contract`
PASS (556 paths), admin `npm run build` 48/48 pages, Playwright probe **32/32 checks,
0 console/page errors** (mocked backend — see § Honest limits).

## Per-item status

| # | Item | Status | Evidence |
|---|------|--------|----------|
| F12 | Tax for admin role | DONE | `'finance'` added to `CAPABILITIES['admin']` (`backend/app/Role.php`) + frontend parity in `apps/admin/src/modules/merchant/permissions.ts`; tax page renders VAT-STD for admin in the browser probe (no capability block) |
| C3 | Bulk edit products | DONE | `POST /api/admin/products/bulk` + `ProductBulkEditDialog`; probe: select row → Bulk edit → price 25 → POST fired |
| D2 | Order edits (pending only) | DONE | `PUT /api/admin/orders/{id}` + `OrderEditDialog` wired to `ordersService.update` (was dead code); probe: Edit order → qty +1 → PUT fired |
| B1 | Dashboard period picker | DONE | Ranges today/week/month/year/7d/30d/90d/custom + compare previous_period/previous_year over the existing Business Pulse service; probe: Custom 2026-11-01–10 fires `range=custom` |
| C1 | Per-list saved-filters API | DONE | `GET/POST/DELETE /api/v2/admin/saved-filters` (`admin_saved_filters` table); `QuickFilters` switched off the Workbench saved-views endpoint; probe: "Active only" filter offered |
| F15b | "Discard unsaved changes?" trap | DONE | Shared fix in `ConfirmDialog` (portal `pointer-events-auto` + document capture-phase Escape); probe: create dialog → dirty → Esc → Discard clickable, form closes |
| — | Mobile checkbox pills | DONE | Shared fix in `globals.css` (rule excludes `role=checkbox/radio/switch`); probe mobile 390: checkbox 16×16, regular button 44px, no h-overflow |
| — | SearchInput onChange ref footgun | DONE | Shared fix in `search-input.tsx` (onChange held in a ref); regression tests incl. stash-proof (old code fails them) |
| P1 | Channel-default | DONE | Backend `is_default` flag on stores + channels, `POST …/default` routes, first-created auto-default; commerce Sites tab UI; probe: Set as default → POST fired |
| F1 | Customers + groups | DONE | `CustomerGroup` CRUD + customers list (`GET /api/admin/customers`, `POST …/{id}/group`); admin Customers section (tabs Customers/Groups) + detail; probe: list, groups tab, detail all render |
| F2 | GDPR requests admin UI | DONE | Pages queue/direct/settings + detail with dry-run-gated fulfil; extension backend already existed; probe: stats + erasure queue render. **RV-06 legal sign-off stays PENDING (excluded, engineering cannot sign)** |
| F3 | Staff impersonation | DONE | One-time 15-min token (`POST /api/admin/customers/{id}/impersonate` → `POST /api/account/impersonate/exchange`), storefront banner + password-change hidden; probe: "Login as customer" button on detail. **Follow-up (not silently skipped): password-change block is UI-level + audit, not token-level — see § Decisions** |
| F4 | Storefront account self-service | DONE | `POST /api/account/orders/{id}/cancel` + storefront Cancel/Reorder/Print-invoice; probe-adjacent: adapter tests 37/37. Live storefront check NOT_PROVEN (see § Honest limits) |
| G1 | Visual homepage builder | ALREADY CLOSED — verified | Theme editor already has drag reorder + `HomepageLivePreview` + save/publish/revisions; probe: sections + preview render. Not rebuilt |
| G4 | Product compare | ALREADY CLOSED — verified | Plugin registered (`siro/product-compare`, 3 slots) + registry/component tests 20/20. Live storefront toggle NOT_PROVEN (see § Honest limits) |
| G2 | One-page checkout | DECIDED — not rebuilt | See § Decisions |
| G3 | One design language | DECIDED — deferred | See § Decisions |
| G5 | Extensibility model | DECIDED — deferred | See § Decisions |

## Commits (12, base `e7e1ed4` → head `9f588ff9`)

1. `1654889` fix(admin): tax for admin role (F12) and shared-layer one-liners (F15b, checkbox pills, SearchInput ref)
2. `8428b6e` feat(admin): bulk product edit (C3) and pending-order edits (D2)
3. `13c6cf2` feat(admin): dashboard period picker (B1)
4. `a7793f9` feat(admin): per-list saved-filters API (C1)
5. `c7a8242` feat(admin): server-side default store and channel (P1)
6. `6e6a3da` feat(admin): customer groups CRUD and customers list with group assignment (F1 backend)
7. `2daa40a` feat(admin): customers section with groups management (F1 UI)
8. `7370e99` feat(admin): GDPR requests admin UI (F2)
9. `a4bad44` feat(admin): staff impersonation — login as customer (F3)
10. `025d8dc` feat(storefront): account self-service — cancel, reorder, print invoice (F4)
11. `3a717a8` docs(api): regenerate OpenAPI spec, SDK and admin types (lane routes)
12. `9f588ff` fix(backend): PHPStan level max — 0 new errors on lane files

## Decisions made under delegation

Each decision below was taken under "tự quyết đi, cách tốt nhất" (decide the best way).

1. **F12 — one word, both layers.** Added `'finance'` to `CAPABILITIES['admin']` in
   `backend/app/Role.php` and mirrored it in `ROLE_CAPABILITIES.admin` in
   `apps/admin/src/modules/merchant/permissions.ts`. Admin can operate `finance`
   but NOT `invoices` (no such backend cap) — asserted in the parity test.
2. **C3 — first-variant pricing.** Bulk price/compare/stock apply to each product's
   FIRST variant (same as the existing single-product update path), plus the same
   price-drop alert on a strictly lower price. Patch fields:
   `status|vendor_id|min_tier|is_preorder|price_minor|compare_price_minor|stock`.
   Per-item failures are collected, never abort the batch. Requires an
   `Idempotency-Key` (same pattern as bulk-orders/cancel). Limit 1–100 ids.
3. **D2 — pending only, no Idempotency-Key.** Order edits are allowed only while
   `state === 'pending'` (the state machine is the source of truth for everything
   else). Totals are recomputed server-side (subtotal = Σ qty×unit_price_minor;
   grand = subtotal − discount + shipping + tax); **tax is NOT recomputed** —
   documented limitation. `admin_note` column added by new migration. No
   Idempotency-Key: PUT is idempotent by method semantics.
4. **B1 — real ranges, not just presets.** Implemented over the existing Business
   Pulse service: `today` (today only), `week` (Mon–today), `month` (1st–today),
   `year` (Jan 1–today), `custom` (explicit dates, max 365 days), plus `compare`
   `previous_period` (default) | `previous_year`. Selection persists via
   localStorage (`siro_bi_selection`) + `?range=&compare=&from=&to=` deep links;
   the URL is NOT rewritten on change (BusinessPulse mounts without a Suspense
   boundary; raw history writes remount the route).
5. **C1 — personal presets, any reader role.** Any staff role that can read a list
   may save its own filters (no `cap:admin_workbench` requirement); delete is
   own-only. No Idempotency-Key (duplicates are harmless and deletable). The
   Workbench saved-views endpoint is untouched.
6. **F15b / checkbox pills / SearchInput — shared-layer fixes, not per-page.**
   Per the `family_fix_shared_layer` skill: enumerated the family (20+
   ConfirmDialog call sites; all Radix toggle controls; all SearchInput users),
   fixed the shared component once, regression-tested through the exact path the
   user walks (probe: discard confirm over a Radix dialog is clickable; mobile
   checkbox measures 16×16).
7. **P1 — backend default flag, NOT UI-picks-first.** The default must survive
   across browsers and users, so it lives in the DB (`is_default` on stores +
   channels; one global store default, one default channel per store). First
   created store / first channel per store becomes the default automatically.
   Frontend prefers the server default (fallback: first store).
8. **F1 — groups are archived, never deleted** (prices may reference them); only
   ACTIVE groups can be assigned; `group_id: null` unassigns. The admin nav
   "Customers" label now honestly points at shoppers (`/customers`); staff users
   stay one click down at `/users`.
9. **F2 — RoleGate, not capability gate.** The frontend cannot gate on
   `gdpr-requests:manage` (unknown caps normalize to null), so the page uses
   `RoleGate roles={["owner","admin"]}`, matching the backend grant (RULE-E7).
   Backend remains the real enforcement. Mutations send an Idempotency-Key
   (extension RULE-E4). RV-06 legal sign-off stays PENDING — noted on the
   settings tab, not signed.
10. **F3 — one-time 15-min token; UI-level password block (follow-up open).**
    Token is stored hashed (SHA-256) only, single-use, 15-min TTL; exchange
    refuses staff (admin/owner) accounts and customers with no sign-in account.
    Storefront shows an impersonation banner and hides password change. The
    password-change block is UI-level + audit trail, NOT token-level: a backend
    guard would need an `impersonated` JWT claim plus middleware on the
    change-password path — a shared-auth-layer change with real blast radius,
    out of scope for this lane. The 15-minute single-use token bounds exposure.
11. **F4 — backend state machine decides cancel.** Pending/awaiting_payment can
    cancel; paid+ gets a 422 (must use returns/refunds). The storefront cannot
    distinguish pending from paid by status alone (both normalize to `"placed"`),
    so the Cancel button also checks `payment.status !== "captured"`; the backend
    remains the final enforcer. Reorder re-adds lines by `variant_id` via the
    existing cart API (history rows carry no lines, so reorder-from-history loads
    the detail first). "Print invoice" is a print view (`window.print()`), not a
    download — no PDF file exists (`download.available: false`).
12. **G1 — verified closed, not rebuilt.** Section reorder (drag + move),
    `HomepageLivePreview`, draft/publish/revisions already exist in the theme
    editor. G4 likewise: the product-compare plugin is registered (3 slots) with
    passing registry/component tests.
13. **G2 — NOT rebuilt in this lane.** Collapsing the 4-step checkout wizard into
    a one-page flow is a storefront redesign with conversion-flow risk; it needs
    its own lane with A/B measurement. Concrete follow-up recorded: collapse the
    Quote step out of the B2C path first (lowest-risk step toward one page).
14. **G3 — deferred as a strategy decision.** "One design language" needs the user
    to pick which language wins across storefront/admin/marketing; an engineering
    lane cannot make that call. Recorded as awaiting user call.
15. **G5 — deferred as a platform-strategy decision.** The extensibility model
    (extension system as a track) is a separate program, not a lane task.
    Recorded as awaiting user call.
16. **OpenAPI — regen exposed stale generator schemas; fixed in the generator.**
    The hardcoded `DashboardBi` schema omitted fields the backend actually
    returns (`top_customers`, `today_orders`, `previous_window`, the six sales
    comparison fields, low-stock `threshold`). Fixed the generator (new
    `DashboardBiTopCustomer`/`DashboardBiTodayOrder` schemas) and mapped all 11
    lane write routes for `check:api-contract` (5 bodyless + 7 request
    definitions). The committed spec had the same omissions at base; the first
    regen exposed them via admin tsc.

## Implementation notes (for the assembler / reviewer)

- **New routes (13):** `POST /api/account/impersonate/exchange`,
  `POST /api/account/orders/{id}/cancel`, `POST /api/admin/channels/{id}/default`,
  `GET/POST /api/admin/customer-groups`, `PUT /api/admin/customer-groups/{id}`,
  `POST /api/admin/customer-groups/{id}/archive`, `GET /api/admin/customers`,
  `POST /api/admin/customers/{id}/group`, `POST /api/admin/customers/{id}/impersonate`,
  `POST /api/admin/products/bulk`, `POST /api/admin/stores/{store}/default`,
  `GET/POST/DELETE /api/v2/admin/saved-filters`; plus `PUT /api/admin/orders/{id}`
  on the existing path. All 13 are in the regenerated spec; 0 paths removed.
- **New migrations (5, new files only — no existing migration edited):**
  `20261201000001_add_admin_note_to_orders`,
  `20261201000002_create_admin_saved_filters`,
  `20261201000003_add_is_default_to_stores_channels`,
  `20261201000004_add_group_id_to_customers`,
  `20261201000005_create_customer_impersonation_tokens`.
- **New backend files:** `AdminCustomerGroupController`, `AdminSavedFilterController`,
  `CustomerGroupService`, `AdminSavedFilterService`, `ImpersonationService`;
  `CustomerController::cancelOrder` / `::impersonate` / `::exchangeImpersonation`,
  `AdminOrderController::update`, `AdminProductController::bulkUpdate`,
  `AdminStoreChannelController::setDefaultStore/Channel`,
  `CustomerController::index/assignGroup`, `AuthService::issueForUser`.
- **New admin files:** customers section (`(dashboard)/customers/page.tsx`,
  `(dashboard)/customers/[id]/page.tsx`), gdpr-requests section
  (`(dashboard)/gdpr-requests/page.tsx`, `[id]/page.tsx`),
  `services/customers.service.ts`, `services/gdpr-requests.service.ts`,
  `services/saved-filters.service.ts`, `hooks/use-customers.ts`,
  `hooks/use-gdpr-requests.ts`, `modules/merchant/order-edit-dialog.tsx`,
  `modules/products/components/product-bulk-edit-dialog.tsx`.
- **Storefront files:** `purchase/contracts.ts` (`Order.lines`, `FinancialDocuments`),
  `api-adapter.ts` / `fixture-adapter.ts` / `service.ts` (cancel + financial
  documents), `usePurchaseFlow.ts` (`cancelOrder`, `reorder`, `reorderById`,
  `loadFinancialDocuments`, impersonation mount effect + banner flag),
  `AccountStep.tsx` (Cancel/Reorder per history row), `OrderDetailStep.tsx`
  (working Reorder + Cancel + Print invoice; the old disabled reorder button is
  gone), `globals.css` (`.order-actions`), 10 new `purchase` locale keys in
  all 5 locales (ja/de/zh are my translations, not reviewed by a native speaker).
- **Gotchas found this lane (worth knowing at assembly):**
  `Model::find` uses a static identity map — re-finding after a query-builder
  update returns the stale instance; `setAttribute` + `save()` is a no-op when
  the value equals the stale in-memory value after a bulk clear-update (use
  query-builder `update()`); arrow functions cannot have `use`; new controllers
  need a `use` import in `routes/api.php` or the router throws
  `ReflectionException`; `order_lines.variant_id` is NOT NULL; `insertGetId`
  returns an int rowid, not a CHAR(26) string PK (use `CreatesModels::createRow`);
  `OrderRepository::show()` does not exist (use `->find($id)`); this PHPStan
  setup drops `@return` from single-line `/** @param … @return … */` docblocks
  (use multi-line docblocks — proven with a probe file); `echo RC=$?` after a
  pipe measures the pipe, not the command.

## Gates (all run 1 Dec 2026, worktree `beat-lane1-admin`)

| Gate | Command | Result |
|---|---|---|
| Backend targeted phpunit (9 files) | `cd backend && REDIS_PORT=6399 php8.3 vendor/bin/phpunit --no-coverage --filter 'BulkProductsApiTest\|OrderEditApiTest\|DashboardBiServiceTest\|DashboardBiRouteTest\|SavedFiltersApiTest\|StoreChannelDefaultApiTest\|CustomerGroupsApiTest\|ImpersonationApiTest\|OrderCancelApiTest'` (no `backend/.env`, sqlite) | **43 tests, 211 assertions, 0 failures** |
| Admin vitest (10 lane files) | `cd apps/admin && ../../node_modules/.bin/vitest run <10 files> --maxWorkers=1` | **98/98 pass** |
| Storefront purchase-api | `cd apps/storefront && ../../node_modules/.bin/vitest run src/__tests__/purchase-api.test.ts --maxWorkers=1` | **37/37 pass** |
| Storefront plugin-registry + compare | `vitest run src/__tests__/plugin-registry.test.tsx src/__tests__/product-compare-components.test.tsx` | **20/20 pass** |
| Admin tsc | `cd apps/admin && npx tsc --noEmit` | exit 0 |
| Storefront tsc | `cd apps/storefront && ../../node_modules/.bin/tsc --noEmit` | exit 0 |
| PHPStan level max (changed PHP files) | `cd backend && php8.3 vendor/bin/phpstan analyse <35 files> --level=max` | **0 new errors**; only the 7 pre-existing in `scripts/generate-openapi.php` (verified identical at base `e7e1ed4` via a temp base worktree run — same 7, modulo line shifts + the strict-comparison union now listing the new bodyless paths) |
| API contract | `cd backend && php8.3 scripts/check-api-contract.php` | **PASS (556 paths)** |
| OpenAPI regen | `php8.3 scripts/generate-openapi.php && php8.3 scripts/generate-sdk.php` + `openapi-typescript docs/openapi.json -o src/types/api.ts` | 556 paths, 651 SDK ops; 3 spec copies byte-identical (md5 `5b4a371f98709f1a5d8c600ee0684bf5`); semantic diff vs HEAD: 13 new paths, 0 removed, 2 changed existing paths, 16 new request schemas (the large textual diff is generator reordering, verified semantically) |
| Admin build | `cd apps/admin && npm run build` | exit 0, compiled 42s, **48/48 pages** (incl. `/customers`) |
| Browser probe (mocked backend) | `node probe.mjs` against `next dev --hostname 127.0.0.1 --port 3105` (script + report at `~/workspace/siro-commerce/ui-audit-shots/beat-lane1/`) | **32/32 checks pass, 0 console/page errors** |

Per-file backend results (each run individually at its commit; the final sweep
above re-confirms all of them): BulkProductsApiTest 7/24, OrderEditApiTest 6/17,
DashboardBiServiceTest 6/36, DashboardBiRouteTest 4/4, SavedFiltersApiTest 6/20,
StoreChannelDefaultApiTest 4/26, CustomerGroupsApiTest 3/31,
ImpersonationApiTest 3/20, OrderCancelApiTest 4/9.

NOT run (stated, not hidden): full backend suite (20–50 min on 1.5 CPUs —
targeted only, per the task brief); full admin vitest (655 tests at base —
targeted 10 files only); full storefront vitest (targeted files only);
storefront `npm run build` (not run).

## Browser verification (mocked backend — SAY SO, never real-backend proof)

Rig: `next dev --hostname 127.0.0.1 --port 3105` + Playwright probe
`~/workspace/siro-commerce/ui-audit-shots/beat-lane1/probe.mjs`, screenshots at
1440 + 390 in the same folder (`probe-report.json` holds the 32 checks).
All API responses are intercepted mocks; the probe asserts rendered text,
dialog flows, and that the new POST/PUT requests actually fire. 32/32 pass,
0 console/page errors. Notable live evidence: tax page renders VAT-STD for
admin; bulk edit dialog → `POST /api/admin/products/bulk` fired; order edit
dialog → `PUT /api/admin/orders/{id}` fired; custom BI range fires
`range=custom`; commerce Sites tab → default POST fired; mobile checkbox
measures 16×16 while a regular button measures 44px; the Discard confirm is
clickable over an open Radix dialog and closes it. Money amounts in the rig
render in major units (e.g. `$1,250,000.00` for mock total 1250000) — a
pre-existing formatter behavior on mock data, not a lane regression.

## Honest limits / NOT_PROVEN / BLOCKED

- **Mocked-backend rig only.** Nothing in this lane was verified against the
  real backend or production data. The PHPUnit tests prove the backend logic
  against sqlite; the browser probe proves the UI against mocks. End-to-end
  proof (real admin → real API → real DB) is NOT_PROVEN and belongs to the
  assembly/merge verification.
- **F4 live storefront check NOT_PROVEN.** Cancel/reorder/print-invoice are
  proven at the adapter level (37/37) and by code review of the flow/UI wiring;
  the storefront dev server was not run in this lane, so the shopper-facing
  buttons were not clicked in a live browser.
- **G4 live storefront toggle NOT_PROVEN.** Compare is proven registered +
  component-tested (20/20); the toggle was not clicked on a live storefront.
- **F3 token-level password guard — open follow-up** (see decision 10). The
  UI-level block + audit trail is delivered; a JWT-claim backend guard is not.
- **ja/de/zh locale strings** for the 10 new F4 keys are my translations, not
  reviewed by a native speaker.
- **G2/G3/G5** are documented decisions/deferrals, not implementations (see
  § Decisions 13–15). **GDPR RV-06** stays PENDING (legal sign-off excluded).
- **D2 tax is not recomputed** on order edits (documented limitation, decision 3).
- **Full suites not run** (see § Gates): full backend phpunit, full admin
  vitest (655 tests), full storefront vitest, storefront build.
- The lane touched `backend/scripts/generate-openapi.php` (generator schema
  fixes + request mappings). The 7 pre-existing PHPStan errors in that file are
  unchanged in kind; the strict-comparison error's union now lists the new
  bodyless paths (expected — the error itself pre-dates the lane).
