# siro/shippo-shipping

Shippo multi-carrier shipping for **USPS, UPS, FedEx and DHL Express**,
per store/channel. One Shippo API token reaches every carrier account
connected in the merchant's Shippo dashboard. Follows
`docs/contracts/EXTENSION_ECOSYSTEM_SPEC.md`; it does not modify core.

## Honest status: fake by default, HTTP transport not live-verified

Two transports ship behind `ShippoTransport`:

- **`FakeShippoTransport`** (default, no token configured): deterministic
  and offline. Rates are a pure function of carrier + service + zone
  (domestic / regional / international) + billable weight (max of actual
  and volumetric `L×W×H cm / 5000`). Every payload carries
  `source: "fake"` and the settings mode; settings/quote responses also
  carry `live_verified: false`. Fake rates are estimates for wiring and
  UX — never present them to shoppers as live carrier prices.
- **`HttpShippoTransport`** (token configured): talks to
  `https://api.goshippo.com` (`POST /shipments/` for rates,
  `POST /transactions/` for labels, `POST /refunds/` for label
  cancellation, `GET /tracks/{carrier}/{tracking}` for tracking). The
  mapping follows Shippo's documented API and is unit-tested through an
  injected HTTP callable, but **no real Shippo test or live token has
  been exercised against it yet**. Verify with a Shippo test token
  (`mode: test`) before trusting it in production; `live_verified`
  stays `false` until that happens.

Core checkout shipping selection is unchanged: this plugin registers the
`shippo` shipping provider key, its own admin/public API surface, and
cart + checkout rate slots. Wiring Shippo rates into the amount checkout
actually charges (like flat/table providers) is a follow-up, not done
here.

## Settings

One row per scope in `ext_shippo_settings`
(`UNIQUE (store_id, channel_id)`):

| Field | Meaning |
|---|---|
| `enabled` | Public quotes return rates |
| `mode` | `test` or `live`; a `shippo_test_…` token only saves in test mode and a `shippo_live_…` token only in live mode |
| `api_token` | Shippo API token; **encrypted at rest** (`SecretBox`, sodium secretbox under APP_KEY), never returned in full — responses carry `api_token_masked` (`••••last4`) + `api_token_set` |
| `webhook_secret` | Shared secret for tracking webhooks; encrypted + masked the same way |
| `origin_*` | Ship-from name/street/city/state/postal/country/phone/email |
| `carriers` | Carrier filter (`usps`, `ups`, `fedex`, `dhl_express`); empty = all |
| `label_file_type` | `PDF`, `PDF_4X6`, `PNG` or `ZPLII` |

Sending the masked value (or omitting the field) keeps the stored
secret; `clear_credentials: true` wipes token + webhook secret.
Rotating `APP_KEY` makes stored credentials undecryptable — they then
read as configured-but-unreadable and must be re-entered.

## Routes

Mounted under `/api/ext/siro/shippo-shipping/`:

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `admin/settings` | `shippo:manage` | Settings + localized admin table |
| `PUT` | `admin/settings` | `shippo:manage` | Save settings (Idempotency-Key required) |
| `POST` | `admin/test-quote` | `shippo:manage` | Quote even while disabled (`shippo_enabled: false`) |
| `POST` | `admin/label` | `shippo:manage` | Buy label by `rate_id` or carrier+service; same `order_ref` replays |
| `POST` | `admin/label/refund` | `shippo:manage` | Refund label by shipment id / tracking / transaction |
| `POST` | `admin/label/cancel` | `shippo:manage` | Alias of refund (Shippo cancels via refund) |
| `POST` | `admin/track` | `shippo:manage` | `{carrier, tracking_number}` → status + events |
| `GET` | `admin/shipments` | `shippo:manage` | Purchased labels + localized admin table |
| `GET` | `public` | none, throttled | Enabled flag + carriers (no credentials) |
| `POST` | `public/quote` | none, throttled | Rates while enabled; empty while disabled |
| `POST` | `webhook/{store_id}/{channel_id}` | shared secret | Tracking webhook (see below) |

Quote/label input: `destination_country` (required), `origin_country`
(or configured in settings), `weight_g` (or `weight_kg`),
`length_cm`/`width_cm`/`height_cm` (optional, volumetric weight),
`currency`, destination address fields; label adds `rate_id` on its own
(carrier/service not required — the fake transport resolves them by
matching the rate in a fresh quote for the same shipment fields, the
HTTP transport buys that rate directly) or `carrier` + `service`, plus
`order_ref`. One shipment per scope + `order_ref` is enforced by a
unique index (an absent `order_ref` is stored as NULL and never
collides); replaying the same `order_ref` returns the existing label.

## Tracking webhook

Point Shippo's `track_updated` webhook at
`/api/ext/siro/shippo-shipping/webhook/{store_id}/{channel_id}?secret=…`
(the exact path is returned as `webhook_path` in admin settings).
Shippo does not sign webhooks and cannot send custom headers, so the
shared secret rides in the URL query (an `X-Shippo-Webhook-Secret`
header is also accepted). With no secret configured the webhook fails
closed (401). Every accepted event is recorded in
`ext_shippo_webhook_events` under a dedupe key with a unique
constraint — replays return `duplicate: true` and never re-apply a
status. Only a unique-key violation counts as a duplicate; any other
DB failure returns 500 so Shippo retries instead of the event being
acked and lost. Statuses normalize to
`unknown|pre_transit|transit|delivered|returned|failure`.

Known limitation: the extension route loader requires an
`Idempotency-Key` header on every mutation, which Shippo cannot send.
Until the loader grows a webhook exemption, put a tiny proxy in front
that adds the header, or replay events through the admin API. The
handler itself is idempotent either way.

## Other limitations

- Amount conversion assumes a 2-decimal currency (Shippo returns
  decimal strings); zero-decimal currencies (JPY, VND, …) need a
  follow-up before live use there.
- Customs declarations, carrier-account selection, address validation,
  batch labels and return-label address swapping are not implemented;
  `createReturnLabel` currently buys a normal label.
- Not yet in the ecosystem catalog / landing counts (shared catalog
  files are owned by the catalog lane).

## Storefront + admin UI

The manifest declares `cart` and `checkout` slots: shoppers enter a
destination country and parcel weight and see the enabled carriers'
options from `POST public/quote`, labelled as estimates. Copy ships in
EN/VI/DE/JA/ZH (`shippoShipping` in the storefront locale files). The
admin page (`/shippo-shipping`) edits settings, runs test quotes, and
lists shipments with refund/track actions; copy ships in the same five
locales (`shippo` in the admin locale files). The generic manifest
table panels (settings, shipments) remain available under Extensions.

## Uninstall behavior

- **Disable**: unmounts routes, keeps settings, shipments and events.
- **Uninstall remove data**: migration `down()` drops
  `ext_shippo_webhook_events`, `ext_shippo_shipments` and
  `ext_shippo_settings`; core tables are untouched.
