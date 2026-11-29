"use client";

import Link from "next/link";
import { useEffect, useMemo, useState } from "react";
import { useCompare } from "@/components/compare-store";
import { formatMinor } from "@/lib/money";
import { useLocale } from "@/lib/i18n-client";
import { catalog } from "@/services/catalog";
import type { Product } from "@/types";

export default function ComparePage() {
  const compare = useCompare();
  const locale = useLocale();
  const [products, setProducts] = useState<Product[]>([]);
  const [loading, setLoading] = useState(false);
  const signature = compare.entries.map((entry) => entry.slug).join("|");

  useEffect(() => {
    if (compare.entries.length === 0) {
      setProducts([]);
      return;
    }
    let cancelled = false;
    setLoading(true);
    const source = catalog();
    void Promise.all(compare.entries.map((entry) => source.getProduct(entry.slug).catch(() => undefined)))
      .then((items) => {
        if (cancelled) return;
        setProducts(items.filter((item): item is Product => Boolean(item)));
      })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [signature]);

  const attributes = useMemo(() => {
    const names = new Set<string>();
    products.forEach((product) => product.attributes?.forEach((attribute) => names.add(attribute.name)));
    return [...names];
  }, [products]);

  if (compare.count === 0) {
    return <section className="page-intro"><p className="eyebrow">Compare</p><h1>Compare products</h1><p>Select up to four products from the catalog to compare them side by side.</p><Link className="button" href="/search">Browse products</Link></section>;
  }

  return <>
    <section className="page-intro"><p className="eyebrow">Compare</p><h1>Compare products</h1><p>{compare.count} of 4 products selected. Guest compare works without an account.</p></section>
    {loading && products.length === 0 ? <p role="status">Loading comparison...</p> : products.length === 0 ? <p className="muted">The selected products are no longer available.</p> : (
      <div className="sf-compare-table-wrap">
        <table className="sf-compare-table">
          <caption>Product comparison</caption>
          <thead><tr><th scope="col">Product</th>{products.map((product) => <th scope="col" key={product.id}>
            <Link className="sf-compare-card" href={`/product/${product.slug}`}>
              {product.image && <img src={product.image} alt="" width="120" height="150" loading="lazy" />}
              <span>{product.name}</span>
              <strong>{formatMinor(product.price, product.currency, locale)}</strong>
            </Link>
            <button className="text-button" type="button" onClick={() => compare.remove(product.slug)}>Remove</button>
          </th>)}</tr></thead>
          <tbody>
            <tr><th scope="row">Availability</th>{products.map((product) => <td key={product.id}>{product.status === "out_of_stock" ? "Out of stock" : product.status === "backorder" ? "Backorder" : "Available"}</td>)}</tr>
            <tr><th scope="row">Category</th>{products.map((product) => <td key={product.id}>{product.categoryName || product.category}</td>)}</tr>
            {attributes.map((name) => <tr key={name}><th scope="row">{name}</th>{products.map((product) => <td key={product.id}>{product.attributes?.find((attribute) => attribute.name === name)?.value ?? "—"}</td>)}</tr>)}
            <tr><th scope="row">Tags</th>{products.map((product) => <td key={product.id}>{product.tags.length > 0 ? product.tags.join(", ") : "—"}</td>)}</tr>
          </tbody>
        </table>
      </div>
    )}
    <div className="sf-compare-actions"><button className="text-button" type="button" onClick={compare.clear}>Clear comparison</button><Link className="text-link" href="/search">Continue shopping</Link></div>
  </>;
}
