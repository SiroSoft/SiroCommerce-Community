# Wishlist Sharing (`siro/wishlist-sharing`, Free, v1.0.0)

Share a wishlist as a public link: a read-only shared view with
add-all-to-cart, an optional message, and revocable tokens. Signed-in
owners only; **no email is sent by this plugin** ("share by email" is
excluded from v1 — the owner copies a link into whatever channel they
choose).

## How sharing works

- **Private by default.** A fresh owner has no share row and no
  resolvable link. Sharing is an explicit opt-in in the my-account
  panel.
- **One link per wishlist.** Core has exactly one wishlist per customer,
  so v1 has exactly one share per owner per store/channel.
- **Token.** `bin2hex(random_bytes(32))` (256-bit); only the SHA-256 hash
  is stored. The raw token is returned to the owner exactly once (in the
  create/regenerate response) and is never stored, never logged, and
  never appears in any admin panel or API response again. The storefront
  keeps the link the owner was just shown in the same browser
  (localStorage) so it stays copyable there; on another device the owner
  regenerates a fresh link.
- **Revoke** deletes the token (link 404s immediately, forever).
  **Regenerate** replaces it (old link 404s immediately).
  Toggling back to private keeps the token, so re-enabling restores the
  *same* link.
- **Optional expiry:** none by default; owner may set 7 / 30 / 90 days.
  An expired link 404s like a revoked one.
- **No oracle:** unknown, revoked, private and expired tokens all return
  the identical `{error: "not_found"}` 404.
- **No owner identity** is shown on the shared view or in the public
  payload — no name, no email, no customer id. Only the owner's optional
  plain-text message (max 280 chars by default, HTML-escaped on render).

## Shared view (G13 decision)

There is no plugin page-route seam, so the shared view is **not** a new
page route. The share URL is `{storefront}/?wishlist-share=<token>` and
a `footer`-slot component renders the view as a full-screen takeover
when that parameter is present; without it the component renders
nothing (zero visual or layout effect on normal pages). Share URLs are
never linked from any crawlable page, and the 256-bit token is
unguessable. The root route cannot emit `noindex` for the parameter
without forcing the whole homepage dynamic, so that limitation stands
as recorded in the spec.

## Add-all-to-cart

One button adds every available line to the viewer's cart (guest cart
included — no account needed). There is no bulk add endpoint in core,
so add-all is N sequential single-line adds through the storefront's
own `/cart/add` route (the cart id cookie is httpOnly, so the browser
cannot address the viewer's cart directly via the cart API). Results
are per-line and partial success is reported honestly ("Added 3 of 5 —
2 unavailable"). After the report renders, the client fires one
best-effort beacon (`POST .../shared/{token}/converted`) that
increments the share row's `added_count` / `added_lines` counters.

## Config

Merchant settings (own table `ext_wishlist_sharing_settings`, one row
per store/channel):

| Key | Default | Notes |
|---|---|---|
| `enabled` | `true` | Merchant kill switch — when off, the public endpoint 404s for all tokens and the my-account panel shows "Sharing is disabled by the store" |
| `default_expiry_days` | `null` | No expiry; allowed `null` / 7 / 30 / 90 |
| `message_max_length` | `280` | 0–500; 0 disables messages |

`default_visibility` is fixed at `private` by the spec — it is not a
merchant setting.

## Data

Own tables only (the share layer — never a wishlist copy):

- `ext_wishlist_sharing_settings` — see Config above.
- `ext_wishlist_sharing_shares` — one row per owner per scope:
  `visibility` (`private` | `link_only`), `token_hash` (SHA-256 hex,
  NULL when private/revoked), `message`, `expires_at`, `views_count`
  (raw hits), `added_count`, `added_lines`, `revoked_at`,
  `last_viewed_at`. Status is derived: `active` = link-only + token +
  not expired; `private`; `expired`; `revoked` (private + `revoked_at`
  set).

Core tables read but never written: `wishlists` (via
`WishlistService::list()` only), `products` (read-only id → slug
lookup for the public endpoint, RV-10 option (a)), `users` (owner
name/email for the admin table only).

## Lifecycle

- **Install:** migrations run; manifest validates; settings default
  when first read (no seed row is required — reads fall back to
  defaults).
- **Enable:** registers the `my-account` + `footer` slot components and
  mounts the routes. No backfill: every owner starts `private`.
- **Disable:** slots unregistered, routes unmounted (share links 404);
  share rows are kept and resume unchanged on re-enable.
- **Uninstall (keep data):** tables kept; reinstall reuses the rows
  (same links resume).
- **Uninstall (remove data):** drops `ext_wishlist_sharing_*`; core
  tables untouched (`wishlists` intact — uninstalling sharing never
  deletes anyone's wishlist).

## Endpoints

All under `/api/ext/siro/wishlist-sharing/`:

| Route | Auth | Notes |
|---|---|---|
| `GET mine` | session | Owner share + settings; `link` is always null here |
| `PUT mine` | session | `visibility`, `message`, `expiry_days`; returns `link` only when a fresh token was minted |
| `POST mine/regenerate` | session | New token; old link dies immediately; returns `link` once |
| `POST mine/revoke` | session | Deletes the token; idempotent |
| `GET shared/{token}` | public, `throttle:60,1` | Live list with server-resolved slugs; 404 for every failure mode |
| `POST shared/{token}/converted` | public, `throttle:20,1` | `{added, skipped}` beacon, capped at the list size |
| `GET admin/overview` | `cap:wishlist-sharing:manage` | Active / private / revoked-30d / raw views / lines added |
| `GET admin/shares` | `cap:wishlist-sharing:manage` | Owner + status table |
| `POST admin/shares/{id}/revoke` | `cap:wishlist-sharing:manage` | Idempotent; `wishlists` untouched |
| `GET` / `PUT admin/settings` | `cap:wishlist-sharing:manage` | Merchant settings |

## No secrets

No credential, token value, or secret is stored in this package. Tests
use hashed fixtures only — no raw token ever appears in a fixture, a
log line, or a test. Revoke/regenerate/admin-revoke append a structured
`error_log` line with scope + customer/share id only (no token value);
a full audit log is a platform gap (G6) and is not claimed here.
