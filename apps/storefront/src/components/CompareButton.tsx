"use client";

import { useState } from "react";
import type { Product } from "@/types";
import { COMPARE_MAX, useCompare } from "./compare-store";

export function CompareButton({ product, compact = false }: { product: Pick<Product, "id" | "slug" | "name">; compact?: boolean }) {
  const compare = useCompare();
  const [message, setMessage] = useState("");
  const saved = compare.isCompared(product);
  const toggle = () => {
    const result = compare.toggle(product);
    setMessage(result.full ? `You can compare up to ${COMPARE_MAX} products.` : "");
  };
  return (
    <>
      <button
        type="button"
        className={compact ? "text-button sf-compare-toggle" : "button secondary-button sf-compare-toggle"}
        aria-pressed={saved}
        aria-label={`${saved ? "Remove from compare" : "Add to compare"}: ${product.name}`}
        onClick={toggle}
      >
        {saved ? "Added to compare" : "Compare"}
      </button>
      {message && <span className="muted sf-compare-status" role="status">{message}</span>}
    </>
  );
}
