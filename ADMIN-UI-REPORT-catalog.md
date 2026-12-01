# Admin UI Audit — CATALOG area

- **Base:** origin/main `09246f5` ("Merge pull request #13"), verified 30 Nov 2026.
- **Branch:** `fix/admin-ui-catalog` (worktree `~/workspace/siro-commerce/worktrees/admin-ui-catalog`).
- **Scope:** `apps/admin/src/app/(dashboard)/` — products (+ `[id]`), categories, inventory, media, tags, vendors, pages, posts; their module components and hooks. Shared shell files (`src/layouts/*`, `src/components/ui/*`, shared `src/components/*`, `globals.css`, `tailwind.config.ts`) belong to the SYSTEM worker — not touched; shared root causes are reported in §5.
- **Rig:** real Chromium (Playwright 1.63.0) via `~/workspace/siro-commerce/ui-audit-shots/admin-catalog/_probe.mjs` (mock backend, BASE `http://127.0.0.1:3103`; dev server on port 3103 because 3102 was taken by the theme-audit storefront). Desktop 1440, mobile 390. Evidence (not committed) in `~/workspace/siro-commerce/ui-audit-shots/admin-catalog/`.
- **Gates (final code):** `npx tsc --noEmit` exit 0; related vitest 8 files / 51 tests all pass.
- **Status:** part (a) bug fixes — done, verified, committed. Part (c) datagrid upgrades (benchmark C1/C2/C6) follow on the same branch; this report will be extended then.

## Measurement summary

| Page | Before desktop docW | Before mobile docW | After2 desktop docW | After2 mobile docW |
|---|---|---|---|---|
| products | 1440 | 462 | 1440 | **390** |
| product detail | 1440 | 410 | 1440 | **390** |
| categories | 1440 | 390 | 1440 | 390 |
| inventory | 1440 | 390 | 1440 | 390 |
| media | 1440 | 672 | 1440 | **390** |
| tags | 1440 | 390 | 1440 | 390 |
| vendors | 1440 | 390 | 1440 | 390 |
| pages | 1440 | 390 | 1440 | 390 |
| posts | 1440 | 390 | 1440 | 390 (recheck; after2 run hit a transient 240 s goto timeout, re-verified separately) |

All pages: `h1EqualsSubtitle: false` after (F1 fixed everywhere). Products table now fits its wrapper exactly: `tableW 1150 / wrapW 1150, wrapScrolls: false` (was 1174/1150, scrolling). Media broken images `1/6` after = the sidebar logo only (F5, shared). After2 probe: **0 extras failures** (the desktop products extras failed 3/3 before F15 was fixed).

## 1. Products list — `products/page.tsx`

### F1 — Duplicated page subtitle
- **Bug:** H1 "Products" followed by a muted paragraph also reading "Products".
- **Root cause:** page passed `description={t("products.title")}` to shared `PageHeader`, which renders H1 + description paragraph. No description keys exist in `src/locales/en.ts`.
- **Fix:** `products/page.tsx` — description → `"Manage your product catalog, pricing and stock."` Same fix applied to categories ("Organize products into categories for browsing and filtering."), tags ("Labels that group products and posts across the storefront."), posts ("Write and publish journal posts for the storefront.").
- **Evidence:** before `before-products-desktop.png` (`h1EqualsSubtitle: true`) → after2 `after2-products-desktop.png` (`false`).

### F14 — Mobile horizontal overflow, PageHeader action row
- **Bug:** mobile `docW 462` vs viewport 390.
- **Root cause:** shared `PageHeader` wraps children in `<div class="flex items-center gap-2">` with no `flex-wrap`; the three buttons (Export CSV / Import CSV / Create Product) measured ~402–460 px.
- **Fix (in-area):** `products/page.tsx` — the three buttons wrapped in a single `<div className="flex flex-wrap items-center gap-2">` child. Buttons now wrap to two lines on mobile.
- **Evidence:** `after2-products-mobile.png` (buttons wrapped, all visible).

### F14b — Mobile overflow, Category filter `<select>` (found during after-pass)
- **Bug:** after the F14 fix, mobile `docW` only fell to 438: the Category filter `<select>` extended to x=438.
- **Root cause:** `products/page.tsx:117` — the `<select>` had no width cap; Chromium sizes a native select to its longest option, and the fixture category is named "Apparel & Accessories With A Very Long Category Name" (~420 px). Any real long category name does the same.
- **Fix:** `products/page.tsx:117` — select className gains `w-full max-w-56` (224 px cap; dropdown still lists full names).
- **Evidence:** `after2-products-mobile.png` — Status + Category selects sit side by side on one row; `after2-report.json` products-mobile `docW 390`.

### F6 — Product table hides lifecycle status
- **Bug:** table columns were name/SKU/vendor/price/stock/is_active/created_at/actions; lifecycle `status` (draft/scheduled/published/archived) was never shown although the filter filters by it. "Leather Journal" (scheduled, Active) looked identical to published; "Plate Set" (archived, Inactive) identical to "Vase" (draft, Inactive).
- **Root cause:** `product-table.tsx` had no status column.
- **Fix:** `product-table.tsx` — new `status` accessor column "Lifecycle" (`enableSorting: false` — backend sort-by-status NOT confirmed, so no sorting) with `Badge` mapping published→success, scheduled→warning, draft→secondary, archived→outline. (Shared `StatusBadge` maps draft/scheduled to fallback grey, so `Badge` is used directly; shared file not edited.)
- **Evidence:** `after2-products-desktop.png` — Lifecycle badges read published green, draft grey, archived white-outline, scheduled amber.

### F7 — Zero stock without threshold reads as healthy
- **Bug:** stock badge logic `min && stock<=min ? destructive : stock===0 ? secondary : success` — "Leather Journal" stock 0 / min null rendered neutral grey.
- **Root cause:** `product-table.tsx` stock badge expression.
- **Fix:** `product-table.tsx` — stock badge now `stock === 0 || (min != null && stock <= min) ? "destructive" : "success"`. Leather Journal stock 0 now red.
- **Evidence:** `after2-products-desktop.png`.

### Table fit tweak
- **Observation:** after adding the Lifecycle column the table measured `tableW 1174 / wrapW 1150` (`wrapScrolls: true`, 24 px overflow, no visible scrollbar chrome).
- **Fix:** `product-table.tsx:103` — name cell `max-w-[200px]` → `max-w-[176px]`, reclaiming 24 px.
- **Evidence:** `after2-report.json` products-desktop `tableW 1150 / wrapW 1150, wrapScrolls: false`. Also fixed the empty-state description (`t("products.title")` → "No products match the current filters.").

### F2 — Duplicated dialog description
- **Bug:** create dialog showed "Create Product" bold, then "Create Product" again below it.
- **Root cause:** `product-form-dialog.tsx` set `DialogTitle` AND `DialogDescription` to the same `t("products.edit"/"products.create")`.
- **Fix:** `product-form-dialog.tsx` — DialogDescription → create: "Add a new product to the catalog." / edit: "Update the product's details, pricing and stock."
- **Evidence:** `after2-products-create-dialog-desktop.png`.

## 2. Product detail — `products/[id]/page.tsx`, `product-detail.tsx`, `product-form.tsx`

### F11 — Edit form trapped in a 60vh scroll box (biggest bug)
- **Bug:** on the detail page only Name/SKU/Description/Short Description + the clipped tops of the Price row were visible; Price/Compare-at/Cost/Stock/Category/Vendor/switches/Save were hidden inside an inner scroll region — no Save button visible anywhere on the page. Worse on mobile (only Name/SKU/Description visible).
- **Root cause:** `product-form.tsx:78` hard-coded `<form className="space-y-4 max-h-[60vh] overflow-y-auto pr-2">` — designed for the dialog, but the SAME form is reused on the detail page (`product-detail.tsx:55`).
- **Fix:** `product-form.tsx` — new `scrollable?: boolean` prop (default `true`, preserves dialog behavior); form className is now `scrollable ? "space-y-4 max-h-[60vh] overflow-y-auto pr-2" : "space-y-4"`; `product-detail.tsx` passes `scrollable={false}`.
- **Evidence:** `after2-product-detail-desktop-full.png` — the whole form renders in normal page flow, Save button visible bottom-right; `after2-product-detail-mobile-full.png` likewise; detail mobile `docW 390`.

### F3 — Product form duplicate label
- **Bug:** "stock" and "stock_min" inputs both labelled `t("products.stock")`.
- **Fix:** `product-form.tsx` — stock_min label → "Minimum stock".
- **Evidence:** `after2-product-detail-desktop-full.png` ("Stock" / "Minimum stock").

### F4 — Product form grid
- **Bug:** dimensions grid `sm:grid-cols-3` with FOUR fields (weight/width/height/length — length orphaned on row 2); switches row (`flex items-center gap-6`, Active/Featured/Preorder/Min tier) had no `flex-wrap` — mobile overflow risk.
- **Fix:** `product-form.tsx` — dimensions grid → `sm:grid-cols-2 lg:grid-cols-4`; switches row → `flex flex-wrap items-center gap-6`.
- **Evidence:** `after2-product-detail-desktop-full.png` — Weight/Width/Height/Length in one 4-column row; switches on one wrapping row.

### F15 — Create/Edit dialog is phantom-dirty on mount (dialog cannot be closed by ×)
- **Bug (live-verified):** opening Create Product (or Edit) and clicking × on the PRISTINE form opened "Discard unsaved changes?" instead of closing. Escape did not close it either, and the underlying page stayed covered — the desktop probe's products extras failed 3/3 times on the subsequent "Import CSV" click (240 s timeout).
- **Root cause (proven by instrumentation, after a wrong first hypothesis — see below):** `react-hook-form`'s `isDirty` is `!deepEqual(liveValues, defaultValues)`. The seven optional number fields (`compare_price`, `cost_price`, `stock_min`, `weight`, `width`, `height`, `length`) have default `undefined`, but `register()` syncs the empty input's DOM value `""` into the live values on mount. `"" !== undefined` → the form reads as dirty on mount. Proven live: instrumented `watch()` showed identical values across the false→true flip (only the `undefined`-vs-`""` fields differ from defaults, and `JSON.stringify` omits `undefined`); a `setValue` wrapper logged ZERO `setValue` calls on mount; `dirtyFields` stayed `{}` (the dirty flag comes from the whole-form deepEqual, not a field change).
- **Wrong first hypothesis (corrected):** I first suspected Tiptap's `onUpdate` firing on mount with `"<p></p>"` vs default `""`. Instrumentation proved it false — the description `onChange` NEVER fires on mount. The tiptap guard below is kept only as defensive normalization, not as the fix.
- **Fix:** `product-form.tsx` — module-level `emptyToUndefined = (value: string) => (value === "" ? undefined : Number(value))`, applied as `setValueAs` on the seven optional number `register()` calls. Empty inputs now store `undefined` (matching the default) and real input stores a number. Side benefit: empty optional numbers now submit as `undefined` instead of `""` (previously `z.coerce.number()` turned `""` into `0`, which could fail the `compare_price >= price` refine on create).
- **Defensive (not the fix):** the description `onChange` normalizes `"<p></p>"` → `""` and skips `setValue` when the value is unchanged; the same guard was applied to `post-form.tsx:90` (`content`). PostForm has no number fields, so it was not phantom-dirty from this cause; the guard is harmless.
- **Evidence (live, probe harness):**
  - `_diag-close2` before fix: `AFTER-X {dialogs:3, discard:1, "Discard unsaved changes?"}` + `IMPORT CLICK FAILED: Timeout 15000ms`. After fix (`/tmp/diag-close15.log`): `AFTER-X {dialogs:1, overlays:0, discard:0}` + `IMPORT CLICK: OK`.
  - Edit flow (`/tmp/diag-close17.log`): pristine Edit dialog × → closed (`dialogs:1`); after typing "X" in Name, × → "Discard unsaved changes?" appears — real dirty detection still works.
  - After2 probe: 0 extras failures (was 3/3).
- **Remaining half of F15 — the confirm dialog itself is a trap (SHARED, see §5):** even for a genuinely dirty form, the "Discard unsaved changes?" dialog cannot be clicked or Escaped out of. That is a separate shared-component bug, not fixed here.

## 3. Categories / Tags / Posts lists

- **F1** (duplicated subtitle) fixed on all three — see §1. No other live defects found: categories table clean; tags data load verified in after2 (`tags-desktop` 5 real rows, `wrapScrolls: false`); posts clean (status filter pills, Featured Yes=blue/No=grey). Posts mobile recheck `docW 390, dup: false` (`after2-posts-mobile.png`).

## 4. Inventory — `inventory/page.tsx`

### F13 — Premature validation error
- **Bug:** the red "On-hand cannot be below reserved stock (2). No request will be sent." showed on a pristine form.
- **Root cause:** `inventory/page.tsx:41` — `belowReserved = !!item && Number.isInteger(Number(onHand)) && Number(onHand) < item.reserved` — empty input coerces via `Number("") === 0`, so `0 < 2` is true before the user types. (`adjustmentValid` on line 42 already guarded `onHand !== ""`.)
- **Fix:** `inventory/page.tsx:41` — `belowReserved` now requires `onHand !== ""`.
- **Evidence:** `after2-inventory-loaded-desktop.png` (loaded state: Variant stock table, Stock by source, Adjust/Transfer cards, Product alerts (2), Replenishment hints (2) — the "+0" hint is data, not UI). Loaded state renders; no premature error.
- **Verified non-bugs:** variant stock table, stock-by-source, alerts/hints all render; no overflow (mobile `docW 390`).

## 5. Media library — `media/page.tsx`

### F10 — Broken image shows raw browser broken-icon; video tiles are empty muted boxes
- **Bug:** a missing file rendered the browser's raw broken-image icon + alt text "Missing"; video tiles rendered as an empty muted box (`<video preload="none">`, no controls/poster/label).
- **Root cause:** `media/page.tsx` rendered `<img>` with no `onError`; `<video>` had no `controls`.
- **Fix:** `media/page.tsx` — `failedImages` state (Set of ids); a failed `<img>` falls back to a muted tile "image unavailable · {mime}"; `<video>` now has `controls`.
- **Evidence:** `after2-media-desktop.png` — broken tile reads "image unavailable · image/jpeg"; video tile shows player controls (play, 0:00, volume, fullscreen); PDF tile shows "file · application/pdf". `after2-report.json` media `imgsBroken 1/6` = sidebar logo only (F5).
- **Note:** the thin white vertical strips on some thumbs are a fixture artifact (PIL-generated images have a white line baked in ~20 px from the edge, verified by pixel scan), NOT a product bug. Fixture images were deleted before committing.

### F12 — Media grid mobile overflow
- **Bug:** mobile `docW 672` vs 390; the long title "Clay vase product shot with an extremely long title…" did not truncate.
- **Root cause:** asset `<li>` is a grid item with default `min-width: auto`; the long title with `truncate` failed to shrink, forcing the track to 631 px wide. Probe overflowTop confirmed `<li>` right edge 672.
- **Fix:** `media/page.tsx` — asset `<li>` gets `min-w-0`.
- **Evidence:** `after2-report.json` media-mobile `docW 390`; `after2-media-mobile.png`.

## 6. Vendors / Pages — no fixes needed

- **Vendors:** clean (real description, status badges with icons, 4 icon actions). Desktop table `1150/1150`, mobile `docW 390`.
- **Pages:** clean (real description, filters, Edit/Preview/Publish, status column EXISTS). Desktop `1102/1102`, mobile `docW 390`.

## 7. Shared root causes (SYSTEM worker owns — NOT fixed here, reported prominently)

### F5 — Broken logo on every page
- `/logo.svg` → 404, `/admin/logo.svg` → 200. Hardcoded absolute public-asset paths ignore `basePath: "/admin"`: `src/layouts/sidebar.tsx:32` (`<img src="/logo.svg">`), login `page.tsx:69`, register `page.tsx:71`, root layout metadata `icons: { icon: "/favicon.svg" }` (also 404). Verified live via curl + screenshots (broken-image icon next to "Siro Admin"; probe `imgsBroken=1/1` on every page is just this logo). **Fix (SYSTEM):** prefix public-asset paths with the basePath (or use `next.config` `basePath`-aware asset URLs).

### F15b — "Discard unsaved changes?" confirm dialog is a mouse + keyboard trap (SEVERE)
- **Bug (live-verified):** when the confirm opens from inside a Radix modal dialog (product/post form dialogs — the only place it is used from a modal), its Cancel/Discard buttons cannot be clicked and Escape does not close it. The user is stuck; the only way out is a page reload (or clicking through to Save, since the confirm backdrop is also click-through).
- **Root cause (measured live, `/tmp/diag-confirm.log`):** Radix's modal dialog sets inline `document.body.style.pointerEvents = "none"` and re-enables pointer events only inside its own layer. The custom `ConfirmDialog` (`src/components/confirm-dialog.tsx`) renders via `createPortal(..., document.body)` — a body child outside Radix's layer — so it inherits `pointer-events: none`: measured `bodyPE: "none", bodyStylePE: "none", outerPE: "none", btnPE: "none"`. Clicks pass through to the element below (measured hit at the Discard button's center: `DIV.tiptap ProseMirror`). Separately, Radix's FocusScope holds focus inside the main dialog (measured `activeElement` = the main dialog's × button), so the confirm's own `onKeyDown` Escape handler never fires — verified: Escape leaves the confirm open, Cancel click times out (8 s).
- **Blast radius:** `ConfirmDialog` is used in ~20 pages, but the trap only bites when it opens from inside a Radix modal dialog (product + post form dialogs in this area; any other modal-hosted usage). Page-level usages (e.g. delete confirms on inventory/media/pages lists, no modal underneath) are unaffected because `body` pointer-events is normal there.
- **Fix (SYSTEM, one line minimal):** add `pointer-events-auto` (or `style={{ pointerEvents: "auto" }}`) to the ConfirmDialog's outer `fixed inset-0 z-50` container in `src/components/confirm-dialog.tsx` — mouse Cancel/Discard then work (clicks don't need focus). Fuller fix: reimplement it as a Radix `AlertDialog` so it joins Radix's layer stack (also restores Escape/focus). **Do not fix by editing the shared file from this area.**
- **Evidence:** `diag-confirm-final.png` (confirm visibly rendered over the dimmed Edit dialog, buttons unclickable); `/tmp/diag-confirm.log` (`CONFIRM-ENV`, `AFTER-ESC` still open, `CANCEL CLICK FAILED`).

### Mobile tall-checkbox pills (cosmetic, functional)
- **Bug:** on ≤640 px viewports, table row-selection checkboxes render as tall blue-outlined pills (~16×44 px) instead of 16 px squares; desktop is correct.
- **Root cause (measured live):** shared `src/app/globals.css:157-159` — `@media (max-width: 640px) { button, [role="button"], a { min-height: 2.75rem; } }` — a touch-target rule. The Radix Checkbox is a `<button role="checkbox">` with class `h-4 w-4`; the 44 px `min-height` wins. Measured: checkbox box 16×44, computed height 44 px, class `peer h-4 w-4 shrink-0 …`.
- **Fix (SYSTEM):** scope the rule to exclude checkboxes, e.g. `button:not([role="checkbox"])`, or add a `min-h-0` override in shared `src/components/ui/checkbox.tsx`. In-area workaround (not applied): pass `className="min-h-0"` to the Checkbox in each table — deliberately NOT done, because the root cause is the global rule and the override would have to be repeated in every table.
- **Evidence:** `after2-products-mobile.png` (pills visible in the first column); `/tmp/diag-checkbox.log`.

### F16 — Shared `SearchInput` resets the page on every render (SEVERE, fixed in-area, shared footgun remains)

- **Bug (live-verified, §11):** every list passing an inline `onChange` to shared `SearchInput` could never leave page 1 — any page change was undone by the next commit. Root cause: `src/components/search-input.tsx` runs `useEffect(() => { onChange(debounced); }, [debounced, onChange])`; an inline arrow is a new identity every render, so the effect re-fires constantly and calls the parent's `setPage(1)`. Fixed in-area on all five catalog lists with stable `useCallback` search handlers.
- **Fix (SYSTEM, durable):** hold `onChange` in a ref inside `src/components/search-input.tsx` (or drop it from the effect deps) so the effect fires only when the debounced value changes. Every other list in the admin using `SearchInput` with an inline handler has the same latent bug until then.

### React hydration mismatch (observation, NOT_PROVEN root cause)
- Console error on both viewports in after2: "A tree hydrated but some attributes of the server rendered HTML didn't match the client properties…" (truncated in the report). Root cause not established — likely a server/client branch in a client component (locale/date). Noted as an observation, not a fixed bug.

## 8. Verified non-bugs / clean areas

- Tailwind IS wired and working (primary button `rgb(37, 99, 235)`, Inter font).
- Pagination meta is CORRECT (`{page, per_page, total, last_page}`; products list shows "Showing page 1 of 2 (12 total)") — but see **F16 (§11)**: clicking any page control snapped back to page 1 until the SearchInput fix; the click path is now verified working.
- Tables are internally scrollable by design (shared `DataTable` `overflow-x-auto` + `ui/table.tsx` double wrapper); no double scrollbars seen. Products table now fits without scrolling after the 24 px tweak.
- "Add option/value/variant/media" pale-blue buttons are disabled-when-empty by design (`disabled={busy || !name.trim()}` etc.) — NOT a bug.
- Created-At date wrapping to 2 lines on products/categories is the table self-fitting (do NOT "fix" with nowrap — it would widen the table).
- Booking slots form stacks on mobile; Options/Variants/Media/Booking sections render on the detail page.

## 9. Files changed (11, all in-scope)

| File | Change |
|---|---|
| `apps/admin/src/app/(dashboard)/products/page.tsx` | F1 description; F14 button wrap; F14b Category select `max-w-56` |
| `apps/admin/src/app/(dashboard)/categories/page.tsx` | F1 description |
| `apps/admin/src/app/(dashboard)/tags/page.tsx` | F1 description |
| `apps/admin/src/app/(dashboard)/posts/page.tsx` | F1 description |
| `apps/admin/src/app/(dashboard)/inventory/page.tsx` | F13 `belowReserved` requires `onHand !== ""` |
| `apps/admin/src/app/(dashboard)/media/page.tsx` | F10 broken-image fallback + video `controls`; F12 `min-w-0` on asset `<li>` |
| `apps/admin/src/modules/products/components/product-form-dialog.tsx` | F2 distinct DialogDescription |
| `apps/admin/src/modules/products/components/product-form.tsx` | F11 `scrollable` prop; F3 "Minimum stock" label; F4 grid `sm:grid-cols-2 lg:grid-cols-4` + switches `flex-wrap`; F15 `setValueAs: emptyToUndefined` on 7 optional number fields + defensive tiptap empty-HTML guard |
| `apps/admin/src/modules/products/product-detail.tsx` | F11 `scrollable={false}` |
| `apps/admin/src/modules/products/components/product-table.tsx` | F6 Lifecycle column; F7 stock-0 → destructive; empty-state copy; name cell `max-w-[176px]` |
| `apps/admin/src/modules/posts/components/post-form.tsx` | Defensive tiptap empty-HTML guard (same pattern as product-form) |

Scratch fixture images under `apps/admin/public/audit-fixtures/` were deleted before committing. No shared files touched. No push, no PR (per brief).

## 10. Open items / needs a decision

1. **F15b dead confirm (SYSTEM):** one-line `pointer-events-auto` fix in shared `src/components/confirm-dialog.tsx`, or a Radix `AlertDialog` reimplementation. Until fixed, any genuinely-dirty form close traps the user (mouse-dead, Escape-dead). The phantom-dirty fix makes the confirm rare, but it still triggers on real edits.
2. **F5 logo (SYSTEM):** basePath-aware asset paths.
3. **Checkbox pills (SYSTEM):** scope the `globals.css:158` mobile `min-height` rule.
4. **Hydration mismatch:** root cause NOT_PROVEN — needs a SYSTEM investigation (likely a server/client branch in a client component).
5. **(c) Datagrid upgrades** (benchmark C1 quick filters, C2 per-page + page jump, C6 XLSX) — DONE, see §11. The benchmark gap list is closed except C3 (noted as a gap) and the per-list saved-filters API (ii, noted).
6. **F16 pagination snap-back (this round, §11):** fixed in-area; the shared `SearchInput` footgun is reported for SYSTEM (see §7 addition).

## 11. (c) Datagrid upgrades — benchmark round (30 Nov 2026)

Source: benchmark relay + `~/workspace/siro-commerce/worktrees/benchmark-admin/ADMIN-BENCHMARK.md` (§3, §4(c)). Verification: real Chromium (Playwright) against the mock-backend rig on port 3103, same harness as (a) (`_probe.mjs` + `_diag-c*.mjs` in `~/workspace/siro-commerce/ui-audit-shots/admin-catalog/`).

### C1 — Save Filter → named Quick Filters (FIXED, verified live)

- **Gap:** no list had save-filter; the only save-filter in the app was Workbench "Saved views", hard-coded to resource `orders` + filters `{status: "pending"}`.
- **Fix (existing API only):** new area-scoped component `apps/admin/src/modules/quick-filters/quick-filters.tsx` — loads views via `adminWorkbenchService.get()` (`GET /api/v2/admin/workbench`, filtered client-side by `resource`), saves via `saveView` (`POST /api/v2/admin/workbench/views`), deletes via `deleteView`. Backend verified to accept any `resource` string (no allowlist). Renders a bordered `aria-label="Quick filters"` section under each list's filter row: saved-view chips (click to apply, active chip highlighted, × per chip for immediate delete + toast) + name input + "Save current filter" (disabled when the name is empty). Fails soft: if the workbench read fails, the section hides and the list keeps working. No `ConfirmDialog` for delete (immediate delete + toast; the Workbench page is the management UI with confirm).
- **Wired into:** products (`resource="products"`, filters `{search, status, category_id, min_price, max_price}`), categories (`{search}`), tags (`{search}`), posts (`{search, status}`), vendors (`{search, status}`). `onApply` sets each filter state + `setPage(1)`. Pages/media are out of scope (client-side filters, no server pagination) — noted, not built.
- **Verified live** (`/tmp/diag-c3.log`, `/tmp/diag-c13.log`): products — empty state "No quick filters saved yet" → set Status=draft (2 rows) → save "Draft only" → chip appears → change to published (8 rows) → click chip → back to draft (2 rows) → delete chip → gone. Categories/tags/posts/vendors — section present + chip save works on all four. Unit tests: `src/__tests__/list-controls-quick-filters.test.tsx` (7 tests, incl. resource filtering and save with empties omitted).
- **Evidence:** `c-products-quickfilters-empty.png`, `c-products-quickfilter-applied.png`, `c-{categories,tags,posts,vendors}-controls.png`.
- **Not built (ii):** per-list saved filters as a first-class API (separate endpoint per list). The Workbench endpoint is the existing-API route; a dedicated API is a backend decision, not built here.

### C2 — Per-page selector 10–50 + typed page jump (FIXED, verified live)

- **Gap:** products fixed at `per_page: 10`, no control in the UI (list params already accepted `per_page`).
- **Fix:** new area-scoped component `apps/admin/src/modules/list-controls/list-pager.tsx` (`PER_PAGE_OPTIONS = [10,20,30,40,50]`) — "Rows per page" native select + (when `lastPage >= 2`) a jump form (number input + "Go", clamps to 1..lastPage, resets draft on invalid input). Rendered under the shared `Pagination` in all four tables (kept separate because shared `Pagination` returns `null` on single-page lists, which would hide the per-page control) and on the vendors page. Pages add `perPage` state (default 10; vendors 20) + `per_page` in params + `per_page` handling in `onParamsChange` + `per_page` in the URL-sync effect where it exists (products, categories).
- **Verified live** (`/tmp/diag-c13.log`, `/tmp/diag-c11c.log`): products per-page 10→50 → 12 rows on one page, URL `?per_page=50`; jump to 2 → 2 rows, "Showing page 2 of 2 (12 total)", URL `?page=2`; jump 99 → clamped to page 2. Categories/tags/posts/vendors: per-page select + jump input present (1/1/1). Mobile products: `docW 390`, controls present. Unit tests: same file as C1 (select reports 50; jump clamps 99→2; empty jump is a no-op; jump hidden on single-page lists, per-page stays).
- **Evidence:** `c-products-pager.png`, `c-products-mobile.png`, `c-products-mobile-full.png`, `c-{categories,tags,posts,vendors}-controls.png`.

### C6 — Export formats: XLSX alongside CSV (FIXED, verified live)

- **Gap:** export of all matching rows existed client-side as CSV only (`productsService.listAll` + `downloadCsv`).
- **Fix:** `xlsx ^0.18.5` added to `apps/admin/package.json` (installed successfully — `npm install --workspace apps/admin xlsx`, "added 10 packages"; also resolved the Next version delta: worktree `node_modules` now runs Next 16.4.6, matching `package.json`). Products page gains "Export XLSX" next to "Export CSV": same `listAll` rows/columns (`ID, Name, SKU, Price, Stock, Status`) via `XLSX.utils.aoa_to_sheet` + `writeFile`. The existing bulk bar ("Export selected" + "Clear") still works.
- **Verified live** (`/tmp/diag-c5.log`): download `products-2026-11-30.xlsx` (18,704 bytes) fired; unzipped and inspected — valid OOXML, dimension `A1:F13` (header + 12 products), correct columns and real data ("Linen Shirt — Natural, Extra Long Name That Should Truncate In The Table Cell", "Green Tea Gift Set", …). Evidence: `c-products-export.xlsx`.
- **Not built (ii):** server-side export. Client-side XLSX from the same `listAll` rows is the (i) route; a server export endpoint is a backend decision.

### C3 — Product bulk edit (NOTED AS GAP, not built)

- No bulk-products endpoint exists in `backend/routes/api.php` (only bulk-orders + bulk-coupons). Multi-row bulk edit is (ii) — **not built**. Exact missing piece: a bulk-products endpoint (e.g. `POST /api/admin/products/bulk` accepting row ids + a patch) plus a bulk-action bar wired to it. Per-row edit already exists (row Edit button + dialog + `useUpdateProduct`) — nothing to build there.
- C4 (row-level quick status action) and C5 (order preview modal) belong to the SALES worker (orders list) — not touched.

### F16 — Pagination snap-back: clicking any page control reset to page 1 (PRE-EXISTING, SEVERE, FIXED in-area)

- **Bug (live-verified, found while verifying C2):** on products (and, by the same code, categories/tags/posts/vendors), clicking the shared Pagination's page-2 button, or the new ListPager jump, fetched page 2 and then snapped back to page 1: `page state: 2` → `page state: 1`, 10 rows, "Showing page 1 of 2". The page-2 response arrived (2 rows, "Silk Scarf — Botanical Print") and was discarded. The (a) round's "pagination is CORRECT" verdict covered only the meta math — the click path had never been exercised.
- **Root cause (proven by instrumentation, `/tmp/diag-c8.log`, `/tmp/diag-c12.log`):** shared `src/components/search-input.tsx` keeps a local debounced value and runs `useEffect(() => { onChange(debounced); }, [debounced, onChange])`. All five catalog lists passed an **inline** `onChange={(v) => { setSearch(v); setPage(1); }}` — a new function identity on every render — so the effect re-fired on **every render** and called `setPage(1)`. Any page change was undone by the next commit. Two wrong hypotheses were ruled out first: the URL-sync `window.history.replaceState` effect (disabled it entirely — the revert persisted, `/tmp/diag-c12.log`) and a route remount (mount log shows no unmount after the click).
- **Fix (in-area, 5 pages):** stable `useCallback` search handlers — `const handleSearchChange = useCallback((value: string) => { setSearch(value); setPage(1); }, []);` — passed to `SearchInput` in `products`, `categories`, `tags`, `posts`, `vendors` page files. With a stable `onChange`, the effect fires only when the debounced search text actually changes (real typing), as intended.
- **Shared footgun for SYSTEM:** `SearchInput`'s effect deps `[debounced, onChange]` make ANY inline `onChange` a page-reset trap — every other list in the admin using `SearchInput` with an inline handler has the same latent bug. Durable fix (SYSTEM): hold `onChange` in a ref inside `src/components/search-input.tsx` (or drop it from the effect deps) so the effect fires only on debounced-value changes. Not fixed from this area (shared file).
- **URL-sync hardening (same files, products + categories):** the URL-sync effect now uses Next's `router.replace` (with `usePathname()`, which strips `basePath "/admin"`) instead of raw `window.history.replaceState`, and skips the call when the target equals the current URL. Raw history writes are intercepted by the App Router (first `router.replace` attempt with the full `/admin/...` pathname produced `GET /admin/products 404` in the dev log and a never-settling page; the basePath-stripped form + guard fixed that). Note: list state is still not initialized FROM the URL — a refresh lands on page 1. Restoring state from search params (`useSearchParams` + Suspense) is a follow-up, not built here.
- **Verified live after the fix** (`/tmp/diag-c11c.log`, `/tmp/diag-c13.log`): shared Pagination page-2 click → 2 rows, first "Silk Scarf — Botanical Print", "Showing page 2 of 2 (12 total)", URL `?page=2`. ListPager jump 2 → same; jump 99 → clamped to 2; per-page 50 → 12 rows, URL `?per_page=50`.
- **Evidence:** `c-products-pager.png` (full page, page-2 state after jump in the c13 run); logs `/tmp/diag-c8.log` (instrumented revert), `/tmp/diag-c9.log` (shared-Pagination revert, pre-fix), `/tmp/diag-c12.log` (revert persists with URL sync disabled — the decisive isolation), `/tmp/diag-c11c.log` + `/tmp/diag-c13.log` (fixed).

### (c) files changed (13 + 2 dependency files)

| File | Change |
|---|---|
| `apps/admin/src/modules/quick-filters/quick-filters.tsx` (new) | C1 QuickFilters component + `normalizeQuickFilters` |
| `apps/admin/src/modules/list-controls/list-pager.tsx` (new) | C2 ListPager component + `PER_PAGE_OPTIONS` |
| `apps/admin/src/__tests__/list-controls-quick-filters.test.tsx` (new) | 7 unit tests for both components |
| `apps/admin/src/app/(dashboard)/products/page.tsx` | C1 QuickFilters wired; C2 perPage state/params/URL-sync; C6 Export XLSX; F16 stable search handler; URL-sync via `router.replace` |
| `apps/admin/src/app/(dashboard)/categories/page.tsx` | C1 + C2 wired; F16 stable search handler; URL-sync via `router.replace` |
| `apps/admin/src/app/(dashboard)/tags/page.tsx` | C1 + C2 wired; F16 stable search handler |
| `apps/admin/src/app/(dashboard)/posts/page.tsx` | C1 + C2 wired; F16 stable search handler |
| `apps/admin/src/app/(dashboard)/vendors/page.tsx` | C1 + C2 wired (ListPager after custom pager); F16 stable search handler |
| `apps/admin/src/modules/products/components/product-table.tsx` | C2 ListPager after Pagination |
| `apps/admin/src/modules/categories/components/category-table.tsx` | C2 ListPager after Pagination |
| `apps/admin/src/modules/tags/components/tag-table.tsx` | C2 ListPager after Pagination |
| `apps/admin/src/modules/posts/components/post-table.tsx` | C2 ListPager after Pagination |
| `apps/admin/package.json` + `package-lock.json` | `xlsx ^0.18.5` (C6) |

### (c) gates

- `npx tsc --noEmit` exit 0 (apps/admin).
- Vitest: 9 files / 58 tests, all pass in one run (the (a) 8-file set = 51 + new `list-controls-quick-filters.test.tsx` = 7). Log: `/tmp/vitest-c.log` (8-file re-run) + combined run 30 Nov 2026 ~17:21 ICT.
- `npm run build` — PASSED 30 Nov 2026: "✓ Compiled successfully in 43s", "✓ Generating static pages (46/46)", no errors. Log: `/tmp/build-c.log`.
- All temporary `[diag-*]` instrumentation was removed before committing; `grep -rn "diag-" apps/admin/src/` is clean.
- No shared files touched. No push, no PR (per brief).
