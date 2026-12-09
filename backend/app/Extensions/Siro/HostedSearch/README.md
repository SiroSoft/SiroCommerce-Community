# Hosted Search (`siro/hosted-search`)

Algolia / Typesense hosted catalog search, scoped per store/channel.

## Why this exists (and what it does not replace)

Core already ships catalog search: a Meilisearch adapter
(`CATALOG_SEARCH_PROVIDER=meili`, `SEARCH_URL`/`SEARCH_API_KEY`) with a
native SQL fallback. This plugin adds the two hosted providers merchants
commonly bring with them — **Algolia** and **Typesense** — without
touching core search. If this plugin is disabled, unconfigured, or the
provider errors, the public search contract falls back to the same
native SQL catalog search core uses (`fallback: true` in the response),
so a provider outage never takes storefront search down.

## Settings (admin, per store/channel)

`GET|PUT /api/ext/siro/hosted-search/admin/settings`
(permission `hosted-search:manage`)

- `enabled`, `provider` (`algolia` | `typesense`)
- Algolia: `algolia_app_id`, `algolia_admin_api_key`,
  `algolia_search_api_key` (optional; falls back to the admin key),
  `algolia_index_name`
- Typesense: `typesense_host` (http(s) URL, e.g.
  `https://xyz.a1.typesense.net:443`), `typesense_api_key`,
  `typesense_collection_name`

Keys are stored encrypted at rest (sodium secretbox, key derived from
`APP_KEY`, `JWT_SECRET` fallback) and are only ever returned masked
(`••••1234` plus a `has_*` flag). Sending the masked placeholder back
keeps the stored key; sending an empty string clears it. Rotating
`APP_KEY` makes stored keys unreadable — re-enter them.

## Index sync

- `POST admin/reindex` — full upsert of every active, non-archived
  product in scope, batched by 500. Provider failures are recorded and
  reported (`indexed`/`failed`/`error`), not thrown.
- `POST admin/sync-product` `{product_id}` — incremental: upserts the
  product, or deletes it from the index when it is missing, inactive,
  or archived in scope.
- `POST admin/delete-product` `{product_id}` — explicit index delete.
- `GET admin/status` — configured flag, products in scope, last sync
  status/count/time/error. Also rendered as the admin "Index sync
  status" panel.

Documents reuse the core `CatalogIndexDocumentBuilder`, so hosted
documents carry the same fields as the Meilisearch index (`id`, `name`,
`description`, `tags`, `category`, `brand`, `status`, `archived`,
`min_tier`, `store_id`, `channel_id`, `locale`, `currency`,
`price_minor`, `in_stock`, `created_at`, `slug`). Algolia receives
`objectID = id` via the batch API (`addObject`/`deleteObject`);
Typesense receives JSONL import (`action=upsert`) and per-document
DELETE.

**Typesense collection schema**: create the collection before the first
reindex with at least `name`/`description`/`tags` (string/string[]),
`store_id`/`channel_id`/`slug`/`currency` (string, facet),
`price_minor` (int64), `in_stock` (bool). **Algolia**: configure
`store_id` and `channel_id` as `filterOnly` facet attributes, since
search always filters by scope.

## Storefront search

`GET /api/ext/siro/hosted-search/search?q=...&limit=20&offset=0`
(public, throttled) returns
`{query, provider, fallback, total, ids, items[]}` where items carry
`id`, `name`, `slug`, `price_minor`, `currency`, `in_stock`. The
storefront header slot (`apps/storefront/src/plugins/hosted-search`)
renders a search box over this contract and links hits to
`/product/{slug}`; copy is localized in EN/VI/DE/JA/ZH.

## Verification status

**Not live-verified.** No Algolia/Typesense account keys were available
in this environment, so provider calls are covered by fake-transport
contract tests (payload mapping, headers, response normalization,
fallback) only. Before production use, run one real reindex + search
against a sandbox Algolia app and a Typesense collection and confirm
facet/filter configuration as described above.
