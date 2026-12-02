# siro/flat-rate-shipping

Free flat-rate shipping with a free-shipping threshold. Follows
`docs/contracts/EXTENSION_ECOSYSTEM_SPEC.md` and
`docs/contracts/EXTENSION_PACKAGING_SPEC.md`; it does not modify core.

## What it does

- Quotes ONE flat fee per order (`flat_minor`, default 30000 minor units),
  or 0 when the cart subtotal reaches `free_over_minor` (default 500000).
  `free_over_minor = 0` means "never free".
- Rates are scoped by `store_id` + `channel_id` and editable in the admin
  (`PUT /api/ext/siro/flat-rate-shipping/admin/settings`). With no saved settings the
  shipped manifest config defaults (30000 / 500000) apply — see
  Config defaults below. These are explicit configured defaults defined
  once in `Extension::configDefaults()` (manifest `config`), not hidden
  hardcoded fallbacks: the settings service and the rate provider both
  read the same constants, and the migration column defaults mirror them.
- Wires into the PDP shipping estimate as a selectable provider: set
  `SHIPPING_PROVIDER=flat` and the estimate endpoint returns the flat
  method (`flat-std`, or `flat-free` at/above the threshold) instead of the
  native Standard/Express pair. `native` stays the default; when the
  extension is not enabled, `flat` falls back to native with
  `fallback_reason: provider_unavailable`, exactly like the live carriers.

## What it does NOT do

- **No carrier integration.** There is no label, no shipment and no live
  tracking. `createShipment`, `cancelShipment`, `track` and
  `createReturnLabel` throw a `RuntimeException` ("not supported") instead
  of returning fabricated tracking states. Do not present this extension
  as a carrier integration.
- It does not change checkout totals by itself: the checkout quote path
  keeps using the core native fees plus `siro/shipping-fee-rules`
  adjustments. The flat rate surfaces on the PDP shipping estimate only.

## Routes

Mounted under `/api/ext/siro/flat-rate-shipping/`; admin routes require the manifest
permission `flat-rate:manage` (owner/admin hold it while enabled).

| Method | Path | Purpose |
|---|---|---|
| `GET` | `admin/settings` | Scoped settings + admin table payload |
| `PUT` | `admin/settings` | Save `flat_minor` + `free_over_minor` (requires `Idempotency-Key`) |
| `GET` | `public` | Public rates for the scope (no auth, throttled) |

`PUT admin/settings` accepts:

```json
{
  "flat_minor": 30000,
  "free_over_minor": 500000
}
```

## Config defaults

| Key | Default | Meaning |
|---|---|---|
| `flat_minor` | `30000` | Flat fee in minor units |
| `free_over_minor` | `500000` | Free-shipping threshold in minor units; `0` = never free |

These are the shipped manifest config defaults, defined once in
`Extension::configDefaults()` and exposed as manifest `config`. They are
the fallback only when a scope has no saved settings; any scope with
saved settings uses its own values. The migration's column defaults
mirror the same two numbers, so a row created before any save carries
them too.

No secret, license key or remote endpoint is required (`license.required=false`).

## Service

`FlatRateSettingsService` exposes `settings`, `publicSettings` and `save`
— all scoped. `Extension::getRates($shipment, $ctx)` resolves rates in
this order: explicit `$ctx` overrides (`flat_minor` / `free_over_minor`)
→ scoped settings (when `$ctx` carries `scope` metadata) → shipped
manifest config defaults. Each returned rate row also carries the
`free_over_minor` that produced it, so callers can report the threshold
truthfully.

## Uninstall behavior

- **Disable**: unmounts the extension routes, unregisters the `flat`
  provider (estimates fall back to native), keeps all settings data.
- **Uninstall keep data**: registry row is disabled, `ext_flat_rate_settings`
  stays intact and a reinstall reuses it.
- **Uninstall remove data**: migration `down()` drops
  `ext_flat_rate_settings`; core tables are untouched.
