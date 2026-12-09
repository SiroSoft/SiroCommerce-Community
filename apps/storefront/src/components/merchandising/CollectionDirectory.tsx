import Link from "next/link";
import type { CatalogFacet, Product } from "@/types";
import { fill, getCopy, type Locale } from "@/lib/i18n";
import { localizeCategoryName } from "@/lib/navigation";
import { Reveal } from "@/components/Reveal";
import { preferRasterRendition } from "@/lib/product-image";
import { verticalCopyFor } from "@/lib/theme-copy";

export function CollectionDirectory({ products, facets, locale, heading, themeKey, verticalKey }: { products: Product[]; facets?: CatalogFacet[]; locale?: Locale; heading?: { eyebrow?: string; title?: string; description?: string; browseLabel?: string }; themeKey?: string; verticalKey?: string }) {
  const fullCopy = getCopy(locale);
  const copy = fullCopy.collection;
  const vertical = verticalCopyFor(themeKey, verticalKey, fullCopy);
  const piece = (count: number) => (count === 1 ? vertical.catalogUnit ?? copy.piece : vertical.catalogUnits ?? copy.pieces);
  // Both the tile set AND the counts must come from the full catalog, not the
  // paginated page slice: on /search `products` is only page 1, so a
  // slice-built directory understates every count (e.g. "1 item" for a
  // 9-product category) and drops whole categories that happen not to be on
  // the first page (Personal Care was missing entirely). The category facet
  // is computed over the full filtered set, so prefer it when given; the
  // slice only supplies the feature photo, and a category without one on
  // this page renders as a text tile.
  const categoryFacet = facets?.find((facet) => facet.name === "category");
  const collections = categoryFacet
    ? categoryFacet.values.slice(0, 4).map((value) => {
        const feature = products.find((product) => product.category === value.value);
        return { slug: value.value, name: localizeCategoryName(value.value, feature?.categoryName ?? value.label, fullCopy) };
      })
    : (() => {
        const seen = new Map<string, { slug: string; name: string }>();
        for (const product of products) {
          if (!product.category || seen.has(product.category)) continue;
          seen.set(product.category, { slug: product.category, name: localizeCategoryName(product.category, product.categoryName, fullCopy) });
          if (seen.size >= 4) break;
        }
        return [...seen.values()];
      })();
  const countFor = (slug: string) =>
    categoryFacet?.values.find((value) => value.value === slug)?.count
    ?? products.filter((product) => product.category === slug).length;
  return <section className="section" aria-labelledby="collection-directory-title"><Reveal>
    <div className="section-heading">
      <div><p className="eyebrow">{heading?.eyebrow ?? copy.eyebrow}</p><h2 id="collection-directory-title">{heading?.title ?? vertical.collectionTitle ?? copy.title}</h2><p>{heading?.description ?? fill(vertical.collectionDistinct ?? copy.distinctEdits, { count: collections.length })}</p></div>
      <Link className="text-link" href="/search">{heading?.browseLabel ?? copy.browseAll}</Link>
    </div>
    <div className="directory-grid">
      {collections.map((collection) => {
        const feature = products.find((product) => product.category === collection.slug);
        const count = countFor(collection.slug);
        const note = copy.notes[collection.slug as keyof typeof copy.notes] ?? collection.name;
        return <Link className="collection-tile" href={`/category/${collection.slug}`} key={collection.slug} aria-label={`${copy.explore} ${collection.name}, ${count} ${piece(count)}`}>
          {feature && <div className="collection-media"><img src={feature.image ? preferRasterRendition(feature.image) : "/placeholder-product.svg"} alt={feature.imageAlt || feature.name} loading="lazy" decoding="async" width="900" height="600" /></div>}
          <div className="collection-body">
            <span className="eyebrow">{collection.name}</span>
            <strong>{note}</strong>
            <span className="collection-count">{fill(copy.inCatalog, { count, unit: piece(count) })}</span>
            <span className="text-link">{copy.explore} {collection.name.toLowerCase()}</span>
          </div>
        </Link>;
      })}
    </div>
  </Reveal></section>;
}
