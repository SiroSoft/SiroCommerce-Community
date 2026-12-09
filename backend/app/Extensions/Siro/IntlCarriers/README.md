# siro/intl-carriers

International carrier settings, rate quote, tracking lookup and label
purchase for **DHL, FedEx, UPS and USPS**, per store/channel. Follows
`docs/contracts/EXTENSION_ECOSYSTEM_SPEC.md`; it does not modify core.

## Honest status: fake transport, not live-verified

The shipped `CarrierTransport` implementation is `FakeCarrierTransport`:
deterministic and offline. Rates are a pure function of carrier + service +
zone (domestic / regional / international) + billable weight (max of actual
and volumetric `L×W×H cm / 5000`), so the same input always quotes the same
amount and the whole flow is rig-verifiable without carrier accounts.
Every payload carries `source: "fake"` and the settings `mode`
(`sandbox`/`live`); settings and quote responses also carry
`live_verified: false`.

**No carrier API has been live-verified.** Real rates, labels and tracking
need merchant accounts with each carrier (DHL Express, FedEx, UPS, USPS)
plus a live `CarrierTransport` implementation per carrier, verified against
that carrier's sandbox before replacing the fake. Do not present fake rates
to shoppers as live carrier prices.

Core already ships an env-configured single-carrier DHL estimate, flat-rate
shipping and shipping fee rules; this plugin is the multi-carrier settings +
quote/tracking/label surface. It registers the `intl-carriers` shipping
provider key; core checkout shipping selection is unchanged.

## Settings

One row per scope + carrier in `ext_intl_carrier_settings`
(`UNIQUE (store_id, channel_id, carrier)`):

| Field | Meaning |
|---|---|
| `enabled` | Carrier participates in public quotes |
| `mode` | `sandbox` or `live` (label only until a live transport exists) |
| `account_id` | Merchant carrier account id |
| `api_key` / `api_secret` | Credentials; **never returned in full** — responses carry `api_key_masked` (`••••last4`) + `api_key_set` |
| `origin_country` | Default ship-from country (2-letter) |
| `services` | Enabled service codes; empty list = all catalog services |

Sending the masked value (or omitting the field) keeps the stored secret;
`clear_credentials: true` wipes both credential fields. Credentials are
stored in the database so a future live transport can use them — protect
database access accordingly; there is no at-rest encryption helper in core
yet.

Service catalogs (fake): DHL `express_worldwide`, `express_12`,
`economy_select`; FedEx `international_priority`, `international_economy`,
`ground`; UPS `worldwide_express`, `worldwide_saver`, `standard`; USPS
`priority_mail_express_international`, `priority_mail_international`,
`first_class_package_international`.

## Routes

Mounted under `/api/ext/siro/intl-carriers/`:

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `admin/settings` | `intl-carriers:manage` | All 4 carriers + localized admin table |
| `PUT` | `admin/settings` | `intl-carriers:manage` | Save `{carriers: [{carrier, ...}]}` (Idempotency-Key required) |
| `POST` | `admin/test-quote` | `intl-carriers:manage` | Quote incl. a named disabled carrier (`carrier_enabled: false`) |
| `POST` | `admin/track` | `intl-carriers:manage` | `{carrier, tracking_number}` → status + events |
| `POST` | `admin/label` | `intl-carriers:manage` | Buy label; same `order_ref` replays the existing shipment |
| `POST` | `admin/label/cancel` | `intl-carriers:manage` | Cancel by tracking number |
| `GET` | `admin/shipments` | `intl-carriers:manage` | Purchased labels + localized admin table |
| `GET` | `public` | none, throttled | Enabled carriers + services (no credentials) |
| `POST` | `public/quote` | none, throttled | Rates from enabled carriers only |

Quote/label input: `destination_country` (required), `origin_country`
(or configured in settings), `weight_g` (or `weight_kg`),
`length_cm`/`width_cm`/`height_cm` (optional, volumetric weight),
`currency`, optional `carrier` filter; label adds `service` + `order_ref`.

The generic admin panel is read-only, so the admin UI surface is the two
manifest table panels (settings, shipments, labels localized by scope
locale); test-quote/track/label are API actions for the merchant tooling.

## Storefront slot

The manifest declares the `cart` slot: shoppers enter a destination country
and parcel weight and see the enabled carriers' options from
`POST public/quote`, labelled as estimates. Copy ships in EN/VI/DE/JA/ZH
(`intlCarriers` in the storefront locale files).

## Uninstall behavior

- **Disable**: unmounts routes, keeps settings and shipments.
- **Uninstall remove data**: migration `down()` drops
  `ext_intl_carrier_shipments` and `ext_intl_carrier_settings`; core tables
  are untouched.
