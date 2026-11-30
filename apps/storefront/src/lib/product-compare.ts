export type CompareProduct = {
  slug: string;
  name: string;
  image: string;
  imageAlt: string;
  priceMinor: number;
  currency: string;
  /** Epoch ms the product was added; addition order is the column order. */
  addedAt: number;
};

export const productCompareKey = "sirocommerce:product-compare";
export const productCompareEvent = "siro:product-compare-updated";
export const productCompareDefaultMax = 4;

const slugPattern = /^[A-Za-z0-9][A-Za-z0-9._~-]{0,159}$/;
const currencyPattern = /^[A-Z]{3}$/;

function storageOrUndefined(): Storage | undefined {
  if (typeof window === "undefined") return undefined;
  try {
    return window.localStorage;
  } catch {
    return undefined;
  }
}

function safeSlug(value: unknown): string | undefined {
  return typeof value === "string" && slugPattern.test(value) ? value : undefined;
}

function safeName(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const name = value.trim();
  return name !== "" && name.length <= 200 ? name : undefined;
}

function safeImage(value: unknown): string {
  if (typeof value !== "string") return "";
  const image = value.trim();
  if (image.startsWith("/") && !image.startsWith("//")) return image.slice(0, 2048);
  if (/^https?:\/\//i.test(image)) return image.slice(0, 2048);
  return "";
}

function safeImageAlt(value: unknown, fallback: string): string {
  return typeof value === "string" && value.trim() !== "" ? value.trim().slice(0, 200) : fallback;
}

function toStored(product: CompareProduct): CompareProduct | undefined {
  const slug = safeSlug(product.slug);
  const name = safeName(product.name);
  const priceMinor = Number.isSafeInteger(product.priceMinor) && product.priceMinor >= 0 ? product.priceMinor : undefined;
  const currency = typeof product.currency === "string" && currencyPattern.test(product.currency) ? product.currency : undefined;
  const addedAt = typeof product.addedAt === "number" && Number.isFinite(product.addedAt) && product.addedAt > 0 ? product.addedAt : undefined;
  if (!slug || !name || priceMinor === undefined || !currency || addedAt === undefined) return undefined;
  return {
    slug,
    name,
    image: safeImage(product.image),
    imageAlt: safeImageAlt(product.imageAlt, name),
    priceMinor,
    currency,
    addedAt,
  };
}

/**
 * Reads the stored list, dropping malformed entries. A list longer than
 * `maxItems` is trimmed oldest-first (a lowered admin max must never
 * silently keep the newest picks and drop the oldest without a rule — the
 * rule is oldest-first). No TTL: the list is an explicit shortlist.
 */
export function readCompareList(
  maxItems: number = productCompareDefaultMax,
  storage: Storage | undefined = storageOrUndefined(),
): CompareProduct[] {
  if (!storage) return [];
  try {
    const parsed: unknown = JSON.parse(storage.getItem(productCompareKey) ?? "null");
    if (!Array.isArray(parsed)) return [];
    const seen = new Set<string>();
    const items: CompareProduct[] = [];
    for (const entry of parsed) {
      if (!entry || typeof entry !== "object") continue;
      const record = entry as Record<string, unknown>;
      const stored = toStored({
        slug: record.slug as string,
        name: record.name as string,
        image: record.image as string,
        imageAlt: record.imageAlt as string,
        priceMinor: typeof record.priceMinor === "number" ? record.priceMinor : Number.NaN,
        currency: record.currency as string,
        addedAt: typeof record.addedAt === "number" ? record.addedAt : Number.NaN,
      });
      if (!stored || seen.has(stored.slug)) continue;
      seen.add(stored.slug);
      items.push(stored);
    }
    // Stored order is addition order; oldest first, so trimming from the
    // front drops the oldest picks.
    const cap = Math.floor(maxItems);
    if (cap <= 0) return [];
    return items.slice(-cap);
  } catch {
    return [];
  }
}

function writeList(list: CompareProduct[], storage: Storage | undefined): CompareProduct[] {
  if (storage) {
    try {
      storage.setItem(productCompareKey, JSON.stringify(list));
    } catch {
      return list;
    }
    if (typeof window !== "undefined") {
      window.dispatchEvent(new Event(productCompareEvent));
    }
  }
  return list;
}

export type AddCompareResult =
  | { added: true; list: CompareProduct[] }
  | { added: false; reason: "duplicate" | "full" | "invalid"; list: CompareProduct[] };

/** Adds a product snapshot. Never evicts: at the max the add is refused. */
export function addCompareProduct(
  product: CompareProduct,
  maxItems: number = productCompareDefaultMax,
  storage: Storage | undefined = storageOrUndefined(),
): AddCompareResult {
  const current = readCompareList(maxItems, storage);
  const stored = toStored(product);
  if (!stored) return { added: false, reason: "invalid", list: current };
  if (current.some((item) => item.slug === stored.slug)) return { added: false, reason: "duplicate", list: current };
  if (current.length >= Math.max(0, Math.floor(maxItems))) return { added: false, reason: "full", list: current };
  const next = [...current, stored];
  return { added: true, list: writeList(next, storage) };
}

export function removeCompareProduct(
  slug: string,
  maxItems: number = productCompareDefaultMax,
  storage: Storage | undefined = storageOrUndefined(),
): CompareProduct[] {
  const current = readCompareList(maxItems, storage);
  const next = current.filter((item) => item.slug !== slug);
  if (next.length === current.length) return current;
  return writeList(next, storage);
}

export function clearCompareList(storage: Storage | undefined = storageOrUndefined()): void {
  try {
    storage?.removeItem(productCompareKey);
  } catch {
    return;
  }
  if (typeof window !== "undefined") {
    window.dispatchEvent(new Event(productCompareEvent));
  }
}
