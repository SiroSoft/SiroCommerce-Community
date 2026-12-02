# Catalog changes — raise-8 assembly (NOT applied to catalog.json)

These edits are recorded here for the parent to apply once; `catalog.json`
itself was NOT modified in the lane branches (per lane instructions).
Sections below are concatenated from the lane CATALOG-CHANGES.md files.

## Manifest id rename (2 Dec 2026): `flat-rate` → `siro/flat-rate-shipping`

The Extension QIT pack gate (`ExtensionPackageInstaller`) requires a
lowercase `vendor/name` manifest id and rejected the bare `flat-rate`.
Renamed in `backend/app/Extensions/Siro/FlatRateShipping/manifest.json`
(id + license sku `siro-flat-rate-shipping`), `Extension::EXTENSION_ID`, routes
(now `/api/ext/siro/flat-rate-shipping/…`), and the catalog overlay item id in
`backend/resources/ecosystem/catalog.json` (public feed regenerated).
Permissions (`flat-rate:manage`), the shipping provider key (`flat`,
`SHIPPING_PROVIDER=flat`) and settings storage are unchanged.

---

# Catalog changes — raise-8 batch 1 (NOT applied to catalog.json)

These edits are recorded here for the parent to merge; `catalog.json`
itself was NOT modified in this branch (per lane instructions).

## siro/abandoned-cart-pro

### 1. `description` — drop the unqualified "(email + SMS)" claim

Current:
> Multi-step abandoned-cart reminders (email + SMS), AI copy drafts, reporting and segmentation. Requires siro/abandoned-cart.

Proposed:
> Multi-step abandoned-cart reminders (email; SMS steps are prepared only — no SMS provider in core yet), AI copy drafts, reporting and segmentation. Requires siro/abandoned-cart.

Reason: SMS steps are prepared, never sent — there is no SMS provider
in core and Customer has no phone field. The README already says this
honestly; the catalog copy did not. (Evaluation 30 Nov 2026, item 9.)

### 2. `changelog` — same qualification + scheduler tick

Current:
> Initial Pro release: multi-step reminders, SMS outbox, AI copy drafts with approval, reporting and segmentation.

Proposed:
> Initial Pro release: multi-step reminders, SMS outbox (prepared only, needs provider), AI copy drafts with approval, reporting and segmentation. Pro steps now run automatically on the abandoned-cart-pro.due scheduler tick (commerce:scheduled, every 5 minutes).

### 3. `status` — KEEP `planned` (no change)

Decision: do NOT flip to `published` in this lane.

- `EcosystemCatalogTest.php:130` asserts `planned` for this package, and
  the same convention holds for the other two unsold Pro packages
  (`siro/review-requests-pro`, `siro/gift-cards-pro`).
- Every `published` Pro item in the catalog carries a signed artifact
  (`artifact_url` + `sha256`): `siro/affiliate`, `siro/atelier-noir`,
  `siro/apothecary-calm`. This package has `artifact_url: null` and
  `sha256: null` — no signed artifact has been built/published for it.
- Flipping the status without an artifact would misrepresent commercial
  availability (the ecosystem install flow for Pro requires the signed
  artifact). Status becomes `published` at release time, when the
  artifact is built and the catalog entry gains `artifact_url`/`sha256`/
  `signature` — together with updating the test assertion.

---

# Catalog changes — lane 3 (raise-to-8.0: Flat Rate / Shipping Fee Rules / Affiliate)

Branch: `fix/raise8-shipping` (base v0.3.10.4 `4556f0d`).
`backend/resources/ecosystem/catalog.json` was NOT edited, per lane rules.
Apply the entries below to the catalog (or regenerate it) at release time.

## 1. `siro/affiliate` — description (CHANGE)

- **From:** `Referral attribution, commission ledger and payouts.`
- **To:** `Referral attribution and commission ledger only — payouts are confirmed out of band by finance; no payout rail.`

Reason: `AffiliateService::payout()` is a ledger state machine only
(`pending → approved/rejected → paid`, `PAYOUT_FLOW`); it moves no money.
The package README already says this ("No mailer, no payout flow —
finance confirms `pending` rows out of band"). The old catalog copy
oversold a payout rail that does not exist.

Note: the package manifest
(`backend/app/Extensions/Siro/Affiliate/manifest.json`, `description`)
carries the same old wording. Align it when the catalog is rebuilt so
the two do not drift again.

## 2. `flat-rate` — no change

Description `Flat-rate shipping with a free-shipping threshold.` stays
accurate: the extension is now a real selectable provider
(`SHIPPING_PROVIDER=flat`) with scoped admin settings, not a scaffold.

## 3. `siro/shipping-fee-rules` — no change

No catalog copy change. The admin can now update/delete rules
(`PUT`/`DELETE /api/ext/siro/shipping-fee-rules/rules/{id}`); the
catalog description already covers the feature.

---

# Catalog changes — raise-to-8.0 themes lane (`fix/raise8-themes`)

Branch: `fix/raise8-themes`, base `4556f0d` (v0.3.10.4).
This lane does NOT edit `backend/resources/ecosystem/catalog.json`.
The changes below must be applied by the release lane when this branch merges.

## 1. `preview_url` for the 3 free themes (add to catalog.json)

The preview files already exist in `apps/storefront/public/media/theme-previews/`
and return HTTP 200 live. The catalog currently has `preview_url: null` for all three.

| id | preview_url to set |
|---|---|
| `siro/fashion` | `/media/theme-previews/fashion.jpg` |
| `siro/pharmacy` | `/media/theme-previews/pharmacy.jpg` |
| `siro/fnb` | `/media/theme-previews/fnb.jpg` |

## 2. Branding — now consistent between theme.json and presets

The free theme packages no longer use "Sample *" demo branding.
`theme.json` brand now equals the preset brand (single source of truth = theme.json):

| theme | theme.json brand (was → now) | preset brand (unchanged) |
|---|---|---|
| `siro/fashion` | Sample Atelier → **Atelier Edit** (`atelier/edit`) | Atelier Edit |
| `siro/pharmacy` | Sample Pharmacy → **Care Pharmacy** (`care/pharmacy`) | Care Pharmacy |
| `siro/fnb` | Sample Kitchen → **Daily Table** (`daily/table`) | Daily Table |

Theme package `name` fields were renamed the same way
(`Atelier Edit Editorial`, `Care Pharmacy Trust`, `Daily Table Food & Beverage`).
Catalog `name`/`description` need no change.

## 3. ⚠️ Pro theme artifacts MUST be rebuilt + re-signed before release

`examples/themes/atelier-noir/` (3 new images) and
`examples/themes/apothecary-calm/` (1 new image) changed in this branch,
so the catalog `sha256` / `signature` values for both Pro themes are STALE:

| id | stale sha256 in catalog.json (v0.3.10.4) |
|---|---|
| `siro/atelier-noir` | `ebee4577b7464a0b8bd2af64d42c3f86ade8f7e1fdc66aa5c5d576fe0009c440` |
| `siro/apothecary-calm` | `139af09144b5b91768ae1232d88ddffd3e994d7d23faf487e8f5c424abecdfb0` |

Re-run `scripts/ecosystem-catalog/package-themes.php` and update
`sha256` + `signature` in catalog.json from the fresh build output.
Do NOT ship the old signatures with the new packages (license-gate
verification would reject the artifacts).

## 4. Preset rows in the database must be re-seeded after deploy

`StorefrontVerticalPresetCatalog.php` was reconciled (fashion/pharmacy/fnb
presets now match their `theme.json` packages — same section recipe, order,
copy, brand, header/footer/presentation). The public endpoint
`GET /api/storefront/theme-presets` reads the PHP class directly, so it is
fresh immediately. The admin gallery (`presets()`) reads the
`storefront_vertical_presets` table, which is only refreshed by
`StorefrontConfigSeeder::seed()` (upsert). Re-run the seeder after deploy
so the admin builder serves the reconciled presets.

## 5. New storefront public media (preset banner images now resolve)

`apps/storefront/public/media/storefront/` gained 5 files (copies of the
theme package banner assets under the preset filenames). The presets
referenced these paths before, but the files did not exist in the repo
and returned 404 live. They ship with the next storefront deploy:

- `fashion-tailoring.jpg` (= `examples/themes/fashion/assets/banner-1.jpg`)
- `fashion-denim.jpg` (= `examples/themes/fashion/assets/banner-2.jpg`)
- `pharmacy-refills.jpg` (= `examples/themes/pharmacy/assets/banner-1.jpg`, new image)
- `fnb-coffee.jpg` (= `examples/themes/fnb/assets/banner-1.jpg`)
- `fnb-pantry.jpg` (= `examples/themes/fnb/assets/banner-2.jpg`)

Remaining gap (NOT fixed in this lane): the other 15 presets
(beauty, electronics, b2b, grocery, cosmetics, footwear, jewelry, furniture,
sports, pets, baby, books, flowers, supplements, auto) still reference
`/media/storefront/*.jpg` files that do not exist in the repo, and
`StorefrontConfigDefaults` references `default-banner-1.jpg` /
`default-banner-2.jpg`, which also 404 live. Same fix pattern applies
if those presets are ever reconciled.

---

# Catalog changes — lane 6 (OpenAPI generator + Gift Cards Pro)

`backend/resources/ecosystem/catalog.json` was NOT modified in this lane.
Catalog decisions are recorded here instead.

## Gift Cards Pro (`siro/gift-cards-pro`) — status stays `planned`

Decision: KEEP `status: "planned"`. Do NOT flip to `published` in this lane.

Rationale:

1. Convention: Pro packages stay `planned` until commercial publish.
   `backend/tests/Feature/EcosystemCatalogTest.php:130` asserts
   `'planned'` for `siro/abandoned-cart-pro`; `siro/affiliate` is the
   published-Pro precedent and it ships with a signed artifact
   (catalog `artifact_url` / `sha256` / `signature` set, action
   "Pro license and signed artifact required").
2. No signed artifact exists for Gift Cards Pro yet: catalog
   `artifact_url`, `sha256` and `signature` are all `null`, and the
   release pipeline has not published one. Flipping the status without
   an artifact would misrepresent commercial readiness.
3. No test change is needed for this decision: the test does not assert
   a status for `siro/gift-cards-pro` (only its presence in the
   35-item catalog list and in the Pro-item lists). The `planned`
   assertion at line 130 covers `siro/abandoned-cart-pro` only.

What flips it to `published` (separate change, after this lane):

1. Publish a signed artifact via the release pipeline so the catalog
   entry gains `artifact_url`, `sha256` and `signature`.
2. In the SAME change, set `status` to `published` in `catalog.json`.
   Never flip the status alone.
3. Re-run `EcosystemCatalogTest` (it validates Pro-item invariants)
   and the release gate.

## OpenAPI exclusion is NOT a catalog change

Gift Cards Pro's 20 routes stay out of the public OpenAPI spec by
design. The exclusion is now enforced by the generator
(`backend/scripts/generate-openapi.php` skips every extension whose
`manifest.json` declares `license.required: true`), not by the catalog.
No catalog field controls it, and no catalog edit is needed to keep it.
