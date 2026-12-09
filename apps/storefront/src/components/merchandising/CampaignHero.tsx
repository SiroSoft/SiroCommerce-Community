"use client";

import Link from "next/link";
import type { Product } from "@/types";
import { fill, getCopy, type Locale } from "@/lib/i18n";
import { localizeCategoryName } from "@/lib/navigation";
import { HERO_IMAGE_SIZES, HERO_IMAGE_WIDTHS, srcSetFor } from "@/lib/product-image";
import { useThemeProductImage } from "@/theme/ThemeMediaContext";
import { preferRasterRendition } from "@/lib/product-image";

export function CampaignHero({ product, locale, hero }: { product: Product; locale?: Locale; hero?: Record<string, unknown> }) {
  const copy = getCopy(locale);
  const reviews = product.rating > 0 && product.reviewCount > 0 ? fill(copy.home.heroReviews, { rating: product.rating.toFixed(1), count: product.reviewCount }) : undefined;
  // H1: the hero renders the section props when the theme provides them, so
  // each theme's own headline/eyebrow/CTA shows instead of the same generic
  // copy on every theme. The campaign product is the fallback when a prop
  // is absent. props.image is used only when it is a servable path —
  // theme packages ship "assets/hero.jpg", which the storefront does not
  // serve, so a relative assets/ path must never become an <img> src.
  const heroTitle = typeof hero?.title === "string" && hero.title.trim() ? hero.title.trim().slice(0, 200) : copy.home.title;
  const heroEyebrow = typeof hero?.eyebrow === "string" && hero.eyebrow.trim() ? hero.eyebrow.trim().slice(0, 200) : `${copy.home.eyebrow} · ${localizeCategoryName(product.category, product.categoryName, copy)}`;
  const heroCta = hero?.cta && typeof hero.cta === "object" && !Array.isArray(hero.cta) ? hero.cta as Record<string, unknown> : undefined;
  const ctaLabel = typeof heroCta?.label === "string" && heroCta.label.trim() ? heroCta.label.trim().slice(0, 120) : copy.home.shopCollection;
  const ctaHref = typeof heroCta?.href === "string" && heroCta.href.startsWith("/") && heroCta.href.length <= 500 ? heroCta.href : `/category/${product.category}`;
  // N3: the hero description is per-theme (from the hero section props),
  // not the generic home copy — every preset / theme.json hero carries its
  // own description; the generic line is only the fallback.
  const heroDescription = typeof hero?.description === "string" && hero.description.trim() ? hero.description.trim().slice(0, 200) : copy.home.description;
  const propsImage = typeof hero?.image === "string" && (hero.image.startsWith("/") || /^https?:\/\//.test(hero.image)) ? hero.image.slice(0, 500) : undefined;
  const propsImageAlt = typeof hero?.image_alt === "string" && hero.image_alt.trim() ? hero.image_alt.trim().slice(0, 200) : undefined;
  const demoImage = useThemeProductImage(product.slug, "");
  // Real product photo wins over theme demo imagery (audit P1-5).
  const themeImage = product.image ? "" : demoImage;
  const heroImage = preferRasterRendition(propsImage || product.image || themeImage || "/placeholder-product.svg");
  const heroSrc = propsImage || themeImage ? undefined : srcSetFor(heroImage, HERO_IMAGE_WIDTHS, HERO_IMAGE_SIZES);
  return <section className="hero hero-campaign" aria-labelledby="campaign-title">
    <div className="hero-mesh" aria-hidden="true" />
    <div className="hero-copy">
      {/* Badge is theme copy, not the demo catalog category (APPAREL pill on a pharmacy theme).
          Rendered only when the theme provides one distinct from the eyebrow —
          falling back to the eyebrow duplicated the same line twice. */}
      {typeof hero?.badge === "string" && hero.badge.trim() && hero.badge.trim().slice(0, 80) !== heroEyebrow ? <p className="hero-badge">{hero.badge.trim().slice(0, 80)}</p> : null}
      <p className="eyebrow">{heroEyebrow}</p>
      <h1 id="campaign-title">{heroTitle}</h1>
      <p className="hero-lede">{heroDescription}</p>
      <div className="state-actions">
        <Link className="button" href={ctaHref}>{ctaLabel}</Link>
        <Link className="text-link" href="/search">{copy.discovery.viewAll}</Link>
      </div>
      <ul className="hero-trust">
        <li>{copy.home.heroTrustShipping}</li>
        <li>{copy.home.heroTrustTax}</li>
        <li>{copy.footer.confirmationNote}</li>
      </ul>
    </div>
    <div className="hero-media">
      <img className="hero-image" src={heroImage} srcSet={heroSrc?.srcSet} sizes={heroSrc?.sizes} alt={(propsImage ? propsImageAlt : undefined) ?? product.imageAlt ?? product.name} loading="eager" fetchPriority="high" decoding="async" width="1200" height="1500" />
      {/* Featured pill only when the hero subject is the product itself; a theme-image hero must not feature a mismatched demo product. */}
      {!propsImage && <p className="hero-feature" role="note">{copy.home.featuredNow}: <strong>{product.name}</strong>{reviews && <span> · {reviews}</span>}</p>}
    </div>
  </section>;
}
