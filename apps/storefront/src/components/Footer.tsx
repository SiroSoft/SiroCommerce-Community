import { getCopy, type Locale } from "@/lib/i18n";
import type { StorefrontConfig } from "@/services/storefront-config";
import type { FooterConfig } from "@/theme/types";
import { asFooterLayout } from "@/theme/layouts";
import { resolveNavigation } from "@/lib/navigation";
import { resolveFooterLayout } from "@/components/chrome/footer-layouts";
import { verticalCopyFor } from "@/lib/theme-copy";

export function Footer({ config, locale }: { config?: Pick<StorefrontConfig, "brand" | "navigation" | "policies"> & { footer?: FooterConfig; purchase?: StorefrontConfig["purchase"]; theme?: { key?: string }; vertical?: { key?: string } }; locale?: Locale }) {
  const text = getCopy(locale);
  const shopLinks = resolveNavigation(config?.navigation.items, text.navigation, text.themeCopy);
  const vertical = verticalCopyFor(config?.theme?.key, config?.vertical?.key, text);
  const policyLinks = [
    ...(config?.policies.shippingUrl ? [{ label: text.footer.shippingPolicy, href: config.policies.shippingUrl }] : []),
    ...(config?.policies.returnsUrl ? [{ label: text.footer.returnsPolicy, href: config.policies.returnsUrl }] : []),
    ...(config?.policies.supportUrl ? [{ label: text.footer.supportPolicy, href: config.policies.supportUrl }] : []),
    { label: text.consent.privacyPolicy, href: "/pages/privacy" },
    { label: text.consent.cookiePolicy, href: "/pages/cookie-policy" },
  ];
  const brandName = config?.brand.name ?? "SIRO Commerce";
  const wordmark = config?.brand.wordmark ?? "SIRO/COMMERCE";
  const logoUrl = config?.brand.logoUrl ?? "/brand/siro-commerce-mark.svg";
  const footer = config?.footer ?? { layout: "standard", show_help: true, show_policies: true, columns: [] };
  // Audit P1-4: theme footer columns already carry the shop/help links, so
  // the built-in Shop/Help columns duplicated them (Fashion mega showed
  // SHOP + HELP twice). A custom column with the same title (localized or
  // the authored English) replaces the built-in one; policy links that a
  // custom column already lists are dropped from the Policies column.
  const columns = footer.columns ?? [];
  const columnTitles = new Set(columns.map((column) => column.title.trim().toLowerCase()));
  const columnHrefs = new Set(columns.flatMap((column) => column.links.map((link) => link.href)));
  // Re-audit P1-4: title matching alone missed themed columns ("The
  // collection", "Care services", "Orders") that repeat the auto Shop/Help
  // links under a different name. Drop an auto column when the themed
  // columns already cover two or more of its destinations; a generic
  // footer with a single unrelated column keeps both auto columns.
  const helpHrefs = ["/search", "/account", "/quote", "/pages/shipping", "/pages/returns", "/pages/contact", "/pages/delivery", "/pages/support"];
  const helpCovered = helpHrefs.filter((href) => columnHrefs.has(href)).length >= 2;
  const shopCovered = shopLinks.filter((link) => columnHrefs.has(link.href)).length >= 2;
  const showShop = !shopCovered && !columnTitles.has(text.footer.shop.toLowerCase()) && !columnTitles.has("shop") && !columnTitles.has("menu");
  const showHelp = (footer.show_help ?? true) && !helpCovered && !columnTitles.has(text.footer.help.toLowerCase()) && !columnTitles.has("help");
  const dedupedPolicyLinks = policyLinks.filter((link) => !columnHrefs.has(link.href));
  const footerLayout = asFooterLayout(footer.layout);
  const showQuoteLink = (config?.purchase?.quoteMode ?? "required") === "required";
  const Layout = resolveFooterLayout(footerLayout);
  // Every layout renders h2#footer-heading (minimal in its brand row), so
  // aria-labelledby never dangles.
  return <footer className={footerLayout === "standard" ? "site-footer" : `site-footer footer-${footerLayout}`} data-footer-layout={footerLayout} aria-labelledby="footer-heading">
    <Layout text={text} heading={vertical.footerHeading ?? text.footer.heading} story={vertical.footerStory ?? text.footer.story} brandName={brandName} wordmark={wordmark} logoUrl={logoUrl} shopLinks={shopLinks} policyLinks={dedupedPolicyLinks} showShop={showShop} showHelp={showHelp} showPolicies={(footer.show_policies ?? true) && dedupedPolicyLinks.length > 0} showQuoteLink={showQuoteLink} columns={columns} />
  </footer>;
}
