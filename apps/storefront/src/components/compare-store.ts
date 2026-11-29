"use client";

import { useCallback, useEffect, useMemo, useSyncExternalStore } from "react";
import type { Product } from "@/types";

export const COMPARE_MAX = 4;
export const COMPARE_KEY = "sirocommerce:compare";

export type CompareEntry = { slug: string; added_at: string };
export type CompareProductRef = Pick<Product, "id" | "slug">;
export type CompareToggleResult = { saved: boolean; full?: boolean };

const EVENT = "siro:compare-updated";
const EMPTY: CompareEntry[] = [];

let entries: CompareEntry[] = EMPTY;
let hydrated = false;
let booted = false;
const listeners = new Set<() => void>();

function emit(next: CompareEntry[]): void {
  entries = next;
  listeners.forEach((listener) => listener());
}

function read(): CompareEntry[] {
  if (typeof window === "undefined") return EMPTY;
  try {
    const parsed = JSON.parse(window.localStorage.getItem(COMPARE_KEY) ?? "[]") as unknown;
    if (!Array.isArray(parsed)) return EMPTY;
    const seen = new Set<string>();
    return parsed.flatMap((entry) => {
      if (!entry || typeof entry !== "object") return [];
      const value = entry as Partial<CompareEntry>;
      if (typeof value.slug !== "string" || value.slug.trim() === "" || typeof value.added_at !== "string") return [];
      const slug = value.slug.trim();
      if (seen.has(slug)) return [];
      seen.add(slug);
      return [{ slug, added_at: value.added_at }];
    }).slice(0, COMPARE_MAX);
  } catch {
    return EMPTY;
  }
}

function write(next: CompareEntry[]): void {
  if (typeof window === "undefined") return;
  try {
    window.localStorage.setItem(COMPARE_KEY, JSON.stringify(next));
  } catch {
    return;
  }
  emit(next);
  window.dispatchEvent(new Event(EVENT));
}

function matches(entry: CompareEntry, product: CompareProductRef): boolean {
  return entry.slug === product.slug || entry.slug === product.id;
}

function snapshot(): CompareEntry[] {
  if (!hydrated && typeof window !== "undefined") {
    hydrated = true;
    entries = read();
  }
  return entries;
}

function serverSnapshot(): CompareEntry[] {
  return EMPTY;
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

function boot(): void {
  if (booted || typeof window === "undefined") return;
  booted = true;
  window.addEventListener("storage", (event) => {
    if (event.key === COMPARE_KEY) emit(read());
  });
}

function toggle(product: CompareProductRef): CompareToggleResult {
  const current = snapshot();
  const exists = current.some((entry) => matches(entry, product));
  if (exists) {
    write(current.filter((entry) => !matches(entry, product)));
    return { saved: false };
  }
  if (current.length >= COMPARE_MAX) return { saved: false, full: true };
  write([...current, { slug: product.slug, added_at: new Date().toISOString() }]);
  return { saved: true };
}

export function useCompare() {
  const current = useSyncExternalStore(subscribe, snapshot, serverSnapshot);
  useEffect(() => {
    boot();
    emit(read());
  }, []);
  const isCompared = useCallback((product: CompareProductRef) => current.some((entry) => matches(entry, product)), [current]);
  const toggleProduct = useCallback((product: CompareProductRef) => toggle(product), []);
  const remove = useCallback((slug: string) => write(snapshot().filter((entry) => entry.slug !== slug)), []);
  const clear = useCallback(() => write(EMPTY), []);
  return useMemo(() => ({ entries: current, count: current.length, isCompared, toggle: toggleProduct, remove, clear }), [current, isCompared, toggleProduct, remove, clear]);
}
