import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { cache } from "react";
import { Breadcrumbs } from "@/components/Breadcrumbs";
import { getCopy } from "@/lib/i18n";
import { requestLocale } from "@/lib/request-locale";
import { siteUrl } from "@/lib/locale";
import { jsonLd } from "@/lib/structured-data";
import { fetchBlogPost } from "@/plugins/blog/api";
import { BlogDetailView } from "@/plugins/blog/components";

export const dynamic = "force-dynamic";

// null only for a genuine 404 (missing/draft/disabled). Backend
// failures propagate so the route error boundary renders instead of
// a soft-404 for a post that may exist.
const loadPost = cache(async (slug: string) => fetchBlogPost(slug));

function isValidSlug(value: string): boolean {
  return /^[a-z0-9][a-z0-9-]{0,190}$/.test(value);
}

export async function generateMetadata({
  params,
}: {
  params: Promise<{ slug: string }>;
}): Promise<Metadata> {
  const { slug } = await params;
  const copy = getCopy(await requestLocale()).blog;
  if (!isValidSlug(slug)) return { title: copy.notFound, robots: { index: false, follow: false } };
  const result = await loadPost(slug).catch(() => null);
  if (!result) return { title: copy.notFound, robots: { index: false, follow: false } };
  const { post } = result;
  const canonical = post.seo.canonical_url || `/blog/${post.slug}`;
  return {
    title: post.seo.title,
    description: post.seo.description,
    ...(post.seo.keywords ? { keywords: post.seo.keywords } : {}),
    alternates: { canonical },
    openGraph: {
      title: post.seo.title,
      description: post.seo.description,
      url: canonical.startsWith("/") ? siteUrl(canonical) : canonical,
      type: "article",
      ...(post.published_at ? { publishedTime: post.published_at.replace(" ", "T") } : {}),
      ...(post.author_name ? { authors: [post.author_name] } : {}),
      ...(post.seo.og_image_url ? { images: [{ url: post.seo.og_image_url }] } : {}),
      ...(post.tags.length > 0 ? { tags: post.tags.map((tag) => tag.name) } : {}),
    },
  };
}

export default async function BlogPostPage({
  params,
}: {
  params: Promise<{ slug: string }>;
}) {
  const { slug } = await params;
  if (!isValidSlug(slug)) notFound();
  const locale = await requestLocale();
  const copy = getCopy(locale).blog;
  const result = await loadPost(slug);
  if (!result) notFound();
  const { post, related } = result;
  return (
    <>
      <Breadcrumbs
        current={post.title}
        locale={locale}
        category={{ label: copy.title, href: "/blog" }}
      />
      <BlogDetailView post={post} related={related} copy={copy} locale={locale} />
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{
          __html: jsonLd({
            "@context": "https://schema.org",
            "@type": "BlogPosting",
            inLanguage: locale,
            headline: post.title,
            description: post.seo.description,
            url: siteUrl(`/blog/${post.slug}`),
            ...(post.published_at ? { datePublished: post.published_at.replace(" ", "T") } : {}),
            ...(post.author_name ? { author: { "@type": "Person", name: post.author_name } } : {}),
            ...(post.seo.og_image_url ? { image: [post.seo.og_image_url] } : {}),
            ...(post.category ? { articleSection: post.category.name } : {}),
            ...(post.tags.length > 0 ? { keywords: post.tags.map((tag) => tag.name).join(", ") } : {}),
          }),
        }}
      />
    </>
  );
}
