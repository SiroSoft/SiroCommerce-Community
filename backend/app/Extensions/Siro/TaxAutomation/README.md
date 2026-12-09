# siro/tax-automation

Tax automation per store/channel: **Avalara / TaxJar provider contract**
(fake transport) or the built-in **EU VAT/OSS rules engine** over a
merchant-configured rate table, with OSS threshold tracking. Follows
`docs/contracts/EXTENSION_ECOSYSTEM_SPEC.md`; it does not modify core.
Core native tax rules still drive checkout — this plugin is the
automation/OSS calculation surface.

## Honest status

- **No default legal rates are shipped.** The rate table starts empty and
  the merchant must verify and configure rates per country/tax class
  (basis points, e.g. `1900` = 19%). A missing rate calculates tax 0 with a
  `rate_not_configured:CC` warning — the engine never invents a percentage.
- **Avalara/TaxJar are not live-verified.** They run through
  `FakeTaxTransport` (deterministic, offline, `source: "fake"`,
  `provider_not_live_verified` warning). Live use needs merchant provider
  accounts plus a live transport verified against the provider sandbox.
- **VAT ID validation is format-only** (prefix + per-country shape). It
  does not query VIES and does not prove registration; reverse-charge
  results carry `vat_id_format_only_not_vies_verified`.
- Credentials are never returned in full (`api_key_masked` `••••last4` +
  `api_key_set`); sending the masked value keeps the stored secret,
  `clear_credentials: true` wipes it. Credentials are stored in the
  database for a future live transport — protect database access
  accordingly.

## EU VAT/OSS engine

`EuVatEngine` decides which country's configured rate applies:

| Situation | Scheme | Rate |
|---|---|---|
| Domestic | `domestic` | origin |
| EU → outside EU | `export_outside_eu` | 0 |
| EU → EU B2B, valid-format VAT ID | `reverse_charge` | 0, `reverse_charge: true` |
| EU → EU B2C, OSS enabled or threshold exceeded | `oss_destination` | destination |
| EU → EU B2C, below threshold, OSS not enabled | `below_threshold_origin` | origin |
| Outside EU → EU | `destination` (+ `import_vat_or_ioss_may_apply`) | destination |
| Other cross-border | `destination` | destination |

The OSS threshold defaults to EUR 10,000 (`oss_threshold_minor: 1000000`,
`oss_currency: EUR`) — the EU-wide micro-business threshold for
cross-border B2C supplies. It is a merchant-configurable setting; verify
it for your registration. Sales recorded through admin calculate
(`record_sale: true`) accumulate in `ext_tax_automation_ledger` for the
calendar year; `GET admin/oss` reports year-to-date, remaining, exceeded
and a per-destination breakdown. Crossing the threshold without OSS
enabled adds `oss_threshold_exceeded_registration_required`.

Tax classes: `standard`, `reduced`, `zero`. `prices_include_tax` can be set
per scope or per calculation.

## Routes

Mounted under `/api/ext/siro/tax-automation/`:

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `admin/settings` | `tax-automation:manage` | Settings + localized admin table |
| `PUT` | `admin/settings` | `tax-automation:manage` | Save settings (Idempotency-Key required) |
| `GET` | `admin/rates` | `tax-automation:manage` | Configured rates + localized table |
| `POST` | `admin/rates` | `tax-automation:manage` | Upsert `{country, tax_class, rate_basis_points, label?, source_note?}` |
| `DELETE` | `admin/rates/{id}` | `tax-automation:manage` | Delete a configured rate |
| `POST` | `admin/calculate` | `tax-automation:manage` | Calculate; `record_sale: true` records into the OSS ledger |
| `GET` | `admin/oss` | `tax-automation:manage` | OSS threshold position + localized table |
| `POST` | `public/calculate` | none, throttled | Checkout-facing calculate; never records, `enabled: false` + tax 0 while disabled |

Calculate input: `destination_country`, `amount_minor` (required),
`origin_country` (or configured), `customer_type` (`b2c`/`b2b`), `vat_id`,
`tax_class`, `currency`, `prices_include_tax`. Output: `scheme`,
`rate_country`, `rate_basis_points`, `net_minor`, `tax_minor`,
`gross_minor`, `reverse_charge`, `vat_id_format_valid`, `oss{...}`,
`warnings[]`, `source`, `live_verified: false`.

## Uninstall behavior

- **Disable**: unmounts routes, keeps settings/rates/ledger.
- **Uninstall remove data**: migration `down()` drops the three
  `ext_tax_automation_*` tables; core tables are untouched.
