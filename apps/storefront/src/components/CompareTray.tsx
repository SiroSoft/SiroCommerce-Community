"use client";

import Link from "next/link";
import { useCompare } from "./compare-store";

export function CompareTray() {
  const compare = useCompare();
  if (compare.count === 0) return null;
  return (
    <aside className="sf-compare-tray" aria-label="Compare products">
      <p><strong>{compare.count}</strong> product{compare.count === 1 ? "" : "s"} selected</p>
      <div className="sf-compare-tray-actions">
        <Link className="button" href="/compare">Compare now</Link>
        <button className="text-button" type="button" onClick={compare.clear}>Clear</button>
      </div>
    </aside>
  );
}
