# Form Builder (`siro/form-builder`)

Merchant-defined forms scoped per store/channel: build a form in the
admin, publish it, and shoppers fill it in on the storefront at
`/forms/<slug>` (published forms are also linked from a footer embed).
Submissions land in an admin inbox with a `new` / `read` / `archived`
workflow, filtering, search and CSV export.

## Forms (admin)

`GET|POST /api/ext/siro/form-builder/admin/forms`,
`POST .../admin/forms/publish`, `POST .../admin/forms/delete`
(permission `form-builder:manage`)

- `slug` (unique per store/channel, `^[a-z0-9][a-z0-9-]{0,79}$`),
  `title`, `description`, `published`, `success_message`
- `fields[]` — ordered, at most 50. Each field:
  - `key` (`^[a-z][a-z0-9_]{0,63}$`, unique; `_hp` is reserved)
  - `type` — `text`, `email`, `phone`, `textarea`, `select`, `radio`,
    `checkbox`, `date`
  - `required`, `placeholder`, `help_text`
  - `labels` — multilingual map keyed by locale (`en`, `vi`, `de`,
    `ja`, `zh`); a plain `label` string is stored as `en`. Rendering
    falls back requested locale → `en` → first non-empty label → key,
    so a form authored in one language still renders everywhere.
  - `options[]` — for `select`/`radio` (required) and `checkbox`
    (optional: with options it is a multi-choice list, without options
    it is a single consent checkbox). Options are strings or
    `{value, label|labels}` with the same label fallback.
  - validation — `min_length`, `max_length`, `pattern` (regex, max 200
    chars, must compile)
- `notify_email` — optional notification recipient (see Mail below)
- `rate_limit_per_hour` — per form + IP submission cap (default 10,
  `0` disables; max 1000)

Deleting a form also deletes its submissions.

## Public storefront contract

- `GET .../public/forms` — published forms (`slug`, `title`) for the
  footer embed
- `GET .../public/forms/{slug}` — one published form with labels
  resolved for the request locale. Draft and unknown slugs are both
  `404` (indistinguishable).
- `POST .../public/forms/{slug}/submit` — body
  `{values: {<field key>: <value>}, _hp: ""}` with an
  `Idempotency-Key` header. Values are validated server-side: required,
  email/phone/date formats, option membership, length and pattern
  rules; unknown field keys are rejected (`422`).

## Spam guards

- **Honeypot** — the hidden `_hp` field must stay empty. A filled
  honeypot gets an accepted-looking `201` with a throwaway id and
  stores nothing, so bots cannot tell they were filtered.
- **Rate limit** — submissions per form + IP (stored as a salted HMAC,
  never the raw IP) are capped per hour (`429` when exceeded), on top
  of the route throttle (10/min). The count check and insert are one
  atomic step, so a parallel burst cannot slip past the cap.
- **Pattern safety** — field `pattern` regexes are full-match (HTML
  `pattern` parity); nested/ambiguous quantifiers and backreferences
  are rejected at save time and backtracking is capped per match.

## Submissions (admin)

`GET .../admin/submissions?form_slug=&status=&q=&limit=&offset=`
(paginated; the response carries the unpaged `total`),
`POST .../admin/submissions/status` `{id, status}`,
`GET .../admin/submissions/export?form_slug=&status=&q=` (CSV)

CSV has one column per field key (union across exported forms) plus
metadata; cells are escaped against spreadsheet formula injection
(including after leading spaces). Exports cap at 5,000 rows and say
so via the `X-Form-Builder-Export-Truncated` header.
`GET .../admin/status` reports form/submission counts and whether the
core mailer is configured.

## Mail (honest limits)

Notification email is **not** faked. When a form sets `notify_email`
**and** the core mailer (`App\Support\Mailer`) reports itself
configured, a plain-text notification is sent through it. Every
submission records the real outcome in `notification_status`:
`sent`, `failed`, `not_configured` (notify address set but mail not
configured — nothing was sent), or `not_requested`. There is no
auto-reply to the submitter, no HTML template, and no retry queue;
delivery guarantees are exactly the core mailer's.

Other limits: no file-upload fields, no multi-step/conditional logic,
no CAPTCHA (honeypot + rate limit only), form title/description are
single-language (field and option labels are multilingual). The admin
editor edits option labels as a single `value|Label` line (the `en`
label); other locales' option labels set through the API are preserved
across admin re-saves. Creating a form whose slug already exists is
rejected (`create_only`) instead of overwriting it.

## Verification status

Pure internal logic — no provider, no fake transport. Covered by
backend Feature tests (field/option validation, label fallback,
publish/unpublish visibility, honeypot, rate limit, submission
validation matrix, inbox filters/status, CSV export + formula
escaping, notification outcomes with an injected mail provider, scope
isolation, auth matrix, packaging/QIT, disable/uninstall), admin
vitest (form editor + inbox), and storefront vitest (footer embed,
`/forms/<slug>` rendering + submit).
