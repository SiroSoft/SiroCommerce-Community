# siro/recently-viewed

Free module for a "Recently viewed" strip in the footer slot, on every page.
Follows `docs/contracts/EXTENSION_ECOSYSTEM_SPEC.md`; it does not modify core.

## What it does

- Renders the shopper's recently viewed products in the `footer` slot
  (below `<main>`, on every page — home, category, cart, checkout, account),
  through the presentational `RecentlyViewedList` component (RV-17 split).
- **It reuses core's history, it does not record any.** Recording stays
  core-owned on the PDP (`ProductViewTracker` + the `RecentlyViewed` PDP
  wrapper). The plugin reads core's products store only, via core's own
  `readRecentlyViewedProducts()` helper — no second store, no second
  recording path, no second strip component.
- The strip is lazy (`next/dynamic`, `ssr: false`) and renders null until
  after mount; it makes one small public-settings GET and one localStorage
  read, both after hydration, and never blocks first paint. It sits below
  the fold, so it can never be the LCP element.
- A per-shopper **Clear** button in the strip heading removes both history
  keys (`sirocommerce:recently-viewed-products` and
  `sirocommerce:recently-viewed`) from that browser and re-renders to null.
  No confirmation, no server call, no account needed.

## Client-side storage (core-owned, reused as-is)

| Fact | Value |
|---|---|
| Storage key (products) | `sirocommerce:recently-viewed-products` |
| Storage key (ids, recommendation fallback) | `sirocommerce:recently-viewed` |
| Shape | JSON array of `{slug, name, image, imageAlt, priceMinor, currency, viewedAt}`, most-recent first |
| Item cap | 8 (core's cap; admin `max_items` only narrows what renders) |
| Retention | 30 days (entries older than 30 days are dropped on read) |

**No cross-device continuity:** history lives in each shopper's browser
only — no server copy, no my-account history view, no analytics, no
reporting. Consent classification (OD-3, spec-freeze 27 Nov 2026):
functional/necessary storage (working assumption) — recents never leave
the device and serve the shopper's own navigation; the Clear button is the
privacy control. The plugin adds no tracking and no new consent surface.

## Settings (one row per store/channel)

Stored in `ext_recently_viewed_settings` (`UNIQUE (store_id, channel_id)`),
migration `20261127000021_create_ext_recently_viewed_settings.php`.

| Key | Default | Meaning |
|---|---|---|
| `active` | `false` | New scopes start inactive — the strip renders nothing until enabled |
| `max_items` | `8` | How many recents the strip renders, 1–8 (core cap is 8) |
| `placement_scope` | `non_product` | `non_product`: every route except `/product/*` (the core PDP strip already serves there); `all`: everywhere including PDP (then the PDP shows both strips — and the footer strip excludes the current product by slug) |

Manifest `config` carries these defaults only. There is no
ConfigurationRegistry seeding in the repo, so the scoped table above is
what makes admin settings persist.

Note: these settings govern only the footer strip. The core PDP strip
keeps core's hardcoded 8 items — a merchant who sets `max_items=4` still
sees 8 on product pages.

## Routes

Mounted under `/api/ext/siro/recently-viewed/`:

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `admin/settings` | `recently-viewed:manage` | Read scoped settings + admin table |
| `GET` | `admin/stats` | `recently-viewed:manage` | Overview stats panel (config facts only — there is no server-side data to count) |
| `PUT` | `admin/settings` | `recently-viewed:manage` | Save scoped settings (requires `Idempotency-Key`) |
| `GET` | `public` | none, throttled | `{active, max_items, placement_scope}` |

`PUT admin/settings` accepts:

```json
{
  "active": true,
  "max_items": 4,
  "placement_scope": "non_product"
}
```

Saving is an upsert on the scope, so replaying the same request returns the
same canonical row. Validation rejects `max_items` outside 1–8 and a
`placement_scope` outside `non_product`/`all` with HTTP 422.

`GET public` requires the full commerce scope (`X-Store-Id`, `X-Channel-Id`,
`X-Locale` and `X-Currency` headers or the matching query parameters) and
returns `{active, max_items, placement_scope}`.

Audit note: no audit-log middleware exists for extension routes in Wave 0
(the loader only maps `auth`/`cap:`/`throttle:` + idempotency), so settings
mutations are written to the error log with scope
(`[recently-viewed] settings updated scope=...`) until Platform adds an
audit contract.

## Storefront slot

The manifest declares the `footer` storefront slot (priority 100; in use:
store-locator 80, contact-widget 90, email-capture-popup 95). Register it
explicitly during app bootstrap; importing the plugin has no side effects:

```tsx
import { registerRecentlyViewed } from "@/plugins/recently-viewed/register";

registerRecentlyViewed();
```

The component fetches the public settings with `cache: "no-store"` and
renders nothing until the settings are active. It renders nothing on
empty/corrupt/blocked storage or on fetch failure (fail-closed), and
nothing on product routes unless `placement_scope` is `all`.

## Uninstall behavior

- **Disable**: unmounts the extension routes, keeps all settings data.
  Shopper localStorage history is left untouched — it is the shopper's own
  device data, not plugin data; re-enabling restores the strip with
  history intact.
- **Uninstall keep data**: registry row is disabled,
  `ext_recently_viewed_settings` stays intact and a reinstall reuses it.
- **Uninstall remove data**: migration `down()` drops
  `ext_recently_viewed_settings`; core tables are untouched. Shopper
  history cannot be deleted by uninstall — it lives on shoppers' devices;
  "remove data" is not oversold as wiping recents.

No secret, license key or remote endpoint is required
(`license.required=false`). No Pro artifact exists (Free-only by design —
there is no natural paid tier for a recents strip).
