import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { cache } from "react";
import { Breadcrumbs } from "@/components/Breadcrumbs";
import { fill, getCopy } from "@/lib/i18n";
import { requestLocale } from "@/lib/request-locale";
import { siteUrl } from "@/lib/locale";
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

const loadCategory = cache(
  async (
    slug: string,
    tag?: string,
    search?: string,
    page = 1,
  ): Promise<{ list: BlogList; unavailable: boolean }> => {
    try {
      return { list: await fetchBlogPosts({ category: slug, tag, search, page }), unavailable: false };
    } catch (error) {
      // 404 = plugin not installed (disabled state); other failures are
      // backend errors and render the unavailable state, not "disabled".
      return { list: DISABLED_BLOG_LIST, unavailable: !isBlogNotInstalled(error) };
    }
  },
);

export async function generateMetadata({
  params,
}: {
  params: Promise<{ slug: string }>;
}): Promise<Metadata> {
  const { slug } = await params;
  const copy = getCopy(await requestLocale()).blog;
  const { list } = await loadCategory(slug);
  const category = list.categories.find((entry) => entry.slug === slug);
  if (!list.enabled || !category) {
    return { title: copy.notFound, robots: { index: false, follow: false } };
  }
  const title = fill(copy.categoryTitle, { name: category.name });
  const description = category.description || fill(copy.categoryDescription, { name: category.name });
  return {
    title,
    description,
    alternates: { canonical: `/blog/category/${slug}` },
    openGraph: { title, description, url: siteUrl(`/blog/category/${slug}`), type: "website" },
  };
}

export default async function BlogCategoryPage({
  params,
  searchParams,
}: {
  params: Promise<{ slug: string }>;
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const { slug } = await params;
  const locale = await requestLocale();
  const copy = getCopy(locale).blog;
  const query = await searchParams;
  const search = param(query.q);
  const tag = param(query.tag);
  const page = pageParam(query.page);
  const { list, unavailable } = await loadCategory(slug, tag, search, page);
  const category = list.categories.find((entry) => entry.slug === slug);
  if (list.enabled && !category) notFound();
  const title = category?.name ?? copy.title;
  return (
    <>
      <Breadcrumbs
        current={title}
        locale={locale}
        category={{ label: list.title || copy.title, href: "/blog" }}
      />
      <section className="page-intro">
        <p className="eyebrow">{copy.eyebrow}</p>
        <h1>{title}</h1>
        <p>{category?.description || fill(copy.categoryDescription, { name: title })}</p>
      </section>
      <BlogListView
        list={list}
        copy={copy}
        locale={locale}
        category={slug}
        tag={tag}
        search={search}
        basePath={`/blog/category/${slug}`}
        unavailable={unavailable}
      />
    </>
  );
}
