import { storefrontCurrencyId } from "@/lib/scope-env";
import type { Metadata } from "next";
import type { ReactNode } from "react";
import { CatalogRequestError, catalog } from "@/services/catalog";
import { CatalogState } from "@/components/CatalogState";
import { HomepageRenderer } from "@/components/HomepageRenderer";
import { CampaignHero } from "@/components/merchandising/CampaignHero";
import { CollectionDirectory } from "@/components/merchandising/CollectionDirectory";
import { EditorialCollection } from "@/components/merchandising/EditorialCollection";
import { EditorialStory } from "@/components/merchandising/EditorialStory";
import { ServiceProof } from "@/components/merchandising/ServiceProof";
import { BannerGrid } from "@/components/merchandising/BannerGrid";
import { UspStrip } from "@/components/merchandising/UspStrip";
import { FaqAccordion } from "@/components/merchandising/FaqAccordion";
import { siteUrl } from "@/lib/locale";
import { requestLocale, requestScope } from "@/lib/request-locale";
import { getConfiguredStorefrontConfig } from "@/services/storefront-config";
import { getPreviewTheme } from "@/services/preview-theme";
import type { HomepageSectionType } from "@/homepage/types";
import { CategoryShortcuts, FlashOfferStrip, resolveCategoryHref, TrustBand, type HomeCategoryLink } from "@/homepage/sections";
import { localizeCategoryName } from "@/lib/navigation";
import { hasSectionContent, readTextProp } from "@/homepage/section-data";
import { localizeThemeText, verticalCopyFor } from "@/lib/theme-copy";
import { LazyRecommendationSurface as RecommendationSurface } from "@/components/lazy/LazyRecommendationSurface";
import { resolveFeaturedRecommendations } from "@/services/recommendations";
import { jsonLd } from "@/lib/structured-data";
import { ExperimentSlot } from "@/components/ExperimentSlot";

export async function generateMetadata(): Promise<Metadata> { const config = await getConfiguredStorefrontConfig({ previewTheme: await getPreviewTheme() }); const locale = await requestLocale(); const copy = (await import("@/lib/i18n")).getCopy(locale); const vertical = verticalCopyFor(config.theme.key, config.vertical.key, copy); const title = `${config.brand.name} — ${vertical.homeTitle ?? copy.home.title}`; const description = vertical.homeDescription ?? copy.home.description; return { title, description, alternates: { canonical: "/" }, openGraph: { title, description, url: siteUrl(), locale, type: "website" }, other: { "content-language": locale, "x-commerce-currency": config.scope?.currency ?? storefrontCurrencyId() } }; }

export default async function Home() {
  const config = await getConfiguredStorefrontConfig({ previewTheme: await getPreviewTheme() });
  const locale = await requestLocale();
  const copy = (await import("@/lib/i18n")).getCopy(locale);
  const apiScope = await requestScope();
  let products;
  try { products = await catalog(apiScope, locale).listProducts(); } catch (error) { if (error instanceof CatalogRequestError) return <CatalogState error={error} locale={locale} />; throw error; }
  if (products.length === 0) return <section className="page-intro catalog-empty" aria-labelledby="empty-catalog-title"><p className="eyebrow">{copy.emptyCatalog.eyebrow}</p><h1 id="empty-catalog-title">{copy.emptyCatalog.title}</h1><p>{copy.emptyCatalog.copy}</p><div className="state-actions"><a className="text-link" href="/search">{copy.emptyCatalog.search}</a></div></section>;
  const favorites = [...products].sort((a, b) => b.rating - a.rating || b.reviewCount - a.reviewCount || a.id.localeCompare(b.id)).slice(0, 4);
  const newEdit = products.filter((product) => product.tags.includes("new")).slice(0, 4);
  const campaignProduct = newEdit[0] ?? products[0];
  const storyProduct = products.find((product) => product.category === "home") ?? products[0];
  const categoryLinks: HomeCategoryLink[] = (() => {
    const bySlug = new Map<string, HomeCategoryLink>();
    for (const product of products) {
      const slug = product.category;
      if (!slug) continue;
      const existing = bySlug.get(slug);
      if (existing) existing.count += 1;
      else bySlug.set(slug, { slug, label: localizeCategoryName(slug, product.categoryName, copy), href: resolveCategoryHref(slug), count: 1 });
      if (bySlug.size >= 6) break;
    }
    return [...bySlug.values()];
  })();
  // Theme-authored section copy ships in English; localize every string
  // prop through the themeCopy dictionary at render time (preview presets
  // bypass the backend heal). URLs/images are never translated.
  const localizeProps = (value: unknown, key?: string): unknown => {
    if (typeof value === "string") return key === "href" || key === "image" || key === "image_alt" || key === "ctaHref" || key === "exploreHref" || key === "source" || key === "icon" ? value : localizeThemeText(value, copy);
    if (Array.isArray(value)) return value.map((item) => localizeProps(item));
    if (value && typeof value === "object") return Object.fromEntries(Object.entries(value as Record<string, unknown>).map(([k, v]) => [k, localizeProps(v, k)]));
    return value;
  };
  const localized = (props: Record<string, unknown>) => localizeProps(props) as Record<string, unknown>;
  const text = (props: Record<string, unknown>, key: string) => readTextProp(props, key);
  const homepageRenderers: Record<HomepageSectionType, (props: Record<string, unknown>) => ReactNode> = {
    campaign_hero: (rawProps) => { const props = localized(rawProps); return campaignProduct ? <div className="sf-media-campaign"><div className="sf-media-hero-shell"><CampaignHero product={campaignProduct} locale={locale} hero={props} /></div><FlashOfferStrip products={products} locale={locale} /></div> : null; },
    collection_directory: (rawProps) => { const props = localized(rawProps); return <CollectionDirectory products={products} locale={locale} themeKey={config.theme.key} verticalKey={config.vertical.key} heading={{ eyebrow: text(props, "eyebrow"), title: text(props, "title"), description: text(props, "description"), browseLabel: text(props, "browseLabel") }} />; },
    editorial_story: (rawProps) => { const props = localized(rawProps); const image = text(props, "image"); return storyProduct ? <EditorialStory product={storyProduct} locale={locale} story={{ eyebrow: text(props, "eyebrow"), title: text(props, "title"), description: text(props, "description"), note: text(props, "note"), ctaLabel: text(props, "ctaLabel"), ctaHref: text(props, "ctaHref"), image: image && (image.startsWith("/") || /^https?:\/\//.test(image)) ? image : undefined, imageAlt: text(props, "image_alt") }} /> : null; },
    product_collection: (rawProps) => {
      const props = localized(rawProps);
      const source = props.source === "tag:new" ? "new" : "featured";
      const collection = source === "new" ? newEdit : favorites;
      const cta = props.cta && typeof props.cta === "object" && !Array.isArray(props.cta) ? props.cta as Record<string, unknown> : undefined;
      const ctaHref = typeof cta?.href === "string" && cta.href.startsWith("/") ? cta.href : "/search?sort=featured";
      const ctaLabel = typeof cta?.label === "string" && cta.label.trim() ? cta.label : source === "new" ? copy.editorial.seeEdit : copy.editorial.shopFavorites;
      return <EditorialCollection eyebrow={text(props, "eyebrow") ?? (source === "new" ? copy.editorial.justArrived : copy.editorial.favorites)} title={text(props, "title") ?? (source === "new" ? copy.editorial.newEdit : copy.editorial.favoritesTitle)} description={text(props, "description") ?? (source === "new" ? copy.editorial.newEditCopy : copy.editorial.favoritesCopy)} href={ctaHref} linkLabel={ctaLabel} products={collection} locale={locale} emptyTitle={copy.editorial.betweenSeasons} emptyCopy={copy.editorial.betweenRecovery} cardVariant={config.presentation.productCardVariant} listVariant={config.presentation.productListVariant} />;
    },
    service_proof: (rawProps) => { const props = localized(rawProps); const points = Array.isArray(props.points) ? (props.points as Array<Record<string, unknown>>).flatMap((point) => typeof point.title === "string" && typeof point.copy === "string" ? [{ title: point.title, copy: point.copy }] : []) : undefined; return <ServiceProof locale={locale} proof={{ eyebrow: text(props, "eyebrow"), title: text(props, "title"), exploreLabel: text(props, "exploreLabel"), exploreHref: text(props, "exploreHref"), points }} />; },
    trust_strip: (props) => <TrustBand locale={locale} props={localized(props)} />,
    category_links: (props) => <CategoryShortcuts categories={categoryLinks} props={localized(props)} locale={locale} themeKey={config.theme.key} verticalKey={config.vertical.key} />,
    banner_grid: (props) => <BannerGrid props={localized(props)} locale={locale} />,
    usp_strip: (props) => <UspStrip props={localized(props)} locale={locale} />,
    faq: (props) => <FaqAccordion props={localized(props)} locale={locale} />,
  };
  const scope = config.scope;
  return <>
    {scope && <ExperimentSlot config={config.experiments} scope={scope} experimentId="homepage_notice" variants={{ control: null, alternate: <p className="trust-strip" role="note">{copy.home.experimentNotice}</p> }} fallback={null} />}
    <HomepageRenderer sections={config.homepage.sections} render={(section) => homepageRenderers[section.type](section.props)} hasData={(section) => section.type !== "campaign_hero" ? hasSectionContent(section.type, section.props) : Boolean(campaignProduct)} />
    <RecommendationSurface products={resolveFeaturedRecommendations(products).products} catalogProducts={products} recommendationId="homepage-featured" source="catalog-fallback" eyebrow={copy.recommendation.forLater} title={copy.recommendation.fewThings} cardVariant={config.presentation.productCardVariant} />
     <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLd({ "@context": "https://schema.org", "@type": "WebSite", inLanguage: locale, name: config.brand.name, url: siteUrl(), potentialAction: { "@type": "SearchAction", target: `${siteUrl("/search")}?q={search_term_string}`, "query-input": "required name=search_term_string" } }) }} />
  </>;
}
