# Product Auctions (`siro/product-auctions`)

Timed auctions for one product (or one variant), scoped per
store/channel and priced in the product's currency. Amounts are
integer minor units everywhere — never floats.

## Auction lifecycle (admin)

`GET|POST /api/ext/siro/product-auctions/admin/auctions`,
`POST .../admin/auctions/{id}/publish|cancel|close|delete|reject-proof`,
`GET .../admin/auctions/{id}/bids`, `GET .../admin/products?q=`
(permission `product-auctions:manage`)

- Fields: `product_id`, optional `variant_id`, `title`,
  `start_price_minor`, optional `reserve_price_minor` (≥ start),
  `bid_increment_minor`, `starts_at`, `ends_at`,
  `anti_sniping_minutes`, `extension_minutes`.
- Status flow: `draft` → `live` (publish) → `ended` (end time or
  admin close) or `cancelled`. Only drafts can be edited or deleted;
  price rules never change under placed bids. Open (draft/live)
  auctions may not overlap: a null-variant auction sells the whole
  product, so it blocks every variant auction of that product and
  vice versa (different variants are distinct units and may run side
  by side), so the same unit cannot be sold twice.
- Cancelling a live auction voids its bids and notifies every bidder.
- A live auction whose `starts_at` is in the future shows as
  *scheduled* on the storefront and rejects bids until it starts.

## Bidding (storefront)

- `GET .../public/auctions?product_id=` and
  `GET .../public/auctions/{id}` (`optional-auth`: guests read
  anonymously, a signed-in viewer is attached) — live/scheduled/ended
  auctions with viewer-truthful `is_highest_bidder` / `is_winner` /
  `is_offered` / bid `is_mine`, and the winner-only `order_id`, plus
  current bid, minimum next bid, countdown inputs (`starts_at`,
  `ends_at`, `server_now`), reserve-met flag and a bid history with
  partially masked bidder names (`A*** N***`). Draft/cancelled
  auctions and other currencies/stores are indistinguishable 404s.
  The reserve amount itself is never exposed.
- `POST .../auctions/{id}/bid` `{amount_minor}` requires sign-in;
  the bidder identity is the session user, never a request field.
  First bid ≥ start price; later bids ≥ current bid + increment.
  The highest bidder cannot outbid themselves (no proxy/max bidding).
- **Race safety:** each bid runs in a transaction that locks the
  auction row (`SELECT ... FOR UPDATE` on MySQL), re-reads the
  current price under the lock, then inserts. Two simultaneous bids
  serialize; the loser is revalidated against the new price and
  rejected if below the new minimum.
- **Idempotency:** the `Idempotency-Key` header is stored per bid;
  a retry with the same key and amount returns the original bid, the
  same key with a different amount is a 422 conflict.
- **Anti-sniping:** a bid inside the final `anti_sniping_minutes`
  extends `ends_at` to bid time + `extension_minutes` (capped at 50
  extensions).
- Bids are rejected when the product/variant was deleted or
  deactivated mid-auction.

## Settlement

Settlement is **lazy but exact**: every read, bid and admin action
first finalizes auctions past their end time, wins past their payment
deadline and offers past theirs. Every transition (finalize, win
expiry, offer expiry, offer accept) runs in a transaction that locks
the auction row and compare-and-swaps the settlement state;
notifications and order/reservation side effects run once, after
commit, so concurrent readers cannot duplicate offers or overwrite a
relist. There is
no background scheduler hook in the extension runtime, so an auction
that ends while nobody looks at the store settles on the next touch;
the admin *Close now* action settles immediately.

- No bids, or top bid below reserve → `ended` / `no_sale`, no order.
- Reserve met → winner recorded and a **real core order** created at
  the winning price: one unit reserved through the core inventory
  port (committed when paid, released if the win expires unpaid, so
  offer/relist never double-decrements stock), order + line +
  pending payment (provider `bank_transfer`) through the core order
  port, state `pending → awaiting_payment`, `order.placed` emitted.
  The winner gets a pay CTA deep-linking to the core account order
  (`/account?order=<order_id>#orders`, winner-only `order_id` in the
  API) and pays
  before `payment_deadline_at` (settings `payment_window_hours`,
  default 48) through the core bank-transfer proof flow: submit proof
  in the order detail, merchant verifies/captures in admin, which
  marks the order paid and commits the reserved unit. Honest limit:
  core has no gateway checkout session for a pre-created order, so
  card/gateway payment for auction wins is not supported — bank
  transfer proof is the payment path. Shipping and tax are 0 on the auction order — the winning bid
  is the grand total; merchants who need shipping/tax on top must
  adjust the order in core admin (documented limit).
- If the product is gone or out of stock at settlement, no order is
  created, settlement is `failed`, and the winner is notified that
  the merchant must resolve it manually.
- **On-time proof freezes expiry.** If the winner submits
  bank-transfer proof on or before `payment_deadline_at`, settlement
  moves to `awaiting_verification` and expiry is frozen — the order
  is never cancelled and the item never offered to the next bidder
  while the merchant verifies, however long that takes. The winner
  is notified the proof is being verified and merchant staff
  (admin/owner users) are notified a proof needs verification
  (in-app + email when the mailer is configured); the admin auctions
  list shows *Proof awaiting verification*. Merchant capture marks
  the order paid and settlement `paid` as usual. If the merchant
  rejects the proof (`POST .../admin/auctions/{id}/reject-proof`, or
  the *Reject proof* button in admin), the current proof is cleared
  from the core payment (proof history rows stay for audit), the win
  reopens as `awaiting_payment` for a short resubmission window —
  the smaller of `payment_window_hours` and 24 hours, at least 1
  hour — and the winner is notified with the new deadline. A proof
  resubmitted inside that window freezes expiry again; if the window
  lapses with no on-time proof, the normal expiry action below
  applies. A proof first submitted *after* the deadline does not
  freeze anything.
- Unpaid win past the deadline (and no on-time proof): the winner
  is notified the win
  expired, the unpaid order is cancelled, then
  settings `expiry_action` applies — `offer_next` offers the item to
  the next-highest distinct bidder at their own bid
  (`POST .../auctions/{id}/accept-offer`, same payment window; a
  retry by the accepter after a lost response replays the accepted
  state instead of erroring;
  lapsing offers notify the offered bidder and walk down the bidder
  list), `relist` starts a fresh
  live auction with the same rules for `relist_duration_hours`, or
  `none` closes as `expired`.

## Settings

`GET|PUT .../admin/settings`: `enabled`, default anti-sniping /
extension minutes, `payment_window_hours`, `expiry_action`
(`offer_next|relist|none`), `relist_duration_hours`, `notify_winner`,
`notify_outbid`. Disabling hides auctions from the storefront
(including the footer/my-account links, gated on
`GET .../public/status`) and blocks publishing/bidding/accepting
offers; existing data is kept and settlement pauses for customer
surfaces until re-enabled — opening My Auctions while disabled never
expires a win or walks an offer. Admin surfaces (list, status,
cancel, close, reject-proof) still settle due auctions while
disabled, so the merchant can always finish in-flight wins.
The admin auction list is cursor-paginated (`?limit=&cursor=`,
`next_cursor` in the response; the admin page loads more on demand).
Settlement scans run one bounded, deadline-ordered query per
transition, so a backlog of frozen proof-verification wins cannot
starve live auctions or expiring wins.

## Notifications (honest limits)

Outbid, won, second-chance offer, offer-expired, win-expired,
proof-awaiting-verification (winner), proof-submitted (merchant
staff) and proof-rejected,
reserve-not-met, cancelled and settlement-failed events write an
in-app notification row (visible in `GET .../mine`, mark-read via
`POST .../mine/notifications/read`) and, when the corresponding
notify setting is on, a plain-text email through the core mailer.
The in-app row always lands; `notify_winner` gates winner/offer
email (incl. proof-pending/proof-rejected) and `notify_outbid`
gates bidder email (outbid + cancelled). Merchant proof-submitted
email to admin/owner users is not gated by either toggle.
Copy is localized (en/vi/de/ja/zh) from structured params — `mine`
re-renders in the reader's locale and money is formatted for
locale+currency, never raw minor units. Each row records the real `email_status`
(`sent` / `failed` / `not_configured` / `not_requested`) — nothing
claims an email was sent when it was not. There is no push/SMS, no
HTML template and no retry queue.

Other limits: single-unit auctions only (quantity is always 1); no
proxy/auto bidding, buy-it-now, bid retraction, deposits or seller
(marketplace) auctions — the merchant is always the seller; winner
checkout does not collect a shipping address (the order carries the
winner's account email; fulfilment details are handled in core
admin); countdowns rely on lazy settlement, so pair this with the
admin close action if you need hard real-time endings.

## Verification status

Pure internal logic — no provider, no fake transport. Covered by
backend Feature tests (lifecycle + validation matrix, bidding rules,
masking, idempotent retry, anti-sniping, reserve/no-sale, winner
order + stock + deadline, offer-next walk, relist, cancel-with-bids,
scope/currency isolation, deleted-product and out-of-stock edges,
auth matrix, viewer state over HTTP incl. winner proof submission,
null-variant overlap, disabled-pause settlement, frozen-backlog
starvation, cursor pagination, scope-filtered merchant proof
notifications, on-time proof freeze + reject/reopen +
late-proof expiry, accept-offer retry replay, long-Unicode-title
notifications, guest-order proof authorization, notification
i18n/email settings,
packaging/QIT, disable/uninstall) on SQLite and MySQL, a forked
real-MySQL concurrent expiry-settlement + accept-race check, admin
vitest (editor + settings + localized enums) and storefront vitest
(PDP panel, auction page, countdown, bid form, winner pay CTA,
session restore).
