# Digital Downloads — `siro/digital-downloads` (Free)

Sell downloadable files (ebooks, software, media, templates) with
per-buyer entitlements and signed, expiring, count-limited download
links. Store/channel scoped throughout.

## How it works

- The merchant defines a **downloadable asset**: name, one file source,
  a product binding (`product_sku` and/or `product_slug`), a
  `download_limit` (0 = unlimited) and `expiry_days` (0 = never
  expires), plus an `enabled` switch. The file source is exactly one
  of:
  - `file_url` — an external **https** URL the merchant hosts (no
    embedded credentials). Buyers are redirected there only after
    every entitlement check passes, so the URL is not handed out by
    the lookup; note the redirect target itself is visible to the
    buyer once they download.
  - `storage_path` — a relative path inside the private storage
    directory (`DIGITAL_DOWNLOADS_STORAGE_DIR`, default
    `backend/storage/app/digital-downloads/`). The file is streamed
    by the backend; the real path is never exposed. Upload the file
    into that directory out of band (there is no upload endpoint).
- A buyer holds an **entitlement** keyed by order number + email.
  Limit and expiry are snapshotted from the asset at grant time, so
  later asset edits never silently change what a buyer already holds
  (the file source and enabled flag are read live).
- Entitlements are granted two ways:
  1. **Automatically on `payment.captured`** — the only proven
     paid-order hook core emits (Gift Cards precedent; core checkout
     does not emit `order.paid`). The listener requires at least one
     payment and every payment in `captured|settled`, so a partial
     capture grants nothing and the next capture re-evaluates. It
     matches enabled assets in the order's store/channel by line SKU
     or product slug, and is idempotent per asset + order + email.
     COD orders grant when admin marks the order paid (the core
     re-emit).
  2. **Manually by an admin** (`POST admin/entitlements`) for support
     cases, replacements, or orders placed outside the store.
- The buyer opens the **my-account** slot, enters order number +
  email, and gets their downloads with signed links. A wrong
  combination returns an empty list — no oracle for which half was
  wrong.
- A **download token** is `base64url(payload).base64url(HMAC-SHA256)`
  naming one entitlement, its store/channel and an expiry (the
  entitlement expiry, or 30 days when the entitlement never expires;
  lookup mints a fresh token each time). The download endpoint
  re-checks signature, token expiry, revocation, asset enabled state,
  entitlement expiry and remaining count in the database, then claims
  one download with a single conditional UPDATE so concurrent
  requests cannot pass the limit. A missing private file returns 409
  **without** consuming a download.

## Secret

Tokens are signed with `DIGITAL_DOWNLOADS_SECRET` when set, else the
existing `JWT_SECRET`. There is no hard-coded fallback: with neither
configured (or shorter than 16 chars) token minting/verification
fails closed with HTTP 503. Rotating the secret invalidates
outstanding tokens; buyers simply look up again for a fresh link.

## Routes

Mounted under `/api/ext/siro/digital-downloads/`:

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `download/{token}` | public, throttled | Verify token, claim one download, stream private file or 302 to external URL |
| `POST` | `lookup` | public, throttled | Order number + email → entitlements with signed download URLs |
| `GET` | `admin/overview` | `digital-downloads:manage` | Stats + recent entitlements table |
| `GET` | `admin/assets` | `digital-downloads:manage` | List assets (+ admin table) |
| `POST` | `admin/assets` | `digital-downloads:manage` | Create asset |
| `PUT` | `admin/assets/{id}` | `digital-downloads:manage` | Partial update (merged row re-validated) |
| `DELETE` | `admin/assets/{id}` | `digital-downloads:manage` | Delete; 409 while entitlements exist (disable instead) |
| `GET` | `admin/entitlements` | `digital-downloads:manage` | List/filter (`state`, `order_number`, `email`) |
| `POST` | `admin/entitlements` | `digital-downloads:manage` | Grant manually; replay returns the active entitlement + fresh token |
| `POST` | `admin/entitlements/{id}/revoke` | `digital-downloads:manage` | Revoke (idempotent) |

Admin/lookup calls require the commerce scope headers
(`X-Store-Id`, `X-Channel-Id`, `X-Locale`, `X-Currency`); the download
link carries its scope in the signed payload. Mutations require an
`Idempotency-Key` (loader-enforced).

Download failures: `404` unknown/bad-signature token, `410`
expired/revoked/exhausted/disabled, `409` file unavailable,
`503` signing secret not configured.

## Config defaults

| Key | Default | Meaning |
|---|---|---|
| `default_download_limit` | 5 | Suggested per-buyer limit (0 = unlimited) |
| `default_expiry_days` | 30 | Suggested entitlement lifetime (0 = never) |
| `token_ttl_days` | 30 | Token lifetime cap when entitlement never expires |
| `auto_grant_on_payment_captured` | true | Grant on fully captured orders |

## Storefront slot

The manifest declares the `my-account` storefront slot; the module in
`apps/storefront/src/plugins/digital-downloads/` registers through
`PLUGIN_SLOT_REGISTRY` and renders the order-number + email lookup
with localized copy (en/vi/ja/de/zh). It fetches nothing until the
shopper submits.

## Uninstall behaviour

- **Disable**: unmounts routes and the `payment.captured` listener,
  keeps all assets/entitlements.
- **Uninstall keep data**: tables stay; reinstall reuses them.
- **Uninstall remove data**: migration `down()` drops
  `ext_digital_download_entitlements` and
  `ext_digital_download_assets`; core tables and the private files on
  disk are untouched.

## Limits

- No upload endpoint and no email delivery: files are placed in the
  storage directory out of band; buyers retrieve links via my-account
  lookup (or an admin shares the grant response's `download_url`).
- External `file_url` targets are revealed to the buyer at download
  time (redirect); use `storage_path` when the source must stay
  private.
- Private files must live under the backend project directory
  (core `Response::download` path guard).
