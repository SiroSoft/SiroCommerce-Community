import { describe, expect, it } from "vitest";
import {
  addCompareProduct,
  clearCompareList,
  productCompareKey,
  readCompareList,
  removeCompareProduct,
  type CompareProduct,
} from "@/lib/product-compare";

function memoryStorage(seed?: Record<string, string>): Storage {
  const store = new Map<string, string>(Object.entries(seed ?? {}));
  return {
    get length() {
      return store.size;
    },
    clear: () => store.clear(),
    getItem: (key: string) => store.get(key) ?? null,
    key: (index: number) => Array.from(store.keys())[index] ?? null,
    removeItem: (key: string) => {
      store.delete(key);
    },
    setItem: (key: string, value: string) => {
      store.set(key, value);
    },
  };
}

function product(slug: string, addedAt: number): CompareProduct {
  return { slug, name: `Product ${slug}`, image: `/${slug}.svg`, imageAlt: `Product ${slug}`, priceMinor: 1000, currency: "USD", addedAt };
}

describe("product-compare storage (lib/product-compare)", () => {
  it("adds and dedupes: adding the same slug twice is a no-op", () => {
    const storage = memoryStorage();
    const first = addCompareProduct(product("lamp-a", 1000), 4, storage);
    expect(first.added).toBe(true);
    expect(first.list).toHaveLength(1);
    const second = addCompareProduct(product("lamp-a", 2000), 4, storage);
    expect(second.added).toBe(false);
    if (!second.added) expect(second.reason).toBe("duplicate");
    expect(second.list).toHaveLength(1);
    expect(readCompareList(4, storage)).toHaveLength(1);
  });

  it("remove drops exactly that slug; clear empties", () => {
    const storage = memoryStorage();
    addCompareProduct(product("lamp-a", 1000), 4, storage);
    addCompareProduct(product("lamp-b", 2000), 4, storage);
    expect(removeCompareProduct("lamp-a", 4, storage).map((item) => item.slug)).toEqual(["lamp-b"]);
    clearCompareList(storage);
    expect(readCompareList(4, storage)).toEqual([]);
  });

  it("max enforcement: at 4/4 a 5th add is refused and changes nothing", () => {
    const storage = memoryStorage();
    for (const slug of ["a", "b", "c", "d"]) addCompareProduct(product(slug, 1000), 4, storage);
    const result = addCompareProduct(product("e", 2000), 4, storage);
    expect(result.added).toBe(false);
    if (!result.added) expect(result.reason).toBe("full");
    expect(result.list.map((item) => item.slug)).toEqual(["a", "b", "c", "d"]);
    expect(readCompareList(4, storage).map((item) => item.slug)).toEqual(["a", "b", "c", "d"]);
  });

  it("a lowered max trims a stored list oldest-first on read", () => {
    const storage = memoryStorage();
    for (const slug of ["a", "b", "c", "d"]) addCompareProduct(product(slug, 1000), 4, storage);
    expect(readCompareList(2, storage).map((item) => item.slug)).toEqual(["c", "d"]);
  });

  it("drops corrupt JSON, non-arrays and malformed entries on read", () => {
    const hostile = memoryStorage({
      [productCompareKey]: JSON.stringify([
        { slug: "good", name: "Good", image: "/good.svg", imageAlt: "Good", priceMinor: 100, currency: "USD", addedAt: 1000 },
        { slug: "bad slug!", name: "Bad", image: "/bad.svg", imageAlt: "Bad", priceMinor: 100, currency: "USD", addedAt: 1000 },
        { slug: "no-name", name: "   ", image: "/x.svg", imageAlt: "x", priceMinor: 100, currency: "USD", addedAt: 1000 },
        { slug: "neg-price", name: "Neg", image: "/x.svg", imageAlt: "x", priceMinor: -5, currency: "USD", addedAt: 1000 },
        { slug: "bad-ccy", name: "Ccy", image: "/x.svg", imageAlt: "x", priceMinor: 100, currency: "usd", addedAt: 1000 },
        { slug: "good", name: "Good dup", image: "/good.svg", imageAlt: "Good", priceMinor: 100, currency: "USD", addedAt: 1000 },
        "not-an-object",
        null,
      ]),
    });
    expect(readCompareList(4, hostile).map((item) => item.slug)).toEqual(["good"]);

    const corrupt = memoryStorage({ [productCompareKey]: "{not json" });
    expect(readCompareList(4, corrupt)).toEqual([]);
    const nonArray = memoryStorage({ [productCompareKey]: JSON.stringify({ slug: "x" }) });
    expect(readCompareList(4, nonArray)).toEqual([]);
  });

  it("rejects an invalid snapshot on add without touching the list", () => {
    const storage = memoryStorage();
    const result = addCompareProduct({ slug: "bad slug!", name: "Bad", image: "", imageAlt: "", priceMinor: 100, currency: "USD", addedAt: 1000 }, 4, storage);
    expect(result.added).toBe(false);
    if (!result.added) expect(result.reason).toBe("invalid");
    expect(readCompareList(4, storage)).toEqual([]);
  });
});
