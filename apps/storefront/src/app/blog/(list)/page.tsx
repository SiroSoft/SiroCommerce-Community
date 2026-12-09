import type { Metadata } from "next";
import { Breadcrumbs } from "@/components/Breadcrumbs";
import { getCopy } from "@/lib/i18n";
import { requestLocale } from "@/lib/request-locale";
import { siteUrl } from "@/lib/locale";
import { jsonLd } from "@/lib/structured-data";
import { DISABLED_BLOG_LIST, fetchBlogPosts, isBlogNotInstalled, type BlogList } from "@/plugins/blog/api";
import { BlogListView } from "@/plugins/blog/components";

export const dynamic = "force-dynamic";

function param(value: string | string[] | undefined): string | undefined {
  const single = Array.isArray(value) ? value[0] : value;
  const trimmed = single?.trim();
  return trimmed ? trimmed.slice(0, 120) : undefined;
}

function pageParam(value: string | string[] | undefined): number {
  const parsed = Number.parseInt(param(value) ?? "1", 10);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : 1;
}

async function loadList(query: {
  tag?: string;
  search?: string;
  page: number;
}): Promise<{ list: BlogList; unavailable: boolean }> {
  try {
    return { list: await fetchBlogPosts(query), unavailable: false };
  } catch (error) {
    // 404 = plugin not installed: same shopper-facing state as
    // merchant-disabled. Anything else is a backend failure and must
    // not masquerade as "blog turned off".
    return { list: DISABLED_BLOG_LIST, unavailable: !isBlogNotInstalled(error) };
  }
}

export async function generateMetadata(): Promise<Metadata> {
  const copy = getCopy(await requestLocale()).blog;
  const { list } = await loadList({ page: 1 });
  const title = list.title || copy.title;
  const description = list.description || copy.description;
  return {
    title,
    description,
    alternates: {
      canonical: "/blog",
      types: { "application/rss+xml": "/blog/rss.xml" },
    },
    robots: list.enabled ? undefined : { index: false, follow: false },
    openGraph: { title, description, url: siteUrl("/blog"), type: "website" },
  };
}

export default async function BlogPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const locale = await requestLocale();
  const copy = getCopy(locale).blog;
  const params = await searchParams;
  const search = param(params.q);
  const tag = param(params.tag);
  const page = pageParam(params.page);
  const { list, unavailable } = await loadList({ tag, search, page });
  const title = list.title || copy.title;
  return (
    <>
      <Breadcrumbs current={title} locale={locale} />
      <section className="page-intro">
        <p className="eyebrow">{copy.eyebrow}</p>
        <h1>{title}</h1>
        <p>{list.description || copy.description}</p>
      </section>
      <BlogListView list={list} copy={copy} locale={locale} tag={tag} search={search} basePath="/blog" unavailable={unavailable} />
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{
          __html: jsonLd({
            "@context": "https://schema.org",
            "@type": "Blog",
            inLanguage: locale,
            name: title,
            url: siteUrl("/blog"),
            blogPost: list.posts.map((post) => ({
              "@type": "BlogPosting",
              headline: post.title,
              url: siteUrl(`/blog/${post.slug}`),
              ...(post.published_at ? { datePublished: post.published_at } : {}),
            })),
          }),
        }}
      />
    </>
  );
}
