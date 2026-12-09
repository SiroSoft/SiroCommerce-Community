import { getCopy } from "@/lib/i18n";
import { requestLocale } from "@/lib/request-locale";

/**
 * Skeleton for the /blog list only. Deliberately not mounted on
 * [slug]/category routes: a loading boundary there would stream a
 * 200 shell before notFound() runs (soft-404), per CatalogLoading.
 */
export default async function BlogLoading() {
  const copy = getCopy(await requestLocale()).blog;
  return (
    <section className="page-intro loading-state" aria-busy="true" aria-live="polite" aria-label={copy.loading}>
      <p className="sr-only">{copy.loading}</p>
      <div className="skeleton skeleton-title" aria-hidden="true" />
      <div className="skeleton skeleton-copy" aria-hidden="true" />
      <div className="skeleton skeleton-grid" aria-hidden="true">
        {[0, 1, 2].map((key) => (
          <div className="skeleton-card" key={key} />
        ))}
      </div>
    </section>
  );
}
