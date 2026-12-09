# siro/analytics-pixels

Free module that configures GA4, Meta, TikTok and Pinterest pixels per
store/channel and loads them on the storefront only after the shopper's
consent. Follows `docs/contracts/EXTENSION_ECOSYSTEM_SPEC.md`; it does not
modify core.

## What it does

- Keeps one settings row per scope in `ext_analytics_pixels`, always filtered
  by `store_id` and `channel_id` (`UNIQUE (store_id, channel_id)`).
- Settings: `enabled`, `ga4_measurement_id`, `meta_pixel_id`,
  `tiktok_pixel_id`, `pinterest_tag_id`, `consent_required` (default `true`).
  An empty identifier disables that channel; a disabled scope exposes no
  identifiers through the public payload.
- Pixel identifiers are public by design. No secret, access token or
  server-side (Conversions API) credential is stored or accepted.
- Identifier formats are validated on save (HTTP 422 otherwise):
  - GA4: `G-` plus 4-20 uppercase alphanumerics (lowercase input is
    normalised to uppercase), e.g. `G-ABC123XYZ0`.
  - Meta: 5-20 digits (issued ids are 15-16 digits).
  - TikTok: 10-32 alphanumerics.
  - Pinterest: 5-20 digits (issued ids are 13 digits).

## Routes

Mounted under `/api/ext/siro/analytics-pixels/`:

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `admin/settings` | `analytics-pixels:manage` | Read scoped settings + admin table |
| `PUT` | `admin/settings` | `analytics-pixels:manage` | Save scoped settings (requires `Idempotency-Key`) |
| `GET` | `public` | none, throttled | Enabled flag, consent flag and configured ids |

`PUT admin/settings` accepts:

```json
{
  "enabled": true,
  "ga4_measurement_id": "G-ABC123XYZ0",
  "meta_pixel_id": "123456789012345",
  "tiktok_pixel_id": "C9A1B2C3D4E5F6G7H8I9",
  "pinterest_tag_id": "2612345678901",
  "consent_required": true
}
```

Missing fields keep the current value, so replaying the same request returns
the same canonical row. Send `""` (or `null`) for an identifier to clear that
channel.

`GET public` requires the commerce scope (`X-Store-Id`, `X-Channel-Id`,
`X-Locale`, `X-Currency` headers or matching query parameters) and returns
`{enabled, consent_required, ga4_measurement_id, meta_pixel_id,
tiktok_pixel_id, pinterest_tag_id}` with `null` for unconfigured channels.
A disabled scope returns `enabled: false` and all identifiers `null`.

## Config defaults

| Key | Default | Meaning |
|---|---|---|
| `default_enabled` | `false` | New scopes start disabled |
| `default_consent_required` | `true` | Pixels wait for shopper consent |
| `slot` | `footer` | Storefront slot declared by the manifest |

No secret, license key or remote endpoint is required
(`license.required=false`).

## Storefront slot and consent

The manifest declares the `footer` storefront slot (invisible loader, mounts
on every page, never blocks render). Register it explicitly during app
bootstrap; importing the plugin has no side effects:

```tsx
import { registerAnalyticsPixels } from "@/plugins/analytics-pixels/register";

registerAnalyticsPixels();
```

Consent reuses the storefront consent gates written by `ConsentProvider`
(`sirocommerce:analytics-consent` / `sirocommerce:marketing-consent` in
localStorage):

- GA4 follows the **analytics** choice.
- Meta, TikTok and Pinterest follow the **marketing** choice.
- With `consent_required: false` every configured channel loads immediately.

Scripts are injected `async` only after the matching consent is granted.
While a configured platform is still waiting on consent the loader polls the
gate once a second (ConsentProvider does not dispatch an event) and listens
for cross-tab `storage` changes; polling stops once everything configured
has loaded. Revoking consent stops further events but cannot unload a script
that already ran — that is a browser limitation of every pixel integration.

## Commerce events

Helpers live in `apps/storefront/src/plugins/analytics-pixels/pixels.ts` and
no-op when the plugin is disabled, a channel has no id, its script never
loaded, or consent is not granted:

```ts
import { trackPurchase } from "@/plugins/analytics-pixels";

trackPurchase({
  transactionId: "1001",
  currency: "USD",
  value: 59.98,
  items: [{ id: "SKU-1", name: "Linen shirt", price: 29.99, quantity: 2 }],
});
```

Code that must not import the plugin can dispatch a window event instead:
`siro:analytics-pixel-event` with `detail: { name, ...payload }`.

| Helper | GA4 | Meta | TikTok | Pinterest |
|---|---|---|---|---|
| `trackViewItem` | `view_item` | `ViewContent` | `ViewContent` | `pagevisit` |
| `trackAddToCart` | `add_to_cart` | `AddToCart` | `AddToCart` | `addtocart` |
| `trackBeginCheckout` | `begin_checkout` | `InitiateCheckout` | `InitiateCheckout` | `begin_checkout` (custom) |
| `trackPurchase` | `purchase` | `Purchase` | `CompletePayment` | `checkout` |

Payloads are mapped to each platform's documented shape (`items`,
`contents`/`content_ids`, `line_items`, `value`, `currency`). Core pages do
not call these helpers yet; wiring PDP/cart/checkout call sites is a separate
core change, so until then only code that calls the helpers (or dispatches
the window event) produces events beyond the initial page view.

## Uninstall behavior

- **Disable**: unmounts the extension routes, keeps all pixel settings.
- **Uninstall keep data**: registry row is disabled, `ext_analytics_pixels`
  stays intact and a reinstall reuses it.
- **Uninstall remove data**: migration `down()` drops `ext_analytics_pixels`;
  core tables are untouched.
