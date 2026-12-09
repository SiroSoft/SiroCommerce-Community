# Blog & Content (`siro/blog`)

Storefront blog scoped per store/channel: posts with categories, tags,
draft/published/scheduled states, cover image, SEO meta and a sanitized
rich-text body, plus a public list/detail/category/search/related
contract, an RSS feed, and a footer link slot.

## Why this exists (and what it does not replace)

The core admin `posts` table is an unscoped skeleton CRUD with no
storefront contract, scheduling or SEO fields. This plugin is the
scoped, storefront-facing blog: every table carries
`store_id`/`channel_id`, visibility is decided by the backend, and the
storefront renders `/blog`, `/blog/{slug}` and
`/blog/category/{slug}` from the public contract. It does not migrate
or read core `posts` rows — merchants re-create content here (or a
future importer can copy it over).

## Settings (admin, per store/channel)

`GET|PUT /api/ext/siro/blog/admin/settings` (permission `blog:manage`)

- `enabled` (default off; while off the public contract returns
  `enabled: false` with no posts and the footer link hides),
  `title`, `description`, `posts_per_page` (1–50, default 12)

## Posts (admin CRUD)

`GET|POST /api/ext/siro/blog/admin/posts`,
`GET|PUT /api/ext/siro/blog/admin/posts/{id}`,
`POST /api/ext/siro/blog/admin/posts/{id}/delete`

- `title` (required), `slug` (auto-generated from the title with
  diacritics folded, e.g. `Bài viết mới` → `bai-viet-moi`; collisions
  get a `-2`, `-3`… suffix within the scope), `excerpt` (plain text;
  auto-derived from the body when empty), `body` (rich-text HTML,
  sanitized on save, max 200 KB)
- `cover_image_url`, `category_slug` or `category_id`, `tags` (list of names, max 20; stored as name+slug pairs)
- `status`: `draft` | `published` | `scheduled`; `published_at`
  (required for scheduled; defaults to now when publishing)
- `author_name`, `featured`, SEO: `seo_title`, `seo_description`,
  `seo_keywords`, `og_image_url`, `canonical_url` (public `seo.*`
  falls back to title/excerpt/cover when unset)
- Admin list filters: `?status=&search=&page=&per_page=`

A post is **live** when the blog is enabled, status is published or
scheduled, and `published_at` is not in the future. Scheduled posts
therefore go live by time comparison on read — no cron job, and the
stored status stays `scheduled` (the admin shows `is_live`).

## Categories & tags (admin)

`GET|PUT /api/ext/siro/blog/admin/categories` (create, or update by
`id`; an explicit `slug` owned by another category is a 422 conflict,
never a silent overwrite), `POST /api/ext/siro/blog/admin/categories/delete`
(posts in the category become uncategorized, they are not deleted),
`GET /api/ext/siro/blog/admin/tags`,
`POST /api/ext/siro/blog/admin/tags/delete` (removes the tag from
every post in scope). Tags have no table of their own; the tag list is
the scoped aggregate over post `tags_json` with counts.

## Public contract (storefront, no auth)

- `GET public/posts?category=&tag=&search=&page=&per_page=` — live
  posts only (featured first, then newest), with categories, tags and
  pagination. Search matches title/excerpt/body/tags (`LIKE`, escaped).
- `GET public/posts/{slug}` — one live post + `related` (same category
  first, then shared tags, newest first, max 4). Draft, future and
  unknown slugs all return 404.
- `GET public/categories` — categories with live post counts.
- `GET public/rss?site_url=https://shop.example` — RSS 2.0 of the
  latest 20 live posts; `site_url` must be a bare http(s) origin and
  makes item links absolute (otherwise root-relative). The storefront
  proxies it at `/blog/rss.xml`.

## XSS posture

Bodies are sanitized on save against an allowlist (paragraphs,
headings, lists, links, images, tables, quotes, code…): dangerous
tags (`script`, `iframe`, `form`, `svg`, …) are dropped with their
content, unknown tags are unwrapped, event/style attributes never
survive, and `href`/`src` must be http(s), root-relative, fragment or
`mailto:` (links also get `rel="noopener noreferrer"`). Cover/OG/
canonical URLs follow the same rule. The storefront re-sanitizes with
`sanitizeCmsHtml` at render time (defense in depth).

## Limits

- No comments, no author accounts/avatars, no post revisions, no
  media upload (cover/OG are URLs — use the media library), no
  per-locale post translations (one content set per store/channel;
  UI copy is localized in EN/VI/DE/JA/ZH), no view counters, no
  sitemap inclusion yet, search is `LIKE`-based (no full-text index).
- Body input is capped at 200,000 bytes; on MySQL the column is
  widened to `LONGTEXT` by the migration (plain `TEXT` caps at
  65,535 bytes and strict mode would reject larger posts).

## Verification status

Pure internal logic — no provider, no fake transport. Covered by
backend Feature tests (CRUD, slug generation/collision, scheduling
visibility, category/tag flows, search, related, RSS, XSS sanitizer,
scope isolation, auth matrix, packaging/QIT-lite), storefront vitest
(footer link gating, list/detail rendering, search/category/related)
and admin vitest (post/category/settings CRUD UI in 5 locales).
