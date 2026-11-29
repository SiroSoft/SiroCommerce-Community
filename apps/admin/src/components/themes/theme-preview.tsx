import { Paintbrush } from "lucide-react";
import { cn } from "@/lib/utils";
import type { EcosystemCatalogItem } from "@/services/storefront-theme.service";
import { themeInitial, themePreviewUrl } from "./theme-catalog-utils";

export function ThemePreview({
  item,
  className,
}: {
  item: EcosystemCatalogItem;
  className?: string;
}) {
  const preview = themePreviewUrl(item);
  if (preview) {
    return (
      <img
        src={preview}
        alt={`${item.name} preview`}
        loading="lazy"
        className={cn("h-full w-full object-cover", className)}
      />
    );
  }
  return (
    <div
      aria-hidden="true"
      data-testid={`theme-preview-fallback-${item.id}`}
      className={cn(
        "flex h-full w-full flex-col items-center justify-center gap-2 bg-gradient-to-br from-muted via-muted/60 to-primary/10",
        className,
      )}
    >
      <span className="flex h-12 w-12 items-center justify-center rounded-full border bg-background/80 text-base font-semibold text-primary">
        {themeInitial(item)}
      </span>
      <Paintbrush className="h-4 w-4 text-muted-foreground/70" />
    </div>
  );
}
