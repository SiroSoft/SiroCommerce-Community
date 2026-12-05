import { Badge } from "@/components/ui/badge";
import type { CatalogItem } from "@/services/extensions.service";

export const EDITION_VARIANT: Record<string, "success" | "warning" | "outline"> = {
  free: "success",
  pro: "warning",
};

export const LICENSE_LABEL: Record<string, string> = {
  not_required: "License not required",
  valid: "License valid",
  missing: "License missing",
  expired: "License expired",
  grace: "License in grace",
};

export const LICENSE_VARIANT: Record<string, "success" | "warning" | "destructive" | "outline"> = {
  valid: "success",
  not_required: "outline",
  grace: "warning",
  expired: "destructive",
  missing: "destructive",
};

export function licenseLabel(status: string | null): string {
  if (!status) return "License unknown";
  return LICENSE_LABEL[status] ?? status;
}

export function licenseAllowsItem(item: Pick<CatalogItem, "license_required" | "license_status">): boolean {
  if (!item.license_required) return true;
  return item.license_status === "valid" || item.license_status === "grace";
}

const STOREFRONT_URL = (process.env.NEXT_PUBLIC_STOREFRONT_URL || "https://ecommerce.sirophp.com").replace(/\/+$/, "");

export function safeCatalogHref(url: string | null): string | null {
  if (!url) return null;
  // Catalog preview art is served from the storefront media library.
  if (url.startsWith("/media/")) return `${STOREFRONT_URL}${url}`;
  if (url.startsWith("/") && !url.startsWith("//")) return url;
  if (/^https:\/\//i.test(url)) return url;
  return null;
}

export function actionReasonFor(item: CatalogItem, canInstall: boolean, canUpdate: boolean): string | null {
  if (canInstall || canUpdate) return null;
  if (item.action_reason) return item.action_reason;
  if (item.edition === "pro" && item.license_required && (item.license_status === "missing" || item.license_status === "expired")) {
    return `Pro license required. This item cannot be used until a valid ${item.license_sku ?? "Pro"} license is activated.`;
  }
  return null;
}

export function pluginInitial(item: { name?: string; id: string }): string {
  const source = (item.name ?? "").trim() || item.id.split("/").pop() || item.id;
  const words = source.split(/[\s_-]+/).filter(Boolean);
  if (words.length >= 2) return `${words[0][0] ?? ""}${words[1][0] ?? ""}`.toUpperCase();
  return source.slice(0, 2).toUpperCase();
}

export function CatalogBadges({ item }: { item: CatalogItem }) {
  return (
    <div className="flex flex-wrap items-center gap-1">
      <Badge variant={EDITION_VARIANT[item.edition] ?? "outline"}>{item.edition === "pro" ? "Pro" : "Free"}</Badge>
      <Badge variant="outline">{item.status}</Badge>
      <Badge variant={item.compatible ? "outline" : "destructive"}>{item.compatible ? "Compatible" : "Incompatible"}</Badge>
      {item.update_available && <Badge variant="warning">Update available</Badge>}
      <Badge variant={LICENSE_VARIANT[item.license_status] ?? "outline"}>{licenseLabel(item.license_status)}</Badge>
    </div>
  );
}
