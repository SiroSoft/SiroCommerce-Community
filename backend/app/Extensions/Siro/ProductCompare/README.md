# Product Compare (`siro/product-compare`)

Guest-capable product comparison: add up to 4 products from cards and the
PDP, compare them attribute by attribute in a modal. The compare list lives
in the shopper's browser (`localStorage` key
`sirocommerce:product-compare`); no account needed, no server-side list.

## What it does

- Compare toggle on product cards (`product-card.actions` slot, next to the
  wishlist button, outside the product link) and on the PDP
  (`pdp.below-atc` slot, under Add to Cart). Both toggles share one client
  store, so they stay in sync for the same product.
- Footer-slot tray: thumbnails, count ("2 of 4"), Compare button (disabled
  below 2 products), Clear. Hidden when the list is empty.
- Compare modal: attribute-by-attribute table (union of attribute names,
  missing cells read "—", identical rows collapse into a "Same for all (N)"
  disclosure, differing rows highlighted). Fixed rows first: image, name,
  price (+ compare-at strike), rating, stock, category, vendor, Add to Cart
  per column. Esc / backdrop / Close dismiss; focus returns to Compare.
- Max items 4 by default (admin-configurable 2–4). Adding beyond the max
  does nothing — no silent eviction; the toggle reports "Compare is full".
- No TTL: the list is an explicit shortlist, not history. A slug that 404s
  or is unavailable at modal-open time is dropped with a tray notice.

## Settings (admin, per store/channel)

| Key | Type | Default | Notes |
|---|---|---|---|
| `enabled` | bool | `true` | Off hides every toggle + the tray. |
| `max_items` | int 2–4 | `4` | Lowering it trims a stored longer list oldest-first on read. |
| `highlight_differences` | bool | `true` | Emphasis on rows whose values differ; also toggleable in-modal. |
| `show_on_cards` | bool | `true` | Off hides card toggles only (PDP toggle + tray stay). |

Admin panels: Overview (config state only — **no usage numbers**: the list
is device-local, so the server cannot see it; any "compares" count would be
fabricated) and Compare settings (table). Public endpoint
`GET /api/ext/siro/product-compare/public` returns
`{ active, max_items, highlight_differences, show_on_cards }`,
unauthenticated + throttled; the storefront caches it for the session.

## Slots

| Slot | Priority | Component |
|---|---|---|
| `product-card.actions` | 100 | Card compare toggle |
| `pdp.below-atc` | 100 | PDP compare toggle (before Loyalty's earn line at 120) |
| `footer` | 110 | Compare tray + modal (after Recently Viewed at 100) |

## Data model

One table only: `ext_compare_settings` (`store_id` + `channel_id` NOT NULL,
leading index, unique per scope). No product data is stored server-side.

## Lifecycle

- Install runs migration `20261129000003_create_ext_compare_settings.php`.
- Disable unregisters the slots; the shopper's stored list is kept and
  resumes on re-enable (disabling never clears shopper data).
- Uninstall (keep data) keeps `ext_compare_settings`; reinstall reuses it.
- Uninstall (remove data) drops `ext_compare_settings`; core tables are
  untouched. The shopper's `localStorage` list is device data and is not
  touched by uninstall.

## Known limitations / deviations

- **Click-time eligibility:** the `product-card.actions` / `pdp.below-atc`
  slot data carries only `productId`/`productSlug`, so a toggle cannot know
  at render time whether the product is `unavailable` / `out_of_stock`
  without a per-card fetch — which the LCP rule forbids. The toggle
  therefore renders, and on add-click fetches the product and rejects
  ineligible products with a status message instead of adding them. A
  product already in the list that goes out of stock stays listed until
  removed or dropped at rehydration, per spec §5.6.
- **No `/compare` page in Free v1** (G13): the comparison is a modal via
  the `footer` slot. The tray reads a `?compare=<token>` query param on
  mount as the reserved Pro share-link hook; with Pro absent the param is
  ignored.
- No consent gating: the list is device-local storage written by the
  shopper's own toggle clicks, not marketing or tracking. Clearing browser
  storage loses the list.
- No audit-log middleware exists for extension routes (G6, platform gap);
  settings mutations are written to the error log with scope, the same
  workaround as the other first-party extensions.
