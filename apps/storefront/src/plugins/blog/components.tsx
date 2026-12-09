import type { CSSProperties } from "react";
import { sanitizeCmsHtml } from "@/lib/cms";
import { fill, type StorefrontCopy } from "@/lib/i18n";
import type { BlogCategory, BlogList, BlogPost, BlogTag } from "./api";

/**
 * Presentational blog views shared by the /blog server pages.
 * Every label comes from locale copy (EN/VI/DE/JA/ZH); post body HTML
 * is re-sanitized here even though the backend sanitizes on save.
 */

export type BlogCopy = StorefrontCopy["blog"];

const gridStyle: CSSProperties = {
  display: "grid",
  // min(280px, 100%) keeps a card from forcing horizontal overflow on
  // narrow viewports where the padded container is under 280px.
  gridTemplateColumns: "repeat(auto-fill, minmax(min(280px, 100%), 1fr))",
  gap: 24,
  margin: "24px 0",
};
const cardStyle: CSSProperties = {
  border: "1px solid #e5e7eb",
  borderRadius: 16,
  overflow: "hidden",
  display: "flex",
  flexDirection: "column",
  minWidth: 0,
};
const coverStyle: CSSProperties = { width: "100%", aspectRatio: "16 / 9", objectFit: "cover", display: "block" };
const cardBodyStyle: CSSProperties = {
  padding: 20,
  display: "flex",
  flexDirection: "column",
  gap: 8,
  flex: 1,
  minWidth: 0,
  // Long unbroken words (e.g. German compounds) wrap instead of
  // stretching the card past the viewport.
  overflowWrap: "anywhere",
};
const metaStyle: CSSProperties = { fontSize: 13, color: "#6b7280", margin: 0, overflowWrap: "anywhere" };
const chipRowStyle: CSSProperties = { display: "flex", flexWrap: "wrap", gap: 8, margin: "12px 0" };
const chipStyle: CSSProperties = {
  border: "1px solid #e5e7eb",
  borderRadius: 999,
  padding: "4px 12px",
  fontSize: 13,
  textDecoration: "none",
  color: "inherit",
  overflowWrap: "anywhere",
  maxWidth: "100%",
};
const chipActiveStyle: CSSProperties = { ...chipStyle, background: "#111827", color: "#fff", borderColor: "#111827" };
const searchRowStyle: CSSProperties = { display: "flex", gap: 8, flexWrap: "wrap", margin: "16px 0" };
const searchInputStyle: CSSProperties = {
  flex: "1 1 240px",
  minWidth: 0,
  padding: "10px 14px",
  border: "1px solid #e5e7eb",
  borderRadius: 10,
  fontSize: 15,
  background: "transparent",
  color: "inherit",
};
const buttonStyle: CSSProperties = {
  padding: "10px 18px",
  borderRadius: 10,
  border: "1px solid #111827",
  background: "#111827",
  color: "#fff",
  fontSize: 15,
  cursor: "pointer",
};
const pagerStyle: CSSProperties = {
  display: "flex",
  alignItems: "center",
  gap: 16,
  margin: "24px 0",
  flexWrap: "wrap",
};

export function formatBlogDate(value: string | null, locale: string): string {
  if (!value) return "";
  const date = new Date(value.replace(" ", "T"));
  if (Number.isNaN(date.getTime())) return "";
  return new Intl.DateTimeFormat(locale, { year: "numeric", month: "long", day: "numeric" }).format(date);
}

export function BlogPostCard({ post, copy, locale }: { post: BlogPost; copy: BlogCopy; locale: string }) {
  const date = formatBlogDate(post.published_at, locale);
  return (
    <article data-testid="blog-post-card" style={cardStyle}>
      {post.cover_image_url ? (
        // Merchant-supplied cover URL; next/image remote patterns are not
        // configured for arbitrary blog CDNs, so a plain img is deliberate.
        // eslint-disable-next-line @next/next/no-img-element
        <img src={post.cover_image_url} alt="" style={coverStyle} loading="lazy" />
      ) : null}
      <div style={cardBodyStyle}>
        <p style={metaStyle}>
          {post.category ? (
            <>
              <a href={`/blog/category/${post.category.slug}`}>{post.category.name}</a>
              {date ? " · " : ""}
            </>
          ) : null}
          {date}
          {date ? " · " : ""}
          {fill(copy.readingTime, { minutes: post.reading_minutes })}
        </p>
        <h2 style={{ fontSize: 20, margin: 0 }}>
          <a href={`/blog/${post.slug}`} style={{ color: "inherit", textDecoration: "none" }}>
            {post.title}
          </a>
        </h2>
        {post.excerpt ? <p style={{ margin: 0, color: "#4b5563" }}>{post.excerpt}</p> : null}
        <p style={{ margin: "auto 0 0" }}>
          <a href={`/blog/${post.slug}`}>{copy.readMore}</a>
        </p>
      </div>
    </article>
  );
}

export interface BlogListViewProps {
  list: BlogList;
  copy: BlogCopy;
  locale: string;
  /** Current filters, for chip/search state and pager links. */
  category?: string;
  tag?: string;
  search?: string;
  /** Base path for pager/search links (`/blog` or `/blog/category/x`). */
  basePath: string;
  /**
   * Backend unreachable/errored (distinct from merchant-disabled):
   * renders the unavailable state with a retry link instead of the
   * disabled message.
   */
  unavailable?: boolean;
}

function listHref(basePath: string, params: Record<string, string | undefined>): string {
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value) search.set(key, value);
  }
  const suffix = search.toString();
  return suffix ? `${basePath}?${suffix}` : basePath;
}

export function BlogListView({ list, copy, locale, category, tag, search, basePath, unavailable }: BlogListViewProps) {
  if (unavailable) {
    return (
      <div data-testid="blog-unavailable" role="alert" style={{ margin: "24px 0", color: "#4b5563" }}>
        <p>{copy.unavailable}</p>
        <p>
          <a href={listHref(basePath, { q: search, tag })}>{copy.tryAgain}</a>
        </p>
      </div>
    );
  }
  if (!list.enabled) {
    return (
      <p data-testid="blog-disabled" style={{ margin: "24px 0", color: "#4b5563" }}>
        {copy.disabled}
      </p>
    );
  }
  const hasFilters = Boolean(category || tag || search);
  return (
    <div data-testid="blog-list">
      <form action={basePath} method="get" role="search" style={searchRowStyle}>
        <label className="sr-only" htmlFor="blog-search">
          {copy.searchLabel}
        </label>
        <input
          id="blog-search"
          data-testid="blog-search-input"
          type="search"
          name="q"
          defaultValue={search ?? ""}
          placeholder={copy.searchPlaceholder}
          style={searchInputStyle}
        />
        {tag ? <input type="hidden" name="tag" value={tag} /> : null}
        <button type="submit" style={buttonStyle}>
          {copy.searchButton}
        </button>
        <a href="/blog/rss.xml" style={{ alignSelf: "center" }}>
          {copy.rss}
        </a>
      </form>

      {list.categories.length > 0 ? (
        <nav aria-label={copy.categories} data-testid="blog-categories" style={chipRowStyle}>
          <a href="/blog" style={!category ? chipActiveStyle : chipStyle}>
            {copy.allPosts}
          </a>
          {list.categories.map((entry: BlogCategory) => (
            <a
              key={entry.slug}
              href={`/blog/category/${entry.slug}`}
              style={category === entry.slug ? chipActiveStyle : chipStyle}
              aria-current={category === entry.slug ? "page" : undefined}
            >
              {fill(copy.categoryWithCount, { name: entry.name, count: entry.posts })}
            </a>
          ))}
        </nav>
      ) : null}

      {list.tags.length > 0 ? (
        <nav aria-label={copy.tags} data-testid="blog-tags" style={chipRowStyle}>
          {list.tags.map((entry: BlogTag) => (
            <a
              key={entry.slug}
              href={listHref(basePath, { tag: entry.slug, q: search })}
              style={tag === entry.slug ? chipActiveStyle : chipStyle}
              aria-current={tag === entry.slug ? "page" : undefined}
            >
              {fill(copy.tagLabel, { name: entry.name })}
            </a>
          ))}
        </nav>
      ) : null}

      {search ? (
        <p data-testid="blog-results-for" style={metaStyle}>
          {fill(copy.resultsFor, { query: search, count: list.total })}{" "}
          <a href={basePath}>{copy.clearFilters}</a>
        </p>
      ) : null}

      {list.posts.length === 0 ? (
        <p data-testid="blog-empty" style={{ margin: "24px 0", color: "#4b5563" }}>
          {hasFilters ? copy.emptySearch : copy.empty}
        </p>
      ) : (
        <div style={gridStyle}>
          {list.posts.map((post) => (
            <BlogPostCard key={post.id || post.slug} post={post} copy={copy} locale={locale} />
          ))}
        </div>
      )}

      {list.pages > 1 ? (
        <nav aria-label={copy.pagination} data-testid="blog-pagination" style={pagerStyle}>
          {list.page > 1 ? (
            <a href={listHref(basePath, { q: search, tag, page: String(list.page - 1) })}>{copy.previous}</a>
          ) : null}
          <span>{fill(copy.pageOf, { page: list.page, pages: list.pages })}</span>
          {list.page < list.pages ? (
            <a href={listHref(basePath, { q: search, tag, page: String(list.page + 1) })}>{copy.next}</a>
          ) : null}
        </nav>
      ) : null}
    </div>
  );
}

export function BlogDetailView({
  post,
  related,
  copy,
  locale,
}: {
  post: BlogPost;
  related: BlogPost[];
  copy: BlogCopy;
  locale: string;
}) {
  const date = formatBlogDate(post.published_at, locale);
  const safeBody = sanitizeCmsHtml(post.body);
  return (
    <article data-testid="blog-post">
      <p>
        <a href="/blog">{copy.backToBlog}</a>
      </p>
      <h1 style={{ overflowWrap: "anywhere" }}>{post.title}</h1>
      <p style={metaStyle}>
        {post.author_name ? <>{fill(copy.byAuthor, { author: post.author_name })}{date ? " · " : ""}</> : null}
        {date}
        {date ? " · " : ""}
        {fill(copy.readingTime, { minutes: post.reading_minutes })}
        {post.category ? (
          <>
            {" · "}
            <a href={`/blog/category/${post.category.slug}`}>{post.category.name}</a>
          </>
        ) : null}
      </p>
      {post.cover_image_url ? (
        // eslint-disable-next-line @next/next/no-img-element
        <img
          src={post.cover_image_url}
          alt=""
          style={{ width: "100%", borderRadius: 16, margin: "20px 0", display: "block" }}
        />
      ) : null}
      {safeBody ? (
        <div
          data-testid="blog-post-body"
          className="sf-cms-richtext"
          dangerouslySetInnerHTML={{ __html: safeBody }}
        />
      ) : post.excerpt ? (
        <p>{post.excerpt}</p>
      ) : null}
      {post.tags.length > 0 ? (
        <nav aria-label={copy.tags} data-testid="blog-post-tags" style={chipRowStyle}>
          {post.tags.map((entry) => (
            <a key={entry.slug} href={`/blog?tag=${encodeURIComponent(entry.slug)}`} style={chipStyle}>
              {fill(copy.tagLabel, { name: entry.name })}
            </a>
          ))}
        </nav>
      ) : null}
      {related.length > 0 ? (
        <section aria-label={copy.related} data-testid="blog-related">
          <h2>{copy.related}</h2>
          <div style={gridStyle}>
            {related.map((entry) => (
              <BlogPostCard key={entry.id || entry.slug} post={entry} copy={copy} locale={locale} />
            ))}
          </div>
        </section>
      ) : null}
    </article>
  );
}
