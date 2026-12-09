import type { Metadata } from "next";
import { Header } from "@/components/Header";
import { Footer } from "@/components/Footer";
import { PromoBanner } from "@/components/PromoBanner";
import "./globals.css";
import "./site-extras.css";
import { storefrontLocale } from "@/lib/locale";
import { getConfiguredStorefrontConfig } from "@/services/storefront-config";
import { getPreviewTheme } from "@/services/preview-theme";
import { requestCurrency, requestLocale } from "@/lib/request-locale";
import { ThemeProvider } from "@/theme/ThemeProvider";
import { fontVariablesForTheme } from "@/theme/fonts";
import { resolveWebfontStack } from "@/theme/webfont-stacks";
import { verticalCopyFor } from "@/lib/theme-copy";
import { ThemeMediaProvider } from "@/theme/ThemeMediaContext";
import { PresentationVariantProvider } from "@/presentation/variant-context";
import { siteUrl } from "@/lib/locale";
import { getCopy } from "@/lib/i18n";
import { LocaleProvider } from "@/lib/i18n-client";
import { PwaRuntime } from "@/components/PwaRuntime";
import { StorefrontShell } from "@/components/StorefrontShell";
import { ConsentProvider } from "@/components/consent/ConsentProvider";
import { Slot, SlotProvider, defaultSlotRegistry } from "@/slots";
import { SlotPluginBootstrap } from "@/plugins/SlotPluginBootstrap";

export const viewport = { themeColor: "#1e2420", width: "device-width", initialScale: 1 };
async function previewTheme(): Promise<string | undefined> {
  return getPreviewTheme();
}

export async function generateMetadata(): Promise<Metadata> {
  const preview = await previewTheme();
  const config = await getConfiguredStorefrontConfig({ previewTheme: preview });
  const copy = getCopy(await requestLocale());
  const vertical = verticalCopyFor(config.theme.key, config.vertical.key, copy);
  const homeTitle = vertical.homeTitle ?? copy.home.title;
  const description = vertical.homeDescription ?? copy.home.description;
  // Theme favicon consumer (audit P1): brand.favicon_url shipped in every
  // Pro package but nothing read it, so the tab always showed /icon.svg.
  const favicon = config.brand.faviconUrl ?? config.brand.logoUrl;
  const faviconType = favicon?.endsWith(".svg") ? "image/svg+xml" : favicon?.endsWith(".png") ? "image/png" : favicon?.endsWith(".jpg") || favicon?.endsWith(".jpeg") ? "image/jpeg" : undefined;
  const icons = favicon ? { icon: [{ url: favicon, ...(faviconType ? { type: faviconType } : {}) }], shortcut: favicon } : { icon: [{ url: "/icon.svg", type: "image/svg+xml" }], shortcut: "/icon.svg" };
  return { metadataBase: new URL(siteUrl()), title: { default: preview ? `Preview · ${config.brand.name} — ${homeTitle}` : `${config.brand.name} — ${homeTitle}`, template: `%s | ${config.brand.name}` }, description, applicationName: config.brand.name, keywords: [config.brand.name, "commerce", "shop"], robots: preview ? { index: false, follow: false } : { index: true, follow: true }, alternates: { canonical: siteUrl() }, icons, manifest: "/manifest.webmanifest", openGraph: { title: preview ? `Preview · ${config.brand.name} — ${homeTitle}` : `${config.brand.name} — ${homeTitle}`, description, type: "website", url: siteUrl(), siteName: config.brand.name, locale: storefrontLocale() }, twitter: { card: "summary" } };
}
export default async function RootLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  const preview = await previewTheme();
  const config = await getConfiguredStorefrontConfig({ previewTheme: preview });
  const locale = await requestLocale();
  const currency = await requestCurrency();
  const copy = getCopy(locale);
  const scope = config.scope;
  // The theme tokens live on ThemeProvider's display:contents div inside
  // <body>, so body's own background resolved --paper at :root (the
  // default theme) for every theme. Paint html/body with the active
  // theme's paper/ink directly; descendants still resolve via the div.
  const paper = config.theme.tokens.colors.paper;
  const ink = config.theme.tokens.colors.ink;
  // Body typography cascade (audit P0): --theme-font-body lives on
  // ThemeProvider's div inside <body>, so body's own font-family resolved
  // --sans at :root (Inter 16px for every theme) and descendants inherited
  // that computed value. Paint body with the active theme's body stack and
  // base size directly, like paper/ink above.
  const typography = config.theme.tokens.typography;
  const bodyFont = typography.body_stack ? resolveWebfontStack(typography.body_stack) : undefined;
  const bodySize = typeof typography.base_size === "number" ? typography.base_size : undefined;
  const fontVariables = await fontVariablesForTheme(config.theme, locale);
  return <html lang={locale} className={fontVariables} style={{ backgroundColor: paper }} data-scroll-behavior="smooth" data-store-id={scope?.store_id} data-channel-id={scope?.channel_id} data-locale={scope?.locale} data-currency={scope?.currency}><body style={{ backgroundColor: paper, color: ink, ...(bodyFont ? { fontFamily: bodyFont } : {}), ...(bodySize ? { fontSize: bodySize } : {}) }}><ThemeMediaProvider images={config.productImages}><ThemeProvider theme={config.theme}><PresentationVariantProvider card={config.presentation.productCardVariant} detail={config.presentation.productDetailVariant} list={config.presentation.productListVariant} purchase={config.presentation.purchaseVariant}><LocaleProvider locale={locale}><ConsentProvider><StorefrontShell><SlotProvider registry={defaultSlotRegistry}><SlotPluginBootstrap enabledExtensions={config.extensions} />{preview ? <div className="theme-preview-bar" role="status">Preview theme: <strong>{config.brand.name}</strong> · <a href="/preview">Theme gallery</a> · <a href="/preview/exit">Exit preview</a></div> : null}<PwaRuntime /><a className="skip-link" href="#main-content">{copy.header.skipToContent}</a><Header config={config} locale={locale} currency={currency} /><Slot name="header" as="div" className="sf-slot sf-slot-header" /><PromoBanner /><main id="main-content" className="main">{children}</main><Slot name="footer" as="div" className="sf-slot sf-slot-footer" /><Footer config={config} locale={locale} /></SlotProvider></StorefrontShell></ConsentProvider></LocaleProvider></PresentationVariantProvider></ThemeProvider></ThemeMediaProvider></body></html>;
}
