# Admin UI audit + fix — ASSEMBLY REPORT

- **Branch:** `assembly/admin-ui-audit` — head **`436cb1c`** (`fix(admin): assembly fixups for merged admin UI audit`)
- **Base:** origin/main `09246f5` (Merge PR #13, audit tickets) — main had not moved at last fetch.
- **Merges (in order, all clean, ZERO conflicts, ZERO files touched by more than one lane):**
  `fix/admin-ui-sales` (`156f42f`), `fix/admin-ui-catalog` (`38bf69d`), `fix/admin-ui-system` (`b8815a3`), + assembly fixups (`436cb1c`).
- **Scope:** `apps/admin/` only (+ root `package-lock.json` for the `xlsx` dep, + 3 area reports). No `backend/`, no storefront, no `catalog.json`.
- **Diff vs base:** 74 files, **+2292/−193**.
- **NO push, NO PR** — parent's call after this report.
- (Note: `ASSEMBLY-REPORT.md` in this worktree is the audit-tickets round's
  report, merged into main via PR #13. This file is the admin-UI round's
  report; the old file was left untouched.)

## Gates on the merged tree (run by the assembler, not trusted from workers)

| Gate | Command (from `apps/admin/`) | Result |
|---|---|---|
| tsc | `npx tsc --noEmit` | **exit 0** |
| Full vitest | `npx vitest run --maxWorkers=1` | **102 files, 655 tests, ALL PASS, exit 0** |
| Build | `npm run build` | **exit 0** — compiled in 35.5s, 46/46 static pages |
| Browser | real Chromium 1440 + 390, mocked API, dev server port 3105 | see below |

Note on the first build failure: `next build` initially failed with Turbopack
"Could not find the Next.js package" because the assembly worktree's
`node_modules` were symlinks to the catalog worktree (outside Turbopack's
workspace root). Fixed by running `npm install` in the assembly worktree
(real `node_modules`, `git status` clean — the lock was unchanged). This is a
rig artifact, not a code problem; the catalog worker's own build passed the
same way on their worktree.

## Assembly fixups (commit 436cb1c) — the merged tree initially FAILED vitest

First full-suite run on the merged tree: **6 files failed, 13 tests failed /
642 passed**. All 13 traced to 4 round-caused root causes; all fixed at
assembly (7 files, +9/−9):

1. **B4 `useSearchParams` in `OrderList` + stale `next/navigation` mocks**
   (`order-ui.tsx:58`). `admin-qc` (7 tests) mocked `next/navigation`
   without `useSearchParams`; `dashboard-orders-detail` (2 tests) uses the
   real module, which returns `null` outside App Router context, so
   `searchParams.get("status")` threw. Worse, the throw left
   `mockImplementationOnce`/`mockResolvedValueOnce` entries unconsumed, which
   leaked into the next tests and made the OrderDetail tests fail with a
   stuck "Loading order" skeleton / "Order #undefined" — a cascade, not 7
   independent bugs.
   - Fix (production, real bug): `searchParams?.get("status") ?? ""` in
     `order-ui.tsx`; same null-guard on `orders/print/page.tsx` (`params?.get`),
     which has the identical hazard (pre-existing, no test covers it).
   - Fix (test): added `useSearchParams: () => new URLSearchParams()` and
     `replace: vi.fn()` to the `admin-qc` router mock (also covers F16's
     `router.replace` in `products/page.tsx`, which the catalog-search test
     hit).
2. **F16 URL-sync + C1 QuickFilters second textbox.** Two tests used bare
   `getByRole("textbox")`; the QuickFilters "Name this filter…" input is a
   second textbox on list pages. Fix (test): disambiguate with
   `{ name: /search/i }` in `admin-qc` and `catalog-merchandising`.
3. **B4 added 2 widgets (pulse, inbox).** `dashboard-widgets` expected 6.
   Fix (test): `toBe(8)`.
4. **F1 `normalizeDashboardBi` validation.** `services-contracts-extended`
   mocked a BI payload `{ range: "30d" }` with no `funnel`/`ops`; the new
   validator throws. Fix (test): mock now carries `funnel: {}, ops: {}`.
5. **F12 (Tax for admin) REVERTED at assembly.** The system worker added
   `"finance"` to the frontend `ROLE_CAPABILITIES.admin`, which broke the
   parity test `permissions.test.ts` ("exports the exact backend capability
   map"). Decision: revert, don't weaken the test. Evidence the frontend
   change was dead in production: `backend/app/Role.php` `CAPABILITIES[admin]`
   still omits `finance`, and `canOperateMerchant` prefers a present server
   `permissions` array over the frontend map — a real backend admin stays
   blocked on `/admin/tax` either way. Tax-for-admin is listed below as a
   backend gap (one-word change), NOT fixed in this round. The merged tree's
   `/admin/tax` screenshot confirms the admin still sees the read-only
   banner (`before-desktop-tax.png`).

## Browser pass on the merged tree (port 3105, mocked API, real Chromium)

Screenshots: `~/workspace/siro-commerce/ui-audit-shots/admin-assembly/`
(91 PNGs; probe scripts `probe.mjs`, `probe-catalog.mjs`, `probe-sales.mjs`,
`probe-interactions.mjs`, `probe-f16.mjs` in the same dir).

- **System probe, desktop 1440:** 20/20 pages ok, no horizontal overflow,
  no console errors (dashboard, settings, configuration, extensions ×2,
  storefront ×3, users ×3, profile, search-seo, tax, pickup-points,
  ai-copilot, admin-workbench, parity, launch).
- **System probe, mobile 390:** 20/20 pages ok, `scrollW` = 390 everywhere,
  no overflow, no console errors.
- **Catalog probe, desktop 1440:** 9/9 pages, overflow 0, tables wrap
  correctly (`wrapScrolls: false`), `imgsBroken` 0/1 except product-detail
  2/3 (the intentional missing-image fixture + video poster — fallback
  renders; see F10).
- **Catalog probe, mobile 390:** 9/9 pages, `docW` = 390 everywhere.
  Per-element overflow counts (99–536) are elements inside horizontally
  scrolling wrappers (`wrapScrolls: true` on the tables) — by design, not
  document overflow. Viewed `after-product-detail-mobile.png`:
  form freed from the scroll box, fields fit, no layout breakage.
- **Interactions (verified live, not just screenshotted):**
  - **E1 bell:** opens, badge 5, 5 real events (order.placed/paid/shipped,
    inventory.low_stock, customer.created) + Action Center buckets
    (Urgent "Failed order HD26-00007 needs rescue", 2× Important, Growth).
    Footnote in the UI itself: no mark-as-read yet (no endpoint).
  - **Orders list:** renders 3 rows with per-row quick actions
    (Confirm / Start processing / Mark shipped), Eye preview (C5 dialog
    opens), bulk bar, rows-per-page 20, dates "Nov 28, 2026, 10:00 AM".
  - **Order detail:** "Order #HD26-00006", buyer@example.test, Blue shirt
    Qty 2, $129,500.00, Total $1,250,000.00, stripe pay-1 captured;
    timeline labels only the current stage "Current order status".
  - **D1 drawer + shipment:** "Order actions" → drawer → Shipment tab →
    filled VN / "1 Le Loi, District 1" / 500g → **"Shipment shp-77
    created. Tracking TRK123."**
  - **F16:** products page 2 — URL stays `/admin/products?page=2`,
    Product 11 stays visible after settling. No snap-back.
  - **Mobile:** dashboard / orders / detail all `docW` 390.
  - **Console errors across all interaction runs: none.**
- **Sales diagnostics (JSON):** S1 no read-only flash before session
  restore; S4 avatar overlap is the Next.js dev-tools button, not an app
  bug; S5 logo loads (no 404s); F6 search trigger one line; S6 distinct
  status badges; F11 login form `method="post"`, submit disabled until
  hydrated.

## Viewed by the assembler (own eyes, merged tree)

`after-dashboard-desktop.png` (stat deltas +11.4% orders / +10.2% revenue,
Business pulse with 7d/30d/90d + sales/funnel/ops blocks), `after-orders-
desktop.png`, `after-order-detail-desktop.png`, `after-products-desktop.png`
(Quick Filters panel + Export XLSX visible, stock-0 red badges),
`after-product-detail-mobile.png`, `after-dashboard-mobile.png`,
`after-bell-open-desktop.png`, `after-order-drawer-shipment-desktop.png`,
`before-desktop-tax.png` (read-only banner for admin).

## Per-area status (worker claim → assembly verdict)

### Sales ops — `fix/admin-ui-sales` (16 files, +642/−67)
- **F1 CRITICAL — VERIFIED FIXED + gate-hardened.** Degraded BI payload
  crashed the whole dashboard; `normalizeDashboardBi()` now validates
  `funnel`/`ops` and throws a validation error surfaced as the "Business
  pulse unavailable" empty state with Retry. Assembly note: the validator
  broke 1 contract test; fixed by giving the mock a realistic payload.
- **F2/F3/F4/F5/F6/F7/F8 — VERIFIED** in code + live (timeline copy,
  duplicate link removed, `text-link` class, "-₫0", B2B label, ISO dates,
  print docs). Timeline copy visible in the detail screenshot.
- **B2 stat-card deltas — VERIFIED** (mechanism live; the exact % depends
  on the BI payload: +11.4%/+10.2% in the assembly mock).
- **B5 Home inbox "Needs attention" — VERIFIED** (renders in the bell /
  Action Center buckets).
- **B4 deep links + show/hide widgets — VERIFIED** (deep-link `?status=`
  code + widget toggles; `useSearchParams` null-guard added at assembly).
- **D1 order drawer Shipment/Fulfillment — VERIFIED LIVE** (shipment
  created end-to-end, see above; Fulfillment per-line form replaces the
  old Lines-JSON prefill bug).
- **C2 rows-per-page, C4 per-row quick action, C5 quick preview — VERIFIED
  LIVE** (all visible/clicked in the browser pass).
- **Order detail on string ids — VERIFIED** (HD26-00006 renders; the
  earlier NaN bug is gone).
- **Customers UI (`/users`) clean; POS NOT_FOUND (unchanged).**

### Catalog — `fix/admin-ui-catalog` (21 files, +935/−53)
- **F1–F15 — VERIFIED** in code + live (duplicated subtitles, Lifecycle
  column, stock-0 red badge, media fallbacks + video controls, detail form
  freed from 60vh scroll box, media/products mobile overflow docW→390,
  premature inventory validation, phantom-dirty dialog via
  `setValueAs: emptyToUndefined`).
- **F16 pagination snap-back — VERIFIED LIVE** (page 2 stays page 2).
- **C1 Quick Filters — VERIFIED LIVE** (panel renders on all 5 lists,
  reuses Workbench saved-views endpoint).
- **C2 per-page 10–50 + typed jump — VERIFIED LIVE** (jump input is
  `type="number"`; per-page selector on orders too).
- **C6 XLSX export — VERIFIED** by the worker (real downloaded
  `products-2026-11-30.xlsx`, 18,704 B, valid OOXML); Export XLSX button
  visible in the products screenshot.
- **Build passed on the worker's tree (46/46 pages) and again on the
  merged tree.**

### System — `fix/admin-ui-system` (34 files, +709/−67)
- **F1–F4 degraded-envelope crashes — VERIFIED** in code (configuration
  `Array.prototype.values` trap, extensions unguarded `.length`, launch
  `.find` + `providers.payment.provider`, theme-card `tags`).
- **F5 breadcrumb decode/truncate — VERIFIED LIVE** (HD26-00006 keeps
  hyphens in the detail breadcrumb).
- **F6/F7/F8/F9/F10/F13 — VERIFIED** in code + live (search trigger one
  line, duplicate PageHeader descriptions, duplicate "Password" labels
  with new locale keys, pickup-points errors, parity `JSON.parse`,
  `<p><Badge>` hydration error).
- **F11 login pre-hydration leak — VERIFIED LIVE** (`method="post"`,
  submit disabled until hydrated; diag JSON + login screenshot).
- **F12 Tax for admin — REVERTED at assembly** (see above). Frontend-only
  half; backend half still missing.
- **F14 mobile header overflow — VERIFIED** (20/20 pages `innerWidth` =
  `scrollWidth` = 390 in the system worker's run; confirmed again on the
  merged tree: 20/20 mobile pages at 390).
- **E1 bell — VERIFIED LIVE** (see above). **E2 Visit Shop link — built**
  (`https://ecommerce.sirophp.com`, `_blank`). **N8 global search — verified**
  (catalog/orders/customers, not categories).

### Benchmark — `benchmark-admin` (research only, no code)
- Live Bagisto demo was NOT entered (VM Chromium cannot reach the public
  web; the demo now requires email + business type + country + WhatsApp +
  emailed code; no user inbox available). Docs-based fallback, all
  screenshots verified real PNGs. One upstream mislabel caught: Bagisto's
  published shipment-creation image is byte-identical to its refund image
  (shipment slide-over visual NOT_VERIFIED).
- Biggest finding stands: several A/B gaps were already closed at
  `09246f5` (operational dashboard widgets in BusinessPulse, export-all-
  matching, bulk transitions/print, order-detail NaN fix). The remaining
  gaps fixed in this round are B2/B4/B5/D1/C1/C2/C6/E1/E2 above.

## Deliberately left out / needs a user decision

Backend or product decisions — NOT built silently, per the brief:

1. **F12 backend half (Tax for admin).** Exact missing piece: add
   `"finance"` to `CAPABILITIES["admin"]` in `backend/app/Role.php`
   (one word). Frontend parity test guards this; do not change the test
   to bless the drift.
2. **C3 bulk edit (products).** No bulk-products endpoint exists.
3. **D2 order edits.** No PUT/PATCH order route; `ordersService.update`
   is dead code.
4. **B1 period picker** (dashboard date-range picker) — not built.
5. **B3(ii) unpaid-invoice total; B4(ii) prev-year compare + server CSV;
   B4 drag reorder; B5(ii) persisted dismiss; Users/Products stat-card
   deltas** — no BI source for these.
6. **C1 per-list saved-filters API** — Quick Filters reuses the Workbench
   saved-views endpoint; a per-list API would be new backend.
7. **F1–F4 customers/GDPR/impersonation** (from the benchmark's
   customer-area findings) — not in any lane's scope.
8. **G1–G5 redesign items** (visual redesign, not bugs) — listed in the
   benchmark report, not built.
9. **P1 channel-default.** Backend has `GET /api/admin/stores` + channels
   endpoints and `fe1.service.ts` `stores()`/`storeChannels()`, but
   nothing calls them and there is no `is_default` concept anywhere.
   Needs a backend default flag or a UI-picks-first decision.
10. **GDPR RV-06 — STILL PENDING LEGAL SIGN-OFF** (unchanged by this
    round).
11. **Admin e2e broken at base** (wrong paths + wrong login endpoint) —
    do not rely on it; the mocked-browser rig above is the verification
    used instead.
12. **F15b dead "Discard unsaved changes?" confirm trap** (Radix
    `pointer-events: none` on body portal — mouse/Escape-dead),
    **mobile checkbox pills** (`globals.css:157-159` mobile min-height vs
    Radix Checkbox `h-4 w-4`), **SearchInput `onChange` ref footgun**
    (durable fix: hold `onChange` in a ref) — shared root causes flagged
    by the catalog worker, touched by no lane (no lane owned
    `search-input.tsx`, `globals.css`, or `confirm-dialog.tsx`). All three
    are one-line-ish fixes; left for a follow-up because they sit in
    shared files outside the three lanes.
13. **Hydration mismatch console error** — observed in the catalog probe
    runs (2 entries, both viewports). Per-page attribution on the merged
    tree: login, dashboard, products, product-detail, categories,
    inventory, media, tags, vendors, pages, posts — ALL CLEAN, no console
    errors. Most likely cause is the probe filling the login form before
    hydration finished (the fills get reset by hydration — the same timing
    that broke the catalog probe's first login attempt). Root cause
    NOT_PROVEN; no visible breakage on any page; no action taken.

## Honest limits of this verification

- **Mocked backend only.** No real backend on the rig (API base is
  `http://localhost:8090`, nothing listens there). Every live check above
  runs against route mocks with realistic payloads. Real-backend behavior
  (especially F12 and the BI payload shape) is NOT proven here.
- **M2/M3 true two-process races NOT reproduced** (audit tickets); **M1
  mint-retry branch only null-path proven** (from the audit-tickets round,
  unchanged).
- **Totals render as major units** (`$1,250,000.00` for mock total
  1250000) — pre-existing formatter behavior, mock-data artifact, not
  changed by this round. If the backend returns minor units, the display
  is wrong in production too; worth one check against the real API.
- **Bell "View all"** navigates to `/parity` (existing route), and
  mark-as-read is not built (no endpoint) — the UI says so itself.
- **Rig notes:** the dev server died once mid-pass (restarted, no impact);
  probes must wait for hydration before filling the login form (F11);
  Playwright `*` does not cross `/` in route patterns (mock-pattern
  lesson — cost one debug round).
