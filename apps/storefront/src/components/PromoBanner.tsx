"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

import { useEffect, useState } from "react";
import { readScopeCookie } from "@/lib/scope-cookie";
import { preferRasterRendition } from "@/lib/product-image";

type Banner = { title: string; enabled: boolean; image: string };

export function PromoBanner() {
  const [banner, setBanner] = useState<Banner | null>(null);
  useEffect(() => {
    const base = process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "";
    if (!base) return;
    fetch(`${base}/api/configuration/public`, {
      headers: {
        "X-Store-Id": storefrontStoreId(),
        "X-Channel-Id": storefrontChannelId(),
        "X-Locale": readScopeCookie().locale ?? storefrontLocaleId(),
        "X-Currency": readScopeCookie().currency ?? storefrontCurrencyId(),
      },
    })
      .then((r) => r.json().catch(() => ({})))
      .then((j: { data?: { promo_banner?: Banner } }) => {
        const b = j.data?.promo_banner;
        if (b && b.enabled && (b.title || b.image)) setBanner(b);
      })
      .catch(() => {});
  }, []);
  if (!banner) return null;
  return (
    <div className="promo-banner" role="banner" style={{ background: "var(--theme-paper)", borderBottom: "1px solid var(--line)", padding: "8px 16px", textAlign: "center" }}>
      {banner.image ? <img src={preferRasterRendition(banner.image)} alt={banner.title} width={1200} height={300} loading="lazy" decoding="async" style={{ maxHeight: 60, margin: "0 auto" }} /> : null}
      {banner.title ? <p style={{ margin: banner.image ? "8px 0 0" : 0, fontWeight: 600 }}>{banner.title}</p> : null}
    </div>
  );
}
