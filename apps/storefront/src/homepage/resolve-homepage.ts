import type { HomepageSection, HomepageSectionType } from "./types";
import { isHomepageSectionType } from "./registry";
import { healThemeHref } from "@/lib/theme-href";
import { getCopy, type Locale } from "@/lib/i18n";
const sectionTypes: HomepageSectionType[] = ["campaign_hero", "collection_directory", "editorial_story", "product_collection", "service_proof", "trust_strip", "category_links", "banner_grid", "usp_strip", "faq"];
const nestedSectionTypes = new Set<HomepageSectionType>(["banner_grid", "usp_strip", "faq"]);
export const defaultSections: HomepageSection[] = [
  { id: "campaign", type: "campaign_hero", enabled: true, order: 10, props: {} }, { id: "categories", type: "category_links", enabled: true, order: 15, props: {} }, { id: "new-edit", type: "product_collection", enabled: true, order: 20, props: { source: "tag:new" } }, { id: "collections", type: "collection_directory", enabled: true, order: 30, props: {} }, { id: "story", type: "editorial_story", enabled: true, order: 40, props: {} }, { id: "favorites", type: "product_collection", enabled: true, order: 50, props: { source: "featured" } }, { id: "proof", type: "service_proof", enabled: true, order: 60, props: {} }, { id: "trust", type: "trust_strip", enabled: true, order: 65, props: {} },
];
function sanitizeItemValue(value: unknown): string | Record<string, string> | undefined {
  if (typeof value === "string" && value.trim()) return value.trim().slice(0, 500);
  if (value && typeof value === "object" && !Array.isArray(value)) {
    const nested: Record<string, string> = {};
    for (const [key, child] of Object.entries(value as Record<string, unknown>)) {
      if (/^[a-zA-Z_]+$/.test(key) && typeof child === "string" && child.trim()) nested[key] = child.trim().slice(0, 500);
    }
    return Object.keys(nested).length > 0 ? nested : undefined;
  }
  return undefined;
}
function sanitizeItemList(value: unknown[]): Record<string, unknown>[] {
  return value.slice(0, 20).flatMap((entry) => {
    if (!entry || typeof entry !== "object" || Array.isArray(entry)) return [];
    const item: Record<string, unknown> = {};
    for (const [key, itemValue] of Object.entries(entry as Record<string, unknown>)) {
      if (!/^[a-zA-Z_]+$/.test(key)) continue;
      const clean = sanitizeItemValue(itemValue);
      if (clean !== undefined) item[key] = clean;
    }
    return Object.keys(item).length > 0 ? [item] : [];
  });
}
function sanitizeProps(raw: unknown, type: HomepageSectionType): Record<string, unknown> {
  if (!raw || typeof raw !== "object") return {};
  const props: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(raw as Record<string, unknown>)) {
    // camelCase keys are real props (trust_strip shippingTitle/returnsCopy/
    // supportTitle); a lowercase-only gate silently stripped them and the
    // section fell back to generic copy.
    if (!/^[a-zA-Z_]+$/.test(key)) continue;
    if (typeof value === "string") props[key] = value.slice(0, 2000);
    else if (typeof value === "number" && Number.isFinite(value)) props[key] = value;
    else if (typeof value === "boolean") props[key] = value;
    else if (nestedSectionTypes.has(type) && Array.isArray(value)) props[key] = sanitizeItemList(value);
    // Single-object props (e.g. campaign_hero's cta {label, href}) keep only
    // their string children, same as nested list items. Without this the
    // hero CTA was silently stripped and H1 could never render it.
    else if (value && typeof value === "object" && !Array.isArray(value)) {
      const clean = sanitizeItemValue(value);
      if (clean !== undefined && typeof clean !== "string") props[key] = clean;
    }
  }
  return props;
}
export function resolveHomepageSections(value: unknown, locale?: Locale): HomepageSection[] {
  if (!Array.isArray(value) || value.length === 0) return defaultSections;
  const resolved = value.flatMap((item, index) => {
    if (!item || typeof item !== "object") return [];
    const raw = item as Record<string, unknown>;
    const type = raw.type;
    const id = typeof raw.id === "string" && /^[a-z0-9][a-z0-9_-]{0,60}$/i.test(raw.id) ? raw.id : `section-${index}`;
    const order = typeof raw.order === "number" && Number.isFinite(raw.order) ? Math.max(0, Math.min(1000, raw.order)) : index;
    if (!sectionTypes.includes(type as HomepageSectionType) || !isHomepageSectionType(type)) return [];
    return [{ id, type, enabled: raw.enabled !== false, order, props: sanitizeProps(raw.props, type as HomepageSectionType) } as HomepageSection];
  }).sort((a, b) => a.order - b.order || a.id.localeCompare(b.id));
  const healed = resolved.map((section) => ({ ...section, props: localizeSectionCopy(healSectionHrefs(section.props), locale) }));
  return healed.length > 0 ? healed : defaultSections;
}

/** Banner/CTA hrefs in theme sections get the same route heal as nav. */
function healSectionHrefs(value: unknown): Record<string, unknown> {
  if (!value || typeof value !== "object") return {};
  const out: Record<string, unknown> = {};
  for (const [key, entry] of Object.entries(value as Record<string, unknown>)) {
    if (key === "href" && typeof entry === "string") out[key] = healThemeHref(entry);
    else if (Array.isArray(entry)) out[key] = entry.map((item) => (item && typeof item === "object" ? healSectionHrefs(item) : item));
    else if (entry && typeof entry === "object") out[key] = healSectionHrefs(entry);
    else out[key] = entry;
  }
  return out;
}

const LOCALIZABLE_KEYS = new Set(["title", "eyebrow", "description", "subtitle", "label", "question", "answer", "copy"]);

/** Theme section copy ships in English; translate shipped strings via the
 * themeCopy dictionary for the shopper's locale (merchant strings pass
 * through). */
function localizeSectionCopy(value: Record<string, unknown>, locale?: Locale): Record<string, unknown> {
  if (!locale || locale === "en") return value;
  const dictionary = getCopy(locale).themeCopy as Record<string, string>;
  const walk = (entry: unknown, key?: string): unknown => {
    if (typeof entry === "string") return key && LOCALIZABLE_KEYS.has(key) ? dictionary[entry] ?? entry : entry;
    if (Array.isArray(entry)) return entry.map((item) => walk(item));
    if (entry && typeof entry === "object") {
      return Object.fromEntries(Object.entries(entry as Record<string, unknown>).map(([k, v]) => [k, walk(v, k)]));
    }
    return entry;
  };
  return walk(value) as Record<string, unknown>;
}
