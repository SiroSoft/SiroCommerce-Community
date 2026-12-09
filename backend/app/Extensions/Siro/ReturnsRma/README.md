# Returns & RMA — `siro/returns-rma`

Guest-safe return/exchange requests: a shopper opens a request with the
order number plus the email on that order, gets an RMA code, and tracks
progress with code + email. An admin reviews the queue and moves each
request through `requested → approved/rejected → received →
refunded/closed`. Settings (enabled, return window, instructions) are
per store/channel.

Core already has signed-in returns under my-account
(`GET /api/account/returns`); this plugin adds the guest path, the
admin review workflow and the merchant settings around it. It never
moves money: `refunded` records the decision, the refund itself stays
with core/admin finance flows.

## Guest safety

Core has a safe lookup path — `orders.number` + `orders.guest_email`
(or the owning customer's email) inside the store/channel scope, the
same check the GDPR plugin's guest flow uses — so a request is stored
only after the pair matches (`verified = 1`). Unknown number, wrong
email and other-scope orders all fail with one generic message
("No order matches that number and email"): the endpoint never reveals
whether an order exists and never returns order data. Specific errors
(return window closed, duplicate open request) are only returned after
the pair has matched. The status lookup (`POST public/status`, RMA
code + email in the body, never the URL) answers one generic 404 for
every mismatch.

The shopper email is stored (admin contact + status verification);
lookups compare its SHA-256 hash. Items are the shopper's own
description — free text (one per line) or a structured
`[{name, qty}]` list, normalised on save.

## States

`requested → approved → received → refunded`, `requested → rejected`
(reason required, shown to the shopper), and `closed` from any
non-closed state (e.g. an exchange handled offline, or an approved
return that never arrives). Illegal transitions are 422; a request id
from another store/channel looks absent (404). Every transition is
audit-logged in `ext_returns_rma_events` with the admin actor.

One open request per order + email (`requested`/`approved`/`received`);
a second one is 422 naming the existing RMA code. The return window is
checked against the order's `created_at`.

## Config keys (per store/channel, `ext_returns_rma_settings`)

| Key | Range | Default |
|---|---|---|
| `enabled` | bool | true |
| `return_window_days` | 1–365 | 30 |
| `instructions` | string ≤ 2000 | empty (storefront localised default) |

`instructions` is merchant-authored text shown as-is in every locale;
leave it empty to use the storefront's translated default.

## Routes (`/api/ext/siro/returns-rma/`)

| Route | Who | What |
|---|---|---|
| `GET public` | guest | enabled / window / instructions / reasons |
| `POST public/requests` | guest | create (order number + email verified) |
| `POST public/status` | guest | status by RMA code + email |
| `GET admin/overview` | `returns-rma:manage` | stats panel |
| `GET admin/requests` | `returns-rma:manage` | queue table (open first) |
| `GET admin/requests/{id}` | `returns-rma:manage` | detail + audit trail |
| `POST admin/requests/{id}/transition` | `returns-rma:manage` | `{action, note?}` approve/reject/receive/refund/close |
| `GET/PUT admin/settings` | `returns-rma:manage` | settings panel (partial update) |

## Storefront

- `my-account` slot (priority 110): create form + status lookup.
- `footer` slot (priority 115): "Returns & exchanges" link opening the
  same form in a modal for guests; fetches nothing until opened.

Both render nothing when the plugin is disabled for the scope. All
copy is localised (`returnsRma` in the 5 storefront locales).

## Limitations

- The generic admin extension panel is read-only (stats + queue +
  settings tables); state transitions and settings edits are API
  calls (`POST admin/requests/{id}/transition`, `PUT
  admin/settings`) until a dedicated admin page is built, the same
  split GDPR had before its dedicated pages.
- No email notifications yet (the platform has no returns mail
  templates); shoppers track by RMA code + email.
- No shipping label / carrier integration, no partial-refund amounts,
  no exchange-variant picker — items are a description the admin
  reviews.
- Orders without a store/channel scope (legacy rows) cannot be
  verified and are rejected like any other mismatch, matching the
  GDPR guest flow.

## Install / enable / disable / uninstall

- **Install:** one migration
  (`20261206000001_create_ext_returns_rma.php`) creates
  `ext_returns_rma_requests`, `ext_returns_rma_events`,
  `ext_returns_rma_settings`; manifest validates (schema v2).
- **Enable:** routes mount, slot components register, default-scope
  settings are seeded (enabled, 30 days).
- **Disable:** routes unmount, slots unrender; open requests keep
  their state.
- **Uninstall (remove data):** drops the three `ext_returns_rma_*`
  tables. Core tables untouched.

## Tests

`backend/tests/Feature/ExtensionReturnsRmaTest.php` — manifest/QIT,
guest create + verification failures, validation, return window,
duplicate guard, status lookup, admin auth matrix, legal/illegal
transitions, scope isolation, settings, lifecycle.
Storefront: `apps/storefront/src/__tests__/returns-rma.test.tsx`.
