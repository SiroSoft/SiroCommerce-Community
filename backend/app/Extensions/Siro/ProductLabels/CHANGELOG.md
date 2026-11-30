# Changelog — siro/product-labels

All notable changes to this extension are documented here. Dates are UTC.

## [1.0.0] — 2026-11-26

### Added
- Rule-based product badges (New, Sale, Best seller, custom) on the
  `product-card` slot and just under the PDP title (`pdp.title` slot).
- Rules engine: a rule has `rule_key` (unique per store/channel,
  immutable), `text`, `kind` (`new` | `sale` | `best_seller` | `custom`),
  `conditions` (JSON object, all conditions must pass — AND), `priority`
  (0–1000, lower renders first) and `active`. Kind implies its canonical
  condition unless overridden (`new` → `is_new_days: 30`,
  `sale` → `on_sale: true`, `best_seller` → top 5 by units sold in the
  last 90 days via `DashboardBiReader::topProducts`); `custom` with empty
  conditions matches every product in scope.
- Cap of 3 labels per product (`MAX_LABELS_PER_PRODUCT = 3`).
- Admin CRUD for rules plus an append-only audit table
  (`ext_product_label_audit`); idempotent mutations.
- Tables `ext_product_label_rules` and `ext_product_label_audit`
  (migrations `20261126000011`, `20261126000012`).

### Fixed
- `is_new_days` dropped on cache hits: `CatalogService::show` caches the
  product row for 60s and the cache drivers JSON-encode values, so a
  cached `created_at` comes back as a `{"date": ...}` array instead of a
  `DateTime`. `RuleEvaluator::createdTimestamp()` now also accepts the
  JSON-decoded DateTime array shape (regression unit test included).
