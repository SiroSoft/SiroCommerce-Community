"use client";

import { useEffect, useRef, useState, type FormEvent } from "react";
import { catalog } from "@/services/catalog";
import { formatMinor } from "@/lib/money";
import { fill } from "@/lib/i18n";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { localizeCategoryName } from "@/lib/navigation";
import { buildCompareTable } from "@/lib/compare-table";
import type { CompareProduct } from "@/lib/product-compare";
import type { Product } from "@/types";
import { preferRasterRendition } from "@/lib/product-image";

export type CompareModalProps = {
  /** Snapshot list at open time; the modal rehydrates live products from it. */
  items: CompareProduct[];
  highlightDefault: boolean;
  onClose: () => void;
  onRemove: (slug: string) => void;
  onDropped: (count: number) => void;
};

function ratingMarks(rating: number): string {
  const rounded = Math.min(5, Math.max(0, Math.round(rating)));
  return `${"★".repeat(rounded)}${"☆".repeat(5 - rounded)}`;
}

function defaultVariantId(product: Product): string {
  return product.defaultVariantId ?? product.id;
}

/**
 * Attribute-by-attribute compare modal (Free).
 *
 * Rehydrates each compared slug via `catalog().getProduct` on open only —
 * never on card/PDP/tray render. A slug that 404s or is unavailable is
 * dropped from the list (via `onRemove`) with a tray notice (`onDropped`).
 * Fixed rows first (image, name, price, rating, stock, category, vendor,
 * Add to Cart), then the attribute union; identical rows collapse into a
 * "Same for all (N)" disclosure below the table.
 *
 * Placement decision (spec §5.5): per-column Remove (×) lives in the
 * sticky header row so it stays reachable without scrolling back; Add to
 * Cart is the last fixed row of the table (it scrolls with its column,
 * like every other row — the header × is the always-reachable control).
 */
export function CompareModal({ items, highlightDefault, onClose, onRemove, onDropped }: CompareModalProps) {
  const copy = useCopy();
  const locale = useLocale();
  const initialItems = useRef(items);
  const [products, setProducts] = useState<Product[] | null>(null);
  const [highlight, setHighlight] = useState(highlightDefault);
  const [adding, setAdding] = useState<string | null>(null);
  const dialogRef = useRef<HTMLDivElement | null>(null);
  const closeRef = useRef<HTMLButtonElement | null>(null);
  const droppedReported = useRef(false);

  // Rehydrate once, for the open-time snapshot only.
  useEffect(() => {
    let cancelled = false;
    void (async () => {
      const found: Product[] = [];
      const dropped: string[] = [];
      for (const item of initialItems.current) {
        try {
          const product = await catalog().getProduct(item.slug);
          if (!product || product.capability === "unavailable") {
            dropped.push(item.slug);
          } else {
            found.push(product);
          }
        } catch {
          dropped.push(item.slug);
        }
        if (cancelled) return;
      }
      if (cancelled) return;
      setProducts(found);
      if (dropped.length > 0 && !droppedReported.current) {
        droppedReported.current = true;
        for (const slug of dropped) onRemove(slug);
        onDropped(dropped.length);
      }
    })();
    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Body scroll lock while open; focus the Close button on open.
  useEffect(() => {
    const previous = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    closeRef.current?.focus();
    return () => {
      document.body.style.overflow = previous;
    };
  }, []);

  // Esc closes; Tab cycles inside the dialog (simple focus trap).
  useEffect(() => {
    function onKeyDown(event: KeyboardEvent) {
      if (event.key === "Escape") {
        event.preventDefault();
        onClose();
        return;
      }
      if (event.key !== "Tab" || !dialogRef.current) return;
      const focusables = Array.from(
        dialogRef.current.querySelectorAll<HTMLElement>(
          'button:not([disabled]), a[href], input:not([disabled]), [tabindex]:not([tabindex="-1"])',
        ),
      ).filter((element) => element.offsetParent !== null);
      if (focusables.length === 0) return;
      const first = focusables[0];
      const last = focusables[focusables.length - 1];
      if (!first || !last) return;
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
    document.addEventListener("keydown", onKeyDown);
    return () => document.removeEventListener("keydown", onKeyDown);
  }, [onClose]);

  async function quickAdd(event: FormEvent<HTMLFormElement>, product: Product) {
    event.preventDefault();
    if (adding !== null || typeof window === "undefined") return;
    const form = event.currentTarget;
    setAdding(product.slug);
    try {
      const response = await fetch(form.action, {
        method: "POST",
        body: new FormData(form),
        headers: { Accept: "application/json" },
        redirect: "follow",
      });
      const finalUrl = new URL(response.url || form.action, window.location.origin);
      if (response.ok && finalUrl.searchParams.get("add") !== "failed") {
        window.dispatchEvent(
          new CustomEvent("cart:open", {
            detail: { line: { name: product.name, quantity: 1, unitPriceMinor: product.price, currency: product.currency, slug: product.slug } },
          }),
        );
      }
    } catch {
      // Keep the modal open; the shopper can retry from the PDP.
    } finally {
      setAdding(null);
    }
  }

  const table = products === null ? null : buildCompareTable(products);
  const hasVendor = products !== null && products.some((product) => product.vendor?.name);
  const stockLabel = (product: Product): string =>
    product.status === "out_of_stock" ? copy.product.unavailableNow : product.status === "backorder" ? copy.product.reserve : copy.product.available;

  return (
    <div className="sf-compare-modal-overlay" onClick={onClose} role="presentation">
      <div
        ref={dialogRef}
        className="sf-compare-modal"
        role="dialog"
        aria-modal="true"
        aria-label={copy.compare.modalTitle}
        onClick={(event) => event.stopPropagation()}
      >
        <div className="sf-compare-modal-head">
          <h2>{copy.compare.modalTitle}</h2>
          <button ref={closeRef} className="sf-compare-close" type="button" aria-label={copy.compare.close} onClick={onClose}>
            ×
          </button>
        </div>
        {products === null && <p role="status">{copy.compare.loading}</p>}
        {products !== null && products.length === 0 && <p role="status">{copy.compare.notAvailable}</p>}
        {products !== null && products.length > 0 && table !== null && (
          <>
            <label className="sf-compare-highlight">
              <input type="checkbox" checked={highlight} onChange={(event) => setHighlight(event.target.checked)} />
              {copy.compare.highlightDifferences}
            </label>
            <div className="sf-compare-table-wrap">
              <table className="sf-compare-table">
                <thead>
                  <tr>
                    <th scope="col">
                      <span className="sr-only">{copy.compare.attributeColumn}</span>
                    </th>
                    {products.map((product) => (
                      <th key={product.slug} scope="col">
                        <button
                          className="sf-compare-remove"
                          type="button"
                          aria-label={fill(copy.compare.remove, { name: product.name })}
                          onClick={() => {
                            onRemove(product.slug);
                            setProducts((current) => (current ?? []).filter((item) => item.slug !== product.slug));
                          }}
                        >
                          ×
                        </button>
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  <tr>
                    <th scope="row">{copy.compare.imageLabel}</th>
                    {products.map((product) => (
                      <td key={product.slug}>
                        <img src={product.image ? preferRasterRendition(product.image) : "/placeholder-product.svg"} alt={product.imageAlt || product.name} width={72} height={72} loading="lazy" decoding="async" />
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">{copy.compare.nameLabel}</th>
                    {products.map((product) => (
                      <td key={product.slug}>
                        <a href={`/product/${product.slug}`}>{product.name}</a>
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">{copy.product.priceLabel}</th>
                    {products.map((product) => (
                      <td key={product.slug}>
                        {formatMinor(product.price, product.currency, locale)}
                        {product.compareAtPrice !== undefined && product.compareAtPrice > product.price && (
                          <del className="compare-price"> {formatMinor(product.compareAtPrice, product.currency, locale)}</del>
                        )}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">{copy.compare.ratingLabel}</th>
                    {products.map((product) => (
                      <td key={product.slug}>
                        {product.rating > 0 ? (
                          <>
                            <span aria-hidden="true">{ratingMarks(product.rating)}</span>{" "}
                            <span className="sr-only">{fill(copy.product.ratingOutOf, { rating: product.rating.toFixed(1) })}</span>
                            <span aria-hidden="true">
                              {product.rating.toFixed(1)} · {product.reviewCount} {product.reviewCount === 1 ? copy.product.review : copy.product.reviews}
                            </span>
                          </>
                        ) : (
                          <span aria-label={copy.compare.notSpecified}>—</span>
                        )}
                      </td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">{copy.compare.availabilityLabel}</th>
                    {products.map((product) => (
                      <td key={product.slug}>{stockLabel(product)}</td>
                    ))}
                  </tr>
                  <tr>
                    <th scope="row">{copy.compare.categoryLabel}</th>
                    {products.map((product) => (
                      <td key={product.slug}>{localizeCategoryName(product.category, product.categoryName, copy)}</td>
                    ))}
                  </tr>
                  {hasVendor && (
                    <tr>
                      <th scope="row">{copy.compare.vendorLabel}</th>
                      {products.map((product) => (
                        <td key={product.slug}>{product.vendor?.name ?? <span aria-label={copy.compare.notSpecified}>—</span>}</td>
                      ))}
                    </tr>
                  )}
                  {/* Zero shared attributes (§5.3.6): the attribute section
                      is omitted entirely — only fixed rows + the notice. */}
                  {table.hasSharedAttributes &&
                    table.rows.map((row) => (
                      <tr key={row.key} className={highlight && row.differs ? "sf-compare-differs" : undefined} aria-label={row.differs ? copy.compare.differs : undefined}>
                        <th scope="row">{row.displayName}</th>
                        {row.values.map((value, index) => (
                          <td key={products[index]?.slug ?? index}>
                            {value === null ? <span aria-label={copy.compare.notSpecified}>—</span> : value}
                          </td>
                        ))}
                      </tr>
                    ))}
                  <tr>
                    <th scope="row">{copy.product.addToCart}</th>
                    {products.map((product) => (
                      <td key={product.slug}>
                        {product.productType === "grouped" ? (
                          <span aria-label={copy.compare.notSpecified}>—</span>
                        ) : (
                          <form method="post" action="/cart/add" onSubmit={(event) => void quickAdd(event, product)}>
                            <input type="hidden" name="product_id" value={defaultVariantId(product)} />
                            <input type="hidden" name="quantity" value="1" />
                            <button
                              className={adding === product.slug ? "button is-loading" : "button"}
                              type="submit"
                              aria-busy={adding === product.slug}
                              disabled={adding !== null}
                              aria-label={fill(copy.product.quickAddLabel, { name: product.name })}
                            >
                              {adding === product.slug ? copy.product.addingToBag : copy.product.quickAdd}
                            </button>
                          </form>
                        )}
                      </td>
                    ))}
                  </tr>
                </tbody>
              </table>
            </div>
            {!table.hasSharedAttributes && (
              <p className="sf-compare-note" role="note">
                {copy.compare.noSharedAttributes}
              </p>
            )}
            {table.sameRows.length > 0 && (
              <details className="sf-compare-same">
                <summary>
                  {fill(copy.compare.sameForAll, { count: table.sameRows.length })}
                </summary>
                <dl>
                  {table.sameRows.map((row) => (
                    <div key={row.key}>
                      <dt>{row.displayName}</dt>
                      <dd>{row.values[0] ?? "—"}</dd>
                    </div>
                  ))}
                </dl>
              </details>
            )}
            {products.length === 1 && (
              <p className="sf-compare-note" role="note">
                {copy.compare.addAnother}
              </p>
            )}
          </>
        )}
      </div>
    </div>
  );
}
