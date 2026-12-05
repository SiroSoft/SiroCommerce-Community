import type { EcosystemCatalogItem } from "@/services/storefront-theme.service";

export type ThemeStatusFilter = "all" | "published" | "planned" | "deprecated";

export const THEME_STATUS_FILTERS: ReadonlyArray<{ id: ThemeStatusFilter; label: string }> = [
  { id: "all", label: "All statuses" },
  { id: "published", label: "Published" },
  { id: "planned", label: "Planned" },
  { id: "deprecated", label: "Deprecated" },
];

export const THEME_STATUS_LABELS: Record<string, string> = {
  published: "Published",
  planned: "Planned",
  deprecated: "Deprecated",
};

export const THEME_LICENSE_LABELS: Record<EcosystemCatalogItem["license_status"], string> = {
  not_required: "License not required",
  valid: "License valid",
  missing: "License missing",
  expired: "License expired",
  grace: "License in grace",
};

export function themeStatusLabel(status: string): string {
  return THEME_STATUS_LABELS[status] ?? status;
}

export function themeStatusVariant(status: string): "success" | "warning" | "outline" {
  if (status === "published") return "success";
  if (status === "planned") return "warning";
  return "outline";
}

export function themeLicenseVariant(
  status: EcosystemCatalogItem["license_status"],
): "success" | "warning" | "destructive" | "outline" {
  if (status === "valid" || status === "not_required") return "success";
  if (status === "grace") return "warning";
  if (status === "missing" || status === "expired") return "destructive";
  return "outline";
}

const CORE_THEME_PREVIEWS = new Set(["fashion", "pharmacy", "fnb"]);

const CORE_THEME_PRESETS: Record<string, string> = {
  "siro/fashion": "fashion",
  "siro/pharmacy": "pharmacy",
  "siro/fnb": "fnb",
};

/** Free core themes map to first-party vertical presets and can be applied. */
export function themeApplyTarget(item: Pick<EcosystemCatalogItem, "id" | "edition" | "status">): string | null {
  if (item.edition !== "free" || item.status !== "published") return null;
  return CORE_THEME_PRESETS[item.id] ?? null;
}

/**
 * Core themes ship preview art in the storefront media library. Pro/catalog
 * themes provide preview_url; use the bundled preview before falling back to
 * an empty tile.
 */
const STOREFRONT_URL = (process.env.NEXT_PUBLIC_STOREFRONT_URL || "https://ecommerce.sirophp.com").replace(/\/+$/, "");

/** Preview art lives in the storefront media library, not the admin origin. */
function storefrontMedia(path: string): string {
  return path.startsWith("/media/") ? `${STOREFRONT_URL}${path}` : path;
}

export function themePreviewUrl(item: Pick<EcosystemCatalogItem, "id" | "preview_url">): string | null {
  const direct = safeThemeUrl(item.preview_url);
  if (direct) return storefrontMedia(direct);
  const key = item.id.split("/").pop()?.toLowerCase() ?? "";
  return CORE_THEME_PREVIEWS.has(key) ? storefrontMedia(`/media/theme-previews/${key}.jpg`) : null;
}

export function safeThemeUrl(value: string | null | undefined): string | null {
  if (typeof value !== "string") return null;
  const candidate = value.trim();
  if (!candidate || /[\u0000-\u001f]/.test(candidate)) return null;
  if (candidate.startsWith("/") && !candidate.startsWith("//") && !candidate.startsWith("/\\")) {
    return candidate;
  }
  try {
    const url = new URL(candidate);
    if (url.protocol !== "https:" || url.username || url.password) return null;
    return url.toString();
  } catch {
    return null;
  }
}

export function themeInitial(item: Pick<EcosystemCatalogItem, "name" | "id">): string {
  const source = item.name.trim() || item.id.split("/").pop() || item.id;
  const words = source.split(/[\s_-]+/).filter(Boolean);
  if (words.length >= 2) return `${words[0][0] ?? ""}${words[1][0] ?? ""}`.toUpperCase();
  return source.slice(0, 2).toUpperCase();
}

export function filterThemesByStatus(
  items: EcosystemCatalogItem[],
  status: ThemeStatusFilter,
): EcosystemCatalogItem[] {
  if (status === "all") return items;
  return items.filter((item) => item.status === status);
}
