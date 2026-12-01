import { cookies } from "next/headers";

/** Cookie set by /preview/start; drives theme preview across every page. */
export const PREVIEW_COOKIE = "siro_theme_preview";

/**
 * The theme key the visitor is previewing, if any. Safe to call from any
 * server component: outside a request context it resolves to undefined.
 * Pages must pass the result into getConfiguredStorefrontConfig — the layout
 * alone is not enough, because each page fetches its own config (C1).
 */
export async function getPreviewTheme(): Promise<string | undefined> {
  try {
    return (await cookies()).get(PREVIEW_COOKIE)?.value;
  } catch {
    return undefined;
  }
}
