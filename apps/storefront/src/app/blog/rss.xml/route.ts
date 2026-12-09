import { siteUrl } from "@/lib/locale";
import { blogRssBackendUrl, blogScopeHeaders } from "@/plugins/blog/api";

/**
 * RSS proxy: /blog/rss.xml -> backend public/rss for the current scope,
 * with this storefront's origin so item links are absolute.
 */
export const dynamic = "force-dynamic";

export async function GET(): Promise<Response> {
  const origin = new URL(siteUrl("/")).origin;
  try {
    const response = await fetch(blogRssBackendUrl(origin), {
      method: "GET",
      cache: "no-store",
      headers: blogScopeHeaders(),
    });
    if (!response.ok) {
      return new Response("Blog feed unavailable", { status: 502 });
    }
    const xml = await response.text();
    return new Response(xml, {
      status: 200,
      headers: {
        "Content-Type": "application/rss+xml; charset=utf-8",
        "Cache-Control": "public, max-age=300",
      },
    });
  } catch {
    return new Response("Blog feed unavailable", { status: 502 });
  }
}
