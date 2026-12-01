# SALES Area — Admin UI Audit + Fix Report

- **Branch:** `fix/admin-ui-sales` (base `09246f5`, "Merge pull request #13"; main had not moved at fetch time)
- **Worktree:** `~/workspace/siro-commerce/worktrees/admin-ui-sales`
- **Screenshots:** `~/workspace/siro-commerce/ui-audit-shots/admin-sales/` (`before-*` = base code, `after-*` = fixed code; desktop 1440×900, mobile 390×844)
- **Rig:** admin dev server on port 3101 (webpack, `--hostname 127.0.0.1`), Playwright Chromium 1.65.1. **No backend on the rig** (nothing on 127.0.0.1:8090), so all API traffic was mocked in the probe to the shapes the admin's own services expect (verified against `src/services/*` and the backend route contracts where cited). Every live claim below comes from a screenshot or a captured API call in that rig.
- **Gates:** `npx tsc --noEmit` exit 0. Vitest (run one file at a time, `--pool=forks --maxWorkers=1`; running 4 files at once fails to start workers on this box — infra, see §7): `hooks-orders-products` 10/10, `dashboard-business-pulse` 4/4, `dashboard-home` 4/4, `dashboard-action-center` 4/4, `dashboard-admin-pages` 16/16.

## 0. Scope verdicts

- **Customers UI: FOUND** — it lives at `/users` (`src/app/(dashboard)/users/page.tsx`, nav "Customers" → `/users`). Audited; renders correctly (see §5). No customer work was needed.
- **POS: NOT_FOUND** — no POS page, route, or component exists in the admin (searched `pos` across dashboard pages/modules; only "POST"/"position"-type matches). Nothing to audit.
- **Order-detail string-id bug (`Number(id)` → NaN): ALREADY FIXED at 09246f5, verified live, not re-fixed.** `orders/[id]/page.tsx:8-10` passes `id` as a string; `ordersService.get` uses `encodeURIComponent(String(id))`. Live proof: `before-order-detail-string-desktop.png` shows Order #HD26-00006 fully rendered, and the probe captured the request to `/api/orders/HD26-00006` (never NaN).

## 1. Bug fixes (a) — root causes, all verified live with before/after pairs

### F1. Degraded BI payload crashes the whole dashboard (CRITICAL)
- **Bug:** when `GET /api/v2/admin/dashboard/bi` returns a non-object payload (e.g. `data: []`), `BusinessPulse` renders `data.funnel`/`data.ops` unguarded → `TypeError: Cannot read properties of undefined (reading 'sessions')` at `src/modules/dashboard/business-pulse.tsx:277` (Funnel) → the route error boundary replaces the **entire dashboard** with "Something went wrong!".
- **Root cause:** `dashboardBiService.getBi` returned `response.data.data` unchecked; `BusinessPulse` gates only on truthiness (`data ? …`), and an array is truthy.
- **Fix:** `src/services/dashboard-bi.service.ts` — new `normalizeDashboardBi()` validates the payload is a plain object with object `funnel`/`ops` (throws `AdminApiError` kind `validation`, i.e. non-retryable) and normalizes the four list fields to `[]` when missing. A malformed payload now renders the existing "Business pulse unavailable" empty state with Retry instead of crashing the page.
- **Evidence:** `before-dashboard-bi-degraded-desktop.png` (error boundary) → `after-dashboard-bi-degraded-desktop.png` (dashboard up, stats loaded, "Business pulse unavailable" + Retry). Reproduced by stashing the fix and re-running the degraded-BI probe.
- **Verified live** with the debug script (`e2e/debug-dash.cjs`, deleted before commit).

### F2. Timeline labels every past stage "Current order status"
- **Bug:** in `OrderDetail`'s `Timeline` (`src/modules/merchant/order-ui.tsx`), all stages ≤ current rendered "Current order status" — Pending/Confirmed/Processing all claimed to be current at once.
- **Fix:** past stages now render "Completed", current keeps "Current order status", future "Not reached".
- **Evidence:** `before-order-detail-string-desktop.png` vs `after-order-detail-string-desktop.png` (Timeline card).

### F3. Action Center duplicates the "Open orders" action
- **Bug:** `src/app/(dashboard)/action-center/page.tsx` rendered a ghost "Open orders" button on **every** action row *and* a duplicate "Open orders" link at the page bottom.
- **Fix:** removed the bottom duplicate link (the per-row buttons stay; the nav already has Orders). No behavior loss.
- **Evidence:** `before-action-center-desktop.png` vs `after-action-center-desktop.png`.

### F4. `text-link` class that does not exist (payment-proof receipt link)
- **Bug:** `src/app/(dashboard)/orders/[id]/panels.tsx:59` used `className="text-link break-all"` — `text-link` is defined nowhere (no `link` color in `tailwind.config.ts`), so the receipt URL rendered as unstyled plain text.
- **Fix:** replaced with `break-all text-primary underline-offset-4 hover:underline`.
- **Evidence:** order-detail panels, before/after order-detail shots.

### F5. RangeCards renders "-₫0" for zero refunds
- **Bug:** `src/app/(dashboard)/page.tsx` RangeCards rendered `-{formatMinor(refunds_minor)}` unconditionally, so a zero-refund day showed "Refunds -₫0".
- **Fix:** the minus is only prefixed when `refunds_minor > 0`.
- **Evidence:** `before-dashboard-desktop.png` ("Refunds -₫0" in Today) vs `after-dashboard-desktop.png` ("Refunds ₫0").

### F6. B2B "Catalog item variant ID" label sits beside the Assign button
- **Bug:** `src/app/(dashboard)/b2b/page.tsx:105` — the label was `className="text-sm font-medium"` (inline), so it flowed onto the same line as the preceding "Assign catalog" button. The sibling label at line 92 already had `block` (the correct pattern).
- **Fix:** added `block` to the label.
- **Evidence:** `before-b2b-desktop.png` vs `after-b2b-desktop.png` (Catalog ownership card).

### F7. Raw ISO timestamps shown to merchants (subscriptions, gift cards)
- **Bug:** subscriptions "Next billing" rendered the raw ISO string (`2026-12-15T00:00:00Z`); gift cards rendered `expires 2027-11-30` raw.
- **Fix:** both now use `formatDate()` (`src/lib/utils`), matching the orders list ("Nov 28, 2026, 10:00 AM").
- **Files:** `src/app/(dashboard)/subscriptions/page.tsx`, `src/app/(dashboard)/gift-cards/page.tsx`.
- **Evidence:** `before-subscriptions-desktop.png` vs `after-subscriptions-desktop.png`; `before-gift-cards-desktop.png` vs `after-gift-cards-desktop.png`.

### F8. Print documents are bare on screen
- **Bug:** `src/app/(dashboard)/orders/print/page.tsx` packing slips/invoices rely on `.print-doc`/`.print-table` styles that exist only inside `@media print` in `globals.css` (SYSTEM-owned), so the on-screen preview was unstyled text with colliding columns ("Cotton Tote1").
- **Fix (area-scoped, print-safe):** added Tailwind screen styling to the sections/tables/cells in `print/page.tsx` (`rounded-lg border bg-card p-6 shadow-sm`, cell padding/borders). The `@media print` rules are unlayered CSS, so they still win when printing.
- **Evidence:** `before-order-print-packing-desktop.png` vs `after-order-print-packing-desktop.png` (and invoice pair).

## 2. Dashboard operational widgets (b) — benchmark gap fixes

All use only APIs that already exist; every item was verified live in the browser.

### B2 (i) — DONE: change % on the top stat cards
- **Before:** the four stat cards (Users/Orders/Products/Revenue, `(dashboard)/page.tsx`) showed totals only.
- **Fix:** the page now calls `useDashboardBi("7d")` (same React Query cache `BusinessPulse` already fetches — no extra request) and renders `orders_change_pct` under Total Orders and `gross_change_pct` under Total Revenue (`↗ +8.8% vs prev 7d`, `↗ +12.4% vs prev 7d`, green/red by sign). Users and Products have **no delta source**: the BI sales block only carries `gross_change_pct` / `orders_change_pct` / `aov_change_pct` — no endpoint provides user/product change %. They stay totals-only; noted as a data gap, not built.
- **Evidence:** `before-dashboard-desktop.png` vs `after-dashboard-desktop.png`.

### B3 (i) — VERIFIED, no fix needed: ops attention strip already renders
- `BusinessPulse`'s `OpsRow` renders `data.ops` (`failed_payments`, `pending_refunds`, `queue_dead_letters`, `open_ops_alerts`, each linking to `/operations`). Confirmed live in `before-dashboard-desktop-full.png` (Operations: 2 / 1 / 0 / 3). No code change.

### B3 (ii) — NOT BUILT (gap): "Total Unpaid Invoices" amount
- No aggregate endpoint exists. The finance reconciliation list is per-invoice; there is no unpaid-total aggregate to read. Not built; needs a new backend aggregate (e.g. `GET /api/v2/admin/finance/unpaid-total`).

### B1 — NOT BUILT (gap): period picker (Today/Week/Year/custom)
- The BI API only accepts `7d`/`30d`/`90d` (`DASHBOARD_BI_RANGES`). Today/Week/Year/custom ranges need a backend change. Not built.

### B4 (i) — DONE (cheap parts): show/hide + deep links
- **Show/hide:** `BusinessPulse` was not toggleable in Customize while every other section was. Added `pulse` and `inbox` to `DASHBOARD_WIDGETS` (`src/hooks/use-dashboard-widgets.ts`, localStorage-persisted like the rest); the page now gates `{widgets.visible("pulse") && <BusinessPulse />}`.
- **Deep links:** "Orders by status" rows were plain text; each is now a `<Link href="/orders?status=<status>">`. `OrderList` now honors `?status=` on mount (validated against the known statuses) via `useSearchParams` (`orders/page.tsx` wraps `OrderList` in `<Suspense>` for it). Recent-activity rows have **no** link target: `recent_activity` items carry only an activity `id`, not an order id — not linked.
- **Reorder (drag) NOT built:** no drag-and-drop library is in use; adding one is a product decision. Show/hide covers the cheap half.
- **Evidence:** dashboard after-shots (status rows are links); orders list after-shot with `?status=` pre-filter (verified in the after pass).

### B4 (ii) — NOT BUILT (gap): previous-year compare + server-side large CSV export
- Previous-year comparison needs a BI range the API does not offer; large server-side CSV export needs a backend export job. Not built.

### B5 (i) — DONE: Home inbox from the Action Center
- **New component** `src/modules/dashboard/home-inbox.tsx`: reuses the existing `useActionCenter` (`GET /api/admin/smart/action-center`), renders a "Needs attention" card on the dashboard below BusinessPulse (top 5 items + "Open Action Center" link). It is read-only (rescue/execute stay on the Action Center page) and returns `null` on fetch error, so a failing inbox can never break the dashboard. It renders only for `owner`/`admin` roles, matching the Action Center page's own `RoleGate`.
- **Evidence:** `after-dashboard-desktop-full.png` ("Needs attention" card with both mocked items).

### B5 (ii) — NOT BUILT (gap): persisted per-user dismiss
- No endpoint exists to persist a dismissal. Not built; needs a backend endpoint (e.g. `POST /api/admin/smart/action-center/{id}/dismiss`).

## 3. Order workflow (d)

### D1 (i) — DONE: slide-over create flows on the order page
The `OrderActionDrawer` (right-docked Radix Dialog slide-over, already wired into `OrderDetail` via the "Order actions" button) already had Invoice/Fulfillment/Refund tabs. Two of the three flows were broken or raw-JSON; the shipment flow did not exist. All three are now composed forms using existing endpoints, verified live with real mocked POSTs (see API calls below):

- **Invoice (existed, verified):** `POST /api/admin/invoices` + `POST /api/admin/invoices/{id}/issue`, `payment_id` prefilled from the order's first payment. Live: "Invoice inv-99 created and issued." (`after-drawer-invoice-desktop.png`).
- **Fulfillment — FIXED (was always failing):** the tab was a raw "Lines JSON" textarea whose prefill was always `[]`: the order payload never carries `variant_id` (the backend console row drops it — confirmed in `backend/app/Controllers/SkeletonOrderController.php::row()`), so the prefill filter removed every line and Allocate always threw "lines required". Replaced with a composed per-line form: one card per order item (product name, Variant ID input, Qty input); only lines with a variant ID are sent to `POST /api/admin/fulfillment/allocate`. Live: "Fulfillment allocated. Continue carrier shipping…" (`after-drawer-fulfillment-desktop.png`).
- **Shipment — NEW tab:** composed form for `POST /api/v2/shipments` per `ShippingService::validateShipment` (non-empty `destination`, origin defaults to VN, each package needs positive `weight_g`, Idempotency-Key required): carrier select (`dhl` | `ghn` | `viettelpost` — keys confirmed in `ConfiguredShippingProviderRegistry.php`), recipient name/phone, destination address/city/postal/country (default VN), weight in grams, optional fulfillment ID, order_id prefilled. Live: "Shipment shp-77 created. Tracking TRK123." (`after-drawer-shipment-desktop.png`, `after-drawer-shipment-done-desktop.png`).
- **Refund (existed, verified):** amount / remaining / to-credit via the existing refund hooks (`after-drawer-refund-desktop.png`).
- **Live API calls captured during verification:** `POST /api/admin/invoices`, `POST /api/admin/invoices/inv-99/issue`, `POST /api/admin/fulfillment/allocate`, `POST /api/v2/shipments` (all 200 via mocks).

### D2 — CLASSIFIED, not built: order edit depth
What `OrderDetail` + `panels.tsx` can already edit: status transitions (incl. cancel), refunds (amount / remaining / to store credit), line-item refunds, return requests, digital-download issue. What it cannot edit: line items (qty/price/add/remove), shipping/billing addresses (not even displayed), payment method, fees/coupon/shipping lines, customer, dates.
**Why not built:** there is no backend endpoint for it. `ordersService.update` / `useUpdateOrder` issue `PUT /api/orders/{id}`, but **no PUT/PATCH route for orders exists anywhere in `backend/routes/`** (only GET list/show, POST transition/cancel/refund/refund-remaining/refund-lines/refund-to-credit). The `update` client is dead code against the current backend (only referenced by a unit test). Building an edit UI on it would POST into a 404. Needs a backend order-update endpoint (and a decision on which fields are editable post-placement). Not built.

### D3 — VERIFIED, not rebuilt: bulk print from the list
Bulk "Print packing slips" / "Print invoices" already exist in the list bulk bar; print pages render both document types. Not rebuilt.

## 4. Datagrid (c) — orders list

### C2 (i) — DONE: per-page selector 10–50
- `per_page` was hard-coded `20` in `OrderList`. Added a "Rows per page" select (10/20/50) beside Pagination, wired to `useOrders({…, per_page})`, resetting to page 1 on change. (Pagination itself is shared/SYSTEM — untouched.)
- **Evidence:** `after-orders-desktop.png` ("Rows per page 20"); live: changed to 10 in verification (`after-orders-actions-desktop.png`).

### C4 (i) — DONE: row-level quick status action
- Rows had only "View". Each row now also shows its next legal transition (never Cancel — destructive, stays on the detail page) via a per-row `RowQuickAction` component using `useOrderTransition` / `POST /api/admin/orders/{id}/transition`, with a destructive toast on failure. Labels reuse `transitionLabels` (moved from `order-ui.tsx` into `src/modules/merchant/contracts.ts` so the preview dialog can share them).
- **Evidence:** `after-orders-desktop.png` ("Mark shipped" / "Confirm" / "Mark delivered" per row). Live: clicked "Confirm" on the pending row → `POST /api/admin/orders/HD26-00007/transition` captured.

### C5 (i) — DONE: order quick-preview modal
- **New component** `src/modules/orders/components/order-quick-view.tsx`: eye icon per row (desktop table + mobile card) opens a centered Dialog with status, customer, line items, totals, the same next-step action (C4 reuse), and "Open full order". Data via `ordersService.get(id)` (`useOrder`, disabled until an id is set).
- **Evidence:** `after-quick-preview-desktop.png` (modal with items + "Mark shipped" + "Open full order").

## 5. Per-page audit notes (all pages visited live, desktop + mobile)

| Page | Verdict |
|---|---|
| Dashboard `(dashboard)/page.tsx` | Fixed F1/F5, B2/B4/B5 (§1–2). B3(i) verified rendering. No horizontal overflow (1440). |
| Orders list | Fixed C2/C4/C5 (§4). Bulk bar + bulk print already present. No overflow. |
| Order detail `[id]` | Fixed F2/F4, D1 (§1, §3). String ids verified. Timeline copy fixed. No overflow. |
| Order print | Fixed F8. Packing + invoice docs render for string and numeric ids. |
| Fulfillment | Renders correctly; 4 operator cards are raw-JSON "API console" style — a UX gap, not a CSS bug; not redesigned (product decision). Shipment creation there stays raw JSON; the composed form lives on the order page (D1). |
| Finance | Renders correctly (reconciliation table, invoice ops, credit memos). No bug found. |
| Gift cards | Fixed F7 (expiry date). Otherwise clean. |
| Subscriptions | Fixed F7 (next-billing date). Metric cards + tables clean. |
| B2B | Fixed F6. Tabs + vendors table clean (`min-w-[640px]` inside overflow-x-auto is correct). |
| Operations | Renders correctly (alerts, reconciliation, maintenance, ops table). No bug found. |
| Action Center | Fixed F3. Items render; per-row "Open orders" links every action type to /orders (also true for the low-stock row) — the payload carries no per-action target, so no better link exists; noted, not changed. |
| Campaigns | Clean (safety-limits form, validation). No bug found. |
| Flash sales | Clean. "Create sale" is disabled until dates are set (validation, not a bug). |
| Reporting | Clean structure; insights empty state shown because the probe's insights endpoint returned the generic empty mock — mock artifact, not a product bug. |
| Commerce | Clean (9 tabs, empty states). Sidebar truncates "Commerce manageme…" (shared shell, minor). |
| Users (`/users`, customers UI) | Renders correctly (table, filters, Export, Create User). No bug found. |

**Mobile (390×844):** after-shots captured in the mobile pass (`after-mobile-*-mobile.png`, report `after-mobile-report-mobile.json`; all 19 pages visited, `hOverflow: false` everywhere). The orders list uses the mobile card layout with the new eye icon + quick action on each card; the drawer is full-width with the 4 tabs wrapping to 2 rows and no horizontal overflow (`scrollWidth == innerWidth`, verified on the detail page and with the drawer open: `after-mobile-drawer-shipment-tab-mobile.png`). Tables on Finance/Subscriptions/Operations are wider than 390px but sit inside `overflow-x-auto` cards (document does not scroll) — intended behavior, not a bug. The B2B tab row clips the "Orders" tab half off at the right edge with no scroll affordance (the row scrolls, but nothing signals it) — minor, noted. One shared-shell note: the global `@media (max-width:640px) { button, [role="button"], a { min-height: 2.75rem } }` rule in `globals.css` (SYSTEM-owned) forces 44px on all buttons/links — it did not break the audited pages at 390px, but it is the reason compact controls (tabs, pagination) render tall on mobile; flagged for SYSTEM, not changed here. The floating avatar circle overlaps content at the viewport's bottom-left on mobile too (same shared-shell issue as §7.4).

## 6. Gaps NOT built (exact missing piece)

| Item | Missing piece |
|---|---|
| B1 period picker (Today/Week/Year/custom) | BI API accepts only 7d/30d/90d |
| B3(ii) Total Unpaid Invoices | No unpaid-total aggregate endpoint |
| B4(ii) previous-year compare | BI range the API does not offer |
| B4(ii) server-side large CSV export | Backend export job endpoint |
| B4 reorder (drag) | No dnd library in use; product decision |
| B5(ii) persisted per-user dismiss | No dismiss endpoint |
| D2 order edits (items/addresses/payment/fees) | No PUT/PATCH order route in the backend |
| Users/Products stat-card deltas (B2 remainder) | BI sales block has no user/product change % |
| C1 saved filter views, C3 product bulk edit, C6 export formats, E1–E3 header/2FA, F1–F4 customers/GDPR/impersonation, G1–G5 redesign | Out of scope for this round / need backend or a user decision (per benchmark brief) |
| Order totals currency | Order pages render `formatCurrency(total)` defaulting to USD while the store scope is VND; the order payload carries no currency field, and no scope-currency hook exists to read it from. Noted, not fixed (needs a scope-currency source). |

## 7. Findings for other workers / the user (not mine to fix)

**SYSTEM worker (shared shell/components) — verified live:**
1. **CapabilityGate flashes a false "read-only" banner on every full reload.** `src/components/capability-gate.tsx` renders `<PermissionState/>` whenever `user` is null, but after a reload the access token is memory-only, so the user is null until the refresh+me exchange completes. A real admin reloading `/orders` briefly sees "You have read-only access to this section" and a Dashboard-only sidebar before the session restores. The gate should render a loading state while `isLoading`. Same root cause collapses the sidebar (`src/layouts/sidebar.tsx`). Evidence: every `before-orders-desktop.png` taken before the restore-wait existed.
2. **Header search input wraps to 2 lines at 1440px** (`src/layouts/header.tsx`): the search box is too narrow next to the breadcrumb + scope switcher; visible on almost every page.
3. **Breadcrumb wraps mid-identifier** ("Dashboard > Orders HD26 / 00006", "Action / center", "Flash / sales") — the breadcrumb has no wrapping protection for long segments.
4. **Sidebar "Logout" overlapped by the avatar circle** (bottom-left, every page).
5. **Broken logo on every page:** `<img src="/logo.svg">` bypasses `basePath` (`/admin`); `/logo.svg` 404s (probe `brokenImgs` on every page), `/admin/logo.svg` would work. Same pattern on the login page (alt text "Siro / Admin" stacked in the card).
6. **StatusBadge label map is missing common statuses** (`src/components/status-badge.tsx:7-37`): `shipped`, `delivered`, `confirmed`, `support` (and others) fall through to the raw lowercase string with a gray "secondary" variant, while `pending`/`processing` render capitalized amber. Visible on the orders list ("shipped" lowercase gray) and users table ("support" lowercase gray).
7. **Login page native submit leaks credentials into the URL:** the form has no `method`/`action`, so a pre-hydration submit does a native GET to `/admin/login?email=…&password=…` (observed once during probing). Auth area — needs the auth owner.
8. **Existing admin e2e is broken at 09246f5:** `apps/admin/e2e/auth.spec.ts` does `page.goto("/login")` / `"/"` (404 under the unconditional `basePath: "/admin"` in `next.config.ts:52`) and mocks `**/api/auth/login` while `authService.login` posts to `/api/admin/auth/login`. The whole suite presumably fails the same way.

**Backend / product notes:**
9. `ordersService.update` + `useUpdateOrder` (`PUT /api/orders/{id}`) are dead against the current backend — no such route exists (see D2). Either add the route or remove the client.
10. The fulfillment workspace's raw-JSON operator cards and the shipment JSON form are functional but read as an API console; the composed alternative now exists on the order page (D1), not on the fulfillment page.

## 8. Rig notes (for the parent)

- **No backend on the rig** — all live verification used Playwright route mocks shaped from the admin's own service types and backend route contracts. No screenshot was faked: every before/after pair is a real Chromium render.
- **Auth/session restore:** after a full reload the access token is memory-only, so the session restores via refresh+me; probes must wait for the sidebar's "Orders" link before screenshotting, or pages render the PermissionState. The desktop probe's `waitForRestore` handles this; the spec's interactions section initially lacked it and timed out once.
- **Box pressure:** 7.9 GB RAM shared with other workers' dev servers. Two OOM kills during this round (one Chromium, one next-server) and two runtime restarts; the dev server on 3101 had to be restarted 3× (last restart via `setsid nohup … & disown`). Never run `tsc` concurrently with a browser probe. Vitest 4-files-at-once fails to start fork workers on this box; run one file at a time with `--maxWorkers=1`.
- **Probe scripts are scratch** (`apps/admin/e2e/ui-audit-sales.spec.ts`, `debug-*.cjs`, `reshoot-before.cjs`, `verify-after.cjs`) — deleted before commit; only the report and product changes are committed.
- **Commits:** (a) bug fixes + (b)/(d)/(c) gap fixes, `fix(admin): …` style, on `fix/admin-ui-sales`. No push, no PR (per brief).
