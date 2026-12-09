import Link from "next/link";
import { getCopy } from "@/lib/i18n";
import { requestLocale } from "@/lib/request-locale";
import { getConfiguredStorefrontConfig } from "@/services/storefront-config";
import { getPreviewTheme } from "@/services/preview-theme";
import { verticalCopyFor } from "@/lib/theme-copy";

export default async function NotFound() {
  const fullCopy = getCopy(await requestLocale());
  const copy = fullCopy.states;
  let vertical: ReturnType<typeof verticalCopyFor> = {};
  try {
    const config = await getConfiguredStorefrontConfig({ previewTheme: await getPreviewTheme() });
    vertical = verticalCopyFor(config.theme.key, config.vertical.key, fullCopy);
  } catch { /* 404 copy must render even when config is unavailable */ }
  return <section className="state-page" aria-labelledby="not-found-title">
    <p className="eyebrow">{copy.notFoundEyebrow}</p>
    <h1 id="not-found-title">{copy.notFoundTitle}</h1>
    <p>{vertical.notFoundCopy ?? copy.notFoundCopy}</p>
    <div className="state-actions">
      <Link className="button" href="/">{copy.returnHome}</Link>
      <Link className="text-link" href="/search">{vertical.searchCta ?? copy.searchCollection}</Link>
    </div>
  </section>;
}
