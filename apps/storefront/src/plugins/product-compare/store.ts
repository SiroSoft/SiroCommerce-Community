"use client";

import { useSyncExternalStore } from "react";
import {
  addCompareProduct,
  clearCompareList,
  productCompareEvent,
  productCompareKey,
  productCompareDefaultMax,
  readCompareList,
  removeCompareProduct,
  type AddCompareResult,
  type CompareProduct,
} from "@/lib/product-compare";

/**
 * Shared compare-list store (one list for the card toggle, the PDP toggle
 * and the footer tray — toggling on the PDP updates any visible card toggle
 * and vice versa). Modelled on `wishlist-store.ts`: module-level state +
 * `useSyncExternalStore`, kept in sync across tabs via the `storage` event
 * and across components via `siro:product-compare-updated`.
 */

let state: CompareProduct[] = [];
let hydrated = false;
const listeners = new Set<() => void>();

function emit(next: CompareProduct[]): void {
  state = next;
  listeners.forEach((listener) => listener());
}

function syncFromStorage(maxItems: number = productCompareDefaultMax): void {
  const next = readCompareList(maxItems);
  if (JSON.stringify(next) !== JSON.stringify(state)) emit(next);
}

function getSnapshot(): CompareProduct[] {
  if (!hydrated && typeof window !== "undefined") {
    hydrated = true;
    state = readCompareList();
  }
  return state;
}

function getServerSnapshot(): CompareProduct[] {
  return [];
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  const onStorage = (event: StorageEvent) => {
    if (event.key === productCompareKey) syncFromStorage();
  };
  const onLocal = () => syncFromStorage();
  window.addEventListener("storage", onStorage);
  window.addEventListener(productCompareEvent, onLocal);
  return () => {
    listeners.delete(listener);
    window.removeEventListener("storage", onStorage);
    window.removeEventListener(productCompareEvent, onLocal);
  };
}

export function useCompareList(): CompareProduct[] {
  return useSyncExternalStore(subscribe, getSnapshot, getServerSnapshot);
}

export function isInCompareList(slug: string): boolean {
  return getSnapshot().some((item) => item.slug === slug);
}

export function addToCompareList(product: CompareProduct, maxItems: number): AddCompareResult {
  const result = addCompareProduct(product, maxItems);
  syncFromStorage(maxItems);
  return result;
}

export function removeFromCompareList(slug: string, maxItems: number = productCompareDefaultMax): CompareProduct[] {
  const next = removeCompareProduct(slug, maxItems);
  syncFromStorage(maxItems);
  return next;
}

export function clearCompareListStore(): void {
  clearCompareList();
  syncFromStorage();
}

/** Test-only reset for the module state. */
export function resetCompareListStore(): void {
  state = [];
  hydrated = false;
}
