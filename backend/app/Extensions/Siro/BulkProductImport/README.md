# Bulk Product Import (`siro/bulk-product-import`)

Merchant bulk product import from a spreadsheet, scoped per
store/channel/locale/currency: upload a CSV or XLSX file, map its
columns to catalog fields, dry-run the whole file, then run the import
as a resumable batch job with progress and history. Rows upsert by
SKU, so re-running the same file never duplicates a product — rows
that already match the catalog are skipped.

This is the advanced layer above the core fixed-column CSV import
(`POST /api/admin/products/import`): column mapping, XLSX, human price
formats, images/attributes, batch progress, job history and a
downloadable error report.

## Flow (admin, permission `bulk-product-import:manage`)

All routes live under `/api/ext/siro/bulk-product-import/`.

1. `GET admin/template?format=csv|xlsx` — starter template with two
   example rows.
2. `POST admin/preview` (multipart `file`) — headers, first 5 sample
   rows, row count, a suggested mapping (header aliases in
   EN/VI/DE/JA/ZH, accent-folded), the file fingerprint, and a warning
   when the identical file was imported before. Writes nothing.
3. `POST admin/validate` (multipart `file` + JSON `mapping` +
   `settings`) — full dry-run: every row is validated against the
   mapping, settings and the live catalog (existing SKU scope, slug
   conflicts, category/brand existence, reserved stock). Returns
   would-create / would-update / skipped / failed counts plus
   per-row, per-column errors and warnings. **Writes nothing** — no
   products and no job history.
4. `POST admin/jobs` (same payload) — creates a job with its rows
   stored server-side (`queued`).
5. `POST admin/jobs/{id}/process` `{batch_size}` — processes the next
   batch (default 200, max 1000) and returns progress. The admin UI
   loops this call until the job completes; a short-lived lock makes
   concurrent processors safe (the loser gets `409`), and a crashed
   processor's lock expires after 120s so any job can be resumed from
   history. `GET admin/jobs`, `GET admin/jobs/{id}` (with the first
   200 issues), `POST admin/jobs/{id}/cancel`,
   `POST admin/jobs/{id}/delete` (finished jobs only),
   `GET admin/jobs/{id}/errors` (CSV report), `GET admin/status`.

API clients may send the sheet inline instead of multipart: `content`
(CSV text) or `content_base64` (XLSX bytes) plus `filename`, with
`mapping`/`settings` as JSON objects.

Job states: `queued`, `running`, `completed`,
`completed_with_errors`, `failed` (resumable), `cancelled`. Good rows
import even when sibling rows fail; each row's product/variant/stock/
image/attribute writes are one transaction.

## Mapping and fields

`mapping` is `{columnIndex: field|null}`; `sku` must be mapped exactly
once and no field may be mapped twice. Target fields:

| Field | Notes |
| --- | --- |
| `sku` | Required. 1–64 chars `[A-Za-z0-9._-]`, stored uppercase, unique across the catalog. A SKU owned by another scope is a row error, never hijacked. Duplicated inside the file: later rows fail. |
| `name` | Required for a new SKU, max 191 chars. |
| `slug` | Optional; slugified. Explicit slug conflicts — against the catalog or duplicated inside the file — are row errors in the dry-run and the import alike; auto-generated slugs get a numeric suffix. |
| `price` | Required for a new SKU. Human amount in the scope currency (see Prices). Zero is allowed but warned. |
| `compare_at_price` | Must be ≥ price. `-` clears it. |
| `stock` | Non-negative integer, max 1,000,000, written through the core inventory ledger (`default` source). Cannot go below the reserved quantity. |
| `description` | Max 10,000 chars. `-` clears. |
| `category` | Slug, exact name, or `Parent > Child` path (max 5 levels; deeper paths are row errors). Archived categories are refused with a row error, even with create-missing on. `-` clears. |
| `brand` | Slug or exact name. Archived brands are refused with a row error, even with create-missing on. `-` clears. |
| `image_url` | One URL or up to 10 pipe-separated. `-` clears. See Images. |
| `status` | `draft` / `active` / `archived` (aliases: published/enabled/live → active, disabled/hidden/inactive → draft, 1/0, yes/no). Lifecycle `publish_state` is kept in sync. |
| `tags` | Comma/pipe separated, max 20. `-` clears. |
| `weight_g` | Non-negative integer grams. |
| `attributes` | `key=value; key2=value2`, max 20 pairs, stored in `product_attributes`. Update upserts pairs; `-` deletes all. |

Empty cells mean "no change" on update and "default" on create
(partial-update semantics). Settings: `mode`
(`upsert` default, `create_only` skips existing SKUs, `update_only`
skips new SKUs), `create_missing_categories` (also creates missing
brands; created taxonomy persists even if that row later fails, and is
reused by the next run), `default_status` for new rows without a
status cell (`draft` default, or `active`).

Each row creates/updates one simple product with one variant (the
SKU). Configurable products with several variants are imported as one
row per variant SKU, each becoming its own simple product — variant
grouping is out of scope.

## Prices

Prices are human amounts in the scope currency, parsed to integer
minor units with the currency exponent (VND/JPY = 0, USD/EUR/CNY = 2)
and the scope locale's separator convention: `1.299.000` (vi/VND),
`1,299.50` (en/USD), `1.299,50` (de/EUR), `19,99` and `19.99` all
parse exactly; an optional currency symbol/code is stripped.
Ambiguous or over-precise amounts (e.g. `19.999` in an en/USD scope,
negative amounts, bad digit grouping) are row errors, never guessed.
Thousands grouping in stock/weight (`1.000`, `1,000`) is accepted.

## Files and limits

- CSV: comma, semicolon, tab or pipe delimited (auto-detected);
  UTF-8 with/without BOM, UTF-16, or legacy Windows-1258 (Vietnamese
  Excel) encodings. Quoted multiline cells are supported.
- XLSX: first worksheet, cached cell values (shared/inline strings,
  numbers, booleans). Formula cells use their cached value; date
  cells arrive as serial numbers. Legacy `.xls` is refused with a
  clear message. No spreadsheet library is bundled, so the reader is
  a small built-in one with archive guards: at most 100 zip entries,
  20MB per part, 50MB total uncompressed, compression ratio ≤ 100,
  XML parsed without network access and entity declarations refused.
- Limits: file ≤ 2MB (also raise `MAX_BODY_SIZE_MB` on the server if
  you raise this), ≤ 5,000 data rows, ≤ 50 columns, ≤ 10,000 chars
  per cell. The first row is the header; fully empty rows are ignored.
  Job rows are stored in a JSON column (LONGTEXT-backed on MySQL), so
  the full 5,000-row sheet fits server-side; this is covered by a
  real-MySQL test that creates and processes a ≥1,000-row job.
- The error report CSV carries row number, SKU, level, field, message
  and the original cells, with a UTF-8 BOM and spreadsheet
  formula-injection escaping on **every** written cell — headers,
  SKUs, field names and messages included, not just the row cells. At most 1,000 issues are stored per job
  (the total error count is always exact; the report says when it is
  truncated).

## Images (no SSRF surface)

Image URLs are validated and stored for the storefront browser to
load; the importer **never fetches them server-side**. Only `http(s)`
URLs on standard ports without credentials, or root-relative paths,
are accepted; literal private/loopback/reserved IP hosts are refused
in every spelling browsers resolve — dotted quad, short forms
(`127.1`), octal (`0177.0.0.1`), hex (`0x7f.1`), single-number
(`2130706433`), percent-encoded/fullwidth digits, trailing-dot
hosts, and IPv6 forms embedding an IPv4 address
(`[::ffff:127.0.0.1]`, NAT64, 6to4) — as are `localhost`,
`*.local` and `*.internal`. CGNAT, link-local, documentation,
benchmarking and multicast space is refused too. (DNS names are not
resolved server-side; a public name that resolves privately is the
storefront browser's / DNS operator's concern, since nothing is
fetched here.) `http://` URLs import with a warning. On update a non-empty
image cell replaces the product's whole image set.

Job rows (the parsed sheet) are stored with the job so it can resume
and produce its error report; deleting a finished job purges them.
Imported products are core catalog data and survive extension
uninstall; only `ext_bulk_import_jobs` is dropped.

## Known limitations

- The admin page copy is localized (en/vi/de/ja/zh), but two surfaces
  are English-only for now: the admin sidebar entry ("Bulk product
  import", like every other nav label in the admin shell) and the
  backend per-row error/warning messages shown in the issues list and
  the error report. Localizing row messages needs a message-code
  contract between backend and admin; it is not faked client-side.

## Verification status

Pure internal logic — no provider, no fake transport. Covered by
backend Feature tests (preview/mapping suggestions, dry-run purity,
create/update/skip idempotency, modes, per-row errors with partial
success, duplicate SKU, scope conflicts, price/stock parsing matrix,
category/brand creation + archived/too-deep refusal, duplicate explicit slug, image URL guards (inet_aton + IPv4-mapped IPv6 spellings), a ≥1,000-row job on real MySQL, CSV encodings/delimiters,
XLSX round-trip + zip-bomb refusal, batch progress/resume/cancel,
error report escaping, auth matrix, packaging/QIT,
disable/uninstall) and admin vitest (upload → mapping → dry-run →
progress → history).
