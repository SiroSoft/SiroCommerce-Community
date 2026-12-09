"use client";

import { useEffect, useRef, useState, type ComponentType } from "react";
import type { SlotProps } from "@/slots";
import { catalog } from "@/services/catalog";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import type { CompareProduct } from "@/lib/product-compare";
import { useCompareSettings } from "./settings";
import { addToCompareList, clearCompareListStore, removeFromCompareList, useCompareList } from "./store";
import type { CompareModalProps } from "./modal";
import { preferRasterRendition } from "@/lib/product-image";

export const PRODUCT_COMPARE_ID = "siro/product-compare";

/**
 * Slot components for `siro/product-compare` (Free).
 *
 * - Card toggle (`product-card.actions`, priority 100) + PDP toggle
 *   (`pdp.below-atc`, priority 100): one shared client store, so the two
 *   toggles for the same product stay in sync. No fetch on render: the
 *   toggle is pure local state until the shopper clicks it; the product
 *   snapshot is fetched on add-click only.
 * - Tray (`footer`, priority 110): fixed bottom bar, hidden when empty.
 *   The modal is loaded on first open via a dynamic `import()`, never in
 *   the initial bundle.
 *
 * All three render nothing until the public settings resolve (fail-closed):
 * a disabled extension never flashes a toggle. `show_on_cards=false`
 * hides the card toggle only.
 *
 * Known deviation (spec §3.1.1 vs §5.1): the slot data carries only
 * `productId`/`productSlug`, so the toggle cannot know the product name
 * at render time without a per-card fetch (forbidden by the LCP rule).
 * The accessible label therefore uses the stored snapshot name once the
 * product is in the list, and a de-slugified slug before that — each toggle
 * still has a unique, product-identifying label.
 */

function nameFromSlug(slug: string): string {
  const words = slug.split(/[-_]+/).filter(Boolean);
  if (words.length === 0) return slug;
  return words.map((word) => word.charAt(0).toUpperCase() + word.slice(1)).join(" ");
}

function slotSlug(data: SlotProps["data"]): string | undefined {
  const slug = data?.productSlug;
  return typeof slug === "string" && slug.trim() !== "" ? slug.trim() : undefined;
}

function CompareToggleButton({ slug, respectShowOnCards }: { slug: string; respectShowOnCards: boolean }) {
  const copy = useCopy();
  const settings = useCompareSettings();
  const list = useCompareList();
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");

  if (settings === null) return null;
  if (settings.active !== true) return null;
  if (respectShowOnCards && settings.show_on_cards !== true) return null;

  // Narrowed for the async toggle closure below (TS does not narrow
  // captured variables across awaits).
  const resolvedSettings = settings;
  const stored = list.find((item) => item.slug === slug);
  const inList = stored !== undefined;
  const displayName = stored?.name ?? nameFromSlug(slug);

  async function toggle() {
    if (busy) return;
    setBusy(true);
    setMessage("");
    try {
      if (inList) {
        removeFromCompareList(slug, resolvedSettings.max_items);
        setMessage(copy.compare.removedMessage);
        return;
      }
      // Fetch on click only (never on card/PDP render): the snapshot the
      // tray renders from, plus the click-time eligibility check. The slot
      // data carries no status, so an unavailable / out-of-stock / grouped
      // product is rejected here instead of at render time.
      const product = await catalog().getProduct(slug);
      if (!product) {
        setMessage(copy.compare.notAvailable);
        return;
      }
      if (product.capability === "unavailable" || product.status === "out_of_stock" || product.productType === "grouped") {
        setMessage(copy.compare.notAvailable);
        return;
      }
      const snapshot: CompareProduct = {
        slug: product.slug,
        name: product.name,
        image: product.image,
        imageAlt: product.imageAlt || product.name,
        priceMinor: product.price,
        currency: product.currency,
        addedAt: Date.now(),
      };
      const result = addToCompareList(snapshot, resolvedSettings.max_items);
      if (!result.added && result.reason === "full") {
        setMessage(fill(copy.compare.full, { count: resolvedSettings.max_items, max: resolvedSettings.max_items }));
        return;
      }
      if (result.added) setMessage(copy.compare.addedMessage);
    } catch {
      setMessage(copy.compare.notAvailable);
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <button
        className="compare-toggle sf-compare-toggle"
        type="button"
        aria-pressed={inList}
        aria-label={inList ? fill(copy.compare.removeLabel, { name: displayName }) : fill(copy.compare.addLabel, { name: displayName })}
        title={list.length >= settings.max_items && !inList ? fill(copy.compare.full, { count: settings.max_items, max: settings.max_items }) : undefined}
        onClick={() => void toggle()}
        disabled={busy}
      >
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 4v16M16 4v16M4 8h4M4 16h4M16 8h4M16 16h4" /></svg>{inList ? copy.compare.added : copy.compare.add}
      </button>
      {message !== "" && (
        <span className="muted sf-compare-status" role="status">
          {message}
        </span>
      )}
    </>
  );
}

export function CompareCardToggle({ data }: SlotProps) {
  const slug = slotSlug(data);
  if (!slug) return null;
  return <CompareToggleButton slug={slug} respectShowOnCards />;
}

export function ComparePdpToggle({ data }: SlotProps) {
  const slug = slotSlug(data);
  if (!slug) return null;
  return <CompareToggleButton slug={slug} respectShowOnCards={false} />;
}

export function CompareTray({ locale }: SlotProps) {
  const copy = useCopy();
  const settings = useCompareSettings(locale);
  const list = useCompareList();
  const [open, setOpen] = useState(false);
  const [ModalComponent, setModalComponent] = useState<ComponentType<CompareModalProps> | null>(null);
  const [notice, setNotice] = useState("");
  const compareButtonRef = useRef<HTMLButtonElement | null>(null);
  const clearButtonRef = useRef<HTMLButtonElement | null>(null);
  const returnFocusRef = useRef(false);

  // Focus returns to the tray Compare button after the modal unmounts:
  // focusing inside closeModal() itself is undone when React removes the
  // previously-focused Close button, so the focus move runs post-commit.
  // If the list dropped below 2 while the modal was open, Compare is
  // disabled (and cannot take focus) — fall back to the Clear button.
  useEffect(() => {
    if (!open && returnFocusRef.current) {
      returnFocusRef.current = false;
      const compareButton = compareButtonRef.current;
      if (compareButton !== null && !compareButton.disabled) {
        compareButton.focus();
      } else {
        clearButtonRef.current?.focus();
      }
    }
  }, [open]);

  // Pro share-link hook (spec §5.4): the tray reads `?compare=<token>` on
  // mount. The endpoint is Pro-owned; with Pro absent/deferred the param
  // is ignored — no fetch, no modal. Pro will fetch the shared set here.
  useEffect(() => {
    if (typeof window === "undefined") return;
    const token = new URLSearchParams(window.location.search).get("compare");
    if (token !== null && token !== "") {
      // Reserved for Pro (`siro/product-compare-pro`); Free ignores it.
    }
  }, []);

  if (settings === null) return null;
  if (settings.active !== true) return null;
  if (list.length === 0) return null;

  const maxItems = settings.max_items;
  const canCompare = list.length >= 2;
  const countText =
    list.length < 2
      ? `${fill(copy.compare.trayCount, { count: list.length, max: maxItems })} — ${fill(copy.compare.trayAddMore, { count: 2 - list.length })}`
      : fill(copy.compare.trayCount, { count: list.length, max: maxItems });

  function openModal() {
    setOpen(true);
    if (ModalComponent === null) {
      void import("./modal").then((module) => setModalComponent(() => module.CompareModal));
    }
  }

  function closeModal() {
    returnFocusRef.current = true;
    setOpen(false);
  }

  function handleClear() {
    clearCompareListStore();
    setOpen(false);
    setNotice("");
  }

  function handleDropped(count: number) {
    setNotice(count === 1 ? copy.compare.removedOne : fill(copy.compare.removedMany, { count }));
  }

  return (
    <>
      <section className="sf-compare-tray" aria-label={copy.compare.trayLabel}>
        <ul className="sf-compare-thumbs">
          {list.map((item) => (
            <li key={item.slug}>
              <a href={`/product/${item.slug}`} aria-label={item.name}>
                <img src={item.image ? preferRasterRendition(item.image) : "/placeholder-product.svg"} alt={item.imageAlt} width={40} height={40} loading="lazy" decoding="async" />
              </a>
            </li>
          ))}
        </ul>
        <p className="sf-compare-count" role="status">
          {countText}
        </p>
        {notice !== "" && (
          <p className="sf-compare-notice" role="status">
            {notice}
          </p>
        )}
        <button
          ref={compareButtonRef}
          className="button sf-compare-open"
          type="button"
          disabled={!canCompare}
          onClick={openModal}
        >
          {copy.compare.compareButton}
        </button>
        <button ref={clearButtonRef} className="sf-compare-clear" type="button" aria-label={copy.compare.clearLabel} onClick={handleClear}>
          {copy.compare.clear}
        </button>
      </section>
      {open && ModalComponent !== null && (
        <ModalComponent
          items={list}
          highlightDefault={settings.highlight_differences}
          onClose={closeModal}
          onRemove={(slug) => removeFromCompareList(slug, maxItems)}
          onDropped={handleDropped}
        />
      )}
      {open && ModalComponent === null && (
        <div className="sf-compare-modal-overlay" role="presentation">
          <p role="status">{copy.compare.loading}</p>
        </div>
      )}
    </>
  );
}
